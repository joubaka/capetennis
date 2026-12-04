<?php

namespace App\Services\Scheduling;

use App\Domain\Draws\Services\ScheduleAvailability;
use App\Models\{DrawAuditLog, Event, Fixture, OrderOfPlay, TeamFixture, Venue};
use Carbon\Carbon;
use Illuminate\Support\Facades\{Cache, DB, Gate};
use Illuminate\Support\Str;

/** Exact shifts of existing bookings; never generates matches or publishes times. */
final class RainDelayService
{
    public function preview(Event $event, array $input): array
    {
        Gate::authorize('event.manage', $event);
        $result = $this->build($event, $input);
        $token = (string) Str::uuid();
        Cache::put($this->key($event, $token), ['input' => $input, 'revision' => $result['revision']], now()->addMinutes(30));
        return $result + ['token' => $token];
    }

    public function apply(Event $event, string $token): array
    {
        Gate::authorize('event.manage', $event);
        return DB::transaction(function () use ($event, $token) {
            Venue::orderBy('id')->limit(1)->lockForUpdate()->get();
            DB::table('events')->where('id', $event->id)->lockForUpdate()->get();
            $drawIds = $event->draws()->orderBy('id')->lockForUpdate()->pluck('id');
            $individualIds = Fixture::whereIn('draw_id', $drawIds)->orderBy('id')->lockForUpdate()->pluck('id');
            $teamIds = TeamFixture::whereIn('draw_id', $drawIds)->orderBy('id')->lockForUpdate()->pluck('id');
            DB::table('fixture_results')->whereIn('fixture_id', $individualIds)->lockForUpdate()->get();
            DB::table('team_fixture_results')->whereIn('team_fixture_id', $teamIds)->lockForUpdate()->get();
            DB::table('team_fixture_players')->whereIn('team_fixture_id', $teamIds)->lockForUpdate()->get();
            DB::table('order_of_plays')->whereIn('fixture_id', $individualIds)->lockForUpdate()->get();
            $saved = Cache::get($this->key($event, $token));
            if (! $saved) throw new \InvalidArgumentException('This preview expired or was already applied. Preview the rain delay again.');
            $result = $this->build($event->fresh(), $saved['input']);
            if (! hash_equals($saved['revision'], $result['revision'])) throw new \InvalidArgumentException('The schedule, results or setup changed. Preview the rain delay again.');
            if ($result['blockers']) throw new \InvalidArgumentException(implode(' ', $result['blockers']));
            $cleared = collect(array_merge($result['unscheduled'], $result['future']));
            app(EventVenueScheduleService::class)->unapplyCorrectionSelection($event,
                $cleared->where('fixture_kind', 'individual')->pluck('fixture_id')->all(),
                $cleared->where('fixture_kind', 'team')->pluck('fixture_id')->all());
            foreach ($result['moved'] as $row) {
                if ($row['fixture_kind'] === 'team') {
                    TeamFixture::whereKey($row['fixture_id'])->whereIn('draw_id', $drawIds)->update(['scheduled_at' => $row['proposed_at'], 'clash_flag' => false]);
                } else {
                    OrderOfPlay::where('fixture_id', $row['fixture_id'])->update(['time' => $row['proposed_at']]);
                }
            }
            foreach (collect(array_merge($result['moved'], $cleared->all()))->groupBy('draw_id') as $drawId => $rows) {
                DrawAuditLog::record((int) $drawId, 'rain_delay_applied', null, [
                    'event_id' => $event->id, 'input' => $saved['input'], 'revision' => $saved['revision'],
                    'assignments' => $rows->all(), 'publication_changed' => false,
                ]);
            }
            // The changed booking revision also rejects a concurrent/retried POST.
            DB::afterCommit(fn () => Cache::forget($this->key($event, $token)));
            return $result;
        });
    }

    private function key(Event $event, string $token): string
    {
        return 'rain-delay:'.$event->id.':'.auth()->id().':'.$token;
    }

    private function build(Event $event, array $input): array
    {
        $draw = $event->draws()->findOrFail($input['draw_id']);
        $venueIds = $event->venues()->pluck('venues.id')->merge(DB::table('draw_venues')->whereIn('draw_id', $event->draws()->pluck('id'))->pluck('venue_id'));
        $venue = Venue::whereIn('id', $venueIds)->findOrFail($input['venue_id']);
        $from = Carbon::parse($input['date'].' '.$input['from_time']);
        $end = Carbon::parse($input['date'].' '.$input['end_time']);
        if ($end->lte($from)) throw new \InvalidArgumentException('End of play must be after the delay starts.');
        $minutes = (int) $input['minutes'];
        if ($minutes < 1 || $minutes > 720) throw new \InvalidArgumentException('Choose a delay between 1 and 720 minutes.');
        $scheduler = app(EventVenueScheduleService::class);
        $publication = app(SchedulePublicationService::class);
        $nodes = $scheduler->rainDelayNodes($event);
        $rows = $publication->workingRows($event)->keyBy('fixture_key');
        $selected = $rows->filter(fn ($row) => (int) $row['venue_id'] === (int) $venue->id
            && (! empty($input['all_draws']) || (int) $row['draw_id'] === (int) $draw->id)
            && substr($row['scheduled_at'], 0, 10) === $input['date'] && Carbon::parse($row['scheduled_at'])->gte($from)
            && isset($nodes[$row['fixture_key']]) && ! $nodes[$row['fixture_key']]['played'] && ! $nodes[$row['fixture_key']]['automatic']);
        if ($selected->isEmpty()) throw new \InvalidArgumentException('There are no unplayed saved matches in this selection.');
        $affectedDrawIds = $selected->pluck('draw_id')->unique();
        if ($event->draws()->whereIn('id', $affectedDrawIds)->where('locked', true)->exists()) throw new \InvalidArgumentException('Unlock the affected draws before applying a rain delay.');
        $future = $rows->filter(fn ($row) => $affectedDrawIds->contains($row['draw_id']) && substr($row['scheduled_at'], 0, 10) > $input['date']
            && isset($nodes[$row['fixture_key']]) && ! $nodes[$row['fixture_key']]['played'] && ! $nodes[$row['fixture_key']]['automatic']);
        $retained = $rows->filter(fn ($row) => $affectedDrawIds->contains($row['draw_id']) && substr($row['scheduled_at'], 0, 10) >= $input['date']
            && isset($nodes[$row['fixture_key']]) && $nodes[$row['fixture_key']]['played']);
        $excluded = $selected->concat($future);
        $draft = json_decode((string) DB::table('event_venue_schedule_drafts')->where('event_id', $event->id)->value('options'), true) ?: [];
        $rest = max(0, (int) ($draft['player_rest'] ?? 60));
        $calendar = ScheduleAvailability::load([$venue->id], collect($nodes)->flatMap(fn ($node) => $node['participants'])->unique()->all(),
            $excluded->where('fixture_kind', 'individual')->pluck('fixture_id')->all(), null, $rest,
            $excluded->where('fixture_kind', 'team')->pluck('fixture_id')->all());
        $fingerprint = $calendar->fingerprint();
        $moved = []; $unscheduled = []; $blockers = [];
        $proposed = $selected->map(fn ($row) => $row + ['proposed_at' => Carbon::parse($row['scheduled_at'])->addMinutes($minutes)->toDateTimeString()]);
        $removedKeys = array_fill_keys($future->keys()->all(), true);
        $courtLabels = $scheduler->fullDayCourtLabels($event);
        foreach ($proposed->sortBy('proposed_at') as $key => $row) {
            $at = Carbon::parse($row['proposed_at']);
            $node = $nodes[$key];
            $slot = $row['fixture_kind'] === 'team' ? app(UnifiedTeamScheduleService::class)->slot($node['fixture']) : $node['fixture']->orderOfPlay;
            $duration = (int) $row['duration'];
            $gap = (int) ($slot?->gap_minutes ?? 0);
            $reason = $at->copy()->addMinutes($duration + $gap)->gt($end) ? 'Finishes after end of play.' : null;
            if (! in_array(ScheduleAvailability::courtKey($row['court']), array_map(fn ($label) => ScheduleAvailability::courtKey((string) $label), $courtLabels[$venue->id] ?? []), true)) $reason = 'The saved court is no longer available at this venue.';
            foreach ($node['dependencies'] as $dependency) {
                if (isset($removedKeys[$dependency])) { $reason = 'An earlier required match needs rescheduling.'; break; }
                $earlier = $proposed->get($dependency) ?? $rows->get($dependency);
                if (! $earlier && isset($nodes[$dependency]) && ! $nodes[$dependency]['automatic']) { $reason = 'An earlier required match has no saved time.'; break; }
                if ($earlier && $this->release($node, $dependency, $earlier, $rest)->gt($at)) {
                    $reason = 'Starts before an earlier match and required rest finish.'; break;
                }
            }
            if (! $reason && ! $calendar->nextAvailableForMatch($at, $duration + $gap, $duration + $rest, $venue->id, $row['court'], $node['participants'], $node['participant_group'])->eq($at)) $reason = 'Court booking or player rest conflicts with the delayed time.';
            if ($reason) { $unscheduled[$key] = $row + ['reason' => $reason]; $removedKeys[$key] = true; continue; }
            $calendar->reserveWithRest($venue->id, $row['court'], $at, $duration + $gap, $duration + $rest, $node['participants'], $node['participant_group']);
            $moved[$key] = $row;
        }
        do {
            $changed = false;
            foreach ($moved as $key => $row) {
                if (! array_intersect_key($removedKeys, array_fill_keys($nodes[$key]['dependencies'], true))) continue;
                $unscheduled[$key] = $row + ['reason' => 'An earlier required match needs rescheduling.'];
                $removedKeys[$key] = true;
                unset($moved[$key]);
                $changed = true;
            }
        } while ($changed);
        // Reject rather than silently changing an unaffected venue or a protected match.
        foreach ($rows as $key => $row) {
            if (isset($removedKeys[$key])) continue;
            foreach ($nodes[$key]['dependencies'] ?? [] as $dependency) {
                if (isset($removedKeys[$dependency])) {
                    $blockers[] = $row['draw_name'].' match '.$row['match_nr'].' depends on a cleared match. Include its venue/draw when replanning.';
                    continue;
                }
                if (! isset($moved[$dependency]) || isset($moved[$key])) continue;
                $earlier = $moved[$dependency];
                if ($this->release($nodes[$key], $dependency, $earlier, $rest)->gt(Carbon::parse($row['scheduled_at']))) $blockers[] = $row['draw_name'].' match '.$row['match_nr'].' at another time or venue would start too early. Replan that dependency first.';
            }
        }
        $result = ['moved' => array_values($moved), 'unscheduled' => array_values($unscheduled), 'future' => $future->values()->all(), 'retained' => $retained->values()->all(),
            'blockers' => array_values(array_unique($blockers)), 'published_count' => $publication->publishedAssignments($event)->whereIn('fixture_key', $excluded->pluck('fixture_key'))->count()];
        $result['input'] = $input;
        $evidence = collect($nodes)->map(function ($node) {
            $fixture = $node['fixture'];
            return [array_diff_key($node, ['fixture' => true]), $fixture->getAttributes(),
                $fixture instanceof TeamFixture ? $fixture->teamTie?->getAttributes() : $fixture->orderOfPlay?->getAttributes(),
                $fixture->fixtureResults->map(fn ($result) => $result->getAttributes())->all()];
        })->all();
        $result['revision'] = hash('sha256', json_encode([$result, $evidence, $fingerprint, $draft, $publication->revision($event),
            $event->draws()->with(['settings', 'venues'])->get()->toArray(),
            DB::table('draw_venue_court_allocations')->whereIn('draw_id', $event->draws()->pluck('id'))->orderBy('id')->get()->all(),
            DB::table('event_venues')->where('event_id', $event->id)->orderBy('id')->get()->all(),
            DB::table('event_venue_courts')->where('event_id', $event->id)->orderBy('id')->get()->all()], JSON_THROW_ON_ERROR));
        return $result;
    }

    private function release(array $node, string $dependency, array $earlier, int $rest): Carbon
    {
        $time = Carbon::parse($earlier['proposed_at'] ?? $earlier['scheduled_at']);
        if (in_array($dependency, $node['programme_start_dependencies'] ?? [], true)) return $time;
        return $time->addMinutes((int) $earlier['duration']
            + (in_array($dependency, $node['day_finish_dependencies'] ?? [], true) ? 0 : $rest));
    }
}

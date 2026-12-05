<?php

namespace App\Services\Scheduling;

use App\Models\{Event, Fixture, FixtureResult, FlexibleMonradDraw};
use App\Domain\Draws\Services\ScheduleAvailability;
use App\Services\Draw\FlexibleMonradService;
use Carbon\Carbon;
use Illuminate\Support\Facades\{Cache, DB};

/** Retains reviewed new Monrad slots, never a permission to save stale assignments. */
final class DayBatchSlotReview
{
    private const TTL = 1800;

    public function supports(Event $event, array $options): bool
    {
        if (empty($options['day_batch']) || empty($options['selected_fixture_keys']) || !empty($options['reschedule_existing'])
            || !empty($options['programme']) || !empty($options['apply_venue_ids']) || count($options['selected_fixture_keys']) > 500) return false;
        $draws = $event->draws()->with(['settings', 'flexibleMonrad'])->whereIn('id', $options['draw_ids'] ?? [])->get();
        return $draws->count() === count($options['draw_ids'] ?? []) && $draws->isNotEmpty()
            && $draws->every(fn ($draw) => !$draw->isTeamDraw() && $draw->usesFlexibleMonrad() && (bool)$draw->flexibleMonrad?->graph);
    }

    public function fingerprint(Event $event, array $options): string
    {
        $drawIds = $options['draw_ids'];
        $draws = DB::table('draws')->where('event_id', $event->id)->whereIn('id', $drawIds)->orderBy('id')->get();
        $graphs = DB::table('flexible_monrad_draws')->whereIn('draw_id', $drawIds)->orderBy('draw_id')->get();
        $registrations = []; $rootSlots = [];
        $graphEvidence = $graphs->map(function ($row) use (&$registrations, &$rootSlots) {
            $graph = json_decode($row->graph ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $map = json_decode($row->fixture_map ?? '[]', true, 512, JSON_THROW_ON_ERROR);
            $registrations = array_merge($registrations, $graph['players'] ?? []);
            foreach ($graph['nodes'] ?? [] as $key=>$node) foreach ($node['sources'] ?? [] as $slot=>$source) {
                if (in_array($source['type'] ?? null, ['player','bye'], true)) $rootSlots[$map[$key]][$slot+1] = true;
            }
            // These fields describe outcomes; original sources and entrants stay bound.
            unset($graph['automatic'], $graph['notification_pairs']);
            return ['draw_id'=>$row->draw_id, 'graph'=>$graph, 'draft'=>$row->draft, 'fixture_map'=>$row->fixture_map];
        })->all();
        $fixtures = DB::table('fixtures')->whereIn('draw_id', $drawIds)->orderBy('id')->get()->map(function ($row) use ($rootSlots) {
            $values = (array)$row;
            foreach (['winner_registration','match_status','updated_at','scheduled'] as $field) unset($values[$field]);
            foreach ([1,2] as $slot) if (empty($rootSlots[$row->id][$slot])) unset($values['registration'.$slot.'_id']);
            return $values;
        })->all();
        $clean = fn ($rows) => collect($rows)->map(function ($row) { $row=(array)$row; unset($row['updated_at']); return $row; })->all();
        $memberships = DB::table('player_registrations')->whereIn('registration_id', $registrations)->orderBy('registration_id')->orderBy('player_id')->get();
        $state = [
            'event'=>$clean([DB::table('events')->where('id', $event->id)->first()]),
            'draws'=>$clean($draws), 'graphs'=>$graphEvidence, 'fixtures'=>$fixtures,
            'settings'=>$clean(DB::table('draw_settings')->whereIn('draw_id',$drawIds)->orderBy('draw_id')->get()),
            'categories'=>$clean(DB::table('category_events')->whereIn('id',$draws->pluck('category_event_id'))->orderBy('id')->get()),
            'entries'=>$clean(DB::table('category_event_registrations')->whereIn('category_event_id',$draws->pluck('category_event_id'))->orderBy('category_event_id')->orderBy('registration_id')->get()),
            'assignments'=>DB::table('draw_registrations')->whereIn('draw_id',$drawIds)->orderBy('draw_id')->orderBy('registration_id')->get()->all(),
            'registrations'=>$clean(DB::table('registrations')->whereIn('id',$registrations)->orderBy('id')->get()),
            'memberships'=>$memberships->all(),
            'absences'=>DB::table('event_competition_absences')->where('event_id',$event->id)->orderBy('registration_id')->get()->all(),
            'venues'=>DB::table('draw_venues')->whereIn('draw_id',$drawIds)->orderBy('draw_id')->orderBy('venue_id')->get()->all(),
            'courts'=>DB::table('event_venue_courts')->where('event_id',$event->id)->orderBy('id')->get()->all(),
            'allocations'=>DB::table('draw_venue_court_allocations')->whereIn('draw_id',$drawIds)->orderBy('draw_id')->orderBy('venue_id')->orderBy('court_label')->get()->all(),
            'round_setups'=>DB::table('event_venue_schedule_drafts')->where('event_id',$event->id)->pluck('options')->all(),
            'bookings'=>DB::table('order_of_plays')->whereIn('venue_id',$options['venue_ids'])->orWhereIn('draw_id',$drawIds)->orderBy('fixture_id')->get()->all(),
            'team_bookings'=>DB::table('team_fixtures')->whereIn('venue_id',$options['venue_ids'])->whereNotNull('scheduled_at')->orderBy('id')->get(['id','draw_id','scheduled_at','venue_id','court_label','duration_min','gap_minutes'])->all(),
        ];
        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }

    public function remember(Event $event, array $options, array $preview, string $structure): void
    {
        $selected = $options['selected_fixture_keys']; sort($selected);
        $keys = array_column($preview['matches'], 'fixture_key'); sort($keys);
        if ($selected !== $keys || $preview['unscheduled']) return;
        $value = ['event'=>(int)$event->id, 'actor'=>(int)auth()->id(), 'expires'=>time()+self::TTL,
            'options'=>$this->intent($options), 'preview'=>$preview, 'structure'=>$structure];
        $value['signature'] = $this->signature($value);
        if (!Cache::put($this->key($event, $preview['revision']), $value, self::TTL)) throw new \InvalidArgumentException('The reviewed slots could not be retained. Generate a fresh preview.');
    }

    public function retrieve(Event $event, array $options, string $revision): ?array
    {
        $value = Cache::get($this->key($event, $revision));
        if (!is_array($value)) throw new \InvalidArgumentException('The reviewed slots are unavailable or expired. Generate a fresh preview.');
        $signature = $value['signature'] ?? ''; unset($value['signature']);
        if (!is_string($signature) || !hash_equals($this->signature($value), $signature)
            || $value['event'] !== (int)$event->id || $value['actor'] !== (int)auth()->id()
            || $value['expires'] <= time() || $value['options'] !== $this->intent($options) || $value['preview']['revision'] !== $revision) {
            throw new \InvalidArgumentException('The reviewed slots changed or expired. Generate a fresh preview.');
        }
        if (DB::getDriverName() === 'mysql' && DB::transactionLevel() > 0) {
            throw new \InvalidArgumentException('Save these reviewed slots in a fresh scheduling request.');
        }
        return $value;
    }

    public function forget(Event $event, string $revision): void { Cache::forget($this->key($event, $revision)); }

    private function key(Event $event, string $revision): string { return 'day-batch-slot-review:'.$event->id.':'.(int)auth()->id().':'.$revision; }
    private function signature(array $value): string { return hash_hmac('sha256', serialize($value), (string)config('app.key')); }
    private function intent(array $options): array
    {
        if (!empty($options['full_day_scope'])) $options['allow_partial'] = false;
        if (empty($options['apply_venue_ids'])) unset($options['apply_venue_ids']);
        return $options;
    }

    /** Called after event/draw/fixture/result locks. Does no allocation search. */
    public function refresh(Event $event, array $review): array
    {
        if ($review['expires'] <= time() || $review['event'] !== (int)$event->id || $review['actor'] !== (int)auth()->id()) {
            throw new \InvalidArgumentException('The reviewed slots changed or expired. Generate a fresh preview.');
        }
        if (!hash_equals($review['structure'], $this->fingerprint($event, $review['options']))) {
            throw new \InvalidArgumentException('The draw structure or saved court slots changed. Generate a fresh preview.');
        }
        $preview = $review['preview'];
        $projection = []; $fixturesById = collect(); $fixedFeedIn = [];
        foreach ($review['options']['draw_ids'] as $drawId) {
            $record = FlexibleMonradDraw::where('draw_id',$drawId)->lockForUpdate()->firstOrFail();
            $fixedFeedIn[$drawId] = ($record->draft['mode'] ?? null) === 'feed_in_monrad'
                && ! ($record->graph['rolling_challenges'] ?? false);
            $fixtures = Fixture::withoutEagerLoads()->where('draw_id',$drawId)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $results = FixtureResult::whereIn('fixture_id',$fixtures->keys())->orderBy('fixture_id')->orderBy('id')->lockForUpdate()->get()->groupBy('fixture_id');
            foreach ($fixtures as $fixture) $fixture->setRelation('fixtureResults', $results->get($fixture->id, collect()));
            $progression = app(FlexibleMonradService::class)->progression($record,$fixtures,$record->graph['withdrawn'] ?? [])['matches'];
            foreach ($record->graph['nodes'] as $key=>$node) {
                $fixture = $fixtures[$record->fixture_map[$key]];
                $projection[$drawId][$key] = $node + $progression[$key] + ['id'=>$fixture->id,'number'=>$fixture->match_nr,
                    'sets'=>$fixture->fixtureResults->map(fn($row)=>[$row->registration1_score,$row->registration2_score])->all()];
            }
            $fixturesById = $fixturesById->union($fixtures);
        }
        $rows = collect($preview['matches'])->keyBy('fixture_id');
        $rest = (int)$preview['input']['playerRest'];
        foreach ($projection as $drawId=>$matches) {
            $participants = ScheduleAvailability::participants($matches);
            foreach ($matches as $key=>$match) {
                if (!$rows->has($match['id'])) continue;
                $fixture = $fixturesById[$match['id']];
                if ((int)$fixture->match_status !== 0 || $fixture->fixtureResults->isNotEmpty() || $match['automatic']) {
                    throw new \InvalidArgumentException('A selected match has started, completed or closed automatically. Generate a fresh preview.');
                }
                $row = $rows[$fixture->id];
                $assigned = array_map('intval', [$fixture->registration1_id, $fixture->registration2_id]);
                $resolved = array_map('intval', $match['players']);
                $compatible = $assigned === $resolved;
                // Fixed feed-in qualification is read-only until the next legitimate
                // result write. Empty stored slots may use a fully known canonical pair.
                if (!$compatible && $fixedFeedIn[$drawId] && count($resolved) === 2
                    && min($resolved) > 0 && count(array_unique($resolved)) === 2) {
                    $compatible = (!$assigned[0] || $assigned[0] === $resolved[0])
                        && (!$assigned[1] || $assigned[1] === $resolved[1]);
                }
                if (!$compatible) {
                    throw new \InvalidArgumentException('A selected match has conflicting participant assignments. Generate a fresh preview.');
                }
                $row['participant_ids'] = $participants[$key] ?? [];
                foreach (EventVenueScheduleService::dependenciesForMonradMatch($match, $fixedFeedIn[$drawId]) as $dependency) {
                    $source = $matches[$dependency];
                    if ($source['automatic']) continue;
                    $prior = $rows->get($source['id']);
                    $booking = DB::table('order_of_plays')->where('fixture_id',$source['id'])->first();
                    if (!$prior && !$booking && !$fixturesById[$source['id']]->winner_registration) {
                        throw new \InvalidArgumentException('A selected slot still needs its earlier match scheduled. Generate a fresh preview.');
                    }
                    $time = $prior['scheduled_at'] ?? $booking?->time;
                    $duration = $prior['duration'] ?? $booking?->duration_minutes ?? ($preview['input']['match_timing'][$source['id']]['duration'] ?? $preview['input']['duration']);
                    if ($time && Carbon::parse($time)->addMinutes((int)$duration+$rest)->gt(Carbon::parse($row['scheduled_at']))) {
                        throw new \InvalidArgumentException('A reviewed slot no longer leaves enough time after its earlier match. Generate a fresh preview.');
                    }
                }
                $rows[$fixture->id] = $row;
            }
        }
        $preview['matches'] = $rows->values()->all();
        // Saving new slots never clears an existing automatic match's booking.
        $preview['automatic_fixture_ids'] = [];
        return ['preview'=>$preview,'projection'=>$projection];
    }
}

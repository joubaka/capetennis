<?php

namespace App\Services\Ranking;

use App\Models\{Draw, Event, EventPositionRanking, Registration};
use App\Services\Draw\FlexibleMonradService;
use App\Services\PublicTournamentVisibility;
use App\Support\EventTypePresentation;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\{Cache, DB, Gate};

/** Published finishing positions only. This service never calculates points or mutates its sources. */
final class EventPositionRankingService
{
    public function eligibleDraws(Event $event, ?array $ids = null): Collection
    {
        if (EventTypePresentation::template($event) !== 'cavaliers_trials') return collect();
        return $event->draws()->when($ids !== null, fn ($query) => $query->whereKey($ids))
            ->with(['settings', 'categoryEvent.category', 'flexibleMonrad'])->orderBy('id')->get()
            ->filter(fn ($draw) => !$draw->isTeamDraw() && $draw->usesFlexibleMonrad() && $draw->categoryEvent?->category
                && (int) $draw->categoryEvent->event_id === (int) $event->id)->values();
    }

    public function save(Event $event, array $data, ?EventPositionRanking $ranking = null): EventPositionRanking
    {
        return DB::transaction(function () use ($event, $data, $ranking) {
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('event.manage', $event);
            abort_unless(EventTypePresentation::template($event) === 'cavaliers_trials', 422, 'Select a Cavaliers trials source event.');
            $ids = array_map('intval', $data['draw_ids']);
            $draws = $this->eligibleDraws($event, $ids);
            abort_unless(count($ids) >= 1 && count($ids) <= 6 && count(array_unique($ids)) === count($ids)
                && $draws->count() === count($ids) && $draws->pluck('category_event_id')->unique()->count() === count($ids), 422,
                'Choose up to six distinct individual divisions from this source event.');
            if ($ranking) {
                $ranking = EventPositionRanking::whereKey($ranking->id)->lockForUpdate()->firstOrFail();
                abort_unless((int) $ranking->event_id === (int) $event->id, 404);
                abort_unless($ranking->revision === (int) ($data['revision'] ?? 0), 409, 'Ranking settings changed. Reload before saving.');
            } else $ranking = new EventPositionRanking(['event_id' => $event->id, 'revision' => 0]);
            $before = $ranking->exists ? $ranking->only(['title', 'year', 'draw_ids', 'published', 'revision']) : null;
            $ranking->fill(['title' => $data['title'], 'year' => $data['year'], 'draw_ids' => $ids,
                'published' => false, 'updated_by' => auth()->id(), 'revision' => $ranking->revision + 1])->save();
            $this->audit($ranking, 'event-position-ranking.saved', $before);
            return $ranking;
        });
    }

    public function publish(EventPositionRanking $ranking, bool $published, int $revision): EventPositionRanking
    {
        return DB::transaction(function () use ($ranking, $published, $revision) {
            Event::whereKey($ranking->event_id)->lockForUpdate()->firstOrFail();
            $ranking = EventPositionRanking::whereKey($ranking->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('publish', $ranking);
            abort_unless($ranking->revision === $revision, 409, 'Ranking settings changed. Reload before publishing.');
            if ($published) $this->sources($ranking, true);
            if ($ranking->published !== $published) {
                $before = $ranking->only(['title', 'year', 'draw_ids', 'published', 'revision']);
                $ranking->update(['published' => $published, 'revision' => $revision + 1, 'updated_by' => auth()->id()]);
                $this->audit($ranking, 'event-position-ranking.publication-changed', $before);
            }
            return $ranking;
        });
    }

    /** Always use guest publication rules, including for a logged-in administrator. */
    public function sources(EventPositionRanking $ranking, bool $public): Collection
    {
        $ranking->refresh()->load('event');
        $ids = array_map('intval', $ranking->draw_ids ?? []);
        $draws = $this->eligibleDraws($ranking->event, $ids)->sortBy(fn ($draw) => array_search($draw->id, $ids, true))->values();
        abort_unless($ids && count($ids) <= 6 && $draws->count() === count($ids)
            && $draws->pluck('category_event_id')->unique()->count() === count($ids), 404);
        if ($public) {
            abort_unless(app(PublicTournamentVisibility::class)->eventIsVisible($ranking->event, null), 404);
        }
        return $draws;
    }

    public function visible(EventPositionRanking $ranking): bool
    {
        try { if (!$ranking->published) return false; $this->sources($ranking, true); return $ranking->published; }
        catch (\Symfony\Component\HttpKernel\Exception\HttpException) { return false; }
    }

    public function project(EventPositionRanking $ranking, bool $public = true): array
    {
        $draws = $this->sources($ranking, $public);
        abort_if($public && !$ranking->published, 404);
        if (!$public) return $this->build($ranking, $draws, false);
        $fingerprint = $this->fingerprint($ranking, $draws);
        $key = 'event-position-ranking:'.$ranking->id.':'.$fingerprint;
        $payload = Cache::get($key);
        if ($payload === null) {
            try {
                $payload = Cache::lock('event-position-ranking-build:'.$ranking->id, 15)->block(3,
                    fn () => Cache::remember($key, 20, fn () => $this->build($ranking, $draws)));
            } catch (LockTimeoutException) {
                // Another request may have finished while we waited. Otherwise serve a
                // fresh read-only projection without racing that request's cache write.
                $draws = $this->sources($ranking, true);
                abort_unless($ranking->published, 404);
                $currentKey = 'event-position-ranking:'.$ranking->id.':'.$this->fingerprint($ranking, $draws);
                $payload = Cache::get($currentKey) ?? $this->build($ranking, $draws);
            }
        }
        $current = $this->sources($ranking, true)->keyBy('id');
        abort_unless($ranking->published, 404);
        foreach ($payload['divisions'] as &$division) {
            if (!$current->get($division['id'])?->published) { $division['complete'] = false; $division['rows'] = []; }
        }
        unset($division);
        return $payload;
    }

    private function build(EventPositionRanking $ranking, Collection $draws, bool $public = true): array
    {
        $divisions = [];
        foreach ($draws as $draw) {
            $state = $public && !$draw->published ? [] : app(FlexibleMonradService::class)->state($draw);
            $division = ['id' => (int) $draw->id, 'name' => $draw->categoryEvent->category->name,
                'complete' => (bool) ($state['positions_complete'] ?? false), 'draw_url' => route('public.flexible-monrad.show', $draw), 'rows' => []];
            if ($division['complete']) {
                $positions = collect($state['positions'] ?? [])->filter(fn ($row) => is_int($row['position'] ?? null)
                    && $row['position'] >= 1 && $row['position'] <= 32 && !empty($row['player'])
                    && empty($row['status']) && empty($row['vacant']) && empty($row['bye']));
                $active = array_map('intval', app(FlexibleMonradService::class)->activeRegistrationIds($draw, $positions->pluck('player')->all()));
                $registrations = Registration::with('players')->whereIn('id', $active)->get()->keyBy('id');
                $positionCounts = $positions->countBy('position'); $entrantCounts = $positions->countBy('player');
                $playerCounts = $registrations->filter(fn ($registration) => $registration->players->count() === 1)
                    ->countBy(fn ($registration) => $registration->players->first()->id);
                foreach ($positions->sortBy('position') as $row) {
                    $registration = $registrations->get($row['player']);
                    if (!$registration || $registration->players->count() !== 1 || $positionCounts[$row['position']] !== 1
                        || $entrantCounts[$row['player']] !== 1 || $playerCounts[$registration->players->first()->id] !== 1) continue;
                    $player = $registration->players->first();
                    if (!trim($player->full_name)) continue;
                    $division['rows'][] = ['position' => $row['position'], 'player_id' => (int) $player->id, 'name' => trim($player->full_name)];
                }
            }
            $divisions[] = $division;
        }
        return ['title' => $ranking->title, 'year' => $ranking->year, 'divisions' => $divisions];
    }

    private function fingerprint(EventPositionRanking $ranking, Collection $draws): string
    {
        $ids = $draws->modelKeys(); $categories = $draws->pluck('category_event_id');
        $registrationIds = DB::table('category_event_registrations')->whereIn('category_event_id', $categories)->pluck('registration_id')
            ->merge(DB::table('draw_registrations')->whereIn('draw_id', $ids)->pluck('registration_id'))
            ->merge($draws->flatMap(fn ($draw) => $draw->flexibleMonrad?->graph['players'] ?? []))->unique();
        $snapshots = [$ranking->getAttributes(), $draws->map->getAttributes()->all(),
            $draws->map(fn ($draw) => [$draw->flexibleMonrad?->getAttributes(), $draw->categoryEvent->category->getAttributes()])->all(),
            DB::table('category_event_registrations')->whereIn('category_event_id', $categories)->orderBy('id')->get(),
            DB::table('draw_registrations')->whereIn('draw_id', $ids)->orderBy('draw_id')->orderBy('registration_id')->get(),
            DB::table('registrations')->whereIn('id', $registrationIds)->orderBy('id')->get(['id', 'competition_replacement', 'updated_at']),
            DB::table('player_registrations')->whereIn('registration_id', $registrationIds)->orderBy('player_id')->get(),
            DB::table('players')->whereIn('id', DB::table('player_registrations')->whereIn('registration_id', $registrationIds)->select('player_id'))->orderBy('id')->get(['id', 'name', 'surname', 'updated_at']),
            DB::table('fixtures')->whereIn('draw_id', $ids)->orderBy('id')->get(['id', 'draw_id', 'registration1_id', 'registration2_id', 'winner_registration', 'match_status', 'walkover_reason', 'round_robin_voided_registration_id']),
            DB::table('fixture_results')->whereIn('fixture_id', DB::table('fixtures')->whereIn('draw_id', $ids)->select('id'))->orderBy('id')->get(),
            DB::table('event_competition_absences')->where('event_id', $ranking->event_id)->orderBy('id')->get()];
        return hash('sha256', json_encode($snapshots));
    }

    private function audit(EventPositionRanking $ranking, string $action, ?array $before): void
    {
        $saved = app(\App\Support\Audit\AuditWriter::class)->record(['category' => 'business', 'action' => $action,
            'subject' => $ranking, 'actor' => auth()->user(), 'before' => $before,
            'after' => $ranking->only(['title', 'year', 'draw_ids', 'published', 'revision']), 'metadata' => ['event_id' => $ranking->event_id]], true);
        if (!$saved) throw new \RuntimeException('Ranking changes could not be audited. No change was saved.');
    }
}

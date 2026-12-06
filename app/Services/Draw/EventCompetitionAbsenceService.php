<?php

namespace App\Services\Draw;

use App\Models\{Draw, DrawAuditLog, Event, Fixture, FlexibleMonradDraw, Registration};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Competition availability only: never changes entries, payment or refund rights. */
final class EventCompetitionAbsenceService
{
    public function ids(int $eventId): array
    {
        return DB::table('event_competition_absences')->where('event_id', $eventId)
            ->pluck('registration_id')->map(fn ($id) => (int) $id)->all();
    }

    /** Preview binds all original outcomes and draw revisions, including repeated losers. */
    public function preview(Event $event): array
    {
        $draws = Draw::where('event_id', $event->id)->with('flexibleMonrad')->orderBy('id')->get();
        foreach ($draws as $draw) Gate::authorize('recordEventAbsence', $draw);
        abort_if($draws->contains(fn ($draw) => !$draw->usesFlexibleMonrad()), 409,
            'Bulk event absence supports events using Flexible Monrad draws only. Review other formats separately.');
        $fixtures = Fixture::whereIn('draw_id', $draws->modelKeys())->with(['draw', 'fixtureResults'])->orderBy('id')->get();
        $sources = $fixtures->filter(fn ($fixture) => $fixture->registration1_id && $fixture->registration2_id
            && ($fixture->isWalkover() || $fixture->isRetired()) && in_array((int) $fixture->winner_registration,
                [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true))
            ->map(fn ($fixture) => ['fixture_id' => $fixture->id, 'draw_id' => $fixture->draw_id,
                'registration_id' => (int) ((int) $fixture->registration1_id === (int) $fixture->winner_registration
                    ? $fixture->registration2_id : $fixture->registration1_id)])->values()->all();
        $snapshot = [$event->id, $draws->map(fn ($draw) => [$draw->id, $draw->locked, $draw->flexibleMonrad?->revision])->all(),
            $fixtures->map(fn ($fixture) => [$fixture->getAttributes(), $fixture->fixtureResults->map->getAttributes()->all()])->all(),
            $this->ids((int) $event->id)];
        return ['event_id' => (int) $event->id, 'sources' => $sources,
            'registration_ids' => array_values(array_unique(array_column($sources, 'registration_id'))),
            'revision' => hash('sha256', json_encode($snapshot))];
    }

    public function applyExisting(Event $event, string $revision): array
    {
        return DB::transaction(function () use ($event, $revision) {
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $preview = $this->preview($event);
            abort_unless(hash_equals($preview['revision'], $revision), 409, 'Event results changed. Review the walkovers again.');
            // Capture every loser before resolving any graph: a former loser can be
            // the historical winner of a later walkover against another absentee.
            foreach ($preview['sources'] as $source) {
                $this->record(Fixture::findOrFail($source['fixture_id']), $source['registration_id'], false);
            }
            $this->reconcile((int) $event->id);
            return $preview;
        });
    }

    public function record(Fixture $fixture, int $registrationId, bool $reconcile = true): void
    {
        DB::transaction(function () use ($fixture, $registrationId, $reconcile) {
            $eventId = $fixture->draw->event_id;
            Event::whereKey($eventId)->lockForUpdate()->firstOrFail();
            $draw = Draw::whereKey($fixture->draw_id)->lockForUpdate()->firstOrFail();
            $fixture = Fixture::whereKey($fixture->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $draw->event_id === (int) $eventId && (int) $fixture->draw_id === (int) $draw->id,
                409, 'The match moved. Reload before recording event-wide absence.');
            $fixture->setRelation('draw', $draw);
            Gate::authorize('recordEventAbsence', $draw);
            abort_unless(!$draw->locked && !$draw->isTeamDraw()
                && ($fixture->isWalkover() || $fixture->isRetired())
                && in_array($registrationId, [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true)
                && in_array((int) $fixture->winner_registration, [(int) $fixture->registration1_id, (int) $fixture->registration2_id], true)
                && (!$fixture->isRetired() || $fixture->retiredRegistrationId() === $registrationId)
                && (int) $fixture->winner_registration !== $registrationId, 422,
                'Choose the unavailable player from a saved walkover or retirement.');
            $players = Registration::findOrFail($registrationId)->players()->pluck('players.id');
            abort_unless($players->count() === 1, 409, 'Review this entrant identity before recording event-wide absence.');
            abort_if(Registration::whereKeyNot($registrationId)->whereHas('players', fn ($query) => $query->whereKey($players->all()))
                ->where(fn ($query) => $query->whereHas('draws', fn ($drawQuery) => $drawQuery->where('event_id', $eventId))
                    ->orWhereHas('categoryEvents', fn ($categoryQuery) => $categoryQuery->where('event_id', $eventId)))->exists(),
                409, 'This player has another entrant identity in the event. Review all their draws before marking event-wide absence.');
            abort_if(Draw::where('event_id', $eventId)->where(fn ($query) => $query
                ->whereHas('registrations', fn ($members) => $members->where('registrations.id', $registrationId))
                ->orWhereHas('drawFixtures', fn ($fixtures) => $fixtures
                    ->where(fn ($players) => $players->where('registration1_id', $registrationId)->orWhere('registration2_id', $registrationId))))
                ->get()->contains(fn ($candidate) => !$candidate->usesFlexibleMonrad()), 409,
                'This player also has a draw that does not support event-wide absence. Review that draw first.');
            $existing = DB::table('event_competition_absences')->where('event_id', $draw->event_id)
                ->where('registration_id', $registrationId)->exists();
            if (!$existing) {
                DB::table('event_competition_absences')->insert(['event_id' => $draw->event_id,
                    'registration_id' => $registrationId, 'fixture_id' => $fixture->id,
                    'user_id' => auth()->id(), 'walkover_reason' => $fixture->isWalkover() ? $fixture->walkover_reason : null,
                    'created_at' => now(), 'updated_at' => now()]);
                DrawAuditLog::record($draw->id, 'event_competition_absence_recorded', $fixture->id,
                    ['registration_id' => $registrationId, 'scope' => 'event']);
            }
            if ($reconcile) $this->reconcile((int) $draw->event_id);
        });
    }

    private function reconcile(int $eventId): void
    {
        // Each saved Monrad graph resolves future loser routes and removes bookings.
        $absent = $this->ids($eventId);
        foreach (Draw::where('event_id', $eventId)->with('flexibleMonrad')->orderBy('id')->get() as $candidate) {
            $record = $candidate->flexibleMonrad;
            if (!$record?->graph || !array_intersect($absent, $record->graph['players'])) continue;
            $affected = Draw::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            abort_if($affected->locked, 409, 'Unlock the affected draw before recording event-wide absence.');
            app(FlexibleMonradService::class)->reconcileWithdrawals($affected, $record->revision);
        }
    }
}

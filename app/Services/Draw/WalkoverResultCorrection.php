<?php

namespace App\Services\Draw;

use App\Models\{Draw, DrawAuditLog, Event, Fixture, FlexibleMonradDraw};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Explicit correction of a real assigned walkover; never a registration withdrawal. */
final class WalkoverResultCorrection
{
    public function assignedPair(Fixture $fixture, ?array $projection = null): ?array
    {
        if (!$fixture->draw?->usesFlexibleMonrad() || (int) $fixture->match_status !== 3 || $fixture->fixtureResults->isNotEmpty()) return null;
        if ($fixture->isWalkover()) return [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
        $record = $fixture->draw->flexibleMonrad;
        $key = array_search((int) $fixture->id, array_map('intval', $record?->fixture_map ?? []), true);
        $evidence = $key === false ? null : ($record->graph['notification_pairs'][$key] ?? null);
        if (!$evidence || ($record->graph['automatic'][$key] ?? null) !== 'walkover') return null;
        $projection ??= ((array) app(FlexibleMonradService::class)->state($fixture->draw)['matches'])[$key] ?? [];
        $pair = array_map(fn ($slot) => $projection['players'][$slot] ?? $projection['withdrawn_players'][$slot] ?? null, [0, 1]);
        if (($projection['automatic'] ?? null) !== 'walkover' || array_filter($projection['byes'] ?? [])
            || count(array_unique(array_filter($pair))) !== 2 || array_map('intval', $evidence['players'] ?? []) !== $pair
            || (int) ($evidence['winner'] ?? 0) !== (int) $fixture->winner_registration
            || !in_array((int) $fixture->winner_registration, $pair, true)
            || !in_array((int) ($evidence['unavailable'] ?? 0), $pair, true)
            || (int) ($evidence['unavailable'] ?? 0) === (int) $fixture->winner_registration
            || !in_array((int) ($evidence['unavailable'] ?? 0), array_map('intval', $record->graph['withdrawn'] ?? []), true)) return null;
        return $pair;
    }

    /** Original working footprint wins; older automatic results may use the retained public slot. */
    public function originalBooking(Draw $draw, int $fixtureId): ?array
    {
        $record = $draw->flexibleMonrad;
        $key = array_search($fixtureId, array_map('intval', $record?->fixture_map ?? []), true);
        $saved = $key === false ? null : ($record->graph['absence_bookings'][$key] ?? null);
        if ($saved && (int) ($saved['draw_id'] ?? 0) === (int) $draw->id && (int) ($saved['fixture_id'] ?? 0) === $fixtureId) return $saved;
        $published = DB::table('published_schedule_assignments')->where('event_id', $draw->event_id)
            ->where('draw_id', $draw->id)->where('fixture_kind', 'individual')->where('fixture_id', $fixtureId)->first();
        return $published ? ['fixture_id' => $fixtureId, 'draw_id' => $draw->id, 'venue_id' => $published->venue_id,
            'court' => $published->court, 'time' => $published->scheduled_at, 'duration_minutes' => $published->duration, 'gap_minutes' => 0] : null;
    }

    /** Scorers may recover only the venue of this exact applied declaration. */
    public function challengeDeclineBooking(Draw $draw, Fixture $fixture): ?array
    {
        $record = $draw->flexibleMonrad;
        if ((int) $fixture->draw_id !== (int) $draw->id || (int) $record?->draw_id !== (int) $draw->id
            || !$fixture->isWalkover() || $fixture->fixtureResults->isNotEmpty()
            || ($record->draft['mode'] ?? null) !== 'feed_in_monrad' || ($record->graph['rolling_challenges'] ?? false)) return null;
        $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
        if (min($pair) < 1 || count(array_unique($pair)) !== 2 || !in_array((int) $fixture->winner_registration, $pair, true)) return null;
        $key = array_search((int) $fixture->id, array_map('intval', $record->fixture_map ?? []), true);
        if ($key === false || !isset($record->graph['nodes'][$key]['challenge_positions'])) return null;
        $loser = (int) $fixture->winner_registration === (int) $fixture->registration1_id ? (int) $fixture->registration2_id : (int) $fixture->registration1_id;
        $intent = $record->graph['challenge_declines'][$key][$loser] ?? [];
        if ((int) ($intent['event_id'] ?? 0) !== (int) $draw->event_id || (int) ($intent['draw_id'] ?? 0) !== (int) $draw->id
            || (int) ($intent['fixture_id'] ?? 0) !== (int) $fixture->id || (int) ($intent['registration_id'] ?? 0) !== $loser) return null;
        return $this->originalBooking($draw, (int) $fixture->id);
    }

    public function clear(Draw $draw, int $fixtureId, int $revision): void
    {
        DB::transaction(function () use ($draw, $fixtureId, $revision): void {
            DB::table('venues')->orderBy('id')->limit(1)->lockForUpdate()->get();
            $eventId = (int) $draw->event_id;
            Event::whereKey($eventId)->lockForUpdate()->firstOrFail();
            $draw = Draw::whereKey($draw->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $draw->event_id === $eventId, 409, 'The draw moved. Reload before correcting its result.');
            Gate::authorize('deleteScore', $draw);
            abort_if($draw->locked, 409, 'The draw is locked.');
            $record = FlexibleMonradDraw::where('draw_id', $draw->id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $record->revision === $revision, 409, 'The draw changed. Reload before clearing this walkover.');
            $draw->setRelation('flexibleMonrad', $record);
            $fixtures = $draw->drawFixtures()->with('fixtureResults')->lockForUpdate()->get();
            $fixture = $fixtures->firstWhere('id', $fixtureId);
            abort_unless($fixture, 404);
            $fixture->setRelation('draw', $draw);
            $pair = $this->assignedPair($fixture);
            abort_unless($pair, 422, 'Only a recorded walkover between two assigned players can be cleared here.');
            $loser = (int) $fixture->winner_registration === $pair[0] ? $pair[1] : $pair[0];
            $automatic = !$fixture->isWalkover();
            $currentBooking = $fixture->orderOfPlay()->lockForUpdate()->first();
            $booking = $currentBooking?->getAttributes() ?? $this->originalBooking($draw, $fixtureId);
            if (auth()->user()?->is_event_score_keeper((int) $draw->event_id)) {
                $declineBooking = !$currentBooking ? $this->challengeDeclineBooking($draw, $fixture) : null;
                $venueId = $currentBooking?->venue_id ?? ($declineBooking['venue_id'] ?? null);
                abort_unless(auth()->user()->canScoreVenue((int) $draw->event_id, $venueId === null ? null : (int) $venueId), 403);
            }
            $before = $fixtures->mapWithKeys(fn ($row) => [$row->id => $row->getAttributes()])->all();
            $protected = $fixtures->reject(fn ($row) => (int) $row->id === $fixtureId)
                ->filter(fn ($row) => $row->fixtureResults->isNotEmpty() || $row->isWalkover() || $row->isRetired());
            $absence = DB::table('event_competition_absences')->where('event_id', $draw->event_id)
                ->where('registration_id', $loser)->lockForUpdate()->first();
            $matches = (array) app(FlexibleMonradService::class)->state($draw)['matches'];
            $affectedPaths = [];
            foreach ($record->fixture_map as $key => $id) {
                if ((int) $id === $fixtureId || ($absence && !empty($matches[$key]['automatic'])
                    && in_array($loser, array_map('intval', array_filter($matches[$key]['withdrawn_players'] ?? [])), true))) $affectedPaths[$key] = true;
            }
            do {
                $count = count($affectedPaths);
                foreach ($record->graph['nodes'] as $key => $node) {
                    if (array_intersect(FlexibleMonradCompiler::dependencies($node), array_keys($affectedPaths))) $affectedPaths[$key] = true;
                }
            } while (count($affectedPaths) !== $count);
            foreach (array_keys($affectedPaths) as $key) {
                $later = $fixtures->firstWhere('id', (int) $record->fixture_map[$key]);
                abort_if($later && (int) $later->id !== $fixtureId && ($later->fixtureResults->isNotEmpty() || $later->isWalkover() || $later->isRetired()
                    || (int) $later->match_status === \App\Domain\Draws\Enums\FixtureState::STATUS_PARTIAL), 409,
                    'This correction changes later scored matches. Review those results before clearing the walkover.');
            }
            if ($absence) {
                Gate::authorize('recordEventAbsence', $draw);
                $service = app(FlexibleMonradService::class);
                abort_unless(in_array($loser, array_map('intval', $service->activeRegistrationIds($draw, [$loser])), true), 409,
                    'This entrant is no longer eligible and paid in this division. Review their registration before restoring competition participation.');
                $otherGraphs = FlexibleMonradDraw::where('draw_id', '!=', $draw->id)
                    ->whereIn('draw_id', Draw::where('event_id', $draw->event_id)->select('id'))->get();
                abort_if($otherGraphs->contains(fn ($row) => in_array($loser, array_map('intval', $row->graph['players'] ?? []), true)), 409,
                    'This player has another draw in the event. Review all affected draws before restoring participation.');
                abort_if(Draw::where('event_id', $draw->event_id)->whereKeyNot($draw->id)->where(fn ($q) => $q
                    ->whereHas('registrations', fn ($members) => $members->where('registrations.id', $loser))
                    ->orWhereHas('drawFixtures', fn ($matches) => $matches->where('registration1_id', $loser)->orWhere('registration2_id', $loser)))->exists(), 409,
                    'This player also participates in another draw. Review all affected draws before restoring participation.');
                DB::table('event_competition_absences')->where('id', $absence->id)->delete();
                $draw->registrations()->syncWithoutDetaching([$loser]);
                $graph = $record->graph;
                $graph['withdrawn'] = array_values(array_filter($graph['withdrawn'] ?? [], fn ($id) => (int) $id !== $loser));
                $record->update(['graph' => $graph]);
                DrawAuditLog::record($draw->id, 'event_competition_absence_restored', $fixtureId,
                    ['registration_id' => $loser, 'original_absence' => (array) $absence, 'reason' => 'Explicit walkover result correction']);
            } else {
                abort_if($automatic, 409, 'This walkover follows a registration withdrawal. Restore the entry through its authorised workflow first.');
            }
            $key = array_search($fixtureId, array_map('intval', $record->fixture_map ?? []), true);
            $graph = $record->graph;
            $intent = $key === false ? null : ($graph['challenge_declines'][$key][$loser] ?? null);
            if ($intent && (int) ($intent['fixture_id'] ?? 0) === $fixtureId
                && (int) ($intent['event_id'] ?? 0) === (int) $draw->event_id
                && (int) ($intent['draw_id'] ?? 0) === (int) $draw->id && (int) ($intent['registration_id'] ?? 0) === $loser) {
                unset($graph['challenge_declines'][$key][$loser]);
                if (!$graph['challenge_declines'][$key]) unset($graph['challenge_declines'][$key]);
                if (!$graph['challenge_declines']) unset($graph['challenge_declines']);
                $record->update(['graph' => $graph]);
                DrawAuditLog::record($draw->id, 'challenge_decline_cancelled', $fixtureId,
                    ['registration_id' => $loser, 'reason' => 'Explicit walkover result correction', 'original_declaration' => $intent]);
            }
            $service = app(FlexibleMonradService::class);
            if ($automatic) {
                $service->reconcileWithdrawals($draw, (int) $record->revision);
            } else {
                $service->score($draw, $fixtureId, null, (int) $record->revision, false);
            }
            $after = $draw->drawFixtures()->with('fixtureResults')->get()->keyBy('id');
            foreach ($protected as $row) {
                abort_unless($row->getAttributes() === $after[$row->id]->getAttributes(), 409,
                    'This correction changes later scored matches. Review those results before clearing the walkover.');
            }
            $restored = $after[$fixtureId];
            abort_unless((int) $restored->match_status === 0 && !$restored->winner_registration
                && [(int) $restored->registration1_id, (int) $restored->registration2_id] === $pair, 409,
                'The original pairing cannot be restored. Review the source matches first.');
            $restoreBookings = collect();
            foreach ($after as $row) {
                if ((int) $row->match_status !== 0 || $row->orderOfPlay
                    || ((int) $row->id !== $fixtureId && (int) ($before[$row->id]['match_status'] ?? 0) !== 3)) continue;
                $original = (int) $row->id === $fixtureId ? $booking : $this->originalBooking($draw, (int) $row->id);
                if ($original) $restoreBookings->put($row->id, $original);
            }
            // Restore source times before dependent times; a conflict aborts the
            // entire correction rather than leaving half-restored participation.
            foreach ($restoreBookings->sortBy('time') as $restoreId => $original) {
                try {
                    app(\App\Services\ScheduleEngine::class)->saveFixture($draw->fresh(), (int) $restoreId, $original['time'],
                        (int) $original['venue_id'], (string) $original['court'], !empty($original['duration_minutes']) ? (int) $original['duration_minutes'] : null,
                        true, true, null, (int) ($original['gap_minutes'] ?? 0));
                } catch (\InvalidArgumentException $exception) {
                    abort(409, 'The original match time cannot be restored: '.$exception->getMessage());
                }
            }
            $notifications = app(\App\Services\MatchResultNotificationService::class);
            foreach ($after as $row) if ($before[$row->id] !== $row->getAttributes()) $notifications->invalidate($row);
            $notifications->invalidate($restored);
            DrawAuditLog::record($draw->id, 'monrad_walkover_cleared', $fixtureId,
                ['players' => $pair, 'restored_registration_id' => $absence ? $loser : null, 'booking' => $booking]);
        });
    }
}

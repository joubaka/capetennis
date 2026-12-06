<?php

namespace App\Services\Draw;

use App\Models\{Draw, DrawAuditLog, Fixture, FlexibleMonradDraw};
use App\Support\EventTypePresentation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Collection;

/** Private classification of an actual loss, never an availability override. */
final class MedicalWalkover
{
    public function visibleFixtureIds(Draw $draw): array
    {
        $actor = auth()->user();
        if (!$actor || !$actor->can('saveScore', $draw)) return [];
        return $draw->drawFixtures()->where('walkover_reason', 'medical')->with('orderOfPlay')->get()
            ->filter(fn ($fixture) => !$actor->is_event_score_keeper($draw->event_id)
                || ($fixture->orderOfPlay && $actor->canScoreVenue($draw->event_id, (int) $fixture->orderOfPlay->venue_id)))
            ->map(fn ($fixture) => (int) $fixture->id)->values()->all();
    }

    public function supported(Draw $draw): bool
    {
        return $draw->usesFlexibleMonrad() && EventTypePresentation::template($draw->event) === 'cavaliers_trials';
    }

    public function validate(Draw $draw, ?string $reason, ?int $winner): void
    {
        abort_unless($reason === null || ($reason === 'medical' && $winner !== null && $this->supported($draw)), 422,
            'Medical reason is available for Cavaliers individual walkovers only.');
    }

    /** Existing outcome corrections must not reconcile unrelated routes or bookings. */
    public function annotate(Draw $draw, FlexibleMonradDraw $record, Fixture $fixture, ?string $reason): void
    {
        $old = $fixture->walkover_reason;
        if ($old === $reason) return;
        $fixture->update(['walkover_reason' => $reason]);
        // Only this outcome's owned event absence inherits this classification.
        DB::table('event_competition_absences')->where('event_id', $draw->event_id)
            ->where('fixture_id', $fixture->id)->where('registration_id', $this->loser($fixture))
            ->update(['walkover_reason' => $reason, 'updated_at' => now()]);
        $record->increment('revision');
        DrawAuditLog::record($draw->id, 'walkover_reason_changed', $fixture->id,
            ['previous_reason' => $old, 'walkover_reason' => $reason, 'registration_id' => $this->loser($fixture), 'revision' => $record->revision]);
    }

    public function loser(Fixture $fixture): int
    {
        return (int) $fixture->registration1_id === (int) $fixture->winner_registration
            ? (int) $fixture->registration2_id : (int) $fixture->registration1_id;
    }

    /** Derive automatic provenance from its exact owning absence, not player-wide immunity. */
    public function automaticMedical(Draw $draw, string $key, array $evidence): bool
    {
        if (!$this->supported($draw)) return false;
        $id = (int) ($evidence['unavailable'] ?? 0);
        $record = $draw->flexibleMonrad;
        $pair = array_map('intval', $evidence['players'] ?? []);
        $winner = (int) ($evidence['winner'] ?? 0);
        $target = $record && (int) $record->draw_id === (int) $draw->id
            ? $draw->drawFixtures()->find($record->fixture_map[$key] ?? 0) : null;
        if (($record?->graph['automatic'][$key] ?? null) !== 'walkover'
            || count($pair) !== 2 || min($pair) < 1 || count(array_unique($pair)) !== 2
            || !in_array($id, $pair, true) || !in_array($winner, $pair, true) || $id === $winner
            || !$target || (int) $target->match_status !== 3 || (int) $target->winner_registration !== $winner
            || $target->fixtureResults()->exists()) return false;
        foreach ([$target->registration1_id, $target->registration2_id] as $slot => $raw) {
            if ($raw !== null && (int) $raw !== $pair[$slot]) return false;
        }
        $absence = DB::table('event_competition_absences')->where('event_id', $draw->event_id)
            ->where('registration_id', $id)->where('walkover_reason', 'medical')->first();
        if (!$absence) return false;
        $cause = Fixture::whereKey($absence->fixture_id)->whereHas('draw', fn ($q) => $q->where('event_id', $draw->event_id))->first();
        $causePair = $cause ? [(int) $cause->registration1_id, (int) $cause->registration2_id] : [];
        return $cause && $cause->isWalkover() && $cause->walkover_reason === 'medical'
            && min($causePair) > 0 && count(array_unique($causePair)) === 2
            && in_array((int) $cause->winner_registration, $causePair, true) && !$cause->fixtureResults()->exists()
            && $this->loser($cause) === $id;
    }

    /** Ranking-only replay of terminal losses; never reconciles availability or writes fixtures. */
    public function rankingRows(Draw $draw, Collection $rows, string $identity, Collection $fixtures): Collection
    {
        $record = $draw->flexibleMonrad;
        if (!$record || !$this->supported($draw) || (int) $record->draw_id !== (int) $draw->id) return $rows;
        $medical = [];
        foreach ($fixtures as $fixture) {
            $pair = [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
            if ($fixture->walkover_reason === 'medical' && $fixture->isWalkover() && min($pair) > 0
                && count(array_unique($pair)) === 2 && in_array((int) $fixture->winner_registration, $pair, true)
                && $fixture->fixtureResults->isEmpty()) $medical[] = $this->loser($fixture);
        }
        $copies = $fixtures->map(fn ($fixture) => clone $fixture);
        foreach ($record->graph['notification_pairs'] ?? [] as $key => $evidence) {
            if (!$this->automaticMedical($draw, (string) $key, $evidence)) continue;
            $medical[] = (int) $evidence['unavailable'];
            $copy = $copies->get($record->fixture_map[$key]);
            $copy->registration1_id = $evidence['players'][0];
            $copy->registration2_id = $evidence['players'][1];
            $copy->winner_registration = $evidence['winner'];
            $copy->match_status = 3;
        }
        if (!$medical) return $rows;
        $withdrawn = array_map('intval', array_merge($record->graph['withdrawn'] ?? [], app(EventCompetitionAbsenceService::class)->ids((int) $draw->event_id)));
        try {
            $ranked = app(FlexibleMonradService::class)->progression($record, $copies, array_values(array_diff($withdrawn, $medical)))['positions'];
        } catch (\Throwable) {
            return $rows; // Incomplete/corrupt provenance must not manufacture a rank.
        }
        foreach ($ranked as $rank) {
            $id = (int) ($rank['player'] ?? 0);
            if (!in_array($id, $medical, true) || !$rank['position'] || $rows->contains(fn ($row) => (int) ($row[$identity] ?? 0) === $id)) continue;
            $index = $rows->search(fn ($row) => (int) ($row['position'] ?? 0) === (int) $rank['position'] && empty($row[$identity]));
            if ($index !== false) $rows->put($index, array_replace($rows->get($index), [$identity => $id, 'vacant' => false, 'bye' => false]));
        }
        return $rows;
    }
}

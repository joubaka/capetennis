<?php

namespace App\Services;

use App\Models\{CategoryEvent, CategoryEventRegistration, EventNomination, InterprovincialTrialInvitation, User};
use App\Support\EventTypePresentation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CavaliersNominationWithdrawal
{
    /** Called inside the canonical withdrawal transaction; never changes money or promotes a reserve. */
    public function synchronize(CategoryEventRegistration $entry, User $actor): void
    {
        $division = $entry->categoryEvent;
        if (! $division || EventTypePresentation::template($division->event) !== 'cavaliers_trials') return;
        $players = $entry->registration->players;
        if ($entry->status !== 'withdrawn' || ! $entry->withdrawn_at || $players->count() !== 1) return;
        $playerId = (int) $players->first()->id;
        $division = CategoryEvent::whereKey($division->id)->lockForUpdate()->firstOrFail();
        $drafts = DB::table('cavaliers_trial_roster_drafts')->where('event_id', $division->event_id)->where('category_event_id', $division->id);
        $draft = (clone $drafts)->lockForUpdate()->first();
        if (! $draft) return;
        $nominations = EventNomination::where('category_event_id', $division->id)->where('player_id', $playerId)->lockForUpdate()->get();
        if ($nominations->count() > 1 || $nominations->contains(fn ($nomination) => (int) $nomination->event_id !== (int) $division->event_id)
            || InterprovincialTrialInvitation::whereIn('nomination_id', $nominations->modelKeys())->exists()) return;
        try {
            app(CavaliersNominationDecline::class)->assertNoParticipation($division, $playerId, true, true);
        } catch (ValidationException) {
            // A competing checkout or ambiguous financial history needs administrator review.
            // It must not undo an otherwise valid withdrawal.
            return;
        }
        $state = [];
        foreach (['selected', 'reserves', 'declined', 'no_response'] as $key) {
            $state[$key] = json_decode($draft->$key ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }
        if (! in_array($playerId, [...$state['selected'], ...$state['reserves'], ...$state['no_response']], true)
            && in_array($playerId, $state['declined'], true) && $nominations->isEmpty()) return;
        if (! in_array($playerId, [...$state['selected'], ...$state['reserves'], ...$state['no_response'], ...$state['declined']], true)
            && $nominations->isEmpty()) return;
        if (count($state['declined']) >= 256 && ! in_array($playerId, $state['declined'], true)) return;
        $revision = (string) Str::uuid();
        $changes = ['revision' => $revision];
        foreach (['selected', 'reserves', 'no_response'] as $key) {
            $changes[$key] = json_encode(array_values(array_diff($state[$key], [$playerId])), JSON_THROW_ON_ERROR);
        }
        $changes['declined'] = json_encode(array_values(array_unique([...$state['declined'], $playerId])), JSON_THROW_ON_ERROR);
        abort_unless($drafts->where('revision', $draft->revision)->update($changes) === 1,
            409, 'The roster changed. Review the withdrawal again.');
        foreach ($nominations as $nomination) $nomination->delete();
        activity('cavaliers-nomination')->performedOn($division->event)->causedBy($actor)->withProperties([
            'event_id' => $division->event_id, 'category_event_id' => $division->id, 'player_id' => $playerId,
            'entry_id' => $entry->id, 'nomination_ids' => $nominations->modelKeys(),
            'previous_revision' => $draft->revision, 'revision' => $revision,
        ])->log('Cavaliers withdrawn nomination declined');
    }
}

<?php

namespace App\Services;

use App\Domain\Refunds\Services\AdminRegistrationWalletRefundService;
use App\Models\{CategoryEvent, CategoryEventRegistration, Event, EventNomination, InterprovincialTrialInvitation, Player, User};
use App\Support\EventTypePresentation;
use Illuminate\Support\Facades\{Crypt, DB};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CavaliersNominationWalletRefund
{
    public function preview(User $actor, Event $event, CategoryEvent $division, Player $player, string $reason, string $revision, string $fingerprint): array
    {
        $context = $this->context($actor, $event, $division, $player);
        abort_unless($context['state']['revision'] === $revision && $context['fingerprint'] === $fingerprint, 409, 'The roster changed. Reload before reviewing this refund.');
        $refund = app(AdminRegistrationWalletRefundService::class)->preview($event, $context['entry'], 0, $reason);
        $review = ['actor_id' => $actor->id, 'event_id' => $event->id, 'division_id' => $division->id, 'player_id' => $player->id,
            'entry_id' => $context['entry']->id, 'state' => $context['state'], 'fingerprint' => $context['fingerprint'],
            'refund_token' => $refund['token'], 'reason' => $reason, 'expires' => now()->addMinutes(15)->timestamp];
        return array_replace($refund, ['token' => Crypt::encryptString(json_encode($review, JSON_THROW_ON_ERROR)),
            'player_name' => $player->full_name, 'removes_public_nomination' => $context['nominations']->isNotEmpty()]);
    }

    public function confirm(User $actor, Event $event, CategoryEvent $division, Player $player, string $reason, string $token): array
    {
        abort_unless($actor->hasRole('super-user'), 403);
        try {
            $review = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw ValidationException::withMessages(['preview_token' => 'Refresh the refund preview before confirming.']);
        }
        abort_unless(($review['actor_id'] ?? null) === $actor->id && ($review['event_id'] ?? null) === $event->id
            && ($review['division_id'] ?? null) === $division->id && ($review['player_id'] ?? null) === $player->id
            && ($review['reason'] ?? null) === $reason && ($review['expires'] ?? 0) >= now()->timestamp,
            409, 'This review changed or expired. Preview the refund again.');

        return DB::transaction(function () use ($actor, $event, $division, $player, $reason, $review) {
            $context = $this->context($actor, $event, $division, $player, true);
            abort_unless($review['state'] === $context['state'] && $review['fingerprint'] === $context['fingerprint']
                && $review['entry_id'] === $context['entry']->id, 409, 'The roster or nomination changed. Review the refund again.');
            $result = app(AdminRegistrationWalletRefundService::class)->execute($event, $context['entry'], $actor, 0, $reason, $review['refund_token']);
            // Roll back the entire refund if another checkout or unresolved record
            // prevents removing this exact player from participation.
            app(CavaliersNominationDecline::class)->assertNoParticipation($division, $player->id, true, true);
            // Canonical withdrawal may already have synchronized this exact nominee.
            // The division/draft locks remain held; continue from that committed-in-
            // transaction state instead of overwriting it with the pre-withdrawal copy.
            $state = (array) DB::table('cavaliers_trial_roster_drafts')->where('event_id', $event->id)
                ->where('category_event_id', $division->id)->lockForUpdate()->first();
            $revision = (string) Str::uuid();
            $remove = fn (string $key) => json_encode(array_values(array_diff(json_decode($state[$key], true, flags: JSON_THROW_ON_ERROR), [$player->id])), JSON_THROW_ON_ERROR);
            $changed = DB::table('cavaliers_trial_roster_drafts')->where('event_id', $event->id)->where('category_event_id', $division->id)
                ->where('revision', $state['revision'])->update(['revision' => $revision, 'selected' => $remove('selected'),
                    'reserves' => $remove('reserves'), 'no_response' => $remove('no_response'),
                    'declined' => json_encode(array_values(array_unique([...json_decode($state['declined'], true, flags: JSON_THROW_ON_ERROR), $player->id])), JSON_THROW_ON_ERROR)]);
            abort_unless($changed === 1, 409, 'The roster changed. Review the refund again.');
            foreach ($context['nominations'] as $nomination) $nomination->delete();
            activity('cavaliers-nomination')->performedOn($event)->causedBy($actor)->withProperties([
                'event_id' => $event->id, 'category_event_id' => $division->id, 'player_id' => $player->id,
                'entry_id' => $context['entry']->id, 'nomination_ids' => $context['nominations']->modelKeys(),
                'previous_revision' => $state['revision'], 'revision' => $revision,
            ])->log('Cavaliers nomination refunded and declined');
            return $result;
        }, 3);
    }

    private function context(User $actor, Event $event, CategoryEvent $division, Player $player, bool $lock = false): array
    {
        abort_unless($actor->hasRole('super-user'), 403);
        abort_unless(EventTypePresentation::template($event) === 'cavaliers_trials' && (int) $division->event_id === (int) $event->id, 404);
        $division = CategoryEvent::whereKey($division->id)->where('event_id', $event->id)->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        $draft = DB::table('cavaliers_trial_roster_drafts')->where('event_id', $event->id)->where('category_event_id', $division->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->first();
        abort_unless($draft, 422, 'Save the roster before reviewing a refund.');
        $state = (array) $draft;
        $state = array_intersect_key($state, array_flip(['revision', 'selected', 'reserves', 'declined', 'no_response']));
        abort_unless(in_array($player->id, [...json_decode($state['selected'], true), ...json_decode($state['reserves'], true)], true), 422, 'This player is no longer on the saved selected or reserve list.');
        abort_if(count(json_decode($state['declined'], true)) >= 256, 422, 'Review the declined list before refunding another player.');
        $published = EventNomination::where('category_event_id', $division->id)->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get();
        abort_if($published->contains(fn ($nomination) => (int) $nomination->event_id !== (int) $event->id), 422, 'Review this division’s nomination records first.');
        $nominations = $published->where('player_id', $player->id);
        abort_if($nominations->count() > 1 || InterprovincialTrialInvitation::whereIn('nomination_id', $nominations->modelKeys())->exists(), 422, 'This nomination needs separate review.');
        // Use the same publication fingerprint contract as the roster endpoint.
        $fingerprint = hash('sha256', json_encode([(bool) $division->nominations_published,
            $published->map->only(['id', 'event_id', 'player_id', 'roster_position'])->values()->all()], JSON_THROW_ON_ERROR));
        $entries = CategoryEventRegistration::where('category_event_id', $division->id)
            ->whereHas('registration.players', fn ($query) => $query->whereKey($player->id))
            ->when($lock, fn ($query) => $query->lockForUpdate())->get();
        abort_unless($entries->count() === 1 && $entries->first()->registration->players()->count() === 1, 422, 'Resolve a unique paid entry for this player before refunding.');
        return compact('state', 'fingerprint', 'nominations') + ['entry' => $entries->first()];
    }
}

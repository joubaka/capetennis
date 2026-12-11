<?php

namespace App\Services\Camps;

use App\Models\{CampNominee, Event, User};
use App\Services\PublicTournamentVisibility;
use Illuminate\Support\Facades\{DB, Schema};

/** Public identities and ID-based actions never expose invitation capabilities. */
final class CampNominationAccess
{
    public function manager(?User $actor, Event $event): bool
    {
        return $actor && ($actor->hasRole('super-user') || ($actor->hasRole('admin') && $actor->is_event_admin($event->id)));
    }

    public function canDecline(?User $actor, CampNominee $nominee): bool
    {
        return $actor && ($this->manager($actor, $nominee->event) || in_array((int) $nominee->player_id, $actor->ownedPlayerIds(), true));
    }

    public function ensureVisible(Event $event, ?User $actor): void
    {
        abort_unless($event->isCamp(), 404);
        app(PublicTournamentVisibility::class)->ensureEventIsVisible($event, $actor);
        // A private list preview follows the camp manager scope, not generic staff roles.
        abort_unless($event->published || $this->manager($actor, $event), 404);
    }

    public function listing(Event $event, ?User $actor)
    {
        $this->ensureVisible($event, $actor);
        if (! Schema::hasTable('camp_nominees')) return null;

        $manager = $this->manager($actor, $event);
        $linked = $actor?->ownedPlayerIds() ?? [];
        $configuration = app(CampAdmission::class)->configuration((int) $event->id);
        $open = $event->published && $event->registrationIsOpen()
            && (! $configuration?->registration_closes_at || now()->lte($configuration->registration_closes_at));
        $query = CampNominee::query()->where('event_id', $event->id)->where('status', 'approved')
            ->whereHas('categoryEvent', fn ($q) => $q->where('event_id', $event->id))->whereHas('player')
            ->select(['id', 'event_id', 'category_event_id', 'player_id', 'provenance', 'status'])
            ->with(['player:id,name,surname', 'categoryEvent:id,event_id,category_id', 'categoryEvent.category:id,name'])
            ->orderBy('category_event_id')->orderBy('id');

        return app(CampInvitations::class)->projectParticipation($query)->paginate(200, ['*'], 'camp_nominees_page')->withQueryString()
            ->through(function (CampNominee $nominee) use ($event, $actor, $open, $manager, $linked) {
                $provenance = json_decode((string) $nominee->provenance, true);
                $position = is_array($provenance) && ($provenance['source'] ?? null) === 'published_event_position_ranking'
                    ? ($provenance['position'] ?? null) : null;

                $canRespond = $open && $nominee->participation_state === 'approved';
                return ['id' => (int) $nominee->id, 'name' => $nominee->player->full_name,
                    'division' => $nominee->categoryEvent->category?->name ?? 'Division',
                    'position' => is_int($position) && $position > 0 ? $position : null,
                    'url' => route('camp.nominee.show', [$event, $nominee]),
                    'registered' => $nominee->participation_state === 'paid',
                    'notice' => match ($nominee->participation_state) { 'checkout_pending' => 'Registration in progress', 'withdrawn' => 'Withdrawn', default => null },
                    'register_url' => $canRespond ? route('register.register', ['id' => $event->id, 'camp_nominee' => $nominee->id]) : null,
                    'decline_url' => $canRespond && (!$actor || $manager || in_array((int)$nominee->player_id,$linked,true))
                        ? route('camp.nominee.decline.preview', [$event,$nominee]) : null];
            });
    }

    public function resolve(Event $event, int $nomineeId, ?User $actor): CampNominee
    {
        $this->ensureVisible($event, $actor);
        $nominee = CampNominee::where('event_id', $event->id)->whereKey($nomineeId)
            ->whereHas('categoryEvent', fn ($q) => $q->where('event_id', $event->id))->whereHas('player')
            ->with(['event', 'categoryEvent.category', 'player:id,name,surname'])->firstOrFail();
        abort_unless($nominee->status === 'approved' || $this->canDecline($actor, $nominee), 404);

        return $nominee;
    }

    public function decline(User $actor, Event $event, int $nomineeId): void
    {
        DB::transaction(function () use ($actor, $event, $nomineeId) {
            app(CampAdmission::class)->lockEvents([(int) $event->id]);
            $nominee = $this->resolve($event->fresh(), $nomineeId, $actor->fresh());
            // These current locking reads, not ownedPlayerIds() on an earlier
            // repeatable-read snapshot, decide mutation authority. Preserve both
            // canonical ownership paths: the explicit pivot and legacy userId.
            $player = DB::table('players')->where('id', $nominee->player_id)->lockForUpdate()->first(['id', 'userId']);
            $link = DB::table('user_players')->where('user_id', $actor->id)->where('player_id', $nominee->player_id)->lockForUpdate()->first(['id']);
            $roles = $actor->roles()->whereIn('name', ['super-user', 'admin'])->lockForUpdate()->get(['roles.id', 'roles.name']);
            $assignment = DB::table('event_admins')->where('event_id', $event->id)->where('user_id', $actor->id)->lockForUpdate()->first(['id']);
            $manager = $roles->contains('name', 'super-user') || ($roles->contains('name', 'admin') && $assignment !== null);
            $linked = $link !== null || ($player && (int) $player->userId === (int) $actor->id);
            abort_unless($manager || $linked, 403);
            app(CampInvitations::class)->decline($actor, $nominee->token_encrypted);
        });
    }
}

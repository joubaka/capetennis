<?php

namespace App\Support;

use App\Models\{Event, EventNomination, TeamFixture, User};
use App\Services\NomineeFollowUpService;
use App\Services\TeamSelection\RegionManagerAccessService;

/** Read-only team workspace summary; canonical roster statistics and policies stay authoritative. */
final class TeamEventDashboard
{
    public function forEvent(Event $event, User $actor, array $stats): ?array
    {
        if (! $event->isTeam() || EventDashboardProfile::forEvent($event)->key !== 'team') return null;
        abort_unless($actor->can('event-draw.view', $event), 403);

        $access = app(RegionManagerAccessService::class);
        $canViewTeams = $access->canAccessWorkspace($actor, $event);
        $canManageInvitations = $access->isEventManager($actor, $event);
        $canViewNominations = app(NomineeFollowUpService::class)->canManage($event, $actor);
        $nominations = $canViewNominations
            ? EventNomination::query()->unarchived()->where('event_id', $event->id)
                ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $event->id))
                ->with(['player:id,name,surname', 'categoryEvent:id,event_id,category_id', 'categoryEvent.category:id,name'])
                ->orderBy('category_event_id')->orderBy('id')
                ->paginate(10, ['id', 'category_event_id', 'player_id', 'nominee_name', 'nominee_surname'], 'team_nominations_page')
                ->fragment('team-category-nominations')
            : null;

        return [
            'teams' => (int) $stats['teams'],
            'players' => (int) $stats['players'],
            'draws' => $event->draws()->count(),
            'fixtures' => (int) $stats['matchesTotal'],
            'completed_fixtures' => (int) $stats['matchesPlayed'],
            'saved_times' => TeamFixture::query()->withoutEagerLoads()
                ->whereHas('draw', fn ($query) => $query->where('event_id', $event->id))
                ->whereNotNull('scheduled_at')->count(),
            'can_view_teams' => $canViewTeams,
            'can_manage_invitations' => $canManageInvitations,
            'can_view_communications' => $canViewTeams,
            'can_view_clothing' => $canViewTeams && $event->regions()->exists(),
            'nominations' => $nominations,
        ];
    }
}

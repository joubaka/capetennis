<?php

namespace App\Services\Performance;

use App\Models\{Draw, TeamFixture};
use App\Services\PublicTournamentVisibility;

/** Public fictional marketing only; never an entitlement to real player data. */
class PublishedDrawPlusDemo
{
    public function available(Draw $draw): bool
    {
        return $draw->published && $draw->event
            && app(PublicTournamentVisibility::class)->eventIsVisible($draw->event, null)
            && ! request()->attributes->get('public_schedule_preview')
            && ! request()->routeIs('*.pdf', '*.pdf.*', '*-pdf', 'headoffice.printDrawsPdf', 'headoffice.printDrawsData', 'headoffice.drawPack')
            && ! $draw->event->isTeam() && ! $draw->isTeamDraw()
            && ! $draw->team_category_id && ! $draw->team_event_format_id
            && ! $draw->team_scoring_rules && ! $draw->team_format_snapshot
            && ! TeamFixture::where('draw_id', $draw->id)->exists()
            && $draw->categoryEvent && (int) $draw->categoryEvent->event_id === (int) $draw->event_id
            && ! $draw->categoryEvent->isCancelled()
            && app(PlayerRatingAccess::class)->allowsMarketing(auth()->user());
    }
}

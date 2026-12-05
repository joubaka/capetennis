<?php

namespace App\Services;

use App\Models\{Draw, Registration, User};
use App\Services\Draw\{FlexibleMonradService, InterproRoundRobinFormat};
use Illuminate\Support\Facades\DB;

/** Free navigation within one already-public individual draw, never rating access. */
final class PublishedDrawFamilyFocus
{
    public function context(Draw $draw, ?User $actor, ?int $remembered = null): ?array
    {
        if (!$actor || !$draw->published || $draw->isTeamDraw()
            || !app(PublicTournamentVisibility::class)->eventIsVisible($draw->event, null)) return null;
        if ($draw->category_event_id && (int) $draw->categoryEvent?->event_id !== (int) $draw->event_id) return null;
        $linked = app(MyTennisService::class)->playersFor($actor);
        $previews = DB::table('player_family_relationships')->where('user_id', $actor->id)
            ->whereIn('player_id', $linked->modelKeys())->where('kind', 'staff_preview')->whereNull('revoked_at')->pluck('player_id');
        $linked = $linked->whereNotIn('id', $previews);
        if ($linked->isEmpty()) return null;
        $fixtures = $draw->drawFixtures()->with(['fixtureResults', 'registration1.players', 'registration2.players', 'orderOfPlay'])->limit(2049)->get();
        if ($fixtures->count() > 2048) return null;
        $draw->loadMissing('settings');
        $fixtures->each(fn ($fixture) => $fixture->setRelation('draw', $draw));
        $record = $draw->usesFlexibleMonrad() ? $draw->flexibleMonrad : null;
        $ids = $record?->graph['players'] ?? $fixtures->pluck('registration1_id')->merge($fixtures->pluck('registration2_id'))->filter()->unique()->all();
        if (!is_array($ids) || count($ids) > 512) return null;
        $registrations = Registration::whereIn('id', $ids)->whereHas('categoryEvents', fn ($query) => $query
            ->where('category_events.event_id', $draw->event_id)
            ->when($draw->category_event_id, fn ($category) => $category->where('category_events.id', $draw->category_event_id)))
            ->with('players:id,name,surname')->get();
        $members = $registrations->flatMap(fn ($registration) => $registration->players->pluck('id'))->unique();
        $linked = $linked->whereIn('id', $members);
        if ($linked->isEmpty()) return null;
        $state = $record?->graph ? app(FlexibleMonradService::class)->state($draw) : null;
        $matches = $state ? collect((array) $state['matches'])->keyBy('id') : collect();
        app(\App\Services\Scheduling\SchedulePublicationService::class)->projectFixtures($fixtures);
        $visibleIds = $draw->oop_published ? app(PublicDrawScheduleVisibility::class)->visibleFixtureIds($draw) : collect();
        $choices = [];
        foreach ($linked as $player) {
            $own = $registrations->filter(fn ($registration) => $registration->players->contains('id', $player->id))->modelKeys();
            $next = []; $completed = [];
            foreach ($fixtures as $fixture) {
                $match = $matches->get($fixture->id);
                $assigned = $match['players'] ?? [(int) $fixture->registration1_id, (int) $fixture->registration2_id];
                $assignedOwn = array_values(array_intersect($own, array_filter($assigned)));
                if (!$assignedOwn) continue;
                $registrationId = (int) $assignedOwn[0];
                $automatic = $match['automatic'] ?? null;
                if ($automatic || InterproRoundRobinFormat::noMatchRequired($fixture) || $fixture->isRoundRobinVoided()) continue;
                $resolved = (int) $fixture->match_status !== 2
                    && (app(IndividualMatchOutcomeService::class)->winner($fixture) !== null || app(IndividualMatchOutcomeService::class)->isDraw($fixture));
                if ($resolved) {
                    $completed[] = ['fixture_id' => (int) $fixture->id, 'registration_id' => $registrationId, 'kind' => 'latest', 'stage' => $fixture->stage,
                        'rank' => [(int) $fixture->match_nr, (int) $fixture->round, (int) $fixture->id]];
                    continue;
                }
                if (array_intersect($own, $record?->graph['withdrawn'] ?? [])) continue;
                $time = $draw->oop_published && ($visibleIds === null || $visibleIds->contains((int) $fixture->id)) ? $fixture->orderOfPlay?->time : null;
                $next[] = ['fixture_id' => (int) $fixture->id, 'registration_id' => $registrationId, 'kind' => 'next', 'stage' => $fixture->stage, 'rank' => [(int) $fixture->match_status === 2 ? 0 : 1,
                    $time ? (string) $time : '9999', (int) $fixture->round, (int) $fixture->match_nr, (int) $fixture->id]];
            }
            usort($next, fn ($a, $b) => $a['rank'] <=> $b['rank']);
            usort($completed, fn ($a, $b) => $b['rank'] <=> $a['rank']);
            $target = $next[0] ?? $completed[0] ?? null;
            if ($target) $choices[] = ['id' => (int) $player->id, 'name' => $player->full_name,
                'fixture_id' => $target['fixture_id'], 'registration_id' => $target['registration_id'], 'kind' => $target['kind'], 'stage' => $target['stage']];
        }
        if (!$choices) return null;
        $allowed = array_column($choices, 'id');
        return ['draw_id' => (int) $draw->id, 'players' => $choices,
            'selected_player_id' => in_array($remembered, $allowed, true) ? $remembered : $allowed[0]];
    }
}

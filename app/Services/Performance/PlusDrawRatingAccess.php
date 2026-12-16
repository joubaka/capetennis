<?php

namespace App\Services\Performance;

use App\Models\{Draw, Event, Fixture, TeamFixture};

/** A per-request allowlist for one published individual draw, never its possible feeder opponents. */
class PlusDrawRatingAccess
{
    public const REGISTRATION_LIMIT = 512;
    public const FIXTURE_LIMIT = 4096;
    private const EMPTY_SCOPE = ['players' => [], 'anchors' => [], 'opponents' => [], 'registrations' => [], 'fixtures' => [], 'stage' => null, 'names' => []];

    public function draw(int $id): ?Draw
    {
        $key = '_plus_draw_rating_context:'.$id;
        if (!request()->attributes->has($key)) request()->attributes->set($key, Draw::find($id));
        return request()->attributes->get($key);
    }

    public function scope(Draw $draw): array
    {
        $actor = auth()->user();
        if (!$actor || request()->attributes->get('public_schedule_preview') || !$this->matchesRequest($draw)) return self::EMPTY_SCOPE;
        $key = '_plus_draw_ratings:'.$actor->id.':'.$draw->id;
        if (request()->attributes->has($key)) return request()->attributes->get($key);
        return tap($this->resolve($draw, $actor), fn ($scope) => request()->attributes->set($key, $scope));
    }

    private function matchesRequest(Draw $draw): bool
    {
        if (request()->routeIs('backend.player-performance.badges')) return request()->integer('draw_id') === (int) $draw->id;
        if (!request()->routeIs('public.flexible-monrad.show', 'public.flexible-monrad.live', 'public.roundrobin.show', 'public.roundrobin.main-bracket',
            'frontend.fixtures.index', 'frontend.fixtures.show', 'frontend.bracket.fixtures', 'frontend.showDraw',
            'public.draw.player-overview.context', 'public.draw.player-overview')) return false;
        $routeDraw = request()->route('draw') ?? request()->route('id');
        return (int) ($routeDraw instanceof Draw ? $routeDraw->id : $routeDraw) === (int) $draw->id;
    }

    public function scopeForLinkedAccount(Draw $draw, \App\Models\User $actor, int $playerId): array
    {
        return $this->resolve($draw, $actor, $playerId);
    }

    private function resolve(Draw $draw, \App\Models\User $actor, ?int $playerId = null): array
    {
        $empty = self::EMPTY_SCOPE;
        // Do not trust a submitted/partially loaded Draw's publication or field relationships.
        $draw = Draw::with(['event', 'categoryEvent'])->find($draw->id);
        if (!$draw || !$draw->published || !$draw->event || !$draw->event->published || $draw->event->isTeam()
            || $draw->team_category_id || $draw->team_event_format_id || $draw->team_scoring_rules || $draw->team_format_snapshot
            || TeamFixture::where('draw_id', $draw->id)->exists()
            || !$draw->categoryEvent || (int) $draw->categoryEvent->event_id !== (int) $draw->event_id
            || $draw->categoryEvent->isCancelled() || !Event::visibleTo(null)->whereKey($draw->event_id)->exists()) return $empty;
        if (!PlayerPlusService::ready() || !app(PlayerRatingAccess::class)->allowsDiscovery($actor)) return $empty;
        $stage = app(BallRatingContext::class)->stage($draw);
        if ($stage === null) return $empty;
        $registrationQuery = $draw->registrations();
        if ($draw->usesFlexibleMonrad()) {
            $publishedIds = $draw->flexibleMonrad?->graph['players'] ?? null;
            if (!is_array($publishedIds) || count($publishedIds) > self::REGISTRATION_LIMIT) return $empty;
            $registrationQuery->whereIn('registrations.id', $publishedIds);
        }
        $registrations = $registrationQuery->whereHas('categoryEventRegistrations', fn ($q) => $q->activeAndPaid()
            ->whereNull('withdrawn_at')->where('category_event_id', $draw->category_event_id))
            ->with(['players' => fn ($query) => $query->limit(3)])->limit(self::REGISTRATION_LIMIT + 1)->get();
        if ($registrations->count() > self::REGISTRATION_LIMIT) return $empty;
        $members = [];
        $names = [];
        foreach ($registrations as $registration) {
            $ids = $registration->players->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            if (!$ids || count($ids) > 2) continue;
            $members[(int) $registration->id] = $ids;
            foreach ($registration->players as $player) $names[(int) $player->id] = $player->full_name;
        }
        $entitlement = app(PlayerPlusEntitlement::class);
        $anchors = $entitlement->activePlayers()->whereIn('players.id', array_unique(array_merge([], ...array_values($members))))
            ->whereIn('players.id', $entitlement->linkedPlayers($actor)->select('players.id'))
            ->when($playerId !== null, fn ($query) => $query->whereKey($playerId))
            ->pluck('players.id')->map(fn ($id) => (int) $id)->all();
        if (!$anchors) return $empty;
        $ownRegistrations = [];
        $allowed = [];
        foreach ($members as $registrationId => $ids) {
            $own = array_values(array_intersect($ids, $anchors));
            if ($own) {
                $ownRegistrations[] = $registrationId;
                $allowed = array_merge($allowed, $own);
            }
        }
        if (!$allowed) return $empty;
        $fixtures = Fixture::where('draw_id', $draw->id)->where(fn ($q) => $q->whereIn('registration1_id', $ownRegistrations)->orWhereIn('registration2_id', $ownRegistrations))
            ->limit(self::FIXTURE_LIMIT + 1)->get(['id', 'draw_id', 'stage', 'round_robin_voided_registration_id', 'registration1_id', 'registration2_id']);
        if ($fixtures->count() > self::FIXTURE_LIMIT) return $empty;
        $fixtureIds = [];
        $opponents = array_fill_keys($anchors, []);
        foreach ($fixtures as $fixture) {
            $first = (int) $fixture->registration1_id;
            $second = (int) $fixture->registration2_id;
            if ($fixture->isRoundRobinVoided() || !$first || !$second || $first === $second || !isset($members[$first], $members[$second])
                || array_intersect($members[$first], $members[$second])) continue;
            $fixtureIds[] = (int) $fixture->id;
            if (in_array($first, $ownRegistrations, true)) $allowed = array_merge($allowed, $members[$second]);
            if (in_array($second, $ownRegistrations, true)) $allowed = array_merge($allowed, $members[$first]);
            foreach (array_intersect($members[$first], $anchors) as $own) $opponents[$own] = array_values(array_unique([...$opponents[$own], ...$members[$second]]));
            foreach (array_intersect($members[$second], $anchors) as $own) $opponents[$own] = array_values(array_unique([...$opponents[$own], ...$members[$first]]));
        }
        return ['players' => array_values(array_unique($allowed)), 'anchors' => $anchors, 'opponents' => $opponents,
            'registrations' => $members, 'fixtures' => $fixtureIds, 'stage' => $stage,
            'names' => array_intersect_key($names, array_flip($allowed))];
    }
}

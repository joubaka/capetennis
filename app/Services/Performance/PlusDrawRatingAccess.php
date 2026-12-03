<?php

namespace App\Services\Performance;

use App\Models\{CategoryEventRegistration, Draw, Event, Fixture};

/** A per-request allowlist for one published individual draw, never its possible feeder opponents. */
class PlusDrawRatingAccess
{
    public const REGISTRATION_LIMIT = 512;
    public const FIXTURE_LIMIT = 4096;

    public function draw(int $id): ?Draw
    {
        $key = '_plus_draw_rating_context:'.$id;
        if (!request()->attributes->has($key)) request()->attributes->set($key, Draw::find($id));
        return request()->attributes->get($key);
    }

    public function scope(Draw $draw): array
    {
        $actor = auth()->user();
        $empty = ['players' => [], 'registrations' => [], 'fixtures' => [], 'stage' => null];
        if (!$actor || request()->attributes->get('public_schedule_preview')) return $empty;
        $key = '_plus_draw_ratings:'.$actor->id.':'.$draw->id;
        if (request()->attributes->has($key)) return request()->attributes->get($key);
        return tap($this->resolve($draw, $actor, $empty), fn ($scope) => request()->attributes->set($key, $scope));
    }

    private function resolve(Draw $draw, \App\Models\User $actor, array $empty): array
    {
        // Do not trust a submitted/partially loaded Draw's publication or field relationships.
        $draw = Draw::with(['event', 'categoryEvent'])->find($draw->id);
        if (!$draw || !$draw->published || !$draw->event || !$draw->event->published || $draw->event->isTeam()
            || !$draw->categoryEvent || (int) $draw->categoryEvent->event_id !== (int) $draw->event_id
            || $draw->categoryEvent->isCancelled() || !Event::visibleTo(null)->whereKey($draw->event_id)->exists()) return $empty;
        $stage = app(BallRatingContext::class)->stage($draw);
        if ($stage === null) return $empty;
        $entitlement = app(PlayerPlusEntitlement::class);
        $anchors = $entitlement->activePlayers()->whereIn('players.id', $entitlement->linkedPlayers($actor)->select('players.id'))->pluck('players.id')->map(fn ($id) => (int) $id)->all();
        if (!$anchors || !app(PlayerRatingAccess::class)->allowsDiscovery($actor)) return $empty;
        $registrations = $draw->registrations()->whereHas('categoryEventRegistrations', fn ($q) => $q->activeAndPaid()
            ->whereNull('withdrawn_at')->where('category_event_id', $draw->category_event_id))
            ->with('players')->limit(self::REGISTRATION_LIMIT + 1)->get();
        if ($registrations->count() > self::REGISTRATION_LIMIT) return $empty;
        $members = [];
        $ownRegistrations = [];
        $allowed = [];
        foreach ($registrations as $registration) {
            $ids = $registration->players->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
            if (!$ids || count($ids) > 2) continue;
            $members[(int) $registration->id] = $ids;
            $own = array_values(array_intersect($ids, $anchors));
            if ($own) {
                $ownRegistrations[] = (int) $registration->id;
                $allowed = array_merge($allowed, $own);
            }
        }
        if (!$allowed) return $empty;
        $fixtures = Fixture::where('draw_id', $draw->id)->where(fn ($q) => $q->whereIn('registration1_id', $ownRegistrations)->orWhereIn('registration2_id', $ownRegistrations))
            ->limit(self::FIXTURE_LIMIT + 1)->get(['id', 'draw_id', 'stage', 'round_robin_voided_registration_id', 'registration1_id', 'registration2_id']);
        if ($fixtures->count() > self::FIXTURE_LIMIT) return $empty;
        $fixtureIds = [];
        foreach ($fixtures as $fixture) {
            $first = (int) $fixture->registration1_id;
            $second = (int) $fixture->registration2_id;
            if ($fixture->isRoundRobinVoided() || !$first || !$second || $first === $second || !isset($members[$first], $members[$second])) continue;
            $fixtureIds[] = (int) $fixture->id;
            if (in_array($first, $ownRegistrations, true)) $allowed = array_merge($allowed, $members[$second]);
            if (in_array($second, $ownRegistrations, true)) $allowed = array_merge($allowed, $members[$first]);
        }
        return ['players' => array_values(array_unique($allowed)), 'registrations' => $members, 'fixtures' => $fixtureIds, 'stage' => $stage];
    }
}

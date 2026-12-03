<?php

namespace App\Services\Performance;

use App\Models\{Draw, Fixture, TeamFixture};
use App\Services\PublicTournamentVisibility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** One explicit public matchup projection; never a player-history entitlement. */
class PublishedDrawPlusDemo
{
    public const SESSION_USED = 'plus_draw_matchup_preview_used';

    public function available(Draw $draw): bool
    {
        $format = implode(' ', [$draw->draw_types?->drawTypeName, $draw->categoryEvent?->category?->name, $draw->drawName]);
        return $draw->published && $draw->event
            && app(PublicTournamentVisibility::class)->eventIsVisible($draw->event, null)
            && ! request()->attributes->get('public_schedule_preview')
            && ! request()->routeIs('*.pdf', '*.pdf.*', '*-pdf', 'headoffice.printDrawsPdf', 'headoffice.printDrawsData', 'headoffice.drawPack')
            && ! $draw->event->isTeam() && ! $draw->isTeamDraw()
            && !preg_match('/doubles?|dubbel/i', $format)
            && ! $draw->team_category_id && ! $draw->team_event_format_id
            && ! $draw->team_scoring_rules && ! $draw->team_format_snapshot
            && ! TeamFixture::where('draw_id', $draw->id)->exists()
            && $draw->categoryEvent && (int) $draw->categoryEvent->event_id === (int) $draw->event_id
            && ! $draw->categoryEvent->isCancelled()
            && app(PlayerRatingAccess::class)->allowsMarketing(auth()->user());
    }

    public function used(Request $request): bool
    {
        return $request->session()->get(self::SESSION_USED) === true || Cache::store('file')->has($this->key($request));
    }

    /** Public fixture choices contain identities already visible in the draw, never ratings. */
    public function choices(Draw $draw): array
    {
        if (!$this->available($draw)) return [];
        $fixtures = Fixture::where('draw_id', $draw->id)->whereNotNull('registration1_id')->whereNotNull('registration2_id')
            ->orderBy('match_nr')->orderBy('id')->limit(4097)->get();
        if ($fixtures->count() > 4096) return [];
        $members = $this->members($draw);
        $map = $draw->usesFlexibleMonrad() ? ($draw->flexibleMonrad?->fixture_map ?? []) : [];
        $linkedIds = auth()->check() ? app(PlayerPlusEntitlement::class)->linkedPlayers(auth()->user())
            ->limit(513)->pluck('players.id')->map(fn ($id) => (int) $id)->all() : [];
        if (count($linkedIds) > 512) $linkedIds = [];
        $choices = [];
        foreach ($fixtures as $fixture) {
            $pair = $this->pair($fixture, $members);
            if (!$pair) continue;
            $key = array_search((int) $fixture->id, array_map('intval', $map), true);
            if ($draw->usesFlexibleMonrad() && $key === false) continue;
            $choice = ['id' => (int) $fixture->id, 'number' => $fixture->match_nr,
                'key' => $key === false ? null : (string) $key,
                'names' => array_column($pair, 'name')];
            $own = array_map(fn ($player) => in_array($player['id'], $linkedIds, true), $pair);
            if ($own[0] !== $own[1]) {
                $opponent = $own[0] ? 1 : 0;
                $choice['inline'] = ['player_id' => $pair[$opponent]['id'],
                    'registration_id' => (int) ($opponent ? $fixture->registration2_id : $fixture->registration1_id)];
            }
            $choices[] = $choice;
        }
        return $choices;
    }

    public function preview(Request $request, int $drawId, int $fixtureId): array
    {
        $draw = Draw::with(['event', 'categoryEvent'])->findOrFail($drawId);
        abort_unless($this->available($draw), 404);
        if ($this->used($request)) return ['state' => 'used'];
        $fixture = Fixture::where('draw_id', $draw->id)->whereKey($fixtureId)->firstOrFail();
        abort_if($draw->usesFlexibleMonrad() && !in_array((int) $fixture->id, array_map('intval', $draw->flexibleMonrad?->fixture_map ?? []), true), 404);
        $pair = $this->pair($fixture, $this->members($draw));
        abort_unless($pair, 422, 'This matchup is not currently available. Choose two assigned active singles players.');
        $stage = app(BallRatingContext::class)->stage($draw);
        abort_unless(in_array($stage, ['red', 'orange', 'standard'], true), 422, 'The ball-level rating context is unavailable.');
        $snapshot = app(PlayerAbilitySnapshotStore::class)->current();
        $graph = array_key_exists('reason', $snapshot) && $snapshot['reason'] === null ? ($snapshot['ball_ratings'][$stage] ?? []) : [];
        $players = [];
        foreach ($pair as $player) {
            $rating = $graph['ratings'][$player['id']] ?? null;
            abort_unless(is_array($rating) && is_numeric($rating['score'] ?? null) && is_finite((float) $rating['score'])
                && $rating['score'] >= 0 && $rating['score'] <= 100, 422, 'Both ratings are not yet available in this ball level. Your preview has not been used.');
            $rating = AbilityConfidenceDisplay::normalize($rating);
            $local = ($rating['comparable'] ?? false) !== true || ($rating['component'] ?? null) !== ($graph['reference_component'] ?? null);
            $players[] = ['name' => $player['name'], 'score' => round((float) $rating['score'], 1), 'confidence' => $rating['confidence_label'],
                'suggested' => SuggestedCtrPresentation::isSuggested($rating, $local), 'local' => $local,
                'historical' => !empty($rating['historical_connection'])];
        }
        $payload = ['state' => 'preview', 'matchup' => ['players' => $players, 'pool' => BallRatingModel::LABELS[$stage],
            'label' => match ($stage) { 'red' => 'Red ball rating', 'orange' => 'Orange ball rating', default => 'CTR' },
            'as_of' => $snapshot['snapshot_as_of'] ?? null, 'stale' => ($snapshot['snapshot_stale'] ?? false) === true]];
        // A persistent, atomic add is authoritative even if a concurrent ordinary request saves an older session.
        // Never use the application's potentially process-local array cache for this public-data limit.
        if (!Cache::store('file')->add($this->key($request), true, now()->addDays(max(30, (int) ceil(config('session.lifetime', 120) / 1440))))) return ['state' => 'used'];
        $request->session()->put(self::SESSION_USED, true);
        return $payload;
    }

    private function key(Request $request): string
    {
        return 'plus-matchup-preview:'.hash('sha256', $request->session()->getId());
    }

    private function members(Draw $draw): array
    {
        $query = $draw->registrations()->whereHas('categoryEventRegistrations', fn ($q) => $q->activeAndPaid()
            ->whereNull('withdrawn_at')->where('category_event_id', $draw->category_event_id));
        if ($draw->usesFlexibleMonrad()) {
            $ids = $draw->flexibleMonrad?->graph['players'] ?? null;
            if (!is_array($ids) || count($ids) > 512) return [];
            $query->whereIn('registrations.id', $ids);
        }
        $registrations = $query->with(['players' => fn ($q) => $q->limit(3)])->limit(513)->get();
        if ($registrations->count() > 512) return [];
        $members = [];
        foreach ($registrations as $registration) {
            if ($registration->players->count() !== 1) continue;
            $player = $registration->players->first();
            $members[(int) $registration->id] = ['id' => (int) $player->id, 'name' => $player->full_name];
        }
        return $members;
    }

    private function pair(Fixture $fixture, array $members): ?array
    {
        $first = (int) $fixture->registration1_id; $second = (int) $fixture->registration2_id;
        if ($fixture->isRoundRobinVoided() || !$first || !$second || $first === $second || !isset($members[$first], $members[$second])
            || $members[$first]['id'] === $members[$second]['id']) return null;
        return [$members[$first], $members[$second]];
    }
}

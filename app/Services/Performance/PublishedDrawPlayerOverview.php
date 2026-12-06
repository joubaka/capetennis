<?php

namespace App\Services\Performance;

use App\Models\{CategoryEventRegistration, Draw, Player, Registration, TeamFixture, User};
use App\Services\{PublicTournamentVisibility, TeamFixtureLineupPresenter};
use App\Services\Draw\QualificationDrawService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** One published participant at a time; no directory, profile access or rating calculation. */
class PublishedDrawPlayerOverview
{
    public function context(User $actor, Draw $draw, ?int $rememberedPlayerId = null): array
    {
        $this->assertPublished($draw);
        $plusScope = $actor->hasRole('super-user') ? null : app(PlusDrawRatingAccess::class)->scope($draw);
        if ($plusScope !== null) {
            abort_unless($plusScope['anchors'], 403, 'An active linked Plus player in this draw is required.');
            $choices = array_map(fn ($id) => ['id' => $id, 'name' => $plusScope['names'][$id], 'preview' => false], $plusScope['anchors']);
            usort($choices, fn ($first, $second) => strcmp($first['name'], $second['name']) ?: $first['id'] <=> $second['id']);
        } else $choices = $this->choices($actor);
        $scope = $this->participants($draw);
        if ($plusScope !== null) $scope = $this->filterPlusParticipants($scope, $plusScope['players']);
        $choiceIds = array_column($choices, 'id');
        $drawChoices = array_values(array_intersect($choiceIds, array_keys($scope['players'])));
        $preferred = $drawChoices ?: $choiceIds;
        $defaultPlayerId = in_array($rememberedPlayerId, $preferred, true) ? $rememberedPlayerId : ($preferred[0] ?? null);
        $stage = $plusScope === null ? app(BallRatingContext::class)->stage($draw) : $plusScope['stage'];
        $snapshot = app(PlayerAbilitySnapshotStore::class)->current();
        $graph = $stage && array_key_exists('reason', $snapshot) && $snapshot['reason'] === null ? ($snapshot['ball_ratings'][$stage] ?? []) : [];
        $participants = array_map(fn ($player) => $player + ['rating' => $this->rating($graph, $player['id'])], array_values($scope['players']));
        return ['draw_id' => (int) $draw->id, 'players' => $choices, 'preview_allowed' => $actor->hasRole('super-user'),
            'default_player_id' => $defaultPlayerId,
            'opponents' => $plusScope['opponents'] ?? null,
            'participants' => $participants, 'registrations' => $scope['registrations'], 'slots' => $scope['slots'],
            'rating_context' => ['pool' => $stage ? BallRatingModel::LABELS[$stage] : null,
                'label' => match ($stage) { 'red' => 'Red ball rating', 'orange' => 'Orange ball rating', 'standard' => 'CTR', default => 'Rating' },
                'as_of' => $snapshot['snapshot_as_of'] ?? null, 'stale' => ($snapshot['snapshot_stale'] ?? false) === true]];
    }

    public function card(User $actor, Draw $draw, int $targetId, ?int $selectedId, bool $preview = false, ?string $expectedSlot = null, ?int $expectedRegistration = null): array
    {
        $this->assertPublished($draw);
        $plusScope = $actor->hasRole('super-user') ? null : app(PlusDrawRatingAccess::class)->scope($draw);
        if ($plusScope !== null) {
            abort_unless($selectedId && in_array($selectedId, $plusScope['anchors'], true), 403, 'Choose your active linked Plus player in this draw.');
            abort_unless($targetId === $selectedId || in_array($targetId, $plusScope['opponents'][$selectedId] ?? [], true), 404);
        }
        $selected = null;
        if ($selectedId) {
            abort_unless(PlayerPlusService::ready() || $actor->hasRole('super-user'), 403);
            $selected = app(PlayerPlusEntitlement::class)->linkedPlayers($actor)->whereKey($selectedId)->first(['players.id', 'name', 'surname', 'dateOfBirth']);
            $active = $selected && PlayerPlusService::ready() && app(PlayerPlusEntitlement::class)->forPlayer($actor, $selected);
            abort_unless($selected && ($active || $actor->hasRole('super-user')), 403, 'An active linked Player Plus membership is required.');
            $preview = ! $active;
        } else {
            abort_unless($preview && $actor->hasRole('super-user'), 403, 'Choose your linked Plus player first.');
        }
        $scope = $this->participants($draw);
        abort_unless(isset($scope['players'][$targetId]), 404);
        abort_if($expectedSlot !== null && ($scope['slots'][$expectedSlot] ?? null) !== $targetId, 404);
        abort_if($expectedRegistration !== null && ! in_array($targetId, $scope['registrations'][$expectedRegistration] ?? [], true), 404);
        $stage = $plusScope === null ? app(BallRatingContext::class)->stage($draw) : $plusScope['stage'];
        $snapshot = app(PlayerAbilitySnapshotStore::class)->current();
        $graph = $stage && array_key_exists('reason', $snapshot) && $snapshot['reason'] === null ? ($snapshot['ball_ratings'][$stage] ?? []) : [];
        $own = $selected ? $this->rating($graph, (int) $selected->id) : null;
        $target = $this->rating($graph, $targetId);
        $comparable = $selected && $own && $target && $this->comparable($graph, (int) $selected->id, $targetId);
        $today = CarbonImmutable::today(config('app.timezone'));
        $selectedAge = $this->ageDetails($selected?->dateOfBirth, $today);
        $targetAge = $selected && (int) $selected->id === $targetId ? $selectedAge
            : $this->ageDetails(Player::query()->whereKey($targetId)->value('dateOfBirth'), $today);
        return ['name' => $scope['players'][$targetId]['name'], 'selected_name' => $selected?->full_name,
            'age' => $targetAge['age'], 'birth_year' => $targetAge['birth_year'],
            'selected_age' => $selectedAge['age'], 'selected_birth_year' => $selectedAge['birth_year'],
            'preview' => $preview, 'pool' => $stage ? BallRatingModel::LABELS[$stage] : null,
            'rating_label' => match ($stage) { 'red' => 'Red ball rating', 'orange' => 'Orange ball rating', 'standard' => 'CTR', default => 'Rating' },
            'as_of' => $snapshot['snapshot_as_of'] ?? null, 'stale' => ($snapshot['snapshot_stale'] ?? false) === true,
            'own_rating' => $own, 'target_rating' => $target, 'comparable' => (bool) $comparable,
            'difference' => $comparable ? round($target['score'] - $own['score'], 1) : null,
            'same_player' => $selected && (int) $selected->id === $targetId,
            'recent_results' => $stage ? app(PublishedPlayerRecentResults::class)->forPlayer((new Player)->forceFill(['id' => $targetId]), $stage) : [],
            'selected_recent_results' => $selected && $stage && (int) $selected->id !== $targetId
                ? app(PublishedPlayerRecentResults::class)->forPlayer($selected, $stage) : [],
            'meetings' => $selected && $stage && (int) $selected->id !== $targetId ? $this->meetings($selected, $targetId, $stage) : null];
    }

    private function assertPublished(Draw $draw): void
    {
        abort_unless($draw->published && $draw->event && app(PublicTournamentVisibility::class)->eventIsVisible($draw->event, null), 404);
        abort_if($draw->category_event_id && (int) $draw->categoryEvent?->event_id !== (int) $draw->event_id, 404);
    }

    /** Completed years and recorded birth year; the full birth date stays server-side. */
    private function ageDetails(?string $dateOfBirth, CarbonImmutable $today): array
    {
        $unavailable = ['age' => null, 'birth_year' => null];
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $dateOfBirth ?? '')) return $unavailable;
        try {
            $birth = CarbonImmutable::createFromFormat('!Y-m-d', $dateOfBirth, $today->timezone);
            if (!$birth || $birth->format('Y-m-d') !== $dateOfBirth || $birth->year < 1000 || $birth->greaterThan($today)) return $unavailable;
            return ['age' => (int) $birth->diffInYears($today), 'birth_year' => $birth->year];
        } catch (\Throwable) {
            return $unavailable;
        }
    }

    private function filterPlusParticipants(array $scope, array $allowed): array
    {
        $scope['players'] = array_intersect_key($scope['players'], array_flip($allowed));
        $scope['registrations'] = array_filter(array_map(fn ($ids) => array_values(array_intersect($ids, $allowed)), $scope['registrations']));
        $scope['slots'] = array_filter($scope['slots'], fn ($id) => in_array($id, $allowed, true));
        return $scope;
    }

    private function choices(User $actor): array
    {
        $entitlement = app(PlayerPlusEntitlement::class);
        if (! $actor->hasRole('super-user') && ! PlayerPlusService::ready()) return [];
        $linked = $entitlement->linkedPlayers($actor);
        if (! $actor->hasRole('super-user')) $linked->whereIn('players.id', $entitlement->activePlayers()->select('players.id'));
        $players = $linked->orderBy('players.name')->orderBy('players.id')->limit(50)->get(['players.id', 'name', 'surname']);
        $activeIds = PlayerPlusService::ready() ? $entitlement->activePlayers()->whereIn('players.id', $players->modelKeys())->pluck('players.id')->map(fn ($id) => (int) $id)->all() : [];
        return $players->map(fn ($player) => ['id' => (int) $player->id, 'name' => trim($player->full_name),
            'preview' => ! in_array((int) $player->id, $activeIds, true)])->all();
    }

    /** Identities already shown by this exact published draw, not an event's entire entry list. */
    private function participants(Draw $draw): array
    {
        if ($draw->isTeamDraw()) return $this->teamParticipants($draw);
        $ids = [];
        if ($draw->usesFlexibleMonrad()) {
            $ids = $draw->flexibleMonrad?->graph['players'] ?? [];
            abort_unless(is_array($ids) && count($ids) <= 256, 404);
        } else {
            $fixtures = $draw->drawFixtures()->limit(2049)->get(['id', 'draw_id', 'registration1_id', 'registration2_id']);
            abort_if($fixtures->count() > 2048, 404);
            $ids = $fixtures->pluck('registration1_id')->merge($fixtures->pluck('registration2_id'))->all();
            $groupIds = DB::table('draw_group_registrations')->join('draw_groups', 'draw_groups.id', '=', 'draw_group_registrations.draw_group_id')
                ->where('draw_groups.draw_id', $draw->id)->limit(513)->pluck('draw_group_registrations.registration_id');
            abort_if($groupIds->count() > 512, 404);
            $ids = [...$ids, ...$groupIds->all()];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
        abort_if(count($ids) > 512, 404);
        $link = QualificationDrawService::metadata($draw);
        if ($link && (int) $draw->id === $link['main_draw_id'] && $link['state'] !== 'confirmed') {
            $ids = array_values(array_intersect($ids, [...$link['direct_a'], ...$link['direct_b']]));
        }
        $entries = CategoryEventRegistration::query()->whereIn('registration_id', $ids)
            ->whereHas('categoryEvent', fn ($query) => $query->where('event_id', $draw->event_id)
                ->when($draw->category_event_id, fn ($field) => $field->whereKey($draw->category_event_id)))
            ->pluck('registration_id')->map(fn ($id) => (int) $id)->all();
        $players = $registrations = [];
        foreach (Registration::query()->whereIn('id', $ids)->with(['players' => fn ($query) => $query->select('players.id', 'name', 'surname')->limit(5)])->get() as $registration) {
            if ($registration->players->count() > 4) continue;
            if (! in_array((int) $registration->id, $entries, true) && ! $registration->isAuditedPlayoffLuckyLoserFor($draw)) continue;
            $idsForRegistration = [];
            foreach ($registration->players as $player) {
                $players[(int) $player->id] = ['id' => (int) $player->id, 'name' => trim($player->full_name)];
                $idsForRegistration[] = (int) $player->id;
            }
            $registrations[(int) $registration->id] = $idsForRegistration;
            abort_if(count($players) > 1024, 404);
        }
        return ['players' => $players, 'registrations' => $registrations, 'slots' => []];
    }

    private function teamParticipants(Draw $draw): array
    {
        $fixtures = TeamFixture::query()->where('draw_id', $draw->id)->publicDrawFixtures()->publishedTeamTies()
            ->with(['draw', 'teamTie', 'fixturePlayers'])->limit(513)->get();
        abort_if($fixtures->count() > 512, 404);
        $presenter = app(TeamFixtureLineupPresenter::class);
        $fixtures = $presenter->eligiblePublicLineups($fixtures);
        $presenter->prepare($fixtures, publicDraw: true, includeProfileIds: true);
        $players = $slots = [];
        foreach ($fixtures as $fixture) foreach (['home', 'away'] as $side) {
            foreach ($fixture->lineup_display[$side]['players'] ?? [] as $index => $player) {
                if (! empty($player['player_id'])) {
                    $players[(int) $player['player_id']] = ['id' => (int) $player['player_id'], 'name' => $player['name']];
                    $slots[$fixture->id.':'.$side.':'.$index] = (int) $player['player_id'];
                }
            }
        }
        abort_if(count($players) > 1024, 404);
        return ['players' => $players, 'registrations' => [], 'slots' => $slots];
    }

    private function rating(array $graph, int $id): ?array
    {
        $rating = $graph['ratings'][$id] ?? null;
        if (! is_array($rating) || ! is_numeric($rating['score'] ?? null) || ! is_finite((float) $rating['score']) || $rating['score'] < 0 || $rating['score'] > 100) return null;
        $rating = AbilityConfidenceDisplay::normalize($rating);
        $local = ($rating['comparable'] ?? false) !== true || ($rating['component'] ?? null) !== ($graph['reference_component'] ?? null);
        return ['score' => round((float) $rating['score'], 1), 'confidence' => $rating['confidence_label'],
            'suggested' => SuggestedCtrPresentation::isSuggested($rating, $local), 'local' => $local,
            'historical' => ! empty($rating['historical_connection'])];
    }

    private function comparable(array $graph, int $own, int $target): bool
    {
        $reference = $graph['reference_component'] ?? null;
        $component = $graph['components'][$reference ?? ''] ?? [];
        return $reference && ($component['converged'] ?? false) === true
            && in_array($own, $component['members'] ?? [], true) && in_array($target, $component['members'] ?? [], true)
            && ($graph['ratings'][$own]['component'] ?? null) === $reference && ($graph['ratings'][$target]['component'] ?? null) === $reference
            && ($graph['ratings'][$own]['comparable'] ?? false) === true && ($graph['ratings'][$target]['comparable'] ?? false) === true;
    }

    private function meetings(Player $selected, int $targetId, string $stage): array
    {
        $source = app(PlayerRatingHistoryService::class)->recordSource($selected);
        $rows = $conflicts = [];
        if (($source['reason'] ?? null) !== null) return ['available' => false, 'rows' => [], 'total' => null];
        foreach ($source['evidence'] ?? [] as $row) {
            if (($row['kind'] ?? null) !== 'match' || ! ($row['months'] ?? 0) || ($row['date'] ?? '') > ($source['as_of'] ?? '')
                || str_starts_with($row['source_id'] ?? '', 'teamsheet:') || count($row['players'] ?? []) !== 2) continue;
            $pair = $row['players']; sort($pair); $expected = [(int) $selected->id, $targetId]; sort($expected);
            if ($pair !== $expected || $this->evidencePool($row) !== $stage) continue;
            $side = array_search((int) $selected->id, $row['players'], true);
            $match = ['date' => $row['date'], 'event' => $row['event'], 'date_basis' => $row['date_basis'],
                'won' => $row['winner_side'] === $side + 1,
                'score' => $side === 0 ? $row['score'] : preg_replace_callback('/(\d+)-(\d+)/', fn ($pair) => $pair[2].'-'.$pair[1], $row['score'])];
            $key = $row['source_id'];
            if (isset($rows[$key]) && $rows[$key] !== $match) $conflicts[$key] = true;
            $rows[$key] = $match;
        }
        $rows = array_values(array_diff_key($rows, $conflicts));
        usort($rows, fn ($one, $two) => strcmp($two['date'], $one['date']));
        return ['available' => true, 'total' => count($rows), 'wins' => count(array_filter($rows, fn ($row) => $row['won'])),
            'rows' => array_slice($rows, 0, 5), 'as_of' => $source['as_of'] ?? null, 'stale' => (bool) ($source['stale'] ?? false)];
    }

    private function evidencePool(array $row): ?string
    {
        if (array_key_exists('rating_ball_type', $row) || in_array($row['ball_type'] ?? null, ['red', 'orange', 'green', 'yellow', 'standard'], true)) return BallRatingModel::forMatch($row);
        return BallRatingModel::stage($row['cohort'] ?? '') ?? (($row['cohort'] ?? null) === AllAgeRatingModel::COHORT ? 'standard' : null);
    }
}

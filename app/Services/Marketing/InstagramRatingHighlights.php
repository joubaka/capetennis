<?php

namespace App\Services\Marketing;

use App\Services\Performance\BallRatingModel;
use App\Services\Performance\PlayerAbilitySnapshotStore;
use App\Services\Performance\PlayerRatingArchive;
use App\Services\Performance\PlayerRatingReadBudget;
use App\Services\Performance\PlayerRatingProfileDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InstagramRatingHighlights
{
    private const GENDERS = [
        'Boys' => PlayerRatingProfileDirectory::BOYS_GENDER_VALUES,
        'Girls' => PlayerRatingProfileDirectory::GIRLS_GENDER_VALUES,
    ];

    public function sections(CarbonImmutable $week, bool $movers): array
    {
        if (! app(PlayerRatingArchive::class)->ready() || ! app(PlayerRatingReadBudget::class)->ensure()) {
            return [];
        }

        $reportDate = $week->subDay();
        $guardChecks = [];
        $end = $this->candidate($reportDate, exact: $movers);
        if ($end && ! $this->eligible($end, $guardChecks)) {
            $end = null;
        }
        $start = $movers && $end ? $this->monthlyBaseline($reportDate, $end, $guardChecks) : null;
        if (! $end || ($movers && ! $start)) {
            return $movers ? $this->sections($week, movers: false) : [];
        }

        $sections = [];
        foreach (BallRatingModel::LABELS as $pool => $label) {
            $scores = $this->savedScores($end->id, $pool);
            $query = (clone $scores)->where('b.comparable', true)->where('b.suggested', false);
            if ($movers) {
                $query->join('player_rating_build_scores as a', function ($join) use ($start, $pool) {
                    $join->on('a.player_id', '=', 'b.player_id')->where('a.build_id', $start->id)->where('a.ball_pool', $pool);
                })->where('a.comparable', true)->where('a.suggested', false)->whereNotNull('a.score')
                    ->whereColumn('a.comparison_group', 'b.comparison_group')
                    ->whereColumn('a.reference_group', 'b.reference_group')
                    ->whereColumn('b.score', '>', 'a.score')
                    ->selectRaw('round(b.score - a.score, 4) as gain')->orderByDesc('gain');
                if ($pool !== 'standard') {
                    $sections[] = $this->gainers($query, $label.' monthly gainers', $start->captured_on, $end->captured_on);
                    continue;
                }
                foreach (range(9, 13) as $age) {
                    $group = $this->ageGroup($query, $week, $age);
                    $sections[] = $this->gainers($group, "Green/Yellow CTR U{$age} monthly gainers", $start->captured_on, $end->captured_on);
                }
                continue;
            }

            if ($pool !== 'standard') {
                $sections[] = $this->rankings($this->redOrangeRankings($scores), $label.' top 5', $end->captured_on, 5);
                continue;
            }
            $query->orderByDesc('b.score');
            foreach (range(9, 13) as $age) {
                $group = $this->ageGroup($query, $week, $age);
                $sections[] = $this->rankings($group, "Green/Yellow CTR U{$age}", $end->captured_on, 8);
            }
        }

        $sections = array_values(array_filter($sections, fn (array $section) => $section['players'] !== []));

        return $movers && $sections === [] ? $this->sections($week, movers: false) : $sections;
    }

    public function automaticSections(CarbonImmutable $week): array
    {
        if (! app(PlayerRatingArchive::class)->ready() || ! app(PlayerRatingReadBudget::class)->ensure()) {
            return [];
        }

        $build = $this->candidate($week->subDay(), exact: false);
        $guardChecks = [];
        if (! $build || $build->captured_on < $week->subDays(7)->toDateString() || ! $this->eligible($build, $guardChecks)) {
            return [];
        }

        $ratings = [];
        $layout = [];
        foreach (BallRatingModel::LABELS as $pool => $label) {
            $scores = $this->savedScores($build->id, $pool)->whereBetween('b.score', [0, 100])->orderByDesc('b.score');
            $divisions = $pool === 'standard'
                ? collect(range(9, 13))->mapWithKeys(fn (int $age) => ["Green/Yellow CTR U{$age}" => $this->ageGroup($scores, $week, $age)])->all()
                : [$label.' top 5' => $scores];

            foreach ($divisions as $division => $query) {
                [$players, $groups] = $this->automaticDivision($query, $pool === 'standard' ? 8 : 5);
                if ($players === [] && $groups === []) {
                    continue;
                }

                $ratings[] = ['label' => $division, 'date' => $build->captured_on, 'players' => $players];
                if ($groups !== []) {
                    $layout[$division] = $groups;
                }
            }
        }

        return $ratings === [] ? [] : ['ratings' => $ratings, 'review_layout' => $layout];
    }

    public function calendarMonthMovers(CarbonImmutable $month): array
    {
        if (! app(PlayerRatingArchive::class)->ready() || ! app(PlayerRatingReadBudget::class)->ensure()) {
            return [];
        }

        $dates = DB::table('player_rating_builds')
            ->whereBetween('captured_on', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->distinct()->orderBy('captured_on')->pluck('captured_on');
        $guardChecks = [];
        $candidate = fn (string $date) => $this->candidate(CarbonImmutable::parse($date, $month->timezone), exact: true);
        $end = $dates->reverse()->lazy()->map($candidate)->first(function (?object $build) use (&$guardChecks): bool {
            return $build && $this->eligible($build, $guardChecks);
        });
        if (! $end) {
            return [];
        }

        $start = $dates->lazy()->filter(fn (string $date) => $date < $end->captured_on)->map($candidate)
            ->first(function (?object $build) use ($end, &$guardChecks): bool {
                return $build && $build->policy_hash === $end->policy_hash && $build->model_version === $end->model_version
                    && $this->eligible($build, $guardChecks);
            });
        if (! $start) {
            return [];
        }

        $sections = [];
        foreach (['red' => 'Red Ball', 'orange' => 'Orange Ball', 'standard' => 'Green/Yellow CTR'] as $pool => $label) {
            $query = $this->savedScores($end->id, $pool)
                ->join('player_rating_build_scores as a', function ($join) use ($start, $pool) {
                    $join->on('a.player_id', '=', 'b.player_id')->where('a.build_id', $start->id)->where('a.ball_pool', $pool);
                })
                ->where('a.comparable', true)->where('b.comparable', true)
                ->where('a.suggested', false)->where('b.suggested', false)
                ->where('a.confidence_label', '!=', 'Low')->where('b.confidence_label', '!=', 'Low')
                ->whereBetween('a.score', [0, 100])->whereBetween('b.score', [0, 100])
                ->whereColumn('a.comparison_group', 'b.comparison_group')
                ->whereColumn('a.reference_group', 'b.reference_group')
                ->whereColumn('b.score', '>', 'a.score')
                ->selectRaw('round(b.score - a.score, 4) as gain')->orderByDesc('gain');
            $sections[] = $this->rankings($query, $label, $end->captured_on, 5) + ['comparison_start' => $start->captured_on];
        }

        return collect($sections)->contains(fn (array $section) => $section['players'] !== []) ? $sections : [];
    }

    private function automaticDivision(Builder $scores, int $limit): array
    {
        $ranked = (clone $scores)->where('b.comparable', true)->where('b.suggested', false)->where('b.confidence_label', '!=', 'Low');
        $estimates = (clone $scores)->where('b.suggested', true)->where('b.confidence_label', 'Low');
        $players = [];
        $groups = [];
        $hasEstimates = false;

        foreach (self::GENDERS as $gender => $values) {
            $rankedPlayers = $this->players($this->genderQuery($ranked, $values), $limit);
            $remaining = $limit - count($rankedPlayers);
            $estimatedPlayers = $remaining === 0 ? [] : $this->players($this->genderQuery($estimates, $values), $remaining);
            $hasEstimates = $hasEstimates || $estimatedPlayers !== [];
            $groups[$gender] = [];

            foreach ($rankedPlayers as $player) {
                $players[] = $player + ['gender' => $gender];
                $groups[$gender][] = ['name' => $player['name'], 'score' => $player['value'], 'low' => false];
            }
            foreach ($estimatedPlayers as $player) {
                $groups[$gender][] = ['name' => $player['name'], 'score' => $player['value'], 'low' => true];
            }
        }

        return [$players, $hasEstimates ? $groups : []];
    }

    public function privateRankings(CarbonImmutable $date): ?array
    {
        if (! app(PlayerRatingArchive::class)->ready() || ! app(PlayerRatingReadBudget::class)->ensure()) {
            return null;
        }

        $build = $this->candidate($date, exact: true);
        $guardChecks = [];
        if (! $build || ! $this->eligible($build, $guardChecks)) {
            return null;
        }

        $sections = [];
        foreach (['red', 'orange'] as $pool) {
            $query = $this->redOrangeRankings($this->savedScores($build->id, $pool));
            foreach (self::GENDERS as $gender => $values) {
                $pageName = $pool.'_'.strtolower($gender).'_page';
                $sections[$pool][$gender] = $this->genderQuery($query, $values)->orderBy('p.id')
                    ->simplePaginate(25, pageName: $pageName)->withQueryString()
                    ->fragment('instagram-private-rankings')->through($this->rankingRow(...));
            }
        }

        return $sections;
    }

    private function savedScores(int $buildId, string $pool): Builder
    {
        return DB::table('player_rating_build_scores as b')->join('players as p', 'p.id', '=', 'b.player_id')
            ->where('b.build_id', $buildId)->where('b.ball_pool', $pool)
            ->whereNotNull('b.score')
            ->select('p.name', 'p.surname', 'b.score');
    }

    private function redOrangeRankings(Builder $scores): Builder
    {
        return $scores->whereBetween('b.score', [0, 100])
            ->where(function (Builder $eligible) {
                $eligible->where(fn (Builder $comparable) => $comparable->where('b.comparable', true)->where('b.suggested', false))
                    ->orWhere(fn (Builder $suggested) => $suggested->where('b.suggested', true)->where('b.confidence_label', 'Low'));
            })
            ->addSelect('b.confidence_label')
            ->orderByDesc('b.score');
    }

    private function genderQuery(Builder $query, array $values): Builder
    {
        return (clone $query)->whereIn(DB::raw('LOWER(TRIM(p.gender))'), $values);
    }

    private function ageGroup(Builder $query, CarbonImmutable $week, int $age): Builder
    {
        $year = $week->subDay()->year - $age;

        return (clone $query)->whereBetween('p.dateOfBirth', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)]);
    }

    private function rankings(Builder $query, string $label, string $date, int $limit): array
    {
        return ['label' => $label, 'date' => $date, 'players' => $this->groupedPlayers($query, $limit)];
    }

    private function groupedPlayers(Builder $query, int $limit): array
    {
        $players = [];
        foreach (self::GENDERS as $gender => $values) {
            foreach ($this->players($this->genderQuery($query, $values), $limit) as $player) {
                $players[] = $player + ['gender' => $gender];
            }
        }

        return $players;
    }

    private function gainers(Builder $query, string $label, string $comparisonStart, string $date): array
    {
        $players = [];
        foreach (self::GENDERS as $gender => $values) {
            $candidates = $this->players($this->genderQuery($query, $values), 6);
            if (count($candidates) === 6) {
                foreach (array_slice($candidates, 0, 5) as $player) {
                    $players[] = $player + ['gender' => $gender];
                }
            }
        }

        return ['label' => $label, 'date' => $date, 'comparison_start' => $comparisonStart, 'players' => $players];
    }

    private function players(Builder $query, int $limit): array
    {
        return $query->orderBy('p.id')->limit($limit)->get()->map($this->rankingRow(...))->all();
    }

    private function rankingRow(object $player): array
    {
        return [
            'name' => Str::squish($player->name.' '.$player->surname),
            'value' => isset($player->gain) ? '+'.number_format($player->gain, 4) : number_format($player->score, 2),
        ] + (($player->confidence_label ?? null) === 'Low' ? ['low_confidence' => true] : []);
    }

    private function monthlyBaseline(CarbonImmutable $reportDate, object $end, array &$guardChecks): ?object
    {
        $target = $reportDate->subMonthNoOverflow();
        $targetDate = $target->toDateString();
        $dates = DB::table('player_rating_builds')->where('captured_on', '<', $reportDate->toDateString());
        $earlier = (clone $dates)->where('captured_on', '<=', $targetDate)->max('captured_on');
        $later = (clone $dates)->where('captured_on', '>', $targetDate)->min('captured_on');

        while ($earlier !== null || $later !== null) {
            $useEarlier = $earlier !== null && ($later === null ||
                $target->diffInDays(CarbonImmutable::parse($earlier, $target->timezone), absolute: true)
                <= $target->diffInDays(CarbonImmutable::parse($later, $target->timezone), absolute: true));
            $date = $useEarlier ? $earlier : $later;
            $build = $this->candidate(CarbonImmutable::parse($date, $target->timezone), exact: true);
            if ($build && $build->policy_hash === $end->policy_hash && $build->model_version === $end->model_version
                && $this->eligible($build, $guardChecks)) {
                return $build;
            }

            if ($useEarlier) {
                $earlier = (clone $dates)->where('captured_on', '<', $date)->max('captured_on');
            } else {
                $later = (clone $dates)->where('captured_on', '>', $date)->min('captured_on');
            }
        }

        return null;
    }

    private function candidate(CarbonImmutable $date, bool $exact): ?object
    {
        return DB::table('player_rating_builds')->where('captured_on', $exact ? '=' : '<=', $date->toDateString())
            ->orderByDesc('captured_on')->orderByDesc('built_at')->orderByDesc('id')
            ->selectRaw('id, captured_on, policy_hash, model_version, length(publication_guard) as guard_bytes')->first();
    }

    private function eligible(object $build, array &$guardChecks): bool
    {
        if ($build->guard_bytes > PlayerRatingArchive::GUARD_BYTES) {
            return false;
        }

        try {
            $guard = DB::table('player_rating_builds')->where('id', $build->id)->value('publication_guard');
            if (! is_string($guard) || strlen($guard) > PlayerRatingArchive::GUARD_BYTES) {
                return false;
            }
            $digest = hash('sha256', $guard);
            if (array_key_exists($digest, $guardChecks)) {
                return $guardChecks[$digest];
            }
            $manifest = json_decode($guard, true, 512, JSON_THROW_ON_ERROR);

            return $guardChecks[$digest] = is_array($manifest) && app(PlayerAbilitySnapshotStore::class)->archivePublished($manifest);
        } catch (\Throwable $failure) {
            report($failure);

            return false;
        }
    }
}

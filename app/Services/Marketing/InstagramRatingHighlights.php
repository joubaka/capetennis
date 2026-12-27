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

        $end = $this->build($week->subDay(), exact: $movers);
        $start = $movers ? $this->build($week->subDays(8), exact: true) : null;
        if (! $end || ($movers && (! $start || $start->policy_hash !== $end->policy_hash || $start->model_version !== $end->model_version))) {
            return $movers ? $this->sections($week, movers: false) : [];
        }

        $sections = [];
        foreach (BallRatingModel::LABELS as $pool => $label) {
            $scores = DB::table('player_rating_build_scores as b')->join('players as p', 'p.id', '=', 'b.player_id')
                ->where('b.build_id', $end->id)->where('b.ball_pool', $pool)
                ->whereNotNull('b.score')
                ->select('p.name', 'p.surname', 'b.score');
            $query = (clone $scores)->where('b.comparable', true)->where('b.suggested', false);
            if ($movers) {
                $query->join('player_rating_build_scores as a', function ($join) use ($start, $pool) {
                    $join->on('a.player_id', '=', 'b.player_id')->where('a.build_id', $start->id)->where('a.ball_pool', $pool);
                })->where('a.comparable', true)->where('a.suggested', false)->whereNotNull('a.score')
                    ->whereColumn('a.comparison_group', 'b.comparison_group')
                    ->whereColumn('a.reference_group', 'b.reference_group')
                    ->whereColumn('b.score', '>', 'a.score')
                    ->selectRaw('round(b.score - a.score, 4) as gain')->orderByDesc('gain');
                $poolLabel = $pool === 'standard' ? 'Green/Yellow CTR' : $label;
                foreach (self::GENDERS as $gender => $values) {
                    $group = $this->genderQuery($query, $values);
                    $sections[] = $this->section($group, $poolLabel.' / '.$gender.' gainers', $end->captured_on, limit: $pool === 'standard' ? 10 : 5);
                }
                continue;
            }

            $query->orderByDesc('b.score');
            if ($pool !== 'standard') {
                $section = $this->rankings($query, $label.' top 5', $end->captured_on, 5);
                $estimates = $scores->where('b.suggested', true)->where('b.confidence_label', 'Low')
                    ->orderBy('p.name')->orderBy('p.surname');
                $estimatePlayers = $this->groupedPlayers($estimates, 3);
                if ($estimatePlayers !== []) {
                    $section['estimates'] = $estimatePlayers;
                }
                $sections[] = $section;
                continue;
            }
            foreach (range(9, 13) as $age) {
                $year = $week->year - $age;
                $group = (clone $query)->whereBetween('p.dateOfBirth', [sprintf('%04d-01-01', $year), sprintf('%04d-12-31', $year)]);
                $sections[] = $this->rankings($group, "Green/Yellow CTR U{$age}", $end->captured_on, 8);
            }
        }

        $sections = array_values(array_filter($sections, fn (array $section) => $section['players'] !== [] || ! empty($section['estimates'])));

        return $movers && $sections === [] ? $this->sections($week, movers: false) : $sections;
    }

    private function genderQuery(Builder $query, array $values): Builder
    {
        return (clone $query)->whereIn(DB::raw('LOWER(TRIM(p.gender))'), $values);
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

    private function section(Builder $query, string $label, string $date, int $limit = 8): array
    {
        return [
            'label' => $label,
            'date' => $date,
            'players' => $this->players($query, $limit),
        ];
    }

    private function players(Builder $query, int $limit): array
    {
        return $query->orderBy('p.id')->limit($limit)->get()->map(fn ($player) => [
            'name' => Str::squish($player->name.' '.$player->surname),
            'value' => isset($player->gain) ? '+'.number_format($player->gain, 4) : number_format($player->score, 2),
        ])->all();
    }

    private function build(CarbonImmutable $date, bool $exact): ?object
    {
        $build = DB::table('player_rating_builds')->where('captured_on', $exact ? '=' : '<=', $date->toDateString())
            ->orderByDesc('captured_on')->orderByDesc('built_at')->orderByDesc('id')
            ->selectRaw('id, captured_on, policy_hash, model_version, length(publication_guard) as guard_bytes')->first();
        if (! $build || $build->guard_bytes > PlayerRatingArchive::GUARD_BYTES) {
            return null;
        }

        try {
            $guard = DB::table('player_rating_builds')->where('id', $build->id)->value('publication_guard');
            $manifest = is_string($guard) ? json_decode($guard, true, 512, JSON_THROW_ON_ERROR) : null;

            return is_array($manifest) && app(PlayerAbilitySnapshotStore::class)->archivePublished($manifest) ? $build : null;
        } catch (\Throwable $failure) {
            report($failure);

            return null;
        }
    }
}

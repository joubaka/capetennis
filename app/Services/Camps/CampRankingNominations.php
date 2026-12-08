<?php

namespace App\Services\Camps;

use App\Models\{CategoryEvent, Draw, EventPositionRanking, Player, PracticeCampPlan, User};
use App\Services\PracticeCampPlanner;
use App\Services\Ranking\EventPositionRankingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Import public saved finishing rankings, never selector rosters or calculated ratings. */
final class CampRankingNominations
{
    public function preview(User $actor, PracticeCampPlan $plan, EventPositionRanking $ranking, array $mapping): array
    {
        app(PracticeCampPlanner::class)->authorizePlan($actor, $plan);
        $config = app(CampAdmission::class)->configuration((int) $plan->event_id);
        abort_unless($config, 422, 'Save the camp divisions before choosing ranking players.');
        $projection = app(EventPositionRankingService::class)->project($ranking, true);
        abort_unless($mapping && count($mapping) <= 6, 422, 'Choose the ranking divisions to import.');
        $rows = []; $seen = []; $sources = [];
        foreach ($mapping as $drawId => $divisionId) {
            $source = collect($projection['divisions'])->firstWhere('id', (int) $drawId);
            abort_unless($source && $source['complete'], 422, 'A selected ranking division is unpublished or does not have complete finishing positions.');
            $division = CategoryEvent::where('event_id', $plan->event_id)->with('category')->findOrFail($divisionId);
            $rules = $config->divisions[$division->id] ?? null;
            abort_unless($rules, 422, 'Choose a configured camp division.');
            $sources[] = $source;
            $selected = collect($source['rows'])->filter(fn ($row) => $row['position'] >= 1 && $row['position'] <= 20)->sortBy('position')->values();
            abort_unless($selected->isNotEmpty(), 422, 'The selected ranking has no available top-20 players.');
            foreach ($selected as $row) {
                $player = Player::findOrFail($row['player_id']);
                $age = $player->dateOfBirth ? $plan->event->start_date->year - \Carbon\Carbon::parse($player->dateOfBirth)->year : null;
                abort_unless($age !== null && $age >= $rules['min_age'] && $age <= $rules['max_age']
                    && (! $rules['gender'] || (int) $rules['gender'] === (int) $player->gender), 422,
                    $player->full_name.' does not match the mapped camp division. Review the ranking season and age mapping.');
                abort_if(isset($seen[$player->id]), 422, 'A player appears in more than one mapped ranking division. Review the mapping.');
                $seen[$player->id] = true;
                $rows[] = ['player_id' => (int) $player->id, 'name' => $player->full_name, 'date_of_birth' => $player->dateOfBirth,
                    'gender' => (int) $player->gender, 'position' => (int) $row['position'], 'draw_id' => (int) $drawId,
                    'division_id' => (int) $division->id, 'source_division' => $source['name'], 'division' => $division->category?->name];
            }
        }
        $snapshot = ['actor_id' => (int) $actor->id, 'plan_id' => (int) $plan->id, 'revision' => $plan->revision,
            'configuration_revision' => $config->revision, 'ranking_id' => (int) $ranking->id, 'ranking_revision' => $ranking->revision,
            'source_event_id' => (int) $ranking->event_id, 'ranking_year' => $ranking->year, 'event_date' => $plan->event->start_date->toDateString(),
            'mapping' => $mapping, 'sources' => $sources, 'rows' => $rows];

        return ['title' => $ranking->title, 'year' => $ranking->year, 'rows' => $rows, 'mapping' => $mapping,
            'fingerprint' => hash_hmac('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR), (string) config('app.key'))];
    }

    public function approve(User $actor, PracticeCampPlan $plan, EventPositionRanking $ranking, array $mapping, string $fingerprint): int
    {
        return DB::transaction(function () use ($actor, $plan, $ranking, $mapping, $fingerprint) {
            app(PracticeCampPlanner::class)->authorizePlan($actor, $plan);
            app(CampAdmission::class)->lockEvents([(int) $plan->event_id]);
            $plan = PracticeCampPlan::lockForUpdate()->findOrFail($plan->id);
            $ranking = EventPositionRanking::lockForUpdate()->findOrFail($ranking->id);
            Draw::whereIn('id', array_keys($mapping))->orderBy('id')->lockForUpdate()->get();
            $preview = $this->preview($actor, $plan, $ranking, $mapping);
            abort_unless(hash_equals($preview['fingerprint'], $fingerprint), 409, 'The rankings, player details or camp setup changed. Preview the current top 20 again.');
            $rows = collect($preview['rows'])->sortBy(fn ($row) => [$row['division_id'], $row['player_id']]);
            foreach ($rows as $row) {
                app(CampWorkflow::class)->approve($actor, $plan, $row['player_id'], $row['division_id'], json_encode([
                    'source' => 'published_event_position_ranking', 'ranking_id' => $ranking->id, 'ranking_revision' => $ranking->revision,
                    'ranking_title' => $ranking->title, 'ranking_year' => $ranking->year, 'source_event_id' => $ranking->event_id,
                    'draw_id' => $row['draw_id'], 'position' => $row['position'], 'review_fingerprint' => $fingerprint,
                ], JSON_THROW_ON_ERROR));
            }
            $plan->update(['revision' => (string) Str::uuid(), 'updated_by' => $actor->id]);

            return $rows->count();
        });
    }
}

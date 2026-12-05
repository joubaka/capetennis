<?php

namespace App\Services\Performance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

/** Immutable observations of actual successful saves, never reconstructed history. */
class PlayerRatingArchive
{
    public const SCORE_LIMIT = 15000;
    public const GUARD_BYTES = 16 * 1024 * 1024;
    public const ENRICHMENT_VERSION = 1;
    public const SCALE_BYTES = 2 * 1024 * 1024;
    public const ACTIVITY_BYTES = 32 * 1024;

    public function ready(): bool
    {
        return Schema::hasTable('player_rating_builds') && Schema::hasTable('player_rating_build_scores');
    }

    /** Called inside the strict canonical snapshot replacement transaction only. */
    public function recordSuccessfulSave(array $payload, CarbonImmutable $asOf, string $source, array $manifest, PlayerAbilitySnapshotStore $store): void
    {
        if (DB::connection()->transactionLevel() < 1) throw new \LogicException('Rating archives require the canonical snapshot transaction.');
        // Deploying the reader before its explicitly allowlisted migration must
        // not break the existing overnight calculation. No historical backfill.
        if (!$this->ready()) return;
        $policy = $store->policyHash();
        $built = CarbonImmutable::parse($payload['built_at'], 'Africa/Johannesburg')->setTimezone('Africa/Johannesburg');
        $key = hash('sha256', json_encode([$asOf->toDateString(), $payload['built_at'], $source, $policy, $payload, $manifest], JSON_THROW_ON_ERROR));
        if (DB::table('player_rating_builds')->where('build_key', $key)->exists()) return;
        // Rolling deployment may still have only the original archive schema.
        // Never retrofit an older observation with data from a later calculation.
        $enriched = Schema::hasColumns('player_rating_builds', ['archive_version', 'scale_context'])
            && Schema::hasColumns('player_rating_build_scores', ['strength', 'activity_context']);
        $scale = $enriched ? $this->scaleContext($payload) : null;
        $activityDates = $enriched ? $this->activityDates($payload) : [];
        $rows = [];
        foreach (array_keys(BallRatingModel::LABELS) as $pool) {
            foreach ($payload['ball_ratings'][$pool]['ratings'] ?? [] as $playerId => $raw) {
                if (!is_int($playerId) || $playerId < 1) throw new \UnexpectedValueException('Invalid archived player identity.');
                $score = $raw['score'] ?? null;
                if ($score !== null && (!is_numeric($score) || !is_finite((float) $score) || $score < 0 || $score > 100)) throw new \UnexpectedValueException('Invalid archived rating.');
                $rating = AbilityConfidenceDisplay::normalize($raw);
                $row = ['player_id' => $playerId, 'ball_pool' => $pool, 'score' => $score,
                    'comparable' => (bool) ($raw['comparable'] ?? false), 'comparison_group' => $raw['component'] ?? null,
                    'reference_group' => $payload['ball_ratings'][$pool]['recent_backbone']['component'] ?? null,
                    'confidence_label' => $rating['confidence_label'], 'confidence_index' => isset($raw['confidence_index']) ? (int) $raw['confidence_index'] : null,
                    'suggested' => SuggestedCtrPresentation::isSuggested($rating)];
                if ($enriched) {
                    $strength = $raw['strength'] ?? null;
                    if ($strength !== null && (!is_numeric($strength) || !is_finite((float) $strength))) throw new \UnexpectedValueException('Invalid archived strength.');
                    $row += ['strength' => $strength, 'activity_context' => $this->activityContext($raw, $activityDates[$pool][$playerId] ?? null)];
                }
                $rows[] = $row;
                if (count($rows) > self::SCORE_LIMIT) throw new \OverflowException('Rating archive exceeds its bounded player limit.');
            }
        }
        $guard = json_encode($store->archiveManifest($manifest, $payload['source_matches'] ?? []), JSON_THROW_ON_ERROR);
        if (strlen($guard) > self::GUARD_BYTES) throw new \OverflowException('Rating archive visibility context exceeds its storage bound.');
        $id = DB::table('player_rating_builds')->insertGetId(['build_key' => $key, 'captured_on' => $built->toDateString(),
            'as_of' => $asOf->toDateString(), 'built_at' => $built->format('Y-m-d H:i:s'), 'model_version' => PlayerSharedAbilityService::VERSION,
            'policy_hash' => $policy, 'source_fingerprint' => $source,
            'publication_fingerprint' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
            'publication_guard' => $guard, 'rating_count' => count($rows)]
            + ($enriched ? ['archive_version' => self::ENRICHMENT_VERSION, 'scale_context' => $scale] : []));
        foreach (array_chunk($rows, 250) as $chunk) DB::table('player_rating_build_scores')->insert(array_map(fn ($row) => ['build_id' => $id] + $row, $chunk));
    }

    /** Compact private provenance only: no names, match rows or contact payloads. */
    private function scaleContext(array $payload): string
    {
        $pools = []; $memberships = 0;
        foreach (array_keys(BallRatingModel::LABELS) as $pool) {
            $graph = $payload['ball_ratings'][$pool] ?? [];
            $components = [];
            foreach ($graph['components'] ?? [] as $id => $component) {
                $members = $this->members($component['members'] ?? [], $memberships);
                $components[$id] = ['members' => $members, 'converged' => $component['converged'] ?? null,
                    'trial_anchored' => $component['trial_anchored'] ?? null];
            }
            $referenceMembers = $this->members($graph['recent_backbone']['members'] ?? [], $memberships);
            $policy = array_intersect_key($graph['policy'] ?? [], array_flip(['version', 'regularization', 'window_days', 'recent_window_days', 'as_of', 'scale', 'ball_pool', 'ball_bucket', 'classification_version', 'format']));
            foreach ($policy as $value) {
                if (is_array($value) || is_object($value) || (is_float($value) && !is_finite($value))
                    || (is_string($value) && strlen($value) > 512)) throw new \UnexpectedValueException('Invalid archived scale policy.');
            }
            $pools[$pool] = ['policy' => $policy, 'confidence_policy_version' => SharedAbilityConfidencePolicy::VERSION,
                'scale_basis' => count(array_filter($components, fn ($component) => ($component['trial_anchored'] ?? null) !== false))
                    ? 'unspecified; inspect component anchor metadata' : 'component-centred logistic strength; no fixed external anchors',
                'reference_component' => $graph['reference_component'] ?? null,
                'recent_reference_component' => $graph['recent_backbone']['component'] ?? null,
                'recent_reference_members' => $referenceMembers, 'components' => $components];
        }
        $json = json_encode(['version' => self::ENRICHMENT_VERSION, 'pools' => $pools], JSON_THROW_ON_ERROR);
        if (strlen($json) > self::SCALE_BYTES) throw new \OverflowException('Rating archive scale context exceeds its storage bound.');
        return $json;
    }

    private function members(array $members, int &$total): array
    {
        // Each player may occur once in a component and once in the recent reference.
        $total += count($members);
        if ($total > self::SCORE_LIMIT * 2) throw new \OverflowException('Rating archive membership exceeds its storage bound.');
        foreach ($members as $id) if (!is_int($id) || $id < 1) throw new \UnexpectedValueException('Invalid archived group member.');
        sort($members, SORT_NUMERIC);
        return array_values(array_unique($members));
    }

    /** Counts by accepted evidence date; dates can be proxies, not necessarily played dates. */
    private function activityDates(array $payload): array
    {
        $dates = []; $total = 0;
        foreach (array_keys(BallRatingModel::LABELS) as $pool) {
            $matches = $payload['ball_ratings'][$pool]['history_evidence']['matches'] ?? null;
            if ($matches === null) continue;
            $dates[$pool] = array_fill_keys(array_keys($payload['ball_ratings'][$pool]['ratings'] ?? []), []);
            foreach ($matches as $match) {
                if (++$total > 100000) throw new \OverflowException('Rating archive activity exceeds its storage bound.');
                $date = $match['confidence_date'] ?? null;
                if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)
                    || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) throw new \UnexpectedValueException('Invalid archived activity date.');
                if (BallRatingModel::forMatch($match) !== $pool) throw new \UnexpectedValueException('Archived activity belongs to another ball pool.');
                foreach (['winner', 'loser'] as $side) {
                    $id = $match[$side] ?? null;
                    if (!isset($dates[$pool][$id])) throw new \UnexpectedValueException('Invalid archived activity participant.');
                    $dates[$pool][$id]['accepted'][$date] = ($dates[$pool][$id]['accepted'][$date] ?? 0) + 1;
                    if (!in_array($match['confidence_date_basis'] ?? null, ['scheduled match date', 'actual match date', 'reviewed actual date'], true)) {
                        $dates[$pool][$id]['proxy'][$date] = ($dates[$pool][$id]['proxy'][$date] ?? 0) + 1;
                    }
                }
            }
            foreach ($dates[$pool] as &$counts) foreach ($counts as &$byDate) ksort($byDate);
            unset($byDate);
            unset($counts);
        }
        return $dates;
    }

    private function activityContext(array $raw, ?array $dates): string
    {
        $fields = ['played', 'recent_played', 'effective_played', 'direct_opponents', 'played_events', 'proxy_dated_matches',
            'finish_events', 'last_direct_match', 'last_eligible_activity', 'evidence_basis', 'connection_status',
            'historical_connection', 'connection_age_days', 'connection_reference_date'];
        $activity = array_fill_keys($fields, null);
        foreach ($fields as $field) {
            $value = $raw[$field] ?? null;
            if (is_array($value) || is_object($value) || (is_float($value) && !is_finite($value))
                || (is_string($value) && strlen($value) > 64)) throw new \UnexpectedValueException('Invalid archived activity metadata.');
            $activity[$field] = $value;
        }
        $activity['accepted_matches_by_evidence_date'] = $dates === null ? null : ($dates['accepted'] ?? []);
        $activity['proxy_matches_by_evidence_date'] = $dates === null ? null : ($dates['proxy'] ?? []);
        $json = json_encode($activity, JSON_THROW_ON_ERROR);
        if (strlen($json) > self::ACTIVITY_BYTES) throw new \OverflowException('Rating archive player activity exceeds its storage bound.');
        return $json;
    }
}

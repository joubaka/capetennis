<?php

namespace App\Services\Performance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Schema};

/** Immutable observations of actual successful saves, never reconstructed history. */
class PlayerRatingArchive
{
    public const SCORE_LIMIT = 15000;
    public const GUARD_BYTES = 16 * 1024 * 1024;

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
        $rows = [];
        foreach (array_keys(BallRatingModel::LABELS) as $pool) {
            foreach ($payload['ball_ratings'][$pool]['ratings'] ?? [] as $playerId => $raw) {
                if (!is_int($playerId) || $playerId < 1) throw new \UnexpectedValueException('Invalid archived player identity.');
                $score = $raw['score'] ?? null;
                if ($score !== null && (!is_numeric($score) || !is_finite((float) $score) || $score < 0 || $score > 100)) throw new \UnexpectedValueException('Invalid archived rating.');
                $rating = AbilityConfidenceDisplay::normalize($raw);
                $rows[] = ['player_id' => $playerId, 'ball_pool' => $pool, 'score' => $score,
                    'comparable' => (bool) ($raw['comparable'] ?? false), 'comparison_group' => $raw['component'] ?? null,
                    'reference_group' => $payload['ball_ratings'][$pool]['recent_backbone']['component'] ?? null,
                    'confidence_label' => $rating['confidence_label'], 'confidence_index' => isset($raw['confidence_index']) ? (int) $raw['confidence_index'] : null,
                    'suggested' => SuggestedCtrPresentation::isSuggested($rating)];
                if (count($rows) > self::SCORE_LIMIT) throw new \OverflowException('Rating archive exceeds its bounded player limit.');
            }
        }
        $guard = json_encode($store->archiveManifest($manifest, $payload['source_matches'] ?? []), JSON_THROW_ON_ERROR);
        if (strlen($guard) > self::GUARD_BYTES) throw new \OverflowException('Rating archive visibility context exceeds its storage bound.');
        $id = DB::table('player_rating_builds')->insertGetId(['build_key' => $key, 'captured_on' => $built->toDateString(),
            'as_of' => $asOf->toDateString(), 'built_at' => $built->format('Y-m-d H:i:s'), 'model_version' => PlayerSharedAbilityService::VERSION,
            'policy_hash' => $policy, 'source_fingerprint' => $source,
            'publication_fingerprint' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR)),
            'publication_guard' => $guard, 'rating_count' => count($rows)]);
        foreach (array_chunk($rows, 250) as $chunk) DB::table('player_rating_build_scores')->insert(array_map(fn ($row) => ['build_id' => $id] + $row, $chunk));
    }
}

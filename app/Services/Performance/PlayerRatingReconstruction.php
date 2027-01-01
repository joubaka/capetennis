<?php

namespace App\Services\Performance;

use Carbon\CarbonImmutable;

/** Private retrospective estimates, deliberately separate from actual saved-rating archives. */
class PlayerRatingReconstruction
{
    public const VERSION = 1;
    public const MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(private PlayerSharedAbilityService $ability, private PlayerAbilitySnapshotStore $snapshots, private PlayerAbilityConsistentRead $reads) {}

    public function date(string $value): CarbonImmutable
    {
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $value)
            || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            throw new \InvalidArgumentException('Use an exact valid date in YYYY-MM-DD format.');
        }
        $date = CarbonImmutable::parse($value, 'Africa/Johannesburg')->startOfDay();
        if ($date->isAfter(CarbonImmutable::today('Africa/Johannesburg'))) throw new \InvalidArgumentException('A reconstruction date cannot be in the future.');
        return $date;
    }

    public function calculate(string $value): array
    {
        $date = $this->date($value);
        return $this->reads->run(function () use ($date) {
            $source = $this->ability->fingerprint();
            $snapshot = $this->ability->calculateSnapshot($date);
            if (!array_key_exists('reason', $snapshot) || $snapshot['reason'] !== null) throw new \RuntimeException('Historical calculation was withheld.');
            $pools = []; $count = 0; $playerIds = [];
            foreach (BallRatingModel::LABELS as $pool => $label) {
                $graph = $snapshot['ball_ratings'][$pool] ?? null;
                if (!is_array($graph) || !is_array($graph['ratings'] ?? null)) throw new \RuntimeException('An independent rating pool is unavailable.');
                foreach ($graph['components'] ?? [] as $component) {
                    if (empty($component['converged'])) throw new \RuntimeException('Historical model did not converge.');
                }
                if (!empty($graph['excluded']['Ball-level model did not converge'])) throw new \RuntimeException('Historical model did not converge.');
                $ratings = [];
                foreach ($graph['ratings'] as $id => $rating) {
                    $score = $rating['score'] ?? null;
                    if (!is_int($id) || $id < 1 || !is_numeric($score) || !is_finite((float) $score) || $score < 0 || $score > 100) {
                        throw new \UnexpectedValueException('Invalid historical player rating.');
                    }
                    if (++$count > 30000) throw new \OverflowException('Historical ratings exceed the bounded player limit.');
                    $playerIds[$id] = true;
                    $ratings[$id] = array_intersect_key($rating, array_flip(['score', 'strength', 'component', 'comparable', 'local_score',
                        'confidence_label', 'confidence_index', 'connection_status', 'historical_connection', 'connection_age_days',
                        'connection_reference_date', 'evidence_basis', 'last_direct_match', 'recent_played', 'direct_opponents', 'played_events', 'inferred']));
                }
                $pools[$pool] = ['label' => $label, 'ratings' => $ratings, 'components' => $graph['components'] ?? [],
                    'recent_backbone' => $graph['recent_backbone'] ?? [], 'policy' => $graph['policy'] ?? [],
                    'unrated_reason' => $graph['unrated_reason'] ?? null];
            }
            if (!$count) throw new \RuntimeException('No eligible historical ratings were found.');
            $manifest = $this->snapshots->manifest($snapshot);
            if (!$this->snapshots->published($manifest)) throw new \RuntimeException('Historical source visibility could not be validated.');
            return ['version' => self::VERSION, 'kind' => 'retrospective_reconstruction', 'as_of' => $date->toDateString(),
                'cutoff' => 'Inclusive SAST calendar date, using canonical evidence dates; proxy dates are not verified match completion times.',
                'built_at' => CarbonImmutable::now('Africa/Johannesburg')->toIso8601String(),
                'model_version' => PlayerSharedAbilityService::VERSION, 'policy_hash' => $this->snapshots->policyHash(),
                'source_fingerprint' => $source, 'publication_guard' => $this->snapshots->archiveManifest($manifest, $snapshot['source_matches'] ?? []),
                'rating_count' => $count, 'rated_player_count' => count($playerIds),
                'coverage' => 'All players with eligible evidence at the cutoff in each independent pool; absence from a pool means no reconstructed rating, never zero or a substituted pool.',
                'pools' => $pools];
        });
    }

    public function path(string $date): string
    {
        return storage_path('app/private/player-rating-reconstructions/'.$this->date($date)->toDateString().'.json');
    }

    public function load(string $date): ?array
    {
        return $this->readArtifact($date, $this->path($date));
    }

    public function loadBatch(string $batch, string $date): ?array
    {
        if (!preg_match('/\A[a-z0-9-]{1,80}\z/', $batch)) return null;
        return $this->readArtifact($date, $this->batchPath($batch, $date));
    }

    private function batchPath(string $batch, string $date): string
    {
        if (!preg_match('/\A[a-z0-9-]{1,80}\z/', $batch)) throw new \InvalidArgumentException('Invalid reconstruction batch.');
        $file = $this->date($date)->toDateString().'.json';
        return storage_path("app/private/{$batch}/app/private/player-rating-reconstructions/{$file}");
    }

    private function readArtifact(string $date, string $path): ?array
    {
        if (!is_file($path)) return null;

        $json = file_get_contents($path, length: self::MAX_BYTES + 1);
        if ($json === false || strlen($json) > self::MAX_BYTES) return null;

        $saved = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($saved) || ($saved['as_of'] ?? null) !== $date
            || ($saved['kind'] ?? null) !== 'retrospective_reconstruction'
            || ($saved['version'] ?? null) !== self::VERSION
            || !is_string($saved['reconstruction_key'] ?? null)
            || !is_array($saved['publication_guard'] ?? null)) return null;

        $identity = $saved;
        unset($identity['built_at'], $identity['reconstruction_key']);
        if (!hash_equals($saved['reconstruction_key'], hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)))
            || !$this->snapshots->archivePublished($saved['publication_guard'])) return null;

        return $saved;
    }

    /** Never replaces an existing date, even when source evidence or the model has changed. */
    public function save(array $payload, ?string $batch = null): array
    {
        $path = $batch === null ? $this->path($payload['as_of']) : $this->batchPath($batch, $payload['as_of']);
        if (($payload['kind'] ?? null) !== 'retrospective_reconstruction' || ($payload['version'] ?? null) !== self::VERSION) throw new \InvalidArgumentException('Invalid reconstruction artifact.');
        if (!$this->snapshots->archivePublished($payload['publication_guard'] ?? [])) throw new \RuntimeException('Historical source visibility changed before saving.');
        $identity = $payload; unset($identity['built_at'], $identity['reconstruction_key']);
        $payload['reconstruction_key'] = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (strlen($json) > self::MAX_BYTES) throw new \OverflowException('Historical reconstruction exceeds its storage bound.');
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new \RuntimeException('Cannot create private reconstruction directory.');
        $lock = fopen($path.'.lock', 'c');
        if (!$lock) throw new \RuntimeException('Cannot lock historical reconstruction.');
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX)) throw new \RuntimeException('Cannot lock historical reconstruction.');
            if (is_file($path)) {
                if (filesize($path) > self::MAX_BYTES) throw new \RuntimeException('Existing reconstruction exceeds its storage bound.');
                $saved = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
                $savedIdentity = $saved; unset($savedIdentity['built_at'], $savedIdentity['reconstruction_key']);
                if (($saved['reconstruction_key'] ?? null) !== $payload['reconstruction_key']
                    || hash('sha256', json_encode($savedIdentity, JSON_THROW_ON_ERROR)) !== $payload['reconstruction_key']) {
                    throw new \RuntimeException('This date already has a different or invalid immutable reconstruction. It was preserved.');
                }
                return $saved;
            }
            $temporary = tempnam($directory, '.reconstruction-');
            if ($temporary === false || file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $path)) throw new \RuntimeException('Cannot save historical reconstruction.');
            return $payload;
        } finally {
            if ($temporary && is_file($temporary)) unlink($temporary);
            flock($lock, LOCK_UN); fclose($lock);
        }
    }
}

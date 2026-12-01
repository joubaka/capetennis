<?php

namespace App\Services\Performance;

/** Lossless storage representation only; rating policy and published evidence are unchanged. */
final class PlayerRatingHistoryStorageCodec
{
    public const ENCODING = 'rating-row-keys-v1';

    // Fixed for this encoding version. New aliases require a new encoding tag and
    // retaining this decoder, because older tagged files may already carry that field literally.
    private const KEYS = [
        'score' => '@s', 'component' => '@c', 'group' => '@g', 'last_activity' => '@l',
        'confidence_label' => '@f', 'last_direct_match' => '@d', 'recent_played' => '@r',
        'direct_opponents' => '@o', 'played_events' => '@p', 'proxy_dated_matches' => '@x',
        'evidence_basis' => '@e', 'finish_events' => '@n', 'inferred' => '@i',
        'connection_status' => '@t', 'historical_connection' => '@h',
        'connection_age_days' => '@a', 'connection_reference_date' => '@b',
    ];

    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION;

    public function encode(array $saved): string
    {
        if (array_key_exists('storage_encoding', $saved)) throw new \RuntimeException('History storage encoding is reserved.');
        $this->transformRows($saved, false);
        $saved['storage_encoding'] = self::ENCODING;
        return json_encode($saved, self::JSON_FLAGS);
    }

    public function decode(string $json): array
    {
        $saved = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($saved)) throw new \RuntimeException('Invalid history storage document.');
        if (! array_key_exists('storage_encoding', $saved)) return $saved;
        if ($saved['storage_encoding'] !== self::ENCODING) throw new \RuntimeException('Unknown history storage encoding.');
        // Our tagged format is canonical JSON. This also rejects duplicate JSON keys rather
        // than silently accepting json_decode's last-value-wins interpretation.
        if (json_encode($saved, self::JSON_FLAGS) !== $json) throw new \RuntimeException('Malformed history storage encoding.');
        unset($saved['storage_encoding']);
        $this->transformRows($saved, true);
        return $saved;
    }

    private function transformRows(array &$saved, bool $decode): void
    {
        if (! isset($saved['months']) || ! is_array($saved['months']) || ! array_is_list($saved['months']) || count($saved['months']) > 12) {
            throw new \RuntimeException('Invalid encoded history months.');
        }
        $reverse = array_flip(self::KEYS);
        foreach ($saved['months'] as &$month) {
            if (! is_array($month) || ! isset($month['cohorts']) || ! is_array($month['cohorts']) || count($month['cohorts']) > 1000) throw new \RuntimeException('Invalid encoded history month.');
            $count = 0;
            foreach ($month['cohorts'] as &$players) {
                if (! is_array($players) || ($count += count($players)) > 50000) throw new \RuntimeException('Invalid encoded history cohort.');
                foreach ($players as &$row) {
                    if (! is_array($row)) throw new \RuntimeException('Invalid encoded history rating.');
                    $mapped = [];
                    foreach ($row as $key => $value) {
                        if (is_string($key)) {
                            if (! $decode) {
                                $key = self::KEYS[$key] ?? (str_starts_with($key, '@') ? '@'.$key : $key);
                            } elseif (str_starts_with($key, '@@')) {
                                $key = substr($key, 1);
                            } elseif (str_starts_with($key, '@')) {
                                $key = $reverse[$key] ?? throw new \RuntimeException('Unknown encoded history rating key.');
                            } elseif (isset(self::KEYS[$key])) {
                                throw new \RuntimeException('Unencoded history rating key in tagged document.');
                            }
                        }
                        if (array_key_exists($key, $mapped)) throw new \RuntimeException('Colliding encoded history rating keys.');
                        $mapped[$key] = $value;
                    }
                    $row = $mapped;
                }
                unset($row);
            }
            unset($players);
        }
        unset($month);
    }
}

<?php

namespace App\Services\Performance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;

/** Durable private derived data; atomic replacement retains the last good build on failure. */
class PlayerRatingHistoryStore
{
    public const VERSION = 4;
    public const MAX_BYTES = 20 * 1024 * 1024;

    public function path(): string { return storage_path('app/private/player-rating-history.json'); }

    public function policyHash(): string
    {
        return hash('sha256', self::VERSION.':'.app(PlayerAbilitySnapshotStore::class)->policyHash().':completed-matches:12-calendar-months');
    }

    public function read(): ?array
    {
        return app(PlayerRatingReadScope::class)->remember('validated-history:'.$this->path(), fn () => $this->readFresh());
    }

    /** Reuse the canonical artifact validation for a small exact-player projection. */
    public function readForPlayer(int $playerId): ?array
    {
        return app(PlayerRatingReadScope::class)->remember('validated-player-history:'.$this->path().':'.$playerId, function () use ($playerId) {
            try {
                $saved = app(PlayerHistoryProjectionStore::class)->read($playerId);
                if ($saved !== null && $this->valid($saved)) return $saved;
            } catch (\Throwable) {}
            return $this->read();
        });
    }

    private function readFresh(): ?array
    {
        try {
            if (!File::exists($this->path()) || File::size($this->path()) > self::MAX_BYTES) return null;
            if (! app(PlayerRatingReadBudget::class)->ensure()) return null;
            $saved = app(PlayerRatingHistoryStorageCodec::class)->decode(File::get($this->path()));
            if (!$this->valid($saved)) return null;
            return $saved;
        } catch (\Throwable) { return null; }
    }

    public function replace(array $saved, string $currentFingerprint): void
    {
        $json = $this->encodeReplacement($saved, $currentFingerprint);
        File::ensureDirectoryExists(dirname($this->path()));
        // Invalidate the old projection before publishing its canonical replacement.
        app(PlayerHistoryProjectionStore::class)->invalidate();
        File::replace($this->path(), $json);
    }

    /** Validate the exact prospective write without changing files or projection pointers. */
    public function checkReplacement(array $saved, string $currentFingerprint): int
    {
        return strlen($this->encodeReplacement($saved, $currentFingerprint));
    }

    private function encodeReplacement(array $saved, string $currentFingerprint): string
    {
        if (!$this->valid($saved) || $saved['source_fingerprint'] !== $currentFingerprint) throw new \RuntimeException('History sources or policy changed before save.');
        $existing = $this->read();
        if ($existing && [$existing['as_of'], $existing['built_at']] > [$saved['as_of'], $saved['built_at']]) throw new \RuntimeException('An older history cannot replace the saved build.');
        $json = app(PlayerRatingHistoryStorageCodec::class)->encode($saved);
        if (strlen($json) > self::MAX_BYTES) throw new \RuntimeException('History exceeds storage limit.');
        return $json;
    }

    private function valid(mixed $saved): bool
    {
        if (!is_array($saved) || ($saved['version'] ?? null) !== self::VERSION || ($saved['policy_hash'] ?? '') !== $this->policyHash()
            || !preg_match('/^[a-f0-9]{64}$/', $saved['source_fingerprint'] ?? '')
            || !is_string($saved['as_of'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $saved['as_of'])
            || $saved['as_of'] > CarbonImmutable::today('Africa/Johannesburg')->toDateString()
            || !is_string($saved['built_at'] ?? null) || !is_array($saved['months'] ?? null) || !array_is_list($saved['months']) || count($saved['months']) !== 12
            || !is_array($saved['evidence'] ?? null) || !array_is_list($saved['evidence']) || count($saved['evidence']) > 50000) return false;
        $today = CarbonImmutable::createFromFormat('!Y-m-d', $saved['as_of'], 'Africa/Johannesburg');
        if ($today->toDateString() !== $saved['as_of']) return false;
        foreach ($saved['months'] as $index => $month) {
            $offset = 11 - $index;
            $expected = $offset === 0 ? $today : $today->startOfMonth()->subMonths($offset)->endOfMonth();
            if (($month['date'] ?? null) !== $expected->toDateString() || !is_array($month['cohorts'] ?? null) || count($month['cohorts']) > 1000) return false;
            foreach ($month['ball_status'] ?? [] as $stage => $status) {
                if (!isset(BallRatingModel::LABELS[$stage]) || !is_array($status) || !is_int($status['excluded'] ?? null) || $status['excluded'] < 0 || $status['excluded'] > 50000
                    || (($status['reason'] ?? null) !== null && (!is_string($status['reason']) || strlen($status['reason']) > 200))) return false;
            }
            $count = 0;
            foreach ($month['cohorts'] as $cohort => $players) {
                if (!is_array($players) || ($count += count($players)) > 50000) return false;
                foreach ($players as $rating) {
                    if (!is_array($rating) || !array_key_exists('score', $rating) || !is_string($rating['component'] ?? null)
                        || !preg_match('/^[a-f0-9]{64}$/', $rating['group'] ?? '')
                        || ($rating['score'] !== null && (!is_numeric($rating['score']) || !is_finite((float) $rating['score']) || $rating['score'] < 0 || $rating['score'] > 100))) return false;
                    if (!$this->validEvidenceSummary($rating, $month['date'])) return false;
                    if (($cohort === AllAgeRatingModel::COHORT || BallRatingModel::stage($cohort) !== null) && !$this->validSharedConnection($rating, $month['date'])) return false;
                }
            }
        }
        foreach ($saved['evidence'] as $row) {
            if (!is_array($row) || !in_array($row['kind'] ?? null, ['match', 'finish'], true)
                || !is_string($row['source_id'] ?? null) || strlen($row['source_id']) > 350 || !is_string($row['cohort'] ?? null) || strlen($row['cohort']) > 255
                || !is_int($row['event_id'] ?? null) || (str_starts_with($row['source_id'], 'teamsheet:')
                    ? !($row['event_id'] < 0 && preg_match('/^teamsheet:ts-(?:tournament-rubber|fixture-rubber|challenge)-[1-9][0-9]{0,14}$/', $row['source_id']))
                    : $row['event_id'] < 1) || !is_string($row['event'] ?? null) || mb_strlen($row['event']) > 255
                || !is_string($row['date'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $row['date'])
                || !is_string($row['completed_at'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $row['completed_at'])
                || !is_string($row['date_basis'] ?? null) || strlen($row['date_basis']) > 150
                || !is_int($row['months'] ?? null) || $row['months'] < 1 || $row['months'] > 4095
                || !is_int($row['baseline_months'] ?? null) || $row['baseline_months'] < 0 || ($row['baseline_months'] & ~$row['months']) !== 0
                || !is_array($row['players'] ?? null) || !array_is_list($row['players']) || count($row['players']) < 2 || count($row['players']) > 256
                || count(array_unique($row['players'])) !== count($row['players']) || !is_array($row['names'] ?? null) || !array_is_list($row['names']) || count($row['names']) !== count($row['players'])) return false;
            foreach ($row['players'] as $id) if (!is_int($id) || $id < 1) return false;
            foreach ($row['names'] as $name) if (!is_string($name) || mb_strlen($name) > 255) return false;
            if ($row['kind'] === 'match' && (count($row['players']) !== 2 || !in_array($row['winner_side'] ?? null, [1, 2], true)
                || !is_string($row['score'] ?? null) || strlen($row['score']) > 150)) return false;
            if (array_key_exists('ball_type', $row) && !in_array($row['ball_type'], [null, 'red', 'orange', 'green', 'yellow', 'standard'], true)) return false;
            if (array_key_exists('rating_ball_type', $row) && !in_array($row['rating_ball_type'], [null, 'red', 'orange', 'standard'], true)) return false;
        }
        return true;
    }

    private function validEvidenceSummary(array $rating, string $date): bool
    {
        if (array_key_exists('evidence_basis', $rating) && !in_array($rating['evidence_basis'], ['matches', 'matches_and_finishes', 'finish_only'], true)) return false;
        foreach (['finish_events', 'inferred'] as $field) if (array_key_exists($field, $rating) && (!is_int($rating[$field]) || $rating[$field] < 0)) return false;
        if (($rating['evidence_basis'] ?? null) === 'finish_only' && (($rating['finish_events'] ?? 0) < 1 || ($rating['inferred'] ?? 0) < 1
            || ($rating['confidence_label'] ?? null) !== 'Low' || ($rating['connection_status'] ?? null) !== 'disconnected'
            || ($rating['direct_opponents'] ?? 0) !== 0 || ($rating['played_events'] ?? 0) !== 0)) return false;
        // Optional so existing history remains readable until its next scheduled build.
        if (array_key_exists('confidence_label', $rating) && !in_array($rating['confidence_label'], ['Low', 'Medium', 'High'], true)) return false;
        foreach (['recent_played', 'direct_opponents', 'played_events', 'proxy_dated_matches'] as $field) {
            if (array_key_exists($field, $rating) && (!is_int($rating[$field]) || $rating[$field] < 0)) return false;
        }
        if (isset($rating['last_direct_match'])) {
            $last = $rating['last_direct_match'];
            if (!is_string($last) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $last) || $last > $date) return false;
            try {
                if (CarbonImmutable::createFromFormat('!Y-m-d', $last)->toDateString() !== $last) return false;
            } catch (\Throwable) { return false; }
        }
        return true;
    }

    private function validSharedConnection(array $rating, string $date): bool
    {
        $status = $rating['connection_status'] ?? null;
        if (!in_array($status, ['recent', 'historical', 'disconnected'], true)
            || !is_bool($rating['historical_connection'] ?? null)
            || !array_key_exists('connection_age_days', $rating) || !array_key_exists('connection_reference_date', $rating)) return false;
        if ($status === 'disconnected') {
            return is_numeric($rating['score']) && $rating['historical_connection'] === false
                && $rating['connection_age_days'] === null && $rating['connection_reference_date'] === null;
        }
        $age = $rating['connection_age_days'];
        return $rating['score'] !== null && is_int($age) && $age >= 0 && $age <= AllAgeRatingModel::WINDOW_DAYS
            && $rating['historical_connection'] === ($status === 'historical')
            && ($status === 'historical' ? $age > AllAgeRatingModel::RECENT_WINDOW_DAYS : $age <= AllAgeRatingModel::RECENT_WINDOW_DAYS)
            && is_string($rating['connection_reference_date'])
            && $rating['connection_reference_date'] === CarbonImmutable::parse($date)->subDays($age)->toDateString();
    }
}

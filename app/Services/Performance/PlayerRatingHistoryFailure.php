<?php

namespace App\Services\Performance;

/** Safe operator codes only: exception messages and source records never leave the process. */
final class PlayerRatingHistoryFailure
{
    public static function reason(\Throwable $error): string
    {
        $message = $error->getMessage();
        return match (true) {
            $message === 'History exceeds storage limit.' => 'history_storage_limit',
            $message === 'History sources or policy changed before save.' => 'history_validation_or_source_changed',
            $message === 'An older history cannot replace the saved build.' => 'history_newer_build_exists',
            $message === 'History sources changed during calculation.' => 'history_sources_changed',
            str_starts_with($message, 'Monthly history model did not converge for ') => 'history_model_not_converged',
            $error instanceof \Illuminate\Database\QueryException || $error instanceof \PDOException => 'history_database_error',
            $error instanceof \JsonException => 'history_encoding_error',
            default => 'history_build_failed',
        };
    }
}

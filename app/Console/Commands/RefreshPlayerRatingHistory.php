<?php

namespace App\Console\Commands;

use App\Services\Performance\{PlayerAbilityConsistentRead, PlayerRatingHistoryFailure, PlayerRatingHistoryService, PlayerRatingHistoryStore, PlayerSharedAbilityService, PlayerRatingHistoryRefresh};
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\{Cache, Log};

class RefreshPlayerRatingHistory extends Command
{
    protected $signature = 'player-rating-history:refresh {--check : Calculate and validate without saving history, projections or refresh status}';
    protected $description = 'Save private 12-month player rating histories for fast page reads';

    public function handle(PlayerRatingHistoryService $history, PlayerRatingHistoryStore $store, PlayerSharedAbilityService $ability, PlayerRatingHistoryRefresh $refresh): int
    {
        $check = (bool) $this->option('check');
        $lock = $check ? null : Cache::store('file')->lock('player-rating-history:refresh', 7200);
        if ($lock && !$lock->get()) {
            Log::warning('Player rating history refresh blocked.', ['reason' => 'history_builder_busy']);
            $this->error('A rating history refresh is already running.'); return self::FAILURE;
        }
        // The bounded all-player provenance build needs more than the default 128 MiB.
        // This applies only to the background command process, never HTTP or php.ini.
        $originalLimit = (string) ini_get('memory_limit');
        $limit = ini_parse_quantity($originalLimit);
        if ($limit > 0 && $limit < 512 * 1024 * 1024) ini_set('memory_limit', '512M');
        $canonicalSaved = false;
        try {
            if (!$check) $refresh->running();
            $start = microtime(true);
            $saved = app(PlayerAbilityConsistentRead::class)->run(fn () => $history->calculate(CarbonImmutable::today('Africa/Johannesburg')));
            if ($check) {
                $bytes = $store->checkReplacement($saved, $ability->fingerprint());
                $this->line(json_encode(['check_only' => true, 'storable' => true, 'as_of' => $saved['as_of'],
                    'bytes' => $bytes, 'max_bytes' => $store::MAX_BYTES], JSON_THROW_ON_ERROR));
                return self::SUCCESS;
            }
            $store->replace($saved, $ability->fingerprint());
            $canonicalSaved = true;
            $projections = app(\App\Services\Performance\PlayerHistoryProjectionStore::class);
            if ($projections->ready()) {
                $ids = app(\App\Services\Performance\PlayerPlusEntitlement::class)->activePlayers()
                    ->orderBy('players.id')->limit($projections::MAX_PLAYERS + 1)->pluck('players.id')->map(fn ($id) => (int) $id)->all();
                $projections->replace($saved, $ids);
            }
            $refresh->completed();
            $this->info('Saved 12 monthly histories as of '.$saved['as_of'].' in '.number_format(microtime(true) - $start, 2).' seconds (peak '.number_format(memory_get_peak_usage(true) / 1024 / 1024, 1).' MiB).');
            return self::SUCCESS;
        } catch (\Throwable $error) {
            $reason = PlayerRatingHistoryFailure::reason($error);
            if ($check) {
                $this->line(json_encode(['check_only' => true, 'storable' => false, 'reason' => $reason], JSON_THROW_ON_ERROR));
                return self::FAILURE;
            }
            $refresh->failed();
            Log::warning($canonicalSaved ? 'Player history saved; player projections failed; validated file fallback retained.'
                : 'Player rating history refresh failed; last successful build retained.', ['exception_type' => get_class($error), 'reason' => $reason]);
            $this->error($canonicalSaved
                ? 'Rating history was saved, but player projections failed. Pages retain the validated history fallback; review the failed refresh.'
                : 'Rating history refresh failed. The last successful build was retained.');
            return self::FAILURE;
        } finally {
            $lock?->release();
            if ($limit > 0 && $limit < 512 * 1024 * 1024 && memory_get_usage(true) < $limit) ini_set('memory_limit', $originalLimit);
        }
    }
}

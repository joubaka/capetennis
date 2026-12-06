<?php

namespace App\Console\Commands;

use App\Services\Performance\PlayerRatingReconstruction;
use Illuminate\Console\Command;

class ReconstructPlayerRatings extends Command
{
    protected $signature = 'player-ratings:reconstruct {date : Inclusive SAST date (YYYY-MM-DD)} {--save : Save a private immutable reconstruction; otherwise check only}';
    protected $description = 'Reconstruct all eligible independent ball-pool ratings without changing current ratings or actual archives';

    public function handle(PlayerRatingReconstruction $reconstruction): int
    {
        $original = (string) ini_get('memory_limit');
        $limit = ini_parse_quantity($original);
        if ($limit > 0 && $limit < 512 * 1024 * 1024) ini_set('memory_limit', '512M');
        try {
            $payload = $reconstruction->calculate((string) $this->argument('date'));
            if ($this->option('save')) $payload = $reconstruction->save($payload);
            $this->line(json_encode(['kind' => $payload['kind'], 'as_of' => $payload['as_of'], 'built_at' => $payload['built_at'],
                'rating_count' => $payload['rating_count'], 'rated_player_count' => $payload['rated_player_count'], 'pool_counts' => array_map(fn ($pool) => count($pool['ratings']), $payload['pools']),
                'saved' => (bool) $this->option('save'), 'path' => $this->option('save') ? $reconstruction->path($payload['as_of']) : null], JSON_THROW_ON_ERROR));
            $this->info('Retrospective estimates using the current model, not ratings actually saved on that historical date.');
            return self::SUCCESS;
        } catch (\InvalidArgumentException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        } catch (\Throwable) {
            $this->error('Historical reconstruction could not be completed. Existing ratings and reconstructions were preserved.');
            return self::FAILURE;
        } finally {
            if ($limit > 0 && $limit < 512 * 1024 * 1024 && memory_get_usage(true) < $limit) ini_set('memory_limit', $original);
        }
    }
}

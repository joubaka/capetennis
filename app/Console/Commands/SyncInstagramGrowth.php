<?php

namespace App\Console\Commands;

use App\Services\InstagramGrowthSync;
use Illuminate\Console\Command;

class SyncInstagramGrowth extends Command
{
    protected $signature = 'marketing:instagram-growth';

    protected $description = 'Read follower and recent post metrics for the configured Instagram account';

    public function handle(InstagramGrowthSync $sync): int
    {
        if (! $sync->run()) {
            $this->error('Instagram growth unavailable. Check account settings and read permissions, then retry.');

            return self::FAILURE;
        }

        $this->info('Instagram follower snapshot saved.');

        return self::SUCCESS;
    }
}

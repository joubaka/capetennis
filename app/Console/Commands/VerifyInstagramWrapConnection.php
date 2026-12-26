<?php

namespace App\Console\Commands;

use App\Services\Marketing\InstagramWrapPublisher;
use Illuminate\Console\Command;

class VerifyInstagramWrapConnection extends Command
{
    protected $signature = 'marketing:instagram-verify';

    protected $description = 'Verify the Weekly Wrap Instagram Unified Login connection without creating or publishing media';

    public function handle(InstagramWrapPublisher $publisher): int
    {
        $error = $publisher->unifiedConnectionError();
        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        $this->info('Verified Instagram publishing access for @'.config('instagram.username').'.');

        return self::SUCCESS;
    }
}

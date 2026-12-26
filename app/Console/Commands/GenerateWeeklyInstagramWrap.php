<?php

namespace App\Console\Commands;

use App\Models\InstagramWeeklyWrap;
use App\Services\Marketing\WeeklyInstagramWrap;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class GenerateWeeklyInstagramWrap extends Command
{
    protected $signature = 'marketing:instagram-wrap';
    protected $description = 'Prepare the current weekly Instagram draft for approval';

    public function handle(WeeklyInstagramWrap $service): int
    {
        if (! Schema::hasTable('instagram_weekly_wraps')) {
            $this->error('Apply the weekly wrap migration first.');

            return self::FAILURE;
        }

        if (! InstagramWeeklyWrap::where('week_of', $service->week()->toDateString())->exists()) {
            $service->generate();
        }

        return self::SUCCESS;
    }
}

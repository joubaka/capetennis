<?php

namespace App\Console\Commands;

use App\Models\PlayerPlusOrder;
use App\Services\Performance\PlayerPlusService;
use Illuminate\Console\Command;

class ExpirePlayerPlusCheckouts extends Command
{
    protected $signature = 'player-plus:expire-checkouts {--apply : Close eligible unpaid checkouts} {--limit=200 : Maximum orders, from 1 to 500}';
    protected $description = 'Expire consistent unpaid Player Plus checkouts after their recorded payment window';

    public function handle(PlayerPlusService $service): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        if ($limit === false) { $this->error('Limit must be between 1 and 500.'); return self::INVALID; }
        if (! PlayerPlusService::ready()) { $this->warn('Player Plus schema is not ready.'); return self::SUCCESS; }
        $orders = PlayerPlusOrder::expirable()->orderBy('id')->limit($limit)->get();
        $closed = 0;
        if ($this->option('apply')) foreach ($orders as $order) $closed += (int) $service->expireUnpaid($order);
        $this->info($this->option('apply') ? $closed.' checkouts expired.' : $orders->count().' eligible checkouts. Dry run only.');
        return self::SUCCESS;
    }
}

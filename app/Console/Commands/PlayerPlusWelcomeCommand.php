<?php

namespace App\Console\Commands;

use App\Models\PlayerPlusOrder;
use App\Services\Performance\PlayerPlusNotifications;
use App\Services\Performance\PlayerPlusOnboarding;
use Illuminate\Console\Command;

class PlayerPlusWelcomeCommand extends Command
{
    protected $signature = 'player-plus:welcome {order : Numeric order ID} {--approve= : Exact fingerprint from the reviewed preview}';

    protected $description = 'Preview a welcome for an existing Plus payer or reserve the reviewed message once';

    public function handle(PlayerPlusOnboarding $onboarding, PlayerPlusNotifications $notifications): int
    {
        $id = filter_var($this->argument('order'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $order = $id ? PlayerPlusOrder::find($id) : null;
        if (! $order || $order->mailLogs()->where('mail_type', 'player_plus_welcome')->exists()
            || ! ($content = $onboarding->content($order, 'welcome'))) {
            $this->error('No eligible unsent welcome for this order.');

            return self::FAILURE;
        }
        if ($this->option('approve') === null) {
            $this->info('Preview only. No mail reserved or sent.');
            $this->output->writeln([
                'To: '.$content['email'], 'Subject: '.$content['subject'], $content['body'],
                'Review fingerprint: '.$content['fingerprint'],
            ], \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }
        if (! $notifications->reserveOnboarding($order, 'welcome', $this->option('approve'))) {
            $this->error('Preview changed, already reserved or no longer eligible. Review again.');

            return self::FAILURE;
        }
        $this->info('Welcome reserved for managed delivery. Check the mail log for acceptance.');

        return self::SUCCESS;
    }
}

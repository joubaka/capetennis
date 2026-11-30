<?php

namespace App\Console\Commands;

use App\Domain\Payments\Services\AdminEntryWalletCorrectionService;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class CorrectAdminEntryWalletPayment extends Command
{
    protected $signature = 'payments:correct-admin-entry-wallet {event} {entry} {player} {payer} {receipt}
        {--actor=} {--reason=} {--confirm-no-private-funds} {--confirmation=} {--apply}';

    protected $description = 'Preview or settle one existing ordinary administrative entry from the exact reviewed payer wallet';

    public function handle(AdminEntryWalletCorrectionService $service): int
    {
        $actor = User::find($this->option('actor'));
        if (!$actor?->hasRole('super-user')) { $this->error('An existing super-user actor is required.'); return self::FAILURE; }
        if ($this->option('apply') && !$this->option('confirmation')) { $this->error('Apply requires the fresh preview confirmation.'); return self::FAILURE; }
        try {
            $result = $service->run($actor, ['event_id' => $this->argument('event'), 'entry_id' => $this->argument('entry'),
                'player_id' => $this->argument('player'), 'payer_id' => $this->argument('payer'), 'receipt_id' => $this->argument('receipt')],
                (string) $this->option('reason'), (bool) $this->option('confirm-no-private-funds'),
                $this->option('apply') ? (string) $this->option('confirmation') : null);
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) foreach ($messages as $message) $this->error($message);
            return self::FAILURE;
        }
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->info($result['preview'] ? 'Preview only. No records changed.' : 'Wallet payment applied or verified. No email sent.');
        return self::SUCCESS;
    }
}

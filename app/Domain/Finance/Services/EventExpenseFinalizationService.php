<?php

namespace App\Domain\Finance\Services;

use App\Models\Event;
use App\Models\EventExpense;
use App\Models\User;
use App\Support\Audit\AuditWriter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EventExpenseFinalizationService
{
    public static function version(Event $event, ?Collection $expenses = null, ?Collection $payouts = null): string
    {
        $attributes = static fn (Model $row) => $row->getRawOriginal();
        $expenses = ($expenses ?? $event->expenses()->get())->sortBy('id')->values()->map($attributes);
        $payouts = ($payouts ?? EventDirectorReconciliation::paymentsForEvent($event))->sortBy('id')->values()->map($attributes);

        return hash('sha256', json_encode([$event->id, $expenses, $payouts], JSON_THROW_ON_ERROR));
    }

    public static function ensureOpen(Event $event): void
    {
        if ($event->expenses_finalized_at !== null) {
            throw ValidationException::withMessages(['expense' => 'Expenses are locked because all payouts were confirmed complete.']);
        }
    }

    public function finalize(Event $event, User $actor, string $version): void
    {
        abort_unless($actor->hasRole('super-user'), 403);

        DB::transaction(function () use ($event, $actor, $version) {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if ($event->expenses_finalized_at !== null) {
                return;
            }
            $expenses = $event->expenses()->get();
            $payouts = EventDirectorReconciliation::paymentsForEvent($event);
            if (! hash_equals(self::version($event, $expenses, $payouts), $version)) {
                throw ValidationException::withMessages(['expense' => 'Expenses or recorded payouts changed. Review the current figures before confirming completion.']);
            }
            $operationalExpenses = $expenses->reject(fn (EventExpense $expense) => in_array($expense->expense_type, ['payfast', 'cape_tennis_fee'], true));
            $income = app(FinancialLedgerService::class)->buildForEvent($event)['totals']['registration_net'];
            $profit = $income - $operationalExpenses->sum(EventExpenseReimbursementService::expenseCents(...)) / 100;
            $balances = EventDirectorReconciliation::build($event->convenors()->get(), $operationalExpenses, $payouts, $profit);
            if ($balances->contains(fn (array $row) => $row['payment_resolution_required'] || round($row['final_payout'] * 100) > 0)) {
                throw ValidationException::withMessages(['expense' => 'Resolve outstanding tournament director payouts in Registration reconciliation before locking expenses.']);
            }

            $event->forceFill(['expenses_finalized_at' => now()])->save();
            $auditId = app(AuditWriter::class)->record([
                'category' => 'business',
                'action' => 'event_expenses.finalized',
                'actor' => $actor,
                'subject' => $event,
                'event_id' => $event->id,
                'after' => ['expenses_finalized_at' => $event->expenses_finalized_at->toDateTimeString()],
                'metadata' => ['all_payouts_confirmed_complete' => true, 'reviewed_version' => $version],
            ], critical: true);
            if ($auditId === null) {
                throw new \RuntimeException('Expense finalization requires a saved audit record.');
            }
        });
    }
}

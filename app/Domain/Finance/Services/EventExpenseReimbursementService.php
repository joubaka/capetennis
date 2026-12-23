<?php

namespace App\Domain\Finance\Services;

use App\Models\Event;
use App\Models\EventConvenor;
use App\Models\EventExpense;
use App\Models\EventPayout;
use App\Models\User;
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EventExpenseReimbursementService
{
    public function record(Event $event, User $actor, array $data): EventPayout
    {
        Gate::forUser($actor)->authorize('event-finance.manage', $event);
        validator($data, [
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999.99'],
            'already_paid_excess_confirmed' => ['nullable', 'boolean'],
            'description' => ['nullable', 'string', 'max:255'],
        ])->validate();
        $confirmed = in_array($data['already_paid_excess_confirmed'] ?? false, [true, 1, '1'], true);
        $confirmationMarker = 'Already-paid advance/overpayment confirmed';
        if (! $confirmed && str_starts_with(trim((string) ($data['description'] ?? '')), $confirmationMarker)) {
            throw ValidationException::withMessages(['already_paid_excess_confirmed' => 'Use the explicit Super Admin confirmation to record an already-paid advance or overpayment.']);
        }
        if ($confirmed) {
            abort_unless($actor->hasRole('super-user'), 403);
            $note = trim((string) ($data['description'] ?? ''));
            if (mb_strlen($note) > 200) {
                throw ValidationException::withMessages(['description' => 'The optional advance or overpayment note may contain up to 200 characters.']);
            }
            $data['description'] = $confirmationMarker.($note === '' ? '.' : ': '.$note);
        }

        return DB::transaction(function () use ($event, $actor, $data, $confirmed) {
            Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $director = EventConvenor::where('event_id', $event->id)->whereKey($data['convenor_id'])->lockForUpdate()->first();
            if (! $director) {
                throw ValidationException::withMessages(['convenor_id' => 'Choose a director assigned to this event.']);
            }
            $fields = [
                'event_id' => $event->id, 'convenor_id' => $director->id,
                'amount' => EventExpenseAmounts::decimal(EventExpenseAmounts::cents($data['amount'])),
                'purpose' => 'director_payment', 'funding_source' => 'registration_entries',
                'paid_at' => $data['paid_at'] ?? null, 'reference' => $data['reference'] ?? null,
                'description' => $data['description'] ?? null,
            ];
            $existing = EventPayout::where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                $existing->fill($fields);
                if ($existing->isDirty(array_keys($fields))) {
                    throw ValidationException::withMessages(['amount' => 'This submission was already recorded with different details. Reload before recording another payment.']);
                }
                return $existing;
            }
            $expenses = EventExpense::where('event_id', $event->id)
                ->whereNotIn('expense_type', ['payfast', 'cape_tennis_fee'])->lockForUpdate()->get();
            $directors = EventConvenor::where('event_id', $event->id)->lockForUpdate()->get();
            $payments = EventDirectorReconciliation::paymentsForEvent($event);
            if (EventDirectorReconciliation::hasUnresolvedPayments($directors, $payments, $director)) {
                throw ValidationException::withMessages(['amount' => 'Resolve the unidentified or ambiguous recorded payout recipient before recording another director payment.']);
            }
            $income = app(FinancialLedgerService::class)->buildForEvent($event)['totals']['registration_net'];
            $profit = $income - $expenses->sum(fn ($expense) => self::expenseCents($expense)) / 100;
            $balance = EventDirectorReconciliation::build($directors, $expenses, $payments, $profit)
                ->firstWhere('convenor.id', $director->id)['final_payout'];
            $amount = EventExpenseAmounts::cents($data['amount']);
            if ($amount <= 0 || (! $confirmed && $amount > (int) round($balance * 100))) {
                throw ValidationException::withMessages(['amount' => 'The payment must be positive and cannot exceed the total still owed, unless a Super Admin explicitly confirms an already-paid advance or overpayment.']);
            }
            $payment = EventPayout::create($fields + [
                'recipient_name' => $director->user->name, 'paid_by' => $actor->id,
                'recipient_user_id' => $director->user_id, 'recorded_by_name' => $actor->name,
                'payment_method' => 'recorded_payment', 'idempotency_key' => $data['idempotency_key'],
            ]);
            if ($confirmed) {
                $auditId = app(AuditWriter::class)->record([
                    'category' => 'business', 'action' => 'director_payment.already_paid_excess_recorded',
                    'actor' => $actor, 'subject' => $payment, 'event_id' => $event->id,
                    'reason' => $data['description'],
                    'after' => $payment->only(['event_id', 'convenor_id', 'recipient_user_id', 'amount', 'purpose', 'paid_by', 'paid_at', 'description']),
                    'metadata' => ['moves_money' => false, 'already_paid_confirmed' => true,
                        'outstanding_before_cents' => (int) round($balance * 100), 'recorded_cents' => $amount],
                ], critical: true);
                if ($auditId === null) {
                    throw new \RuntimeException('The payment could not be recorded because its required audit evidence is unavailable.');
                }
            }
            return $payment;
        });
    }

    public static function expenseCents(EventExpense $expense): int
    {
        return $expense->quantity !== null && $expense->unit_price !== null
            ? EventExpenseAmounts::lineTotal($expense->quantity, $expense->unit_price)
            : EventExpenseAmounts::cents($expense->amount);
    }

    public static function recordedCents(int $eventId, int $directorId): int
    {
        $event = Event::findOrFail($eventId);
        $directors = $event->convenors()->get();
        $director = $directors->firstWhere('id', $directorId);
        if (! $director) return 0;
        $payments = EventDirectorReconciliation::paymentsForEvent($event);
        if (EventDirectorReconciliation::hasUnresolvedPayments($directors, $payments, $director)) {
            throw ValidationException::withMessages(['expense' => 'Resolve the recorded payout recipient before reimbursing an expense.']);
        }
        $row = EventDirectorReconciliation::build($directors, collect(), $payments, 0)->firstWhere('convenor.id', $directorId);
        return (int) round(($row['reimbursed'] + $row['director_paid']) * 100);
    }

    public function reimburseWholeExpense(EventExpense $expense, User $actor): void
    {
        DB::transaction(function () use ($expense, $actor) {
            $event = Event::whereKey($expense->event_id)->lockForUpdate()->firstOrFail();
            $expense = EventExpense::whereKey($expense->id)->lockForUpdate()->firstOrFail();
            if ($expense->reimbursed_at) {
                return;
            }
            EventExpenseFinalizationService::ensureOpen($event);
            if (in_array($expense->expense_type, ['payfast', 'cape_tennis_fee'], true) || ! $expense->paid_by_convenor_id) {
                throw ValidationException::withMessages(['expense' => 'Only submitted operational expenses with a paying director can be reimbursed.']);
            }
            if (self::recordedCents($expense->event_id, $expense->paid_by_convenor_id) > 0) {
                throw ValidationException::withMessages(['expense' => 'Record payments for this director in Registration reconciliation to avoid counting the same payment twice.']);
            }
            $expense->update(['reimbursed_at' => now(), 'reimbursed_by' => $actor->id]);
        });
    }
}

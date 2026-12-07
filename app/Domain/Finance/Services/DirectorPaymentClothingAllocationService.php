<?php

namespace App\Domain\Finance\Services;

use App\Models\{ClothingOrder, DirectorPaymentClothingAllocation, Event, EventConvenor, EventPayout, EventRegion, EventRegionFinancialRecipientLink, EventRegionManager, EventExpense, RegionalClothingSettlement, User};
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\{Crypt, DB, Schema, Validator};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/** Reclassify existing cash evidence, never pay a director or a clothing recipient. */
final class DirectorPaymentClothingAllocationService
{
    public const PURPOSE = 'clothing_allocation_adjustment';

    public function available(): bool
    {
        foreach (['director_payment_clothing_allocations', 'event_region_financial_recipient_links', 'event_region_managers', 'event_region_ranking_sources', 'event_admins'] as $table) {
            if (! Schema::hasTable($table)) return false;
        }
        return true;
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->hasRole('super-user'), 403);
        abort_unless($this->available(), 503, 'The clothing allocation schema and recipient-link prerequisites must be installed before this workflow is available.');
    }

    /** At most 25 source payments gain actions; existing history is never truncated. */
    public function actions(Event $event, User $actor, $payments): array
    {
        if (! $actor->hasRole('super-user') || ! $this->available()) return [];
        try { $base = $this->financialState($event); }
        catch (ValidationException $exception) { return []; }
        $actions = [];
        foreach ($payments->filter(fn ($payment) => $this->plainSource($payment))->take(25) as $source) {
            try {
                $state = $this->sourceState($event, $source, $base);
                if ($state['remaining_cents'] > 0 && $state['regions']) $actions[$source->id] = $state['remaining_cents'];
            } catch (ValidationException $exception) {
                // Ineligible or ambiguous history remains visible without offering a mutation.
            }
        }
        return $actions;
    }

    public function reviewSource(Event $event, EventPayout $source, User $actor): array
    {
        $this->authorize($actor);
        return $this->sourceState($event, $source->fresh(), $this->financialState($event));
    }

    public function historyTotals(Event $event, $payments): array
    {
        if (! $this->available()) return [];
        return DirectorPaymentClothingAllocation::where('event_id', $event->id)
            ->whereIn('source_payout_id', $payments->filter(fn ($payment) => $this->plainSource($payment))->pluck('id'))
            ->selectRaw('source_payout_id, SUM(amount_cents) as allocated_cents')->groupBy('source_payout_id')
            ->pluck('allocated_cents', 'source_payout_id')->all();
    }

    public function preview(Event $event, EventPayout $source, User $actor, array $input): array
    {
        $state = $this->reviewSource($event, $source, $actor);
        $data = Validator::make($input, [
            'event_region_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:99999999.99'],
            'actual_paid_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ])->validate();
        $region = $state['regions'][(int) $data['event_region_id']] ?? null;
        $amount = EventExpenseAmounts::cents($data['amount']);
        if (! $region || $amount > min($state['remaining_cents'], $region['available_cents'])) $this->fail('amount', 'Choose an eligible region and no more than its outstanding clothing or the unallocated original payment.');
        $date = $state['source']->paid_at?->toDateString();
        if ($date && filled($data['actual_paid_on'] ?? null) && $data['actual_paid_on'] !== $date) $this->fail('actual_paid_on', 'Use the original recorded payment date.');
        $date ??= $data['actual_paid_on'] ?? null;
        if (! $date) $this->fail('actual_paid_on', 'Verify and enter the actual payment date. The recording date is not payment evidence.');
        $payload = [
            'actor_id' => $actor->id, 'event_id' => $event->id, 'source_id' => $source->id,
            'region_id' => (int) $data['event_region_id'], 'amount_cents' => $amount,
            'actual_paid_on' => $date, 'snapshot' => $state['fingerprint'],
            'source_fingerprint' => $this->fingerprint($state['source']->getAttributes()),
            'request_token' => (string) Str::uuid(), 'expires_at' => now()->addMinutes(15)->timestamp,
        ];
        return $state + ['selected_region' => $region, 'allocation_cents' => $amount, 'actual_paid_on' => $date,
            'review_token' => Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR))];
    }

    public function record(Event $event, EventPayout $source, User $actor, array $input): DirectorPaymentClothingAllocation
    {
        $this->authorize($actor);
        Validator::make($input, ['review_token' => ['required', 'string', 'max:16384'], 'confirmed' => ['required', 'accepted']])->validate();
        try { $payload = json_decode(Crypt::decryptString($input['review_token']), true, flags: JSON_THROW_ON_ERROR); }
        catch (\Throwable $exception) { $this->fail('review_token', 'Open and review this payment allocation again.'); }
        if (($payload['actor_id'] ?? null) !== $actor->id || ($payload['event_id'] ?? null) !== $event->id || ($payload['source_id'] ?? null) !== $source->id) $this->fail('review_token', 'This allocation review belongs to another actor, event or payment.');
        $this->requireTransactionalTables();
        $requestFingerprint = $this->fingerprint($payload);

        try { return DB::transaction(function () use ($event, $source, $actor, $payload, $requestFingerprint) {
            $event = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            ClothingOrder::where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id']);
            EventRegion::where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id']);
            $source = EventPayout::whereKey($source->id)->lockForUpdate()->firstOrFail();
            EventConvenor::where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id']);
            EventRegionManager::where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id']);
            EventRegionFinancialRecipientLink::where('event_id', $event->id)->orderBy('id')->lockForUpdate()->get(['id']);
            $existing = DirectorPaymentClothingAllocation::where('request_token', $payload['request_token'])->lockForUpdate()->first();
            if ($existing) {
                if ($existing->request_fingerprint !== $requestFingerprint || (int) $existing->recorded_by !== $actor->id || (int) $existing->source_payout_id !== $source->id || (int) $existing->event_id !== $event->id) $this->fail('review_token', 'This request was already recorded with different details.');
                $this->assertPairedEvidence($existing, $source);
                return $existing;
            }
            if (($payload['expires_at'] ?? 0) < now()->timestamp) $this->fail('review_token', 'This allocation review expired. Review the current balances again.');
            $this->lockFallbackMapping($event, (int) $payload['region_id']);
            $base = $this->financialState($event);
            $state = $this->sourceState($event, $source, $base);
            $region = $state['regions'][$payload['region_id']] ?? null;
            $amount = $payload['amount_cents'];
            if (! hash_equals($state['fingerprint'], $payload['snapshot']) || ! $region || ! is_int($amount) || $amount < 1 || $amount > min($state['remaining_cents'], $region['available_cents'])) $this->fail('review_token', 'The payment, mapping or balances changed. Review the allocation again.');
            $description = 'Allocated from recorded payment #'.$source->id.'; no new payment.';
            $reference = $source->reference ?: 'Recorded payment #'.$source->id;
            $adjustment = EventPayout::create([
                'event_id' => $event->id, 'convenor_id' => $source->convenor_id, 'recipient_user_id' => $source->recipient_user_id,
                'recipient_name' => $source->recipient_name, 'amount' => '-'.EventExpenseAmounts::decimal($amount),
                'purpose' => self::PURPOSE, 'funding_source' => 'registration_entries', 'payment_method' => 'recorded_clothing_allocation',
                'paid_at' => $payload['actual_paid_on'], 'description' => $description, 'reference' => $reference,
                'paid_by' => $actor->id, 'recorded_by_name' => $actor->name,
                'idempotency_key' => Uuid::uuid5($payload['request_token'], 'registration')->toString(),
            ]);
            $clothing = app(FinancialLedgerService::class)->recordClothingSettlement($event, $actor, [
                'event_region_id' => $payload['region_id'], 'kind' => 'payout', 'amount' => EventExpenseAmounts::decimal($amount),
                'recipient_user_id' => $source->recipient_user_id, 'occurred_at' => $payload['actual_paid_on'],
                'reference' => $reference, 'evidence' => $description,
                'request_token' => Uuid::uuid5($payload['request_token'], 'clothing')->toString(), 'confirmed' => 1,
            ]);
            $allocation = DirectorPaymentClothingAllocation::create([
                'event_id' => $event->id, 'source_payout_id' => $source->id,
                'registration_adjustment_id' => $adjustment->id, 'clothing_settlement_id' => $clothing->id,
                'event_region_id' => $payload['region_id'], 'recipient_user_id' => $source->recipient_user_id,
                'recorded_by' => $actor->id, 'amount_cents' => $amount, 'actual_paid_on' => $payload['actual_paid_on'],
                'source_date_was_unknown' => $source->paid_at === null, 'request_token' => $payload['request_token'],
                'request_fingerprint' => $requestFingerprint, 'source_fingerprint' => $payload['source_fingerprint'],
            ]);
            $after = app(FinancialLedgerService::class)->buildForEvent($event)['totals'];
            foreach (['combined_paid_out', 'balance', 'registration_net', 'clothing_net'] as $key) {
                if ($this->cents($after[$key]) !== $this->cents($base['ledger']['totals'][$key])) throw new \RuntimeException('The allocation did not preserve the cash and profit invariants.');
            }
            $audit = app(AuditWriter::class)->record([
                'category' => 'business', 'action' => 'director_payment.clothing_allocated', 'actor' => $actor,
                'subject' => $allocation, 'event_id' => $event->id, 'reason' => $description,
                'after' => $allocation->getAttributes(),
                'metadata' => ['moves_money' => false, 'source_payout_id' => $source->id, 'registration_adjustment_cents' => -$amount,
                    'clothing_payout_cents' => $amount, 'combined_cash_change_cents' => 0, 'payment_date_precision' => 'date_only'],
            ], critical: true);
            if ($audit === null) throw new \RuntimeException('Required allocation audit evidence is unavailable.');
            return $allocation;
        }, 3); }
        catch (\Illuminate\Database\QueryException $exception) {
            if (in_array((int) ($exception->errorInfo[1] ?? 0), [1205, 1213], true)) $this->fail('review_token', 'Another financial update is in progress. Review the current allocation again.');
            throw $exception;
        }
    }

    /** Lock the selected region's canonical fallback inputs before any snapshot read. */
    private function lockFallbackMapping(Event $event, int $scopeId): void
    {
        $scope = EventRegion::where('event_id', $event->id)->whereKey($scopeId)->lockForUpdate()->first();
        if (! $scope) $this->fail('review_token', 'The selected event region changed. Review again.');
        if (EventRegionManager::where('event_region_id', $scopeId)->lockForUpdate()->first()) return;
        $sources = DB::table('event_region_ranking_sources')->where('event_region_id', $scopeId)->orderBy('id')->lockForUpdate()->get();
        if ($sources->contains(fn ($row) => (int) $row->event_id !== (int) $event->id || (int) $row->region_id !== (int) $scope->region_id)) {
            $this->fail('review_token', 'The regional ranking source belongs to another event or region. Reconcile its mapping first.');
        }
        $ids = collect([$event->id]);
        foreach ($sources->pluck('series_id')->filter()->unique()->sort() as $seriesId) {
            $members = Event::where('series_id', $seriesId)->orderBy('id')->lockForUpdate()->limit(501)->get(['id']);
            if ($members->count() > 500) $this->fail('allocation', 'This series requires a separately reviewed recipient mapping.');
            $ids = $ids->merge($members->pluck('id'));
        }
        foreach ($ids->unique()->sort() as $eventId) {
            DB::table('event_admins')->where('event_id', $eventId)->orderBy('id')->lockForUpdate()->get();
        }
    }

    private function fallbackEvidence(Event $event): array
    {
        $sources = DB::table('event_region_ranking_sources')->whereIn('event_region_id', EventRegion::where('event_id', $event->id)->select('id'))->orderBy('id')->limit(501)->get();
        $members = Event::whereIn('series_id', $sources->pluck('series_id')->filter()->unique())->orderBy('id')->limit(501)->get(['id', 'series_id']);
        $admins = DB::table('event_admins')->whereIn('event_id', $members->pluck('id')->push($event->id)->unique())->orderBy('id')->limit(501)->get();
        if (max($sources->count(), $members->count(), $admins->count()) > 500) $this->fail('allocation', 'This recipient dependency scope requires a separate review.');
        return [$sources->all(), $members->map->getAttributes()->all(), $admins->all()];
    }

    private function financialState(Event $event): array
    {
        $ledger = app(FinancialLedgerService::class)->buildForEvent($event);
        $directors = $event->convenors()->with('user')->get();
        $expenses = EventExpense::where('event_id', $event->id)->whereNotIn('expense_type', ['payfast', 'cape_tennis_fee'])->get();
        $payments = EventDirectorReconciliation::paymentsForEvent($event);
        $profit = $ledger['totals']['registration_net'] - $expenses->sum(fn ($expense) => EventExpenseReimbursementService::expenseCents($expense)) / 100;
        $recon = EventDirectorReconciliation::build($directors, $expenses, $payments, $profit);
        $clothing = app(RegionalClothingSettlementService::class)->report($event, $ledger['paymentRows']->merge($ledger['refundRows']));
        $projection = app(ConvenorPayoutProjection::class)->build($event, $recon, $clothing);
        $evidence = $ledger['paymentRows']->merge($ledger['refundRows'])->map(fn ($row) => [
            $row->type, $row->subtype ?? null, $row->source_tx_id ?? null, $row->source_order_id ?? null,
            $row->source_pf_id ?? null, $row->event_id ?? null, $row->created_at ?? null,
            $row->refund_status ?? null, $row->net, ($row->model ?? null)?->getAttributes(), ($row->order ?? null)?->getAttributes(),
        ])->sortBy(fn ($row) => serialize($row))->values()->all();
        $fingerprint = $this->fingerprint([$this->fallbackEvidence($event), $ledger['totals'], $evidence, $directors->map->getAttributes()->all(),
            $payments->map->getAttributes()->all(), $expenses->map->getAttributes()->all(), $clothing->map(fn ($row) => [$row['scope']->getAttributes(), $row['available_cents'], $row['pending_cents'], $row['entries']->map->getAttributes()->all()])->all(),
            EventRegionManager::where('event_id', $event->id)->orderBy('id')->get()->map->getAttributes()->all(),
            EventRegionFinancialRecipientLink::where('event_id', $event->id)->orderBy('id')->get()->map->getAttributes()->all(),
            $projection['cards']->map(fn ($card) => [$card['convenor_id'], $card['user_id'], $card['registration_cents'], $card['combined_cents'], $card['regions']->map(fn ($row) => [$row['region_id'], $row['manager_id'], $row['available_cents']])->all()])->all()]);
        return compact('ledger', 'directors', 'payments', 'clothing', 'projection', 'fingerprint');
    }

    private function sourceState(Event $event, EventPayout $source, array $base): array
    {
        if ((int) $source->event_id !== $event->id || ! $this->plainSource($source)) $this->fail('payment', 'Choose an original, positive general director payment without net-settlement or reversal links.');
        $director = $base['directors']->firstWhere('id', $source->convenor_id);
        // Staff access dates do not invalidate the recorded financial recipient.
        if (! $director || ! $director->user || $director->role === 'score-keeper' || (int) $director->user_id !== (int) $source->recipient_user_id
            || $base['directors']->where('user_id', $director->user_id)->count() !== 1
            || EventDirectorReconciliation::hasUnresolvedPayments($base['directors'], $base['payments'], $director)
            || $source->reversal()->exists() || RegionalClothingSettlement::where('event_payout_id', $source->id)->exists()) $this->fail('payment', 'The original payment recipient or its linked history needs reconciliation.');
        $allocations = DirectorPaymentClothingAllocation::with(['adjustment', 'clothing'])->where('source_payout_id', $source->id)->orderBy('id')->limit(501)->get();
        if ($allocations->count() > 500) $this->fail('payment', 'Review the allocation history before adding another allocation.');
        foreach ($allocations as $allocation) $this->assertPairedEvidence($allocation, $source);
        $remaining = EventExpenseAmounts::cents($source->amount) - $allocations->sum('amount_cents');
        if ($remaining < 0) $this->fail('payment', 'The original payment allocation history exceeds its recorded amount.');
        $regions = [];
        $card = $base['projection']['cards']->get($director->id);
        foreach ($card['regions'] ?? [] as $row) {
            $report = $base['clothing']->firstWhere('scope.region_id', $row['region_id']);
            $undatedReceipts = $base['ledger']['paymentRows']->contains(fn ($entry) => $entry->type === 'clothing_payment'
                && (int) ($entry->order?->team?->region_id ?? 0) === (int) $row['region_id'] && ! $entry->order?->paid_at);
            if ($report && ! $undatedReceipts && $report['recording_available'] && $row['available_cents'] > 0) $regions[$report['scope']->id] = [
                'event_region_id' => $report['scope']->id, 'name' => $row['region_name'], 'available_cents' => $row['available_cents'],
            ];
        }
        return ['source' => $source, 'director' => $director, 'remaining_cents' => $remaining, 'regions' => $regions,
            'registration_balance_cents' => $card['registration_cents'] ?? null, 'combined_balance_cents' => $card['combined_cents'] ?? null,
            'fingerprint' => $this->fingerprint([$base['fingerprint'], $source->getAttributes(), $allocations->map->getAttributes()->all()])];
    }

    private function plainSource(EventPayout $source): bool
    {
        return $source->purpose === 'director_payment' && $source->payment_method === 'recorded_payment'
            && $source->funding_source === 'registration_entries' && ! $source->settlement_details && ! $source->reversal_of_id
            && $source->convenor_id && $source->recipient_user_id && (float) $source->amount > 0;
    }

    private function assertPairedEvidence(DirectorPaymentClothingAllocation $allocation, EventPayout $source): void
    {
        $adjustment = $allocation->adjustment; $clothing = $allocation->clothing;
        if ((int) $allocation->event_id !== (int) $source->event_id || (int) $allocation->recipient_user_id !== (int) $source->recipient_user_id
            || ! hash_equals($allocation->source_fingerprint, $this->fingerprint($source->getAttributes()))
            || ! $adjustment || $adjustment->purpose !== self::PURPOSE || $adjustment->settlement_details || $adjustment->reversal_of_id
            || (int) $adjustment->event_id !== (int) $source->event_id || (int) $adjustment->convenor_id !== (int) $source->convenor_id
            || (int) $adjustment->recipient_user_id !== (int) $source->recipient_user_id || $this->cents($adjustment->amount) !== -$allocation->amount_cents
            || $adjustment->payment_method !== 'recorded_clothing_allocation' || (int) $adjustment->paid_by !== (int) $allocation->recorded_by
            || $adjustment->idempotency_key !== Uuid::uuid5($allocation->request_token, 'registration')->toString()
            || $adjustment->paid_at?->toDateString() !== $allocation->actual_paid_on->toDateString()
            || ! $clothing || (int) $clothing->event_id !== (int) $source->event_id || (int) $clothing->event_region_id !== (int) $allocation->event_region_id
            || $clothing->kind !== 'payout' || $clothing->event_payout_id || $this->cents($clothing->amount) !== $allocation->amount_cents
            || (int) $clothing->recorded_by !== (int) $allocation->recorded_by || $clothing->request_token !== Uuid::uuid5($allocation->request_token, 'clothing')->toString()
            || ! $clothing->hasDateOnlyEvidence() || $clothing->occurred_at->toDateString() !== $allocation->actual_paid_on->toDateString()) $this->fail('allocation', 'The linked clothing allocation evidence is inconsistent. Reconcile it before continuing.');
    }

    private function requireTransactionalTables(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') return;
        $tables = ['events', 'event_payouts', 'regional_clothing_settlements', 'director_payment_clothing_allocations', 'audit_events', 'activity_log',
            'clothing_orders', 'event_regions', 'event_convenors', 'event_region_managers', 'event_region_financial_recipient_links', 'event_region_ranking_sources', 'event_admins'];
        $rows = DB::table('information_schema.tables')->where('TABLE_SCHEMA', DB::connection()->getDatabaseName())->whereIn('TABLE_NAME', $tables)->get();
        if ($rows->count() !== count($tables) || $rows->contains(fn ($row) => $row->ENGINE !== 'InnoDB')) $this->fail('allocation', 'Transactional finance and audit tables are required; no allocation was recorded.');
    }

    private function fingerprint(array $value): string { return hash('sha256', serialize($value)); }
    private function cents(mixed $value): int { return (int) round((float) $value * 100); }
    private function fail(string $field, string $message): never { throw ValidationException::withMessages([$field => $message]); }
}

<?php
namespace App\Domain\Finance\Services;

use App\Models\{ClothingSupplierInvoice, ClothingSupplierPayment, Event, EventRegion, User};
use App\Support\Audit\AuditWriter;
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;

/** Regional remitted-funds costs only. Never debits or reserves Cape Tennis cash. */
class ClothingSupplierCosts
{
    public function available(): bool
    {
        return Schema::hasTable('clothing_supplier_invoices') && Schema::hasTable('clothing_supplier_payments');
    }
    public function hasRecords(Event $event): bool
    {
        return $this->available() && ClothingSupplierInvoice::where('event_id', $event->id)->exists();
    }

    public function report(Event $event): array
    {
        if (! $this->available()) return ['available' => false, 'regions' => collect()];
        $totals = DB::table('clothing_supplier_invoices as i')
            ->leftJoin('clothing_supplier_invoices as r', 'r.reversal_of_id', '=', 'i.id')
            ->leftJoin('clothing_supplier_payments as p', 'p.invoice_id', '=', 'i.id')
            ->where('i.event_id', $event->id)->whereNull('i.reversal_of_id')->groupBy('i.event_region_id')
            ->selectRaw('i.event_region_id, SUM(CASE WHEN r.id IS NULL THEN i.amount_cents ELSE 0 END) as cost_cents,
                SUM(COALESCE(p.amount_cents, 0)) as paid_cents,
                SUM(CASE WHEN r.id IS NOT NULL THEN COALESCE(p.amount_cents, 0) ELSE 0 END) as reversed_invoice_paid_cents,
                SUM(CASE WHEN r.id IS NULL AND p.id IS NULL THEN i.amount_cents ELSE 0 END) as outstanding_cents')->get();
        return ['available' => true, 'regions' => $totals->mapWithKeys(function ($row) use ($event) {
            $query = ClothingSupplierInvoice::where('event_id', $event->id)->where('event_region_id', $row->event_region_id);
            return [$row->event_region_id => ['invoices' => (clone $query)->with(['payment', 'reversal', 'recorder'])->orderByDesc('id')->limit(50)->get(),
                'history_count' => $query->count(), 'cost_cents' => (int) $row->cost_cents, 'paid_cents' => (int) $row->paid_cents,
                'reversed_invoice_paid_cents' => (int) $row->reversed_invoice_paid_cents, 'outstanding_cents' => (int) $row->outstanding_cents]];
        })];
    }

    public function invoice(Event $event, User $actor, array $input): ClothingSupplierInvoice
    {
        $this->authorize($actor);
        $data = validator($input, ['event_region_id' => 'required|integer', 'supplier' => 'required|string|max:150',
            'reference' => 'required|string|max:150', 'description' => 'nullable|string|max:255',
            'amount' => 'required|numeric|decimal:0,2|min:0.01|max:99999999.99',
            'invoice_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'already_paid' => 'nullable|boolean',
            'paid_on' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'payment_reference' => 'nullable|string|max:150',
            'request_token' => 'required|uuid'])->validate();
        $data['supplier'] = trim($data['supplier']); $data['reference'] = trim($data['reference']);
        if ($data['supplier'] === '' || $data['reference'] === '') throw ValidationException::withMessages(['reference' => 'Supplier and invoice reference are required.']);
        $data['amount'] = EventExpenseAmounts::decimal(EventExpenseAmounts::cents($data['amount']));
        $data['already_paid'] = in_array($data['already_paid'] ?? false, [true, 1, '1'], true);
        if ($data['already_paid'] && (empty($data['paid_on']) || trim($data['payment_reference'] ?? '') === '')) throw ValidationException::withMessages(['paid_on' => 'Record the actual supplier payment date and payment reference.']);
        $fingerprint = $this->fingerprint($event, $actor, $data);
        return DB::transaction(function () use ($event, $actor, $data, $fingerprint) {
            $this->scope($event, $data['event_region_id']);
            $existing = ClothingSupplierInvoice::where('request_token', $data['request_token'])->first();
            if ($existing) { $this->match($existing->request_fingerprint, $fingerprint); return $existing; }
            $identity = hash('sha256', $event->id.':'.$data['event_region_id'].':'.mb_strtolower($data['supplier']).':'.mb_strtolower($data['reference']));
            if (ClothingSupplierInvoice::where('invoice_identity', $identity)->whereDoesntHave('reversal')->exists()) throw ValidationException::withMessages(['reference' => 'This supplier invoice reference is already recorded. Review the original; do not record its cost twice.']);
            $invoice = ClothingSupplierInvoice::create(['event_id' => $event->id, 'event_region_id' => $data['event_region_id'],
                'supplier' => $data['supplier'], 'reference' => $data['reference'], 'description' => $data['description'] ?? null,
                'amount_cents' => EventExpenseAmounts::cents($data['amount']), 'invoice_on' => $data['invoice_on'],
                'recorded_by' => $actor->id, 'request_token' => $data['request_token'], 'request_fingerprint' => $fingerprint, 'invoice_identity' => $identity]);
            if ($data['already_paid']) $this->createPayment($invoice, $actor, $data['paid_on'], trim($data['payment_reference']), $data['request_token'], $fingerprint);
            $this->audit($invoice, $actor, 'clothing_supplier.invoice_recorded');
            return $invoice;
        });
    }

    public function pay(Event $event, ClothingSupplierInvoice $invoice, User $actor, array $input): ClothingSupplierPayment
    {
        $this->authorize($actor);
        $data = validator($input, ['paid_on' => 'required|date_format:Y-m-d|before_or_equal:today', 'reference' => 'required|string|max:150', 'request_token' => 'required|uuid', 'confirmed' => 'required|accepted'])->validate();
        $data['reference'] = trim($data['reference']);
        if ($data['reference'] === '') throw ValidationException::withMessages(['reference' => 'Enter the actual payment reference.']);
        $fingerprint = $this->fingerprint($event, $actor, ['invoice_id' => $invoice->id] + $data);
        return DB::transaction(function () use ($event, $invoice, $actor, $data, $fingerprint) {
            $this->scope($event, $invoice->event_region_id);
            $invoice = ClothingSupplierInvoice::where('event_id', $event->id)->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $existing = ClothingSupplierPayment::where('request_token', $data['request_token'])->first();
            if ($existing) { $this->match($existing->request_fingerprint, $fingerprint); return $existing; }
            if ($invoice->reversal_of_id || $invoice->reversal || $invoice->payment) throw ValidationException::withMessages(['invoice' => 'This invoice is already paid or reversed. No further payment may be recorded.']);
            return $this->createPayment($invoice, $actor, $data['paid_on'], $data['reference'], $data['request_token'], $fingerprint);
        });
    }

    public function reverse(Event $event, ClothingSupplierInvoice $invoice, User $actor, array $input): ClothingSupplierInvoice
    {
        $this->authorize($actor);
        $data = validator($input, ['reason' => 'required|string|min:5|max:255', 'confirmed' => 'required|accepted', 'request_token' => 'required|uuid'])->validate();
        $data['reason'] = trim($data['reason']);
        if (mb_strlen($data['reason']) < 5) throw ValidationException::withMessages(['reason' => 'Explain the accounting correction.']);
        $fingerprint = $this->fingerprint($event, $actor, ['invoice_id' => $invoice->id] + $data);
        return DB::transaction(function () use ($event, $invoice, $actor, $data, $fingerprint) {
            $this->scope($event, $invoice->event_region_id);
            $invoice = ClothingSupplierInvoice::where('event_id', $event->id)->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $existing = ClothingSupplierInvoice::where('request_token', $data['request_token'])->first();
            if ($existing) { $this->match($existing->request_fingerprint, $fingerprint); return $existing; }
            if ($invoice->reversal_of_id || $invoice->reversal) throw ValidationException::withMessages(['invoice' => 'This invoice already has an accounting reversal.']);
            $reversal = ClothingSupplierInvoice::create(['event_id' => $event->id, 'event_region_id' => $invoice->event_region_id,
                'supplier' => $invoice->supplier, 'reference' => $invoice->reference, 'invoice_on' => $invoice->invoice_on,
                'amount_cents' => -$invoice->amount_cents, 'recorded_by' => $actor->id, 'reversal_of_id' => $invoice->id,
                'reversal_reason' => $data['reason'], 'request_token' => $data['request_token'], 'request_fingerprint' => $fingerprint]);
            $this->audit($reversal, $actor, 'clothing_supplier.invoice_reversed');
            return $reversal;
        });
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->hasRole('super-user'), 403);
        abort_unless($this->available(), 503, 'Clothing supplier records require their reviewed migration.');
        if (DB::getDriverName() === 'mysql') {
            $tables = ['events', 'event_regions', 'clothing_supplier_invoices', 'clothing_supplier_payments', 'audit_events'];
            $engines = DB::table('information_schema.TABLES')->where('TABLE_SCHEMA', DB::getDatabaseName())->whereIn('TABLE_NAME', $tables)->get(['TABLE_NAME', 'ENGINE']);
            if ($engines->count() !== count($tables) || $engines->contains(fn ($row) => $row->ENGINE !== 'InnoDB')) throw ValidationException::withMessages(['invoice' => 'Transactional invoice, event and audit tables are required. No supplier evidence was recorded.']);
        }
    }
    private function scope(Event $event, int $regionId): void
    {
        Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
        $region = EventRegion::where('event_id', $event->id)->whereKey($regionId)->lockForUpdate()->first();
        if (! $region || ! $region->region || EventRegion::where('event_id', $event->id)->where('region_id', $region->region_id)->count() !== 1) throw ValidationException::withMessages(['event_region_id' => 'Choose one exact unambiguous region belonging to this event.']);
    }
    private function fingerprint(Event $event, User $actor, array $data): string
    {
        ksort($data); return hash('sha256', json_encode([$event->id, $actor->id, $data], JSON_THROW_ON_ERROR));
    }
    private function match(string $saved, string $submitted): void
    {
        if (! hash_equals($saved, $submitted)) throw ValidationException::withMessages(['request_token' => 'This request was already recorded with different details or by another actor.']);
    }
    private function createPayment(ClothingSupplierInvoice $invoice, User $actor, string $date, string $reference, string $token, string $fingerprint): ClothingSupplierPayment
    {
        $payment = ClothingSupplierPayment::create(['invoice_id' => $invoice->id, 'amount_cents' => $invoice->amount_cents,
            'paid_on' => $date, 'reference' => $reference, 'recorded_by' => $actor->id, 'request_token' => $token, 'request_fingerprint' => $fingerprint]);
        $this->audit($invoice, $actor, 'clothing_supplier.payment_recorded', ['payment_id' => $payment->id, 'paid_on' => $date, 'payment_reference' => $reference]);
        return $payment;
    }
    private function audit(ClothingSupplierInvoice $invoice, User $actor, string $action, array $details = []): void
    {
        $id = app(AuditWriter::class)->record(['category' => 'business', 'action' => $action, 'actor' => $actor,
            'subject' => $invoice, 'event_id' => $invoice->event_id, 'after' => $invoice->toArray(),
            'reason' => $invoice->reversal_reason, 'metadata' => ['moves_money' => false, 'funding_responsibility' => 'convenor_remitted_funds'] + $details], critical: true);
        if ($id === null) throw new \RuntimeException('Required supplier audit evidence is unavailable.');
    }
}

<?php

namespace App\Http\Controllers\Backend;

use App\Domain\Finance\Services\EventExpenseFinalizationService;
use App\Domain\Finance\Services\FinancialLedgerService;
use App\Domain\Finance\Services\EventFinanceReceiptReport;
use App\Http\Controllers\Controller;
use App\Models\CategoryEventRegistration;
use App\Models\Draw;
use App\Models\Event;
use App\Models\EventConvenor;
use App\Models\EventExpense;
use App\Models\EventIncomeItem;
use App\Models\SiteSetting;
use App\Models\EventVenueConvenor;
use App\Models\ExpenseType;
use App\Models\User;
use App\Models\Venue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class EventFinanceController extends Controller
{
    public function __construct(private FinancialLedgerService $ledger)
    {
    }

    /* ------------------------------------------------------------------ */
    /*  INDEX                                                              */
    /* ------------------------------------------------------------------ */

    public function index(Request $request, Event $event)
    {
        $this->authorize('event-finance.view', $event);

        if ($request->boolean('withdrawals')) {
            return response()->view('backend.event.finance-withdrawals', [
                'event' => $event,
                'withdrawals' => app(\App\Domain\Finance\Services\EventEntrySummary::class)->withdrawals($event),
            ])->header('Cache-Control', 'private, no-store');
        }

        $financeTabs = [
            'breakdown' => ['label' => 'Breakdown', 'icon' => 'ti-chart-pie'],
            'transactions' => ['label' => 'Transactions', 'icon' => 'ti-receipt'],
            'income' => ['label' => 'Registration income', 'icon' => 'ti-cash'],
            'clothing' => ['label' => 'Clothing', 'icon' => 'ti-shirt'],
            'expenses' => ['label' => 'Expenses', 'icon' => 'ti-list'],
            'reconciliation' => ['label' => 'Reconciliation', 'icon' => 'ti-arrows-exchange'],
        ];
        // Preserve real historical clothing receipts even if an old event was reclassified.
        if (! \App\Support\EventCapabilities::clothing($event) && ! \App\Models\ClothingOrder::where('event_id', $event->id)->exists()
            && ! app(\App\Domain\Finance\Services\ClothingSupplierCosts::class)->hasRecords($event)) {
            unset($financeTabs['clothing']);
        }
        $activeFinanceTab = $request->query('tab', 'breakdown');
        abort_unless(is_string($activeFinanceTab) && array_key_exists($activeFinanceTab, $financeTabs), 404);

        $report = $this->reportData($event, true);
        $expenseVersion = ! $event->expenses_finalized_at && $request->user()->hasRole('super-user')
            ? EventExpenseFinalizationService::version($event, $report['expenses'], $report['reimbursementPayments']) : null;
        $view = view('backend.event.finances', array_merge($report, compact('financeTabs', 'activeFinanceTab', 'expenseVersion')));

        // Fragments use this same authorized, event-scoped report and never accept a view path.
        return $request->ajax()
            ? response($view->fragment('finance-'.$activeFinanceTab))->header('Cache-Control', 'private, no-store')
            : $view;
    }

    public function directorBreakdown(Request $request, Event $event, EventConvenor $director)
    {
        $this->authorize('event-finance.view', $event);
        abort_unless((int) $director->event_id === (int) $event->id && $director->role !== 'score-keeper', 404);
        $request->validate(array_fill_keys(['expense_page', 'payment_page', 'clothing_page', 'refund_page'], ['nullable', 'integer', 'min:1', 'max:1000000']));
        // Reuse the canonical read-only report once; never synchronize system expense rows here.
        $data = $this->reportData($event, false);
        $row = $data['recon']->firstWhere('convenor.id', $director->id);
        abort_unless($row, 404);
        $payments = \App\Domain\Finance\Services\EventDirectorReconciliation::paymentsForDirector(
            $data['convenors'], $data['reimbursementPayments'], $director)->sortByDesc('id')->values();
        $expenses = $data['expenses']->reject(fn ($expense) => in_array($expense->expense_type, ['payfast', 'cape_tennis_fee'], true))
            ->where('paid_by_convenor_id', $director->id)->sortByDesc('id')->values();
        $regions = $data['convenorPayoutProjection']['cards']->get($director->id)['regions'] ?? collect();
        $regionalReports = $data['clothingReconciliation']->filter(fn ($region) => $regions->contains('region_id', $region['scope']->region_id))->values();
        $settlements = $regionalReports->flatMap(fn ($region) => $region['entries']->map(fn ($entry) => [
            'region' => $region['scope'], 'entry' => $entry,
        ]))->sortByDesc(fn ($record) => $record['entry']->id)->values();
        $refunds = $regionalReports->flatMap(fn ($region) => $region['refunds']->map(fn ($refund) => [
            'region' => $region['scope'], 'refund' => $refund,
        ]))->sortByDesc(fn ($record) => $record['refund']->id)->values();
        $paginate = function ($items, string $name) use ($request) {
            $page = min(max(1, (int) $request->query($name, 1)), max(1, (int) ceil($items->count() / 10)));
            return (new \Illuminate\Pagination\LengthAwarePaginator($items->forPage($page, 10)->values(), $items->count(), 10, $page,
                ['path' => $request->url(), 'pageName' => $name]))->appends($request->query());
        };
        return response()->view('backend.event.director-finance-breakdown', [
            'event' => $event, 'director' => $row['convenor'], 'row' => $row,
            'netRegistrationIncome' => $data['netRegistrationIncome'], 'totalExpenses' => $data['totalExpenses'], 'netProfit' => $data['netProfit'],
            'expenseHistory' => $paginate($expenses, 'expense_page'), 'paymentHistory' => $paginate($payments, 'payment_page'),
            'regionalReports' => $regionalReports, 'supplierCosts' => $data['supplierCosts'],
            'allocationSources' => $data['allocationSources'],
            'clothingHistory' => $paginate($settlements, 'clothing_page'), 'clothingRefundHistory' => $paginate($refunds, 'refund_page'),
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    protected function reportData(Event $event, bool $syncSystemExpenses = false): array
    {
        // Registration income and transaction rows come from the same canonical
        // event ledger used by the super-admin finance and transaction pages.
        $feePerEntry = (float) $event->cape_tennis_fee;
        $isTeamEvent = $event->isTeam();

        $ledgerData = $this->ledger->buildForEvent($event);
        $paymentRows = $ledgerData['paymentRows'];
        $refundRows = $ledgerData['refundRows'];
        $ledgerTotals = $ledgerData['totals'];
        $eventTransactions = $paymentRows
            ->merge($refundRows)
            ->sortByDesc('created_at')
            ->values();

        $totalGross = $ledgerTotals['registration_received'];
        $registrationReceived = $ledgerTotals['registration_received'];
        $clothingReceived = $ledgerTotals['clothing_received'];
        $clothingNet = $ledgerTotals['clothing_net'];
        $totalPayfastFees = abs($paymentRows->whereIn('type', ['payment', 'admin_entry_fee'])->sum('fee'));
        $totalCapeTennisFees = abs($ledgerTotals['cape_fees']);
        $netRegistrationIncome = $ledgerTotals['registration_net'];
        $registrationRefundImpact = round($netRegistrationIncome - ($totalGross - $totalPayfastFees - $totalCapeTennisFees), 2);
        $entryRows = $paymentRows->whereIn('type', ['payment', 'admin_entry_fee']);
        $totalEntries = $entryRows->sum(fn ($row) => $row->entryCount ?? 1);
        $entrySummary = app(\App\Domain\Finance\Services\EventEntrySummary::class)->build($event);

        $receiptReport = app(EventFinanceReceiptReport::class)->build($event, $eventTransactions);
        $clothingReceipts = $receiptReport['clothing'];
        $registrationReceipts = $receiptReport['registrations'];
        $clothingReconciliation = app(\App\Domain\Finance\Services\RegionalClothingSettlementService::class)->report($event, $eventTransactions);

        $incomeItems      = $event->incomeItems()->get();
        $totalIncomeItems = $incomeItems->sum(fn($i) => $i->calculatedTotal());
        // Registration profit excludes regional clothing funds and other event income.
        $grandTotalIncome = $netRegistrationIncome;

        // ── Convenors (Hoof first, then Hulp, then others) ───────────────
        $convenors = $event->convenors()
            ->with('user')
            ->orderByRaw("CASE role WHEN 'hoof' THEN 1 WHEN 'hulp' THEN 2 WHEN 'admin' THEN 3 ELSE 4 END")
            ->get();

        // Auto-sync (create or update) PayFast and Cape Tennis Fee rows
        if ($syncSystemExpenses && ! $event->expenses_finalized_at) {
            DB::transaction(function () use ($event, $totalPayfastFees, $totalCapeTennisFees, $totalEntries, $feePerEntry) {
                $lockedEvent = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
                $event->expenses_finalized_at = $lockedEvent->expenses_finalized_at;
                if (! $lockedEvent->expenses_finalized_at) {
                    $systemExpenses = $lockedEvent->expenses()->whereIn('expense_type', ['payfast', 'cape_tennis_fee'])->get();
                    $this->autoSyncSystemExpenses($lockedEvent, $totalPayfastFees, $totalCapeTennisFees, $systemExpenses, $totalEntries, $feePerEntry);
                }
            });
        }

        // Refresh after potential sync
        $expenses = EventExpense::where('event_id', $event->id)
            ->with(['paidByConvenor.user', 'approvedByUser', 'reimbursedByUser'])
            ->orderByDesc('created_at')
            ->get();

        $expenseTypes = $this->expenseTypes();

        // ── Split: system fee rows vs. operational expense rows ───────────
        // System fees (payfast, cape_tennis_fee) are already deducted from gross income
        // in $grandTotalIncome. They must NOT be double-counted in $totalExpenses.
        $systemTypes         = ['payfast', 'cape_tennis_fee'];
        $operationalExpenses = $expenses->reject(fn($e) => in_array($e->expense_type, $systemTypes));
        $systemExpenseRows   = $expenses->filter(fn($e) => in_array($e->expense_type, $systemTypes));

        // Group operational expenses by paying convenor for per-convenor sections
        $expensesByConvenor = $operationalExpenses->groupBy('paid_by_convenor_id');

        // Group operational expenses by type (for summary accordion)
        $expensesByType = $operationalExpenses->groupBy('expense_type');

        // Totals use operational expenses only — system fees are income deductions, not expenses
        $totalExpenses        = $operationalExpenses->sum(fn($e) => $e->calculatedAmount());
        $totalSystemFees      = round($totalPayfastFees + $totalCapeTennisFees, 2);
        $totalBudget          = $operationalExpenses->whereNotNull('budget_amount')->sum('budget_amount');
        $pendingReimbursement = $operationalExpenses->whereNotNull('paid_by_convenor_id')->whereNull('reimbursed_at')->count();

        // Net profit: grandTotalIncome is already net of system fees;
        // subtract only operational expenses to avoid double-counting.
        $netProfit = $grandTotalIncome - $totalExpenses;

        // ── Per-convenor totals for reconciliation (operational only) ─────
        $reimbursementPayments = \App\Domain\Finance\Services\EventDirectorReconciliation::paymentsForEvent($event);
        $allocationSources = \Illuminate\Support\Facades\Schema::hasTable('director_payment_clothing_allocations')
            ? \App\Models\DirectorPaymentClothingAllocation::where('event_id', $event->id)
                ->whereIn('registration_adjustment_id', $reimbursementPayments->pluck('id'))
                ->whereIn('source_payout_id', $reimbursementPayments->pluck('id'))
                ->get(['id', 'event_id', 'registration_adjustment_id', 'source_payout_id', 'recipient_user_id', 'amount_cents'])->keyBy('registration_adjustment_id')
            : collect();
        $recon = \App\Domain\Finance\Services\EventDirectorReconciliation::build($convenors, $operationalExpenses, $reimbursementPayments, $netProfit);
        $convenorPayoutProjection = app(\App\Domain\Finance\Services\ConvenorPayoutProjection::class)
            ->build($event, $recon, $clothingReconciliation);
        $supplierCosts = app(\App\Domain\Finance\Services\ClothingSupplierCosts::class)->report($event);
        $profitAllocationSummary = \App\Domain\Finance\Services\EventProfitAllocation::summary($convenors, $netProfit);

        // Budget cap warning threshold (90%) — based on operational expenses only
        $budgetCapWarning = $event->budget_cap
            ? ($totalExpenses / $event->budget_cap) >= 0.9
            : false;

        // All expense types including system types (for the manage-types modal)
        $allExpenseTypes = ExpenseType::ordered()->get();

        // ── Venue convenors for this event ────────────────────────────────
        $venueConvenors = $event->venueConvenors()->get();

        // ── Per-venue entry counts (via draws linked to this event) ──────
        // draws → draw_venues → venues, entries counted from category_event_registrations
        $venueEntrySummary = Venue::query()
            ->join('draw_venues', 'draw_venues.venue_id', '=', 'venues.id')
            ->join('draws', 'draws.id', '=', 'draw_venues.draw_id')
            ->join('category_events', 'category_events.id', '=', 'draws.category_event_id')
            ->join('category_event_registrations', 'category_event_registrations.category_event_id', '=', 'category_events.id')
            ->where('draws.event_id', $event->id)
            ->select(
                'venues.id',
                'venues.name',
                DB::raw('COUNT(DISTINCT category_event_registrations.registration_id) as entry_count')
            )
            ->groupBy('venues.id', 'venues.name')
            ->orderBy('venues.name')
            ->get();

        $directorSettlementPreviews = auth()->user()?->hasRole('super-user')
            ? app(\App\Domain\Finance\Services\EventDirectorNetSettlementService::class)->previews($event) : [];

        return compact(
            'supplierCosts',
            'profitAllocationSummary',
            'directorSettlementPreviews',
            'event',
            'eventTransactions',
            'totalGross',
            'registrationReceived',
            'clothingReceived',
            'clothingNet',
            'totalPayfastFees',
            'totalCapeTennisFees',
            'totalEntries',
            'entrySummary',
            'feePerEntry',
            'netRegistrationIncome',
            'registrationRefundImpact',
            'clothingReceipts',
            'registrationReceipts',
            'clothingReconciliation',
            'incomeItems',
            'totalIncomeItems',
            'grandTotalIncome',
            'convenors',
            'expenses',
            'expenseTypes',
            'allExpenseTypes',
            'expensesByConvenor',
            'expensesByType',
            'totalExpenses',
            'totalSystemFees',
            'totalBudget',
            'pendingReimbursement',
            'recon',
            'convenorPayoutProjection',
            'reimbursementPayments',
            'allocationSources',
            'budgetCapWarning',
            'netProfit',
            'venueEntrySummary',
            'venueConvenors'
        );

    }

    public function downloadReport(Event $event)
    {
        $this->authorize('event-finance.view', $event);
        return $this->reportPdf($event)->download($this->reportFilename($event))
            ->header('Cache-Control', 'private, no-store');
    }

    public function emailReport(Request $request, Event $event)
    {
        $this->authorize('event-finance.view', $event);
        $input = $request->validate(['recipient' => ['required', 'email:rfc', 'max:254'], 'request_key' => ['required', 'uuid']]);
        $result = app(\App\Services\EventFinanceReportDelivery::class)->queue(
            $event, $request->user(), strtolower(trim($input['recipient'])), $input['request_key'],
            fn () => $this->reportPdf($event)->output(), $this->reportFilename($event)
        );
        return response()->json($result + ['next_request_key' => (string) \Illuminate\Support\Str::uuid()], $result['failed'] ? 503 : 200);
    }

    private function reportPdf(Event $event): \Barryvdh\DomPDF\PDF
    {
        return \Barryvdh\DomPDF\Facade\Pdf::loadView('backend.event.pdf.finance-breakdown', $this->reportData($event))
            ->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
    }

    private function reportFilename(Event $event): string
    {
        return 'income-expense-breakdown-'.$event->id.'.pdf';
    }

    /* ------------------------------------------------------------------ */
    /*  EXPENSES – CRUD                                                    */
    /* ------------------------------------------------------------------ */

    public function finalizeExpenses(Request $request, Event $event, EventExpenseFinalizationService $service)
    {
        abort_unless($request->user()->hasRole('super-user'), 403);
        $validated = $request->validate(['confirmed' => 'accepted', 'version' => 'required|string|size:64']);
        $service->finalize($event, $request->user(), $validated['version']);

        return redirect()->route('admin.events.finances', ['event' => $event, 'tab' => 'expenses'])
            ->with('success', 'Payout completion confirmed and expenses locked.');
    }

    public function storeExpense(Request $request, Event $event)
    {
        $this->authorize('event-finance.manage', $event);

        $validated = $request->validate([
            'expense_type'            => 'required|string|max:50',
            'paid_by_convenor_ids'    => 'nullable|array',
            'paid_by_convenor_ids.*'  => ['integer', \Illuminate\Validation\Rule::exists('event_convenors', 'id')->where('event_id', $event->id)],
            'paid_by_convenor_id'     => ['nullable', \Illuminate\Validation\Rule::exists('event_convenors', 'id')->where('event_id', $event->id)],
            'convenor_name'           => 'nullable|string|max:100',
            'description'             => 'nullable|string|max:255',
            'recipient_name'          => 'nullable|string|max:150',
            'amount'                  => 'required|numeric|min:0',
            'quantity'                => 'nullable|numeric|min:0',
            'unit_price'              => 'nullable|numeric|min:0',
            'budget_amount'           => 'nullable|numeric|min:0',
            'date'                    => 'nullable|date',
            'receipt'                 => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        // Compute amount from qty × unit_price when both provided
        $amount = $this->resolveAmount($validated);

        $base = [
            'event_id'             => $event->id,
            'expense_type'         => $validated['expense_type'],
            'convenor_name'        => $validated['convenor_name'] ?? null,
            'description'          => $validated['description'] ?? null,
            'recipient_name'       => $validated['recipient_name'] ?? null,
            'amount'               => $amount,
            'quantity'             => $validated['quantity'] ?? null,
            'unit_price'           => $validated['unit_price'] ?? null,
            'budget_amount'        => $validated['budget_amount'] ?? null,
            'date'                 => $validated['date'] ?? now(),
        ];

        // Multi-director mode: create one expense per selected director
        $convenorIds = ($validated['paid_by_convenor_ids'] ?? []) ?: [$validated['paid_by_convenor_id'] ?? null];
        DB::transaction(function () use ($event, $request, $base, $convenorIds) {
            $lockedEvent = Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            EventExpenseFinalizationService::ensureOpen($lockedEvent);
            $base['receipt_path'] = $request->file('receipt')?->store("event_receipts/{$event->id}", 'public');
            foreach ($convenorIds as $convenorId) {
                EventExpense::create(array_merge($base, ['paid_by_convenor_id' => $convenorId]));
            }
        });
        $count = count($convenorIds);
        $msg = $count === 1 ? 'Expense added successfully.' : "{$count} expenses added successfully.";

        return $request->wantsJson()
            ? response()->json(['message' => $msg])
            : back()->with('success', $msg);
    }

    public function updateExpense(Request $request, EventExpense $expense)
    {
        $this->authorize('event-finance.expense', $expense);

        $validated = $request->validate([
            'expense_type'          => 'required|string|max:50',
            'paid_by_convenor_id'   => ['nullable', \Illuminate\Validation\Rule::exists('event_convenors', 'id')->where('event_id', $expense->event_id)],
            'convenor_name'         => 'nullable|string|max:100',
            'description'           => 'nullable|string|max:255',
            'recipient_name'        => 'nullable|string|max:150',
            'amount'                => 'required|numeric|min:0',
            'quantity'              => 'nullable|numeric|min:0',
            'unit_price'            => 'nullable|numeric|min:0',
            'budget_amount'         => 'nullable|numeric|min:0',
            'date'                  => 'nullable|date',
            'receipt'               => 'nullable|file|mimes:jpg,jpeg,png,pdf|max:5120',
        ]);

        $amount = $this->resolveAmount($validated);

        $updates = array_merge($validated, ['amount' => $amount]);
        unset($updates['receipt']);

        $oldReceipt = DB::transaction(function () use ($expense, $updates, $request) {
            $event = Event::whereKey($expense->event_id)->lockForUpdate()->firstOrFail();
            EventExpenseFinalizationService::ensureOpen($event);
            $current = EventExpense::where('event_id', $event->id)->lockForUpdate()->findOrFail($expense->id);
            $current->update($updates);
            $receipt = $request->file('receipt');
            if ($receipt) {
                $oldReceipt = $current->receipt_path;
                $current->update(['receipt_path' => $receipt->store("event_receipts/{$event->id}", 'public')]);

                return $oldReceipt;
            }

            return null;
        });
        $this->deleteUnusedExpenseReceipt($oldReceipt);

        return $request->wantsJson()
            ? response()->json(['message' => 'Expense updated successfully.'])
            : back()->with('success', 'Expense updated successfully.');
    }

    public function destroyExpense(EventExpense $expense)
    {
        $this->authorize('event-finance.expense', $expense);

        $receiptPath = DB::transaction(function () use ($expense) {
            Event::whereKey($expense->event_id)->lockForUpdate()->firstOrFail();
            $current = EventExpense::where('event_id', $expense->event_id)->lockForUpdate()->findOrFail($expense->id);
            $current->delete();

            return $current->receipt_path;
        });
        $this->deleteUnusedExpenseReceipt($receiptPath);

        if (request()->wantsJson()) {
            return response()->json(['message' => 'Expense deleted.']);
        }

        return back()->with('success', 'Expense deleted.');
    }

    private function deleteUnusedExpenseReceipt(?string $receiptPath): void
    {
        if ($receiptPath && ! EventExpense::where('receipt_path', $receiptPath)->exists()) {
            Storage::disk('public')->delete($receiptPath);
        }
    }

    /* ------------------------------------------------------------------ */
    /*  EXPENSES – REIMBURSEMENT                               */
    /* ------------------------------------------------------------------ */

    public function reimburseExpense(EventExpense $expense)
    {
        $this->authorize('event-finance.expense', $expense);

        app(\App\Domain\Finance\Services\EventExpenseReimbursementService::class)->reimburseWholeExpense($expense, Auth::user());

        return request()->wantsJson()
            ? response()->json(['message' => 'Reimbursement marked.'])
            : back()->with('success', 'Reimbursement marked.');
    }

    /* ------------------------------------------------------------------ */
    /*  INCOME ITEMS – CRUD                                                */
    /* ------------------------------------------------------------------ */

    public function storeIncomeItem(Request $request, Event $event)
    {
        $this->authorize('event-finance.manage', $event);

        $validated = $request->validate([
            'label'      => 'required|string|max:255',
            'quantity'   => 'nullable|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'total'      => 'nullable|numeric|min:0',
            'source'     => 'nullable|string|max:255',
            'date'       => 'nullable|date',
        ]);

        $total = ($validated['quantity'] ?? null) !== null && ($validated['unit_price'] ?? null) !== null
            ? (float) $validated['quantity'] * (float) $validated['unit_price']
            : (float) ($validated['total'] ?? 0);

        EventIncomeItem::create([
            'event_id'   => $event->id,
            'label'      => $validated['label'],
            'quantity'   => $validated['quantity'] ?? null,
            'unit_price' => $validated['unit_price'] ?? null,
            'total'      => $total,
            'source'     => $validated['source'] ?? null,
            'date'       => $validated['date'] ?? null,
        ]);

        return $request->wantsJson()
            ? response()->json(['message' => 'Income item added.'])
            : back()->with('success', 'Income item added.');
    }

    public function updateIncomeItem(Request $request, EventIncomeItem $item)
    {
        $this->authorize('event-finance.income', $item);

        $validated = $request->validate([
            'label'      => 'required|string|max:255',
            'quantity'   => 'nullable|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'total'      => 'nullable|numeric|min:0',
            'source'     => 'nullable|string|max:255',
            'date'       => 'nullable|date',
        ]);

        $total = ($validated['quantity'] ?? null) !== null && ($validated['unit_price'] ?? null) !== null
            ? (float) $validated['quantity'] * (float) $validated['unit_price']
            : (float) ($validated['total'] ?? $item->total);

        $item->update(array_merge($validated, ['total' => $total]));

        return $request->wantsJson()
            ? response()->json(['message' => 'Income item updated.'])
            : back()->with('success', 'Income item updated.');
    }

    public function destroyIncomeItem(EventIncomeItem $item)
    {
        $this->authorize('event-finance.income', $item);

        $item->delete();

        return request()->wantsJson()
            ? response()->json(['message' => 'Income item deleted.'])
            : back()->with('success', 'Income item deleted.');
    }

    /* ------------------------------------------------------------------ */
    /*  PRIVATE HELPERS                                                    */
    /* ------------------------------------------------------------------ */

    private function expenseTypes(): array
    {
        return ExpenseType::asOptions();
    }

    /**
     * If qty × unit_price are both provided, override the submitted amount.
     */
    private function resolveAmount(array $validated): float
    {
        if (
            !empty($validated['quantity']) &&
            !empty($validated['unit_price'])
        ) {
            return (float) $validated['quantity'] * (float) $validated['unit_price'];
        }

        return (float) $validated['amount'];
    }

    /**
     * Auto-create or update system expense rows for PayFast fees and Cape Tennis fees
     * derived from actual transaction data. Rows are updated whenever the live totals
     * change (e.g. after new registrations come in).
     *
     * Quantity and unit_price are stored so the "Quantity × Price" column renders
     * meaningful data rather than dashes:
     *   - Cape Tennis fee: entries × fee_per_entry
     *   - PayFast fee:     entries × avg_payfast_fee_per_entry (percentage-based, so this
     *                      is an effective/average rate — not a fixed tariff)
     */
    private function autoSyncSystemExpenses(
        Event $event,
        float $totalPayfastFees,
        float $totalCapeTennisFees,
        $expenses,
        int   $totalEntries = 0,
        float $feePerEntry  = 0.0
    ): void {
        $payfastRow = $expenses->where('expense_type', 'payfast')->first();
        $ctRow      = $expenses->where('expense_type', 'cape_tennis_fee')->first();

        $payfastAmount = abs($totalPayfastFees);

        // Average PayFast fee per entry (percentage-based, so this is effective/average)
        $payfastUnitPrice = ($totalEntries > 0) ? round($payfastAmount / $totalEntries, 4) : 0.0;

        if ($payfastAmount > 0 || $payfastRow) {
            $payfastData = [
                'description'  => 'PayFast fees (auto-synced)',
                'amount'       => $payfastAmount,
                'quantity'     => $totalEntries ?: null,
                'unit_price'   => $payfastUnitPrice ?: null,
            ];
            if (!$payfastRow) {
                EventExpense::create(array_merge($payfastData, [
                    'event_id'     => $event->id,
                    'expense_type' => 'payfast',
                    'date'         => now(),
                ]));
            } elseif (
                (float) $payfastRow->amount    !== $payfastAmount       ||
                (int)   $payfastRow->quantity  !== $totalEntries        ||
                (float) $payfastRow->unit_price !== $payfastUnitPrice
            ) {
                $payfastRow->update($payfastData);
            }
        }

        if ($totalCapeTennisFees > 0 || $ctRow) {
            $ctData = [
                'description'  => 'Cape Tennis fee (auto-synced)',
                'amount'       => $totalCapeTennisFees,
                'quantity'     => $totalEntries ?: null,
                'unit_price'   => $feePerEntry ?: null,
            ];
            if (!$ctRow) {
                EventExpense::create(array_merge($ctData, [
                    'event_id'     => $event->id,
                    'expense_type' => 'cape_tennis_fee',
                    'date'         => now(),
                ]));
            } elseif (
                (float) $ctRow->amount    !== $totalCapeTennisFees ||
                (int)   $ctRow->quantity  !== $totalEntries        ||
                (float) $ctRow->unit_price !== $feePerEntry
            ) {
                $ctRow->update($ctData);
            }
        }
    }

    /* ------------------------------------------------------------------ */
    /*  CONVENORS – CRUD (per event, called from finance page)             */
    /* ------------------------------------------------------------------ */

    public function storeConvenor(Request $request, Event $event)
    {
        $this->authorize('event-finance.convenor', $event);

        $request->validate([
            'user_ids'         => 'required|array|min:1',
            'user_ids.*'       => 'integer|exists:users,id',
            'role'             => 'nullable|string|max:20',
            'profit_share_pct' => 'nullable|numeric|decimal:0,2|min:0|max:100',
            'starts_at'        => 'nullable|date',
            'expires_at'       => 'nullable|date|after_or_equal:starts_at',
        ]);

        $role            = $request->input('role', 'hulp');
        $profitSharePct  = $request->input('profit_share_pct');
        $startsAt        = $request->input('starts_at');
        $expiresAt       = $request->input('expires_at');

        $added    = 0;
        $skipped  = 0;
        $created  = [];

        DB::transaction(function () use ($request, $event, $role, $profitSharePct, $startsAt, $expiresAt, &$added, &$skipped, &$created) {
        Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
        $shareService = app(\App\Domain\Finance\Services\EventDirectorProfitShares::class);
        $shareService->requireTransactionalTables();
        $sharesBefore = $shareService->state($event);
        foreach ($request->input('user_ids') as $userId) {
            $exists = EventConvenor::where('event_id', $event->id)
                ->where('user_id', $userId)
                ->exists();

            if ($exists) {
                $skipped++;
                continue;
            }

            $convenor = EventConvenor::create([
                'event_id'         => $event->id,
                'user_id'          => $userId,
                'role'             => $role,
                'profit_share_pct' => $profitSharePct ?? null,
                'starts_at'        => $startsAt ?? null,
                'expires_at'       => $expiresAt ?? null,
            ]);

            $convenor->load('user');
            $created[] = [
                'id'          => $convenor->id,
                'user_name'   => $convenor->user->name ?? 'Unknown',
                'role'        => $convenor->role,
                'destroy_url' => route('admin.events.finances.convenor.destroy', $convenor),
            ];
            $added++;
        }

        $shareService->auditChange($event, $request->user(), $sharesBefore);
        });
        $message = $added === 1 ? '1 event director added.' : "{$added} event directors added.";
        if ($skipped > 0) {
            $message .= " {$skipped} skipped (already assigned).";
        }

        if ($added === 0) {
            if ($request->wantsJson()) {
                return response()->json(['message' => $message], 422);
            }
            return back()->with('error', $message);
        }

        return $request->wantsJson()
            ? response()->json(['message' => $message, 'convenors' => $created])
            : back()->with('success', $message);
    }

    public function updateConvenor(Request $request, EventConvenor $convenor)
    {
        $convenor->load('event');
        $this->authorize('event-finance.convenor', $convenor->event);

        $validated = $request->validate([
            'role'             => 'nullable|string|max:20',
            'profit_share_pct' => 'nullable|numeric|decimal:0,2|min:0|max:100',
            'starts_at'        => 'nullable|date',
            'expires_at'       => 'nullable|date|after_or_equal:starts_at',
        ]);

        DB::transaction(function () use ($convenor, $validated, $request) {
        Event::whereKey($convenor->event_id)->lockForUpdate()->firstOrFail();
        $convenor = EventConvenor::whereKey($convenor->id)->lockForUpdate()->firstOrFail();
        $shareService = app(\App\Domain\Finance\Services\EventDirectorProfitShares::class);
        $shareService->requireTransactionalTables();
        $sharesBefore = $shareService->state($convenor->event);
        $convenor->update([
            'role'             => $validated['role'] ?? $convenor->role,
            'profit_share_pct' => array_key_exists('profit_share_pct', $validated)
                                    ? $validated['profit_share_pct']
                                    : $convenor->profit_share_pct,
            'starts_at'        => $validated['starts_at'] ?? null,
            'expires_at'       => $validated['expires_at'] ?? null,
        ]);

        $shareService->auditChange($convenor->event, $request->user(), $sharesBefore);
        });

        return $request->wantsJson()
            ? response()->json(['message' => 'Convenor updated.'])
            : back()->with('success', 'Convenor updated.');
    }

    public function destroyConvenor(EventConvenor $convenor)
    {
        $convenor->load('event');
        $this->authorize('event-finance.convenor', $convenor->event);

        $id = $convenor->id;
        DB::transaction(function () use ($convenor) {
            Event::whereKey($convenor->event_id)->lockForUpdate()->firstOrFail();
            $shares = app(\App\Domain\Finance\Services\EventDirectorProfitShares::class);
            $shares->requireTransactionalTables();
            $before = $shares->state($convenor->event);
            EventConvenor::whereKey($convenor->id)->lockForUpdate()->firstOrFail()->delete();
            $shares->auditChange($convenor->event, auth()->user(), $before);
        });

        return request()->wantsJson()
            ? response()->json(['message' => 'Convenor removed.', 'id' => $id])
            : back()->with('success', 'Convenor removed.');
    }

    /* ------------------------------------------------------------------ */
    /*  VENUE CONVENORS – CRUD                                             */
    /* ------------------------------------------------------------------ */

    public function storeVenueConvenor(Request $request, Event $event)
    {
        $this->authorize('event-finance.convenor', $event);
        $batch = $request->exists('names');
        $normalize = static fn ($name) => is_string($name) ? trim(preg_replace('/\s+/u', ' ', $name)) : $name;
        if ($batch && is_array($request->input('names'))) {
            $request->merge(['names' => array_map($normalize, $request->input('names'))]);
        } elseif (! $batch) {
            $request->merge(['name' => $normalize($request->input('name'))]);
        }
        $validated = $request->validate($batch ? [
            'names' => ['required', 'array', 'min:1', 'max:50'],
            'names.*' => ['required', 'string', 'max:150'],
        ] : ['name' => ['required', 'string', 'max:150']], [], ['names' => 'convenor names', 'names.*' => 'convenor name']);
        $names = $batch ? $validated['names'] : [$validated['name']];
        $result = DB::transaction(function () use ($event, $names, $normalize) {
            Event::whereKey($event->id)->lockForUpdate()->firstOrFail();
            $existing = EventVenueConvenor::where('event_id', $event->id)->get()
                ->keyBy(fn ($convenor) => mb_strtolower($normalize($convenor->name)));
            $rows = collect();
            $added = 0;
            foreach ($names as $name) {
                $key = mb_strtolower($name);
                $convenor = $existing->get($key);
                if (! $convenor) {
                    $convenor = EventVenueConvenor::create(['event_id' => $event->id, 'name' => $name]);
                    $existing->put($key, $convenor);
                    $added++;
                }
                $rows->put($convenor->id, $convenor);
            }

            return ['added' => $added, 'rows' => $rows->values(), 'skipped' => count($names) - $added];
        });

        if (! $batch && ! $result['added']) {
            $message = 'A venue convenor with that name already exists for this event.';
            return $request->wantsJson()
                ? response()->json(['message' => $message], 422)
                : back()->with('error', $message);
        }
        $rows = $result['rows']->map(fn ($convenor) => [
            'id' => $convenor->id, 'name' => $convenor->name,
            'destroy_url' => route('admin.events.finances.venue-convenor.destroy', $convenor),
        ])->all();
        $message = $batch ? $result['added'].' venue convenor'.($result['added'] === 1 ? '' : 's').' added.' : 'Venue convenor added.';
        if ($batch && $result['skipped']) {
            $message .= ' '.$result['skipped'].' already listed.';
        }

        return $request->wantsJson()
            ? response()->json([
                'message'       => $message,
                'venueConvenor' => $rows[0],
                'venueConvenors' => $rows,
                'added' => $result['added'], 'skipped' => $result['skipped'],
            ])
            : back()->with('success', $message);
    }

    public function destroyVenueConvenor(EventVenueConvenor $venueConvenor)
    {
        $venueConvenor->load('event');
        $this->authorize('event-finance.convenor', $venueConvenor->event);

        $id   = $venueConvenor->id;
        $name = $venueConvenor->name;
        $venueConvenor->delete();

        return request()->wantsJson()
            ? response()->json(['message' => "Venue convenor \"{$name}\" removed.", 'id' => $id])
            : back()->with('success', "Venue convenor \"{$name}\" removed.");
    }
}

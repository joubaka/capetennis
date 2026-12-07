<?php

namespace App\Http\Controllers\Backend;

use App\Domain\Finance\Services\{DirectorPaymentClothingAllocationService, FinancialLedgerService};
use App\Http\Controllers\Controller;
use App\Models\{Event, EventPayout};
use Illuminate\Http\Request;

final class DirectorPaymentClothingAllocationController extends Controller
{
    public function show(Request $request, Event $event, EventPayout $payout, DirectorPaymentClothingAllocationService $service)
    {
        $this->authorize('event-finance.manage', $event);
        try { $review = $service->reviewSource($event, $payout, $request->user()); }
        catch (\Illuminate\Validation\ValidationException $exception) {
            return redirect()->route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation'])->withErrors($exception->errors());
        }
        return view('backend.event.director-clothing-allocation', compact('event', 'payout', 'review'));
    }

    public function preview(Request $request, Event $event, EventPayout $payout, DirectorPaymentClothingAllocationService $service)
    {
        $this->authorize('event-finance.manage', $event);
        try { $review = $service->preview($event, $payout, $request->user(), $request->all()); }
        catch (\Illuminate\Validation\ValidationException $exception) {
            return redirect()->route('admin.events.director-clothing-allocations.show', [$event, $payout])
                ->withErrors($exception->errors())->withInput($request->only('amount', 'event_region_id', 'actual_paid_on'));
        }
        return view('backend.event.director-clothing-allocation', compact('event', 'payout', 'review'));
    }

    public function store(Request $request, Event $event, EventPayout $payout, FinancialLedgerService $ledger)
    {
        $this->authorize('event-finance.manage', $event);
        try {
            $ledger->allocateDirectorPaymentToClothing($event, $payout, $request->user(), $request->all());
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return redirect()->route('admin.events.director-clothing-allocations.show', [$event, $payout])->withErrors($exception->errors());
        }
        return redirect()->to(route('admin.events.finances', ['event' => $event, 'tab' => 'reconciliation']).'#director-payment-records')
            ->with('success', 'Existing payment allocated to clothing. No new payment or transfer was made.');
    }
}

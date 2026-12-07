<?php
namespace App\Http\Controllers\Backend;

use App\Domain\Finance\Services\ClothingSupplierCosts;
use App\Http\Controllers\Controller;
use App\Models\{ClothingSupplierInvoice, Event};
use Illuminate\Http\Request;

class ClothingSupplierCostController extends Controller
{
    public function history(Event $event, \App\Models\EventRegion $region, ClothingSupplierCosts $costs)
    {
        $this->authorize('event-finance.view', $event);
        abort_unless($costs->available() && (int) $region->event_id === (int) $event->id, 404);
        return view('backend.event.supplier-history', ['event' => $event, 'region' => $region,
            'invoices' => ClothingSupplierInvoice::with(['payment', 'reversal', 'recorder'])->where('event_id', $event->id)
                ->where('event_region_id', $region->id)->orderByDesc('id')->paginate(50)]);
    }
    public function store(Request $request, Event $event, \App\Domain\Finance\Services\FinancialLedgerService $ledger)
    {
        $ledger->recordClothingSupplierInvoice($event, $request->user(), $request->all());
        return $this->back($event);
    }
    public function pay(Request $request, Event $event, ClothingSupplierInvoice $invoice, \App\Domain\Finance\Services\FinancialLedgerService $ledger)
    {
        $ledger->recordClothingSupplierPayment($event, $invoice, $request->user(), $request->all());
        return $this->back($event);
    }
    public function reverse(Request $request, Event $event, ClothingSupplierInvoice $invoice, \App\Domain\Finance\Services\FinancialLedgerService $ledger)
    {
        $ledger->reverseClothingSupplierInvoice($event, $invoice, $request->user(), $request->all());
        return $this->back($event);
    }
    private function back(Event $event)
    {
        return redirect()->to(route('admin.events.finances', ['event' => $event, 'tab' => 'clothing']).'#clothing-supplier-costs')->with('success', 'Clothing supplier evidence recorded. No money was transferred.');
    }
}

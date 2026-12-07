<?php
namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Domain\Finance\Services\EventDirectorProfitShares;
use Illuminate\Http\Request;

class EventDirectorProfitShareController extends Controller
{
    public function store(Request $request, Event $event, \App\Domain\Finance\Services\FinancialLedgerService $ledger)
    {
        try {
            $ledger->configureDirectorProfitShares($event, $request->user(), $request->all());
        } catch (\Illuminate\Validation\ValidationException $exception) {
            throw $exception->redirectTo(route('admin.events.settings', $event).'#settings-access');
        }
        return redirect()->to(route('admin.events.settings', $event).'#settings-access')->with('success', 'Director profit shares saved.');
    }
}

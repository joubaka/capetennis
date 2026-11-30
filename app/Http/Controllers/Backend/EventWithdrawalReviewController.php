<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\EventWithdrawalReviewService;
use Illuminate\Http\Request;

class EventWithdrawalReviewController extends Controller
{
    public function index(Request $request, Event $event, EventWithdrawalReviewService $service)
    {
        abort_unless($service->canReview($request->user(), $event), 403);
        $history = $request->boolean('history');
        return response()->view('backend.event.withdrawal-review', [
            'event' => $event, 'history' => $history, ...$service->review($event, $request->user(), $history),
        ])->header('Cache-Control', 'no-store');
    }

    public function acknowledge(Request $request, Event $event, EventWithdrawalReviewService $service)
    {
        abort_unless($service->canReview($request->user(), $event), 403);
        $data = $request->validate(['snapshot' => 'required|string|max:30000']);
        $service->acknowledge($event, $request->user(), $data['snapshot']);
        return redirect()->route('admin.events.overview', $event)
            ->with('success', 'The withdrawals shown have been marked as seen for you.');
    }
}

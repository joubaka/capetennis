<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Services\Scheduling\RainDelayService;
use Illuminate\Http\Request;

final class RainDelayController extends Controller
{
    public function show(Request $request, Event $event, RainDelayService $service)
    {
        $this->authorize('event.manage', $event);
        $draws = $event->draws()->orderBy('drawName')->get();
        $venues = $event->venues()->get()->concat($draws->flatMap(fn ($draw) => $draw->venues))->unique('id');
        $applied = session('rain_delay_result');
        if (($applied['event_id'] ?? null) !== (int) $event->id || $request->isMethod('post')) $applied = null;
        $values = $applied['input'] ?? $request->only(['draw_id', 'venue_id', 'date', 'from_time', 'end_time', 'minutes', 'all_draws']);
        $preview = $applied['result'] ?? null;
        if ($request->isMethod('post')) {
            $values = $request->validate([
                'draw_id' => ['required', 'integer'], 'venue_id' => ['required', 'integer'],
                'date' => ['required', 'date_format:Y-m-d'], 'from_time' => ['required', 'date_format:H:i'],
                'end_time' => ['required', 'date_format:H:i'], 'minutes' => ['required', 'integer', 'min:1', 'max:720'],
                'all_draws' => ['sometimes', 'boolean'],
            ]);
            abort_unless($draws->contains('id', (int) $values['draw_id']) && $venues->contains('id', (int) $values['venue_id']), 422, 'Choose a draw and venue belonging to this event.');
            try {
                $preview = $service->preview($event, $values);
            } catch (\InvalidArgumentException $exception) {
                return back()->withInput()->withErrors(['rain_delay' => $exception->getMessage()]);
            }
        }
        return response()->view('backend.schedule.rain-delay', compact('event', 'draws', 'venues', 'values', 'preview', 'applied'))->header('Cache-Control', 'private, no-store');
    }

    public function apply(Request $request, Event $event, RainDelayService $service)
    {
        $this->authorize('event.manage', $event);
        $data = $request->validate(['token' => ['required', 'uuid']]);
        try {
            $result = $service->apply($event, $data['token']);
        } catch (\InvalidArgumentException $exception) {
            return redirect()->route('backend.event-venue-schedule.rain-delay', $event)->withErrors(['rain_delay' => $exception->getMessage()]);
        }
        return redirect()->route('backend.event-venue-schedule.rain-delay', $event)
            ->with('rain_delay_result', ['event_id' => (int) $event->id, 'result' => $result, 'input' => $result['input']])
            ->with('success', count($result['moved']).' matches delayed; '.count($result['unscheduled']).' need rescheduling; '.count($result['future']).' future bookings cleared. Fixtures and results retained. Published times remain unchanged: review and publish updates or hide old times.');
    }
}

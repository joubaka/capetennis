<?php

namespace App\Http\Controllers;

use App\Models\{Event, EventPositionRanking};
use App\Services\Ranking\EventPositionRankingService;
use Illuminate\Http\Request;

class EventPositionRankingController extends Controller
{
    public function __construct(private readonly EventPositionRankingService $rankings) {}

    public function manage(Event $event)
    {
        $this->authorize('create', [EventPositionRanking::class, $event]);
        return view('backend.ranking.event-positions', ['event' => $event, 'ranking' => null,
            'draws' => $this->rankings->eligibleDraws($event), 'lists' => EventPositionRanking::where('event_id', $event->id)->latest('id')->paginate(12)])
            ->with('defaultYear', (int) \Carbon\Carbon::parse($event->start_date ?? now())->year + 1);
    }

    public function edit(Event $event, EventPositionRanking $ranking)
    {
        $this->bound($event, $ranking); $this->authorize('update', $ranking);
        return view('backend.ranking.event-positions', ['event' => $event, 'ranking' => $ranking,
            'draws' => $this->rankings->eligibleDraws($event), 'lists' => collect(), 'defaultYear' => $ranking->year]);
    }

    public function store(Request $request, Event $event)
    {
        $this->authorize('create', [EventPositionRanking::class, $event]);
        $ranking = $this->rankings->save($event, $this->validated($request));
        return redirect()->route('event-position-rankings.edit', [$event, $ranking])->with('success', 'Private ranking saved.');
    }

    public function update(Request $request, Event $event, EventPositionRanking $ranking)
    {
        $this->bound($event, $ranking); $this->authorize('update', $ranking);
        $this->rankings->save($event, $this->validated($request), $ranking);
        return redirect()->route('event-position-rankings.edit', [$event, $ranking])->with('success', 'Saved privately. Review before publishing.');
    }

    public function publication(Request $request, Event $event, EventPositionRanking $ranking)
    {
        $this->bound($event, $ranking); $this->authorize('publish', $ranking);
        $data = $request->validate(['published' => 'required|boolean', 'revision' => 'required|integer|min:1']);
        $this->rankings->publish($ranking, (bool) $data['published'], (int) $data['revision']);
        return redirect()->route('event-position-rankings.edit', [$event, $ranking])->with('success', $data['published'] ? 'Ranking published.' : 'Ranking hidden.');
    }

    public function preview(Event $event, EventPositionRanking $ranking)
    {
        $this->bound($event, $ranking); $this->authorize('view', $ranking);
        return response()->view('frontend.ranking.event-positions', ['ranking' => $ranking, 'payload' => $this->rankings->project($ranking, false), 'preview' => true])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function show(EventPositionRanking $ranking)
    {
        return response()->view('frontend.ranking.event-positions', ['ranking' => $ranking, 'payload' => $this->rankings->project($ranking), 'preview' => false])
            ->header('Cache-Control', 'private, no-store, max-age=0');
    }

    public function live(Request $request, EventPositionRanking $ranking)
    {
        $payload = $this->rankings->project($ranking);
        $etag = '"'.hash('sha256', json_encode($payload)).'"';
        // Publication is rechecked by project() before considering a 304.
        if ($request->header('If-None-Match') === $etag) return response('', 304)->header('ETag', $etag)->header('Cache-Control', 'private, no-store, max-age=0');
        return response()->json($payload)->header('ETag', $etag)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    private function bound(Event $event, EventPositionRanking $ranking): void { abort_unless((int) $ranking->event_id === (int) $event->id, 404); }
    private function validated(Request $request): array
    {
        return $request->validate(['title' => 'required|string|max:160', 'year' => 'required|integer|min:2020|max:2100',
            'draw_ids' => 'required|array|min:1|max:6', 'draw_ids.*' => 'required|integer|min:1|distinct', 'revision' => 'sometimes|integer|min:1']);
    }
}

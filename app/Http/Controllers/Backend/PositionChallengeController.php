<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Services\Draw\PositionChallengeService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PositionChallengeController extends Controller
{
    public function __invoke(Request $request, Draw $draw, PositionChallengeService $service)
    {
        $this->authorize('appendPositionChallenges', $draw);
        $data = $request->validate(['challenge_pairs' => ['required', 'array', 'min:1', 'max:2'],
            'challenge_pairs.*' => ['required', 'integer', 'distinct', Rule::in([2, 4])],
            'revision' => ['required', 'string', 'size:64']]);
        $count = $service->append($draw, $data['challenge_pairs'], $data['revision'], $request->user());
        if ($request->expectsJson()) return response()->json(['success' => true, 'appended' => $count]);
        return redirect()->to(route('backend.draw.roundrobin.show', $draw).'#settings')
            ->with('success', $count ? "Added {$count} challenge matches. Existing results and publication retained. Schedule new matches separately." : 'These challenges are already selected.');
    }
}

<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Services\Draw\{GroupAssignmentService, QualificationDrawService};
use Illuminate\Http\Request;

final class QualificationDrawController extends Controller
{
    public function setup(Draw $draw, QualificationDrawService $service)
    {
        $this->authorize('update', $draw);
        QualificationDrawService::assertIndependent($draw);
        abort_unless($draw->category_event_id && !$draw->isTeamDraw(), 422, 'Choose an individual category draw first.');
        return view('backend.draw.qualification.setup', ['draw' => $draw, 'revision' => $service->setupRevision($draw),
            'entries' => app(GroupAssignmentService::class)->assignable($draw)->with('registration.players')->get()->unique('registration_id')]);
    }

    public function store(Request $request, Draw $draw, QualificationDrawService $service)
    {
        $this->authorize('update', $draw);
        $main = $service->create($draw, $request->all());
        return redirect()->route('backend.draw.roundrobin.show', $main)->with('success', 'Linked qualification and main draws saved privately. Review scoring and schedule each stage.');
    }

    public function review(Draw $draw, QualificationDrawService $service)
    {
        $this->authorize('view', $draw);
        $review = $service->review($draw);
        $this->authorize('view', $review['source']);
        $this->authorize('view', $review['main']);
        return view('backend.draw.qualification.review', ['draw' => $draw] + $review);
    }

    public function confirm(Request $request, Draw $draw, QualificationDrawService $service)
    {
        $data = $request->validate(['revision' => 'required|string|size:64', 'confirm_qualification' => 'required|accepted']);
        try {
            $main = $service->confirm($draw, $data['revision']);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) throw $exception;
            if ($request->expectsJson()) return response()->json(['message' => $exception->getMessage()], 409);
            return redirect()->route('draw.qualification.review', $draw)
                ->withErrors(['qualification' => $exception->getMessage()]);
        }
        return redirect()->route('backend.draw.roundrobin.show', $main)->with('success', 'Qualification confirmed. The winner now occupies the reserved main-draw place.');
    }
}

<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Services\Draw\FourthPlacePlayoutService;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class FourthPlacePlayoutController extends Controller
{
    public function review(Draw $draw, FourthPlacePlayoutService $service)
    {
        return view('backend.draw.fourth-place-playout', ['draw' => $draw, 'review' => $service->review($draw)]);
    }

    public function store(Request $request, Draw $draw, FourthPlacePlayoutService $service)
    {
        $this->authorize('createFourthPlacePlayout', $draw);
        $data = $request->validate(['revision' => 'required|string|size:64', 'confirm_playout' => 'required|accepted']);
        try {
            $child = $service->create($draw, $data['revision']);
        } catch (HttpExceptionInterface $exception) {
            if ($request->expectsJson() || !in_array($exception->getStatusCode(), [409, 422], true)) throw $exception;
            return redirect()->route('draw.fourth-place-playout.review', $draw)->withErrors(['playout' => $exception->getMessage()]);
        }
        return redirect()->route('backend.draw.roundrobin.show', $child)
            ->with('success', 'Fourth-place play-out saved privately. Schedule these new matches and publish separately.');
    }
}

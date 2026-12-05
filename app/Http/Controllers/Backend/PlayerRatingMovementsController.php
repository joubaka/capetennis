<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Services\Performance\PlayerRatingMovements;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

class PlayerRatingMovementsController extends Controller
{
    public function __invoke(Request $request, PlayerRatingMovements $movements)
    {
        abort_unless($request->user()?->hasRole('super-user'), 403);
        $filters = $request->query();
        $filters['to'] ??= CarbonImmutable::today('Africa/Johannesburg')->toDateString();
        return response()->view('backend.player-performance.movements', $movements->build($filters))
            ->header('Cache-Control', 'private, no-store');
    }
}

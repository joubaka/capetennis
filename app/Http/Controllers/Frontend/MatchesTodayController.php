<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\MatchesTodayService;
use Illuminate\Http\{JsonResponse, Request};

final class MatchesTodayController extends Controller
{
    public function __invoke(Request $request, MatchesTodayService $matches): JsonResponse
    {
        return response()->json($matches->for($request->user()))
            ->header('Cache-Control', 'private, no-store, max-age=0')->header('Vary', 'Cookie');
    }
}

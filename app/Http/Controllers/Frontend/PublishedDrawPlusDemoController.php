<?php

namespace App\Http\Controllers\Frontend;

use App\Http\Controllers\Controller;
use App\Services\Performance\PublishedDrawPlusDemo;
use Illuminate\Http\Request;

class PublishedDrawPlusDemoController extends Controller
{
    public function __invoke(Request $request, int $draw, PublishedDrawPlusDemo $demo)
    {
        $validated = $request->validate(['fixture_id' => 'required|integer|min:1']);
        return response()->json($demo->preview($request, $draw, (int) $validated['fixture_id']));
    }
}

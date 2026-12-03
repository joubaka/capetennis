<?php

use App\Http\Controllers\Frontend\PublishedDrawPlayerOverviewController;
use App\Http\Middleware\PrivateDrawPlayerOverview;
use Illuminate\Support\Facades\Route;

Route::post('draws/{draw}/plus-demo', \App\Http\Controllers\Frontend\PublishedDrawPlusDemoController::class)
    ->whereNumber('draw')->middleware([PrivateDrawPlayerOverview::class, \App\Http\Middleware\ThrottleDrawPlusDemo::class])->block(10, 10)->name('public.draw.plus-demo');

Route::middleware([PrivateDrawPlayerOverview::class, 'auth', 'throttle:60,1'])->group(function () {
    Route::get('roundrobin/{draw}/player-overview/context', [PublishedDrawPlayerOverviewController::class, 'context'])->whereNumber('draw')->name('public.draw.player-overview.context');
    Route::get('roundrobin/{draw}/player-overview/{player}', [PublishedDrawPlayerOverviewController::class, 'show'])->whereNumber(['draw', 'player'])->name('public.draw.player-overview');
});

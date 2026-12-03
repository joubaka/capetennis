<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ThrottleDrawPlusDemo
{
    public function handle(Request $request, Closure $next)
    {
        // Venue parents may share an IP. Persist this normal 60/minute limit even with an array app cache.
        $limiter = new RateLimiter(Cache::store('file'));
        $key = 'plus-demo-rate:'.app()->environment().':'.hash('sha256', (string) $request->ip());
        if ($limiter->tooManyAttempts($key, 60)) {
            return response()->json(['message' => 'Too many preview requests. Please try again shortly.'], 429)
                ->header('Retry-After', (string) $limiter->availableIn($key));
        }
        $limiter->hit($key, 60);
        return $next($request);
    }
}

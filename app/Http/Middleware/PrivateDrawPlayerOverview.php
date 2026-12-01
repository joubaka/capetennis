<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class PrivateDrawPlayerOverview
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');
        $response->headers->set('Vary', 'Cookie, Authorization');
        return $response;
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class PrivateDrawPlayerOverview
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $response = $next($request);
        } catch (\Throwable $error) {
            $handler = app(\Illuminate\Contracts\Debug\ExceptionHandler::class);
            $handler->report($error);
            $response = $handler->render($request, $error);
        }
        $response->headers->set('Cache-Control', 'private, no-store, no-cache, must-revalidate, max-age=0');
        $response->headers->set('Vary', 'Cookie, Authorization');
        return $response;
    }
}

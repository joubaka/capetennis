<?php

namespace App\Http\Middleware;

use App\Services\Performance\PlayerPlusCheckoutLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** Early request failures remain visible even before route binding or payer authorization. */
class PlayerPlusCheckoutTelemetry
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('POST') || ! preg_match('~\Aplayer-plus/(?:players/([1-9][0-9]{0,17})|orders/([1-9][0-9]{0,17})/(pay|cancel))\z~D', $request->path(), $match)) return $next($request);

        $context = ['correlation_id' => (string) Str::uuid(),
            'operation' => ! empty($match[1]) ? 'create_checkout' : $match[3],
            'unverified_player_id' => $match[1] ?: null, 'unverified_order_id' => $match[2] ?? null];
        $log = app(PlayerPlusCheckoutLog::class);
        $log->request('request_ingress', $context);
        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $log->request('request_outcome', $context + [
                'inferred_http_status' => $exception instanceof ValidationException ? 422 : ($exception instanceof HttpExceptionInterface ? $exception->getStatusCode() : 500),
                'exception_class' => $exception::class,
            ]);
            throw $exception;
        }
        $log->request('request_outcome', $context + ['http_status' => $response->getStatusCode()]);
        return $response;
    }
}

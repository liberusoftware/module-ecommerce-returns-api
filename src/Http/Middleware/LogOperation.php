<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Returns\Api\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * One structured line per operation, through the host's own logger.
 *
 * No metrics stack, no storage, no dashboard: a deployment that wants counters
 * derives them from these lines, and one that has a log pipeline already does
 * not want a second one shipped inside a route package.
 *
 * First in the group so that it also sees what the host's guard refuses — an
 * operation rejected at authentication is exactly the one an operator wants in
 * the log — and because `Illuminate\Routing\Pipeline` renders a throwable from
 * anything further in as a response, so `$next()` returns the 401, 403, 404,
 * 409, 422 or 429 rather than throwing past this.
 *
 * **What is deliberately absent is the point of this file.** The logged path is
 * the route's *pattern* and never the URL as it arrived, because the URL
 * carries the authorisation number — which this package treats as close enough
 * to a credential that every failed guess at one is answered identically.
 * Writing it into a log stream would hand it to a much wider audience than the
 * returns desk, and would do it for the failures as well as the hits. Nothing
 * from a body is logged either: a body here names order lines, quantities, a
 * reason for sending something back, and on one route the reference for a
 * movement of money.
 *
 * The request id is the caller's when they sent one, so a line here joins up
 * with the same request in the host's own logs, and comes back on the response
 * either way so a caller reporting a failure can quote it.
 */
final class LogOperation
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = trim((string) $request->header('X-Request-Id')) ?: (string) Str::uuid();

        $response = $next($request);
        $status = $response->getStatusCode();

        $response->headers->set('X-Request-Id', $requestId);

        Log::channel(config('returns-api.log_channel'))->info('returns.api', [
            'request_id' => $requestId,
            'actor_id' => $request->user()?->getAuthIdentifier(),
            'operation' => Route::currentRouteName(),
            'method' => $request->method(),
            // The pattern, not the path. `staff/returns/{number}`.
            'route' => Route::current()?->uri(),
            'status' => $status,
            'outcome' => $status < 400 ? 'success' : 'failure',
        ]);

        return $response;
    }
}

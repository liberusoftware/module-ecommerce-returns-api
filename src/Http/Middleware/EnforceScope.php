<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Returns\Api\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Returns\Api\Http\Scopes;
use Symfony\Component\HttpFoundation\Response;

/**
 * A token may only do what it was issued for.
 *
 * This is a narrowing, never a widening: the module's policy still runs and
 * still decides on every operator route, and a token carrying every scope gets
 * exactly the access its owner has.
 *
 * Enforced against whatever the actor answers to `tokenCan()` — Sanctum's
 * abilities, Passport's scopes, or a host's own implementation. An actor with
 * no such method carries no scope list to check, which is the case for
 * session-authenticated first-party callers; they are governed by the policy
 * alone, and the OpenAPI document says so.
 *
 * **The narrowing that earns this file is the money one.** Recording that a
 * refund happened is its own scope, so an integration issued the whole of the
 * operator grant — authorise returns, take delivery, record inspections — still
 * cannot write a figure into the table an accountant reconciles against a bank.
 * A deployment that wants one credential to do both issues both scopes; one
 * that does not now has somewhere to say so.
 *
 * Every route in this package needs an actor, so unlike a token-addressed
 * surface there is no case here where there is nobody to narrow. A request with
 * no actor is a 401 from the controller, not an unscoped success.
 */
final class EnforceScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $scope = Scopes::forRoute((string) Route::currentRouteName(), $request->method());
        $actor = $request->user();

        if ($scope !== null && $actor !== null && method_exists($actor, 'tokenCan') && ! $actor->tokenCan($scope)) {
            abort(403, 'This token is missing the ['.$scope.'] scope.');
        }

        return $next($request);
    }
}

<?php

namespace Liberu\Ecommerce\Returns\Api;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Liberu\Ecommerce\Returns\Api\Http\Controllers\CustomerController;
use Liberu\Ecommerce\Returns\Api\Http\Controllers\StaffController;
use Liberu\Ecommerce\Returns\Api\Http\Middleware\EnforceScope;
use Liberu\Ecommerce\Returns\Api\Http\Middleware\LogOperation;

/**
 * Registered by `ModuleManagerServiceProvider` from `module.json`, never by
 * Composer discovery — this package ships no `extra.laravel.providers`, so
 * installing it boots nothing until the deployment names the module in
 * `MODULES_ENABLED`.
 *
 * Enablement is only the first of two decisions. An enabled module still
 * publishes no routes until `returns-api.groups` names some. One of these
 * groups is reachable by whoever holds a shopper session and the other can
 * write a figure into an accounting record; a package that starts answering for
 * either because Composer ran has made those commitments for the operator.
 *
 * Nothing here subscribes to another module's event and nothing here raises a
 * counter that lives in another module's tables. Either would be an import, and
 * this package has none: it presents exactly one module, and the suite asserts
 * that every commerce namespace it mentions is that one.
 */
class ReturnsApiServiceProvider extends ServiceProvider
{
    /**
     * What an authorisation number can look like.
     *
     * The module mints `RMA-` plus twelve hex characters from the platform's
     * random source and stores it in a `varchar(255)`; the bound here is the
     * conservative 32 the fleet uses for a public reference. Constraining the
     * segment means a URL carrying anything else is a 404 from the router
     * rather than a query, so a scanner walking the path space never reaches
     * the database.
     */
    private const NUMBER = '[A-Za-z0-9-]{1,32}';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/returns-api.php', 'returns-api');
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/returns-api.php' => config_path('returns-api.php'),
        ], 'returns-api-config');

        /** @var list<string> $groups */
        $groups = (array) config('returns-api.groups', []);

        if ($groups === []) {
            return;
        }

        if (in_array('customer', $groups, true)) {
            $this->group('customer_middleware', $this->customerRoutes(...));
        }

        if (in_array('staff', $groups, true)) {
            $this->group('middleware', $this->staffRoutes(...));
        }
    }

    private function group(string $guard, callable $routes): void
    {
        $version = (string) config('returns-api.version', 'v1');

        Route::prefix(trim((string) config('returns-api.prefix', 'api'), '/').'/'.$version)
            ->middleware($this->middleware($guard))
            ->name('returns.api.'.$version.'.')
            ->group($routes);
    }

    /**
     * What every route in a group runs through, in order.
     *
     * The logger is first so that it also records what the host's guard turns
     * away; the host's own middleware next, because everything after it wants
     * an actor — and, for the shopper group, because that is where the host
     * resolves the eligibility this package refuses to invent; the limiter
     * after that, so a refusal is cheap and per-actor; and the scope check
     * last, because narrowing a token is only meaningful once the request is
     * going to be answered at all.
     *
     * @return array<int, mixed>
     */
    private function middleware(string $guard): array
    {
        $limiter = trim((string) config('returns-api.rate_limit.limiter', ''));

        // Only if nothing else has claimed the name. A deployment with an
        // opinion registers its own and this leaves it alone — the alternative
        // is a package overwriting the host's rate limiting because it booted
        // later.
        if ($limiter !== '' && RateLimiter::limiter($limiter) === null) {
            RateLimiter::for($limiter, fn (Request $request): Limit => Limit::perMinute((int) config('returns-api.rate_limit.per_minute', 30))
                ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));
        }

        return [
            LogOperation::class,
            ...array_values((array) config('returns-api.'.$guard, [])),
            ...($limiter === '' ? [] : ['throttle:'.$limiter]),
            EnforceScope::class,
        ];
    }

    /**
     * The shopper's two operations.
     *
     * `POST /returns` and `GET /returns/{number}`, and nothing else, ever. Read
     * `Http\Controllers\CustomerController` for which of the module's clocks
     * this group may advance and the name of each one it may not.
     *
     * There is no listing here on purpose. A shopper reads a return they hold
     * the number for; a list of *my* returns would be one more query whose
     * scoping has to be right, and the host already has a page that knows which
     * orders belong to whom.
     */
    private function customerRoutes(): void
    {
        Route::post('returns', [CustomerController::class, 'store'])
            ->name('customer.returns.store');

        Route::get('returns/{number}', [CustomerController::class, 'show'])
            ->name('customer.returns.show')->where('number', self::NUMBER);
    }

    /**
     * The operator's surface.
     *
     * Addressed by the return's `number` throughout, never by its row id. That
     * is the module's decision and not this package's: it publishes a lookup by
     * number and none by id, because a number is a reference somebody quotes
     * and an incrementing id in a URL is an enumeration of everybody's returns.
     *
     * Each write is a resource under the return rather than a verb on it, and
     * each is a `POST` that appends rather than a `PUT` that replaces, because
     * every one of them is append-only in the module.
     *
     * **The refund route is named outside the `staff` segment on purpose.**
     * Scopes are derived from the route name, so being `refunds.store` rather
     * than `staff.refunds.store` is what makes recording money a separate grant
     * from the rest of the operator surface. It is registered with this group
     * because it is the same audience — but it is not the same permission.
     */
    private function staffRoutes(): void
    {
        Route::get('staff/returns', [StaffController::class, 'index'])
            ->name('staff.returns.index');

        Route::get('staff/returns/{number}', [StaffController::class, 'show'])
            ->name('staff.returns.show')->where('number', self::NUMBER);

        Route::post('staff/returns/{number}/approval', [StaffController::class, 'approve'])
            ->name('staff.approval.store')->where('number', self::NUMBER);

        Route::post('staff/returns/{number}/transitions', [StaffController::class, 'transition'])
            ->name('staff.transitions.store')->where('number', self::NUMBER);

        Route::post('staff/returns/{number}/receipts', [StaffController::class, 'receive'])
            ->name('staff.receipts.store')->where('number', self::NUMBER);

        Route::post('staff/returns/{number}/inspection', [StaffController::class, 'inspect'])
            ->name('staff.inspection.store')->where('number', self::NUMBER);

        Route::post('staff/returns/{number}/refunds', [StaffController::class, 'refund'])
            ->name('refunds.store')->where('number', self::NUMBER);
    }
}

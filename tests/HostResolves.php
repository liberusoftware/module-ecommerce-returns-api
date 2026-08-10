<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Returns\Api\Tests;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a deployment writes for itself, standing in for it here.
 *
 * The shopper's identity, the order, the tenant and — the one that matters —
 * **what is still returnable** are the host's to resolve, because whether a
 * unit may come back is arithmetic over counters that live in whatever owns
 * order lines. This package refuses to look any of it up and reads it off the
 * request instead; this is the middleware that puts it there.
 *
 * The state is static so a test can change what the host resolved without
 * rebooting the application: middleware is bound to a route group when the
 * provider boots, so a config change mid-test would not reach it.
 * `TestCase::setUp()` resets everything between tests.
 *
 * Line ids are nine million and change, and nothing in the database has heard
 * of them. That is the boundary proved rather than asserted: no module that
 * owns orders is installed in this suite, so a line id here is a number and
 * nothing else.
 */
final class HostResolves
{
    public const ORDER_ID = 9000800;

    public const LINE_A = 9000501;

    public const LINE_B = 9000502;

    /** Whether the host resolves anything at all. False is a deployment that wired nothing. */
    public static bool $resolving = true;

    /** @var list<array<string, mixed>> */
    public static array $eligibility = [];

    public static ?int $teamId = null;

    public static ?int $customerId = null;

    public static string $currency = 'GBP';

    public static function reset(): void
    {
        self::$resolving = true;
        self::$teamId = TestCase::TEAM_ID;
        self::$customerId = null;
        self::$currency = 'GBP';
        self::$eligibility = [
            [
                'order_line_id' => self::LINE_A,
                'returnable_quantity' => 3,
                'name' => 'Rain Coat',
                'sku' => 'RC-001',
                'product_id' => 4711,
                'variant_id' => 4712,
            ],
            [
                'order_line_id' => self::LINE_B,
                'returnable_quantity' => 2,
                'name' => 'Wool Hat',
                'sku' => 'WH-002',
            ],
        ];
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::$resolving) {
            return $next($request);
        }

        // The shopper is whoever the host authenticated, which is what a real
        // deployment sets. A test that wants somebody else's return acts as
        // somebody else rather than asserting an id in a body — because a body
        // cannot assert one.
        $customerId = self::$customerId ?? $request->user()?->getAuthIdentifier();

        $request->attributes->set('returns.customer_id', $customerId);
        $request->attributes->set('returns.order_id', self::ORDER_ID);
        $request->attributes->set('returns.currency', self::$currency);
        $request->attributes->set('returns.team_id', self::$teamId);
        $request->attributes->set('returns.store_id', TestCase::STORE_ID);
        $request->attributes->set('returns.eligibility', self::$eligibility);

        return $next($request);
    }
}

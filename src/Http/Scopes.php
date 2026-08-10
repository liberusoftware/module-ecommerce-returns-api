<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Returns\Api\Http;

/**
 * The scopes this package publishes, and the one rule that assigns them.
 *
 * Derived from the route name rather than declared per route, because a
 * per-route argument is a per-route opportunity to write the wrong one — and a
 * scope that does not match the operation it guards is worse than no scope at
 * all. The rule is the whole of it: the audience segment of the route name
 * decides the grant, and the HTTP method's safety decides read or write.
 *
 * **There are three audiences, not two, and the third is the point.** A token
 * that may authorise a return, take delivery of goods and record an inspection
 * is *not* a token that may write down that money went back. Those are
 * different-sized mistakes: the first annoys a shopper, the second puts a
 * figure in the table an accountant reconciles against a bank. So `refunds` is
 * its own segment with its own scope, and an operator token carrying the whole
 * of `returns:staff.write` still cannot reach it.
 *
 * Both the middleware that enforces these and the test that checks the OpenAPI
 * document read them here, so a document naming a scope this class does not
 * issue fails the suite rather than a consumer's integration.
 */
final class Scopes
{
    /**
     * Every scope the document is allowed to name.
     *
     * There is no `returns:refunds.read`, because there is no route that reads
     * a refund on its own: refunds come back inside the return an operator can
     * already see. A scope with nothing behind it is a promise to a token
     * issuer that nothing checks.
     *
     * @var list<string>
     */
    public const ALL = [
        'returns:customer.read',
        'returns:customer.write',
        'returns:staff.read',
        'returns:staff.write',
        'returns:refunds.write',
    ];

    /**
     * The scope an operation requires, or null when the route is not this
     * package's.
     *
     * Matched on the audience segment rather than on position, so the
     * configurable version segment — which a host may set to anything,
     * including something with a dot in it — cannot shift the answer. None of
     * the three segments appears anywhere else in a route name: the prefix is
     * `returns.api.` and the resource segments are `returns`, `approval`,
     * `transitions`, `receipts` and `inspection`.
     */
    public static function forRoute(string $routeName, string $method): ?string
    {
        if (preg_match('/\.(customer|staff|refunds)\./', $routeName, $matches) !== 1) {
            return null;
        }

        $safe = in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true);

        return 'returns:'.$matches[1].'.'.($safe ? 'read' : 'write');
    }
}

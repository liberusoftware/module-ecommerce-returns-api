<?php

namespace Liberu\Ecommerce\Returns\Api\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Liberu\Ecommerce\Returns\Api\Http\Refusals;
use Liberu\Ecommerce\Returns\Exceptions\IllegalReturnTransition;
use Liberu\Ecommerce\Returns\Exceptions\InvalidMoney;
use Liberu\Ecommerce\Returns\Exceptions\ReturnNotRefundable;
use Liberu\Ecommerce\Returns\Exceptions\ReturnQuantityExceeded;
use Liberu\Ecommerce\Returns\Exceptions\UnexpectedReturnLine;

/**
 * The few things every endpoint in this package does the same way.
 *
 * Deliberately not a place for anything else. A base controller is where
 * business rules go to hide from the tests that should have found them, and
 * every rule here belongs to the module being presented — this one only knows
 * how to find the actor, shape a response, turn refusals into status codes, and
 * answer a miss the same way every time.
 *
 * In particular it decides nothing about which status may follow which, nothing
 * about how much of something may come back, and nothing about whether a refund
 * may be recorded. Those have exactly one implementation each, and none of them
 * is here.
 */
abstract class Controller extends BaseController
{
    /**
     * The one answer to every failed lookup, whatever failed about it.
     *
     * A return's number is the handle a shopper quotes and a support desk
     * takes, and it is close enough to a credential to be treated as one: it is
     * minted from the platform's random source, it is never chosen by a client,
     * and a caller who guesses one must learn nothing from having guessed.
     *
     * So a number that names no return, a number that names somebody else's,
     * and a number that names another team's all produce this — the same status
     * and the same bytes. A distinction here is an oracle: given a differing
     * answer, an attacker walks the number space and keeps the hits. The
     * limiter in `returns-api.rate_limit` is the other half of that, and the
     * two only work together.
     */
    protected const MISS = 'Not found.';

    /**
     * The refusals this transport publishes, as status codes.
     *
     * Here rather than in middleware, which is where this was first written in
     * the fleet and where it silently did nothing: `Illuminate\Routing\Pipeline`
     * catches a throwable from the route itself and renders it through the
     * application's exception handler *before* the surrounding middleware sees
     * it, so a middleware `try` around `$next($request)` never fires for
     * anything a controller throws. An uncaught `RuntimeException` is then a
     * 500 — an alert, a log line and a pager, for a request that was only
     * asking for something the rules do not allow.
     *
     * Here rather than in the host's exception handler because the mapping is
     * this transport's opinion and only this transport's: a queued expiry sweep
     * seeing a refused transition should fail the job, not answer 409. A
     * `renderable()` callback registered from a provider cannot tell the
     * difference.
     *
     * Two tiers, and the boundary between them is the useful part:
     *
     * - **409** — the request is fine and the *resource* is in a state that
     *   refuses it. A move the state machine does not have; goods against a
     *   return that is not open to them; more delivered than was authorised;
     *   money against a return that has taken delivery of nothing. Nothing in
     *   the body fixes any of those. **An illegal transition is this and
     *   nothing else.** It is not a 422, because the body was valid and there
     *   is nothing in it to correct; and it is certainly not a 500, because the
     *   module refused on purpose and wrote nothing.
     * - **422** — the request is well-formed and the rules say no, and a
     *   different body would be accepted. Asking to send back more than the
     *   host said was returnable is the case: ask for fewer and it works.
     *
     * Which tier a given refusal falls in is asked of `Refusals`, because two
     * of these classes each cover conditions on both sides of that line. See
     * that file for how they are told apart and why it is done by consulting
     * the module's own message factories rather than by copying its prose.
     *
     * @param  string  $method
     * @param  array<string, mixed>  $parameters
     * @return mixed
     */
    public function callAction($method, $parameters)
    {
        try {
            return parent::callAction($method, $parameters);
        } catch (IllegalReturnTransition $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (ReturnQuantityExceeded|UnexpectedReturnLine|ReturnNotRefundable $e) {
            return response()->json(['message' => $e->getMessage()], Refusals::statusFor($e));
        } catch (InvalidMoney $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    /**
     * The authenticated actor, or 401.
     *
     * Enforced here rather than left to configured middleware, so a host that
     * publishes the config and empties `middleware` gets an unauthenticated 401
     * instead of an unauthenticated list of every return in the business — or
     * an unauthenticated write against somebody's order.
     */
    protected function actor(Request $request): Authenticatable
    {
        $actor = $request->user();

        if (! $actor instanceof Authenticatable) {
            abort(401, 'Unauthenticated.');
        }

        return $actor;
    }

    /**
     * Who to record against a history row or a refund.
     *
     * The module stores it as a plain nullable column with no foreign key, so a
     * non-integer identifier — a ULID, a UUID — is recorded as nothing rather
     * than cast into a number that names somebody else.
     */
    protected function actorId(Authenticatable $actor): ?int
    {
        $id = $actor->getAuthIdentifier();

        return is_numeric($id) ? (int) $id : null;
    }

    /** @param  array<string, mixed>|list<mixed>  $data */
    protected function payload(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status);
    }

    /** The single answer to every miss. See {@see self::MISS}. */
    protected function miss(): never
    {
        abort(404, self::MISS);
    }
}

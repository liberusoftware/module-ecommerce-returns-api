<?php

namespace Liberu\Ecommerce\Returns\Api\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Liberu\Ecommerce\Returns\Actions\RequestReturn;
use Liberu\Ecommerce\Returns\Api\Http\Eligibility;
use Liberu\Ecommerce\Returns\Api\Http\Resources\Wire;
use Liberu\Ecommerce\Returns\Data\ReturnData;
use Liberu\Ecommerce\Returns\Enums\ReturnReason;
use Liberu\Ecommerce\Returns\Queries\ReturnQuery;

/**
 * The shopper's surface: **start a return, and read it back.**
 *
 * The module has five clocks — requested, approved, received, inspected,
 * resolved — plus three terminal ones a merchant can stop it on. A shopper may
 * advance exactly one of them, the first, and the reason is that this is the
 * module where a customer-reachable API is most dangerous: the record it keeps
 * ends in an amount of money and a reference to a movement of it.
 *
 * So, by name, and each with a test of its own:
 *
 * - **Approving is refused.** Authorisation is the merchant deciding what may
 *   come back and how much, and it is what a shipping label is issued against.
 *   A shopper who could approve their own return could approve five of
 *   something they bought one of.
 * - **Receiving is refused.** A receipt is a statement that goods are
 *   physically in a building. It is made by whoever is holding them.
 * - **Inspecting is refused.** A disposition says what is saleable again, and
 *   it is the input a merchant prices the outcome from.
 * - **Refusing, cancelling and resolving are refused.** All three are the
 *   merchant closing a return, and resolving one is the last thing that happens
 *   before nobody looks at it again.
 * - **Recording a refund is refused twice over** — there is no route for it in
 *   this group at all, and the route that does exist needs a scope no shopper
 *   credential is issued.
 *
 * Nothing reachable from here sets an amount, chooses a reference, or causes an
 * approval, and no field in either body names one. What a shopper supplies is
 * an order line, a quantity and a reason from a closed set. Everything
 * else — whose return it is, which order, what is left to send back, what the
 * thing is called — is resolved by the host before the request arrives. See
 * `Eligibility`.
 */
class CustomerController extends Controller
{
    /**
     * The ceiling on one request.
     *
     * A return writes a row per line inside one transaction, so an unbounded
     * list is an unbounded write, from the least trusted caller this package
     * has.
     */
    private const MAX_LINES = 100;

    /**
     * What a caller is told when the host has resolved nothing about them.
     *
     * Deliberately one message for both halves of the resolution. A caller
     * learns that this surface is not answering for them, and nothing about
     * which part of somebody's middleware is missing.
     */
    private const UNRESOLVED = 'This request has no shopper and no order resolved against it.';

    public function __construct(private readonly ReturnQuery $returns) {}

    /**
     * Ask to send something back.
     *
     * The only write a shopper has, and it advances one clock: the return is
     * created `requested` and nothing else about it moves. No quantity is
     * authorised, no goods are expected, and no money is recorded — the
     * merchant does all three, later, from the other group.
     *
     * **The authorisation number is minted by the module and is never accepted
     * from a client.** It comes out of the platform's random source rather than
     * a counter, and a body naming one is refused rather than ignored: a caller
     * that sent `"number"` and got a `201` would have been told its return is
     * filed under a reference it is not.
     *
     * Everything else refused by name below is refused for the same shape of
     * reason. A caller asserting a `customer_id` is a caller filing a return
     * against somebody else's account; one asserting a `returnable_quantity` is
     * writing its own eligibility policy; one asserting a `status` is skipping
     * the state machine. Each is a `422` rather than a silently dropped key.
     */
    public function store(Request $request, RequestReturn $action): JsonResponse
    {
        $actor = $this->actor($request);
        $eligibility = Eligibility::forRequest($request);

        if (! $eligibility->isResolved()) {
            abort(403, self::UNRESOLVED);
        }

        $input = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.order_line_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],

            /*
             * A closed set of slugs, and the one field on this surface a
             * shopper chooses the value of. It is what a merchant groups by to
             * find the batch that is faulty and the courier that keeps arriving
             * late, and free text answers none of that because nobody types the
             * same sentence twice. It is also the field a shopper is most
             * likely to type a personal detail into, and the module's own event
             * logger copies it.
             */
            'lines.*.reason' => ['required', 'string', Rule::enum(ReturnReason::class)],

            /*
             * Refused, not ignored. Each of these is either the host's to
             * resolve or the module's to mint, and a caller that sends one and
             * gets a 201 has been told something untrue about what was written.
             */
            'number' => ['prohibited'],
            'status' => ['prohibited'],
            'order_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'team_id' => ['prohibited'],
            'store_id' => ['prohibited'],
            'currency' => ['prohibited'],
            'goods_due_by' => ['prohibited'],
            'amount_minor' => ['prohibited'],
            'reference' => ['prohibited'],
            'lines.*.returnable_quantity' => ['prohibited'],
            'lines.*.approved_quantity' => ['prohibited'],
            'lines.*.name' => ['prohibited'],
            'lines.*.sku' => ['prohibited'],

            /*
             * The module keeps a free-text field on a return line and contains
             * it by rule — never in a read model, an event or a log line. This
             * package writes nothing to it from anywhere, and refusing it here
             * is where that decision is enforced: a text box next to a state
             * machine, on the one surface a shopper can reach, is where a phone
             * number and an account detail get typed. A shopper with something
             * to describe reaches a person. See `docs/domain.md` §5.
             */
            'lines.*.note' => ['prohibited'],
        ]);

        /** @var list<array{order_line_id: int, quantity: int, reason: string}> $lines */
        $lines = $input['lines'];

        $return = $action->handle($eligibility->requestInput($lines), $this->actorId($actor));

        return $this->payload(
            Wire::customerReturn(ReturnData::from($return->load(['lines', 'refunds']))),
            201,
        );
    }

    /**
     * Read one back.
     *
     * Scoped to the shopper the host resolved, and to nobody when it resolved
     * none — a bound comparison against a value, never a query for the rows
     * whose column is null, which would list exactly the returns belonging to
     * nobody.
     *
     * **Every way this can fail produces the same answer**, byte for byte: a
     * number that names no return, one that names another shopper's, one that
     * names another team's. The number is minted from the platform's random
     * source and is close enough to a credential to be treated as one, and a
     * differing answer would turn it into an oracle — walk the space, keep the
     * hits.
     */
    public function show(Request $request, string $number): JsonResponse
    {
        $this->actor($request);

        $eligibility = Eligibility::forRequest($request);

        if ($eligibility->customerId === null) {
            abort(403, self::UNRESOLVED);
        }

        $return = $this->returns->byNumber($number);

        if ($return === null || $return->customer_id !== $eligibility->customerId) {
            $this->miss();
        }

        return $this->payload(Wire::customerReturn(ReturnData::from($return)));
    }
}

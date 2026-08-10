<?php

namespace Liberu\Ecommerce\Returns\Api\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Liberu\Ecommerce\Returns\Actions\ApproveReturn;
use Liberu\Ecommerce\Returns\Actions\InspectReturn;
use Liberu\Ecommerce\Returns\Actions\ReceiveGoods;
use Liberu\Ecommerce\Returns\Actions\RecordRefund;
use Liberu\Ecommerce\Returns\Actions\TransitionReturn;
use Liberu\Ecommerce\Returns\Api\Http\Resources\Wire;
use Liberu\Ecommerce\Returns\Data\LineDisposition;
use Liberu\Ecommerce\Returns\Data\LineReceipt;
use Liberu\Ecommerce\Returns\Data\RefundData;
use Liberu\Ecommerce\Returns\Data\ReturnData;
use Liberu\Ecommerce\Returns\Enums\RefundKind;
use Liberu\Ecommerce\Returns\Enums\ReturnStatus;
use Liberu\Ecommerce\Returns\Queries\ReturnQuery;
use Liberu\Ecommerce\Returns\Support\MinorUnits;

/**
 * The operator's surface over the five clocks.
 *
 * One resource per thing that happens, each a `POST` that appends: an approval,
 * a receipt, an inspection, a transition, a refund. None of them is a `PUT`,
 * because none of them replaces anything — the module's counters are
 * append-only and its history is a log, so there is no shape of request here
 * that overwrites a fact.
 *
 * **`expired` is not publishable and its absence is a decision.** The module
 * has the state, and a host's sweep moves a return into it when the goods never
 * came. But the policy publishes no ability for it — the seven it does publish
 * are approve, refuse, cancel, receive, inspect, refund and resolve — and an
 * endpoint over an ability nobody granted is an endpoint whose authorization
 * answer nobody chose. It is also the wrong shape for HTTP: expiry is a fact
 * about elapsed time, discovered by reading `awaitingGoodsSince()` on a
 * schedule, not a button an impatient queue presses on a parcel that is two
 * days late. `docs/runbook.md` carries the sweep.
 *
 * **A return another team owns answers exactly as one that does not exist.**
 * That is stricter than the sibling package over orders, and deliberately: an
 * order is addressed by an actor and a team policy, but a return is addressed
 * by a number that is minted from the platform's random source precisely so it
 * can be quoted, and telling a cross-tenant operator that a number is real
 * turns a shared support queue into an enumeration surface. A refusal of a
 * *named ability* on a return the actor can see is still a 403, because that
 * one is about the credential and says nothing about the number.
 */
class StaffController extends Controller
{
    /**
     * The policy's subject, as a string.
     *
     * An `-api` package may not import a class out of the presented package's
     * storage namespace — the boundary suite greps for it, and the reason is
     * sound: a transport coupled to somebody else's rows breaks when they
     * rename a column. `Gate::authorize` on an instance needs no class name at
     * all; only the class-level `viewAny` does, and this is the one place it
     * appears.
     */
    private const RETURN_REQUEST = 'Liberu\Ecommerce\Returns\Models\ReturnRequest';

    /**
     * A reason is a slug, not a sentence.
     *
     * The column holds 64 characters and the module's event logger copies the
     * value straight into a structured record. A free-text box next to an event
     * logger is where a shopper's email address gets typed into a log line that
     * a retention policy then keeps for a year. Constrained at the edge, so
     * nothing that would need redacting ever reaches the module.
     */
    private const REASON = ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/'];

    /**
     * A refund reference is an opaque handle, and this is the shape of one.
     *
     * Whatever the host calls the movement — a gateway's id, a credit note
     * number, a ledger entry. It is never parsed, here or in the module, and it
     * travels only so a row can be reconciled against the system that actually
     * moved the money.
     *
     * The pattern admits every reference shape the fleet's payment integrations
     * produce and admits **no whitespace**, which is what stops this field
     * becoming the free-text box the rest of the package refuses. A note typed
     * into a reference is a note in an accounting export.
     */
    private const REFERENCE = ['nullable', 'string', 'max:191', 'regex:/^[A-Za-z0-9_.:\/-]+$/'];

    /** The ceiling on one write. A row per entry, inside one transaction. */
    private const MAX_LINES = 100;

    public function __construct(private readonly ReturnQuery $returns) {}

    /**
     * The returns open for work in the actor's own team.
     *
     * The team is the actor's own and never a parameter. `store_id` narrows
     * within it and cannot widen past it, and an actor in no team is refused by
     * `viewAny` before any query runs — so no read ever falls back to "all
     * teams".
     *
     * This is the only listing published. The module's query object has four
     * others; `forOrder`, `forOrderLine` and `forCustomer` are scoped to
     * neither a team nor a store, because the panels and sweeps that use them
     * already know their tenant. Exposing one would mean adding the team filter
     * here, which would make this package a second place the tenancy rule is
     * written — and the first mistake in a second copy of a tenancy rule is a
     * cross-tenant listing.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);

        Gate::forUser($actor)->authorize('viewAny', self::RETURN_REQUEST);

        $input = $request->validate([
            'store_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['integer', 'min:1', 'max:'.(int) config('returns-api.pagination.max_per_page', 100)],
        ]);

        $returns = $this->returns
            ->open($this->teamOf($actor), isset($input['store_id']) ? (int) $input['store_id'] : null)
            // Eager loaded rather than left off: a listing whose returns all
            // carry an empty `lines` array is a listing that lies about them,
            // and the quantities on those lines are the whole record.
            ->with(['lines', 'refunds'])
            ->paginate((int) ($input['per_page'] ?? (int) config('returns-api.pagination.per_page', 25)));

        return response()->json(
            $returns->through(fn (object $return): array => $this->wire($return))->toArray()
        );
    }

    /** One return, in whatever state, by its number. */
    public function show(Request $request, string $number): JsonResponse
    {
        $actor = $this->actor($request);
        $return = $this->find($number);

        $this->mustSee($actor, $return);

        return $this->payload($this->wire($return));
    }

    /**
     * Authorise it, for a quantity of the merchant's choosing.
     *
     * Approval is not a rubber stamp on the request: a shopper asks for five
     * and the merchant agrees to three, and both numbers are kept. Less than
     * was asked for is allowed; more is refused by the module, because
     * authorising more invents a request the shopper never made and those extra
     * units then arrive, get received, and turn into a refund nobody agreed to.
     *
     * **`goods_due_by` is supplied, never computed.** How long a shopper gets
     * to post something back is merchant policy, and a package that defaulted
     * it to thirty days would have written somebody's returns policy into a
     * constant. Send none and the return simply never appears in the expiry
     * sweep, which is the honest behaviour for a deployment that has not
     * decided.
     */
    public function approve(Request $request, string $number, ApproveReturn $action): JsonResponse
    {
        $actor = $this->actor($request);
        $return = $this->find($number);

        $this->mayAct($actor, $return, 'approve', $return->status->canTransitionTo(ReturnStatus::Approved));

        $input = $request->validate([
            'quantities' => ['array', 'max:'.self::MAX_LINES],
            'quantities.*' => ['integer', 'min:1'],
            'goods_due_by' => ['nullable', 'date'],
            'reason' => self::REASON,
        ]);

        $quantities = [];

        /** @var array<array-key, int> $supplied */
        $supplied = $input['quantities'] ?? [];

        foreach ($supplied as $orderLineId => $quantity) {
            $quantities[(int) $orderLineId] = (int) $quantity;
        }

        $action->handle(
            $return,
            $quantities,
            $this->actorId($actor),
            $input['reason'] ?? null,
            isset($input['goods_due_by']) ? Carbon::parse((string) $input['goods_due_by'])->toImmutable() : null,
        );

        return $this->payload($this->wire($this->find($number)));
    }

    /**
     * Close it: refused, cancelled or resolved.
     *
     * The three moves that are a decision and nothing else — no quantities, no
     * goods, no money. The other four states each have their own endpoint
     * because each carries numbers with it, and `expired` has none at all: see
     * the class docblock.
     *
     * Every refusal from the module here is a **409**. The body was valid and
     * there is nothing in it to correct, and the module wrote nothing — not the
     * status, not the timestamp, not a history row, not an event.
     */
    public function transition(Request $request, string $number, TransitionReturn $action): JsonResponse
    {
        $actor = $this->actor($request);
        $return = $this->find($number);

        // Seeing it comes first, so a caller with no business here does not get
        // the shape of the body back as a consolation. The named ability has to
        // wait for the body, because which of the three it is depends on where
        // the caller is asking to go.
        $this->mustSee($actor, $return);

        $input = $request->validate([
            'to' => ['required', 'string', Rule::in(array_keys(self::closures()))],
            'reason' => self::REASON,
        ]);

        $to = ReturnStatus::from((string) $input['to']);

        if ($return->status->canTransitionTo($to)) {
            Gate::forUser($actor)->authorize(self::closures()[$to->value], $return);
        }

        $action->handle($return, $to, $this->actorId($actor), $input['reason'] ?? null);

        return $this->payload($this->wire($this->find($number)));
    }

    /**
     * Take delivery of goods.
     *
     * **Quantities here are deltas, never totals.** A return that comes back in
     * two parcels is received twice, with two and then three, never with two
     * and then five. The module's counters are append-only and so is whatever
     * the host raises on the far side from the event this causes, so a total
     * posted twice is double the goods.
     *
     * Short is fine and is not an error: three arriving against five authorised
     * is what a courier does, and the two that never came are simply never
     * resolvable. Over is refused with a **409**, because an operator raises the
     * authorisation and the same parcel goes through unchanged. Goods naming a
     * line this return never asked for are a **422** — no amendment to this
     * return makes that parcel belong to it.
     */
    public function receive(Request $request, string $number, ReceiveGoods $action): JsonResponse
    {
        $actor = $this->actor($request);
        $return = $this->find($number);

        $this->mayAct($actor, $return, 'receive', $return->acceptsGoods());

        $input = $request->validate([
            'receipts' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'receipts.*.order_line_id' => ['required', 'integer', 'min:1'],
            'receipts.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        /** @var list<array{order_line_id: int, quantity: int}> $receipts */
        $receipts = $input['receipts'];

        $action->handle(
            $return,
            array_map(fn (array $r): LineReceipt => new LineReceipt((int) $r['order_line_id'], (int) $r['quantity']), $receipts),
            $this->actorId($actor),
        );

        return $this->payload($this->wire($this->find($number)));
    }

    /**
     * Say what condition the goods are in.
     *
     * A returned unit is not automatically saleable, which is why this step
     * exists: an unopened box goes back on the shelf and a worn jumper does
     * not. **Nothing here writes stock.** The module publishes what was
     * concluded and whoever owns the stock ledger takes the movement, because a
     * warehouse that quarantines returns for a week and one that restocks at
     * the desk are both correct.
     *
     * Recording a disposition closes the return to further goods. That is the
     * module's one-way door, not this package's, and it is why an inspection is
     * a separate deliberate call rather than something a receipt implies.
     */
    public function inspect(Request $request, string $number, InspectReturn $action): JsonResponse
    {
        $actor = $this->actor($request);
        $return = $this->find($number);

        $this->mayAct($actor, $return, 'inspect', $return->status->canTransitionTo(ReturnStatus::Inspected));

        $input = $request->validate([
            'dispositions' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'dispositions.*.order_line_id' => ['required', 'integer', 'min:1'],
            'dispositions.*.restockable' => ['required', 'integer', 'min:0'],
            'dispositions.*.rejected' => ['nullable', 'integer', 'min:0'],
        ]);

        /** @var list<array{order_line_id: int, restockable: int, rejected?: int|null}> $dispositions */
        $dispositions = $input['dispositions'];

        $action->handle(
            $return,
            array_map(
                fn (array $d): LineDisposition => new LineDisposition(
                    (int) $d['order_line_id'],
                    (int) $d['restockable'],
                    (int) ($d['rejected'] ?? 0),
                ),
                $dispositions,
            ),
            $this->actorId($actor),
        );

        return $this->payload($this->wire($this->find($number)));
    }

    /**
     * Write down that money went back. **Record, not refund.**
     *
     * The verb is the whole design and it is inherited: money movement belongs
     * to whoever owns the tender, and this package has no gateway, names no
     * provider and does not know what a capture is. The host moves the money
     * and hands the resulting reference here, in that order. Nothing on this
     * route causes a payment.
     *
     * **It carries its own token scope**, `returns:refunds.write`, which the
     * operator grant does not include. Authorising a return and writing a
     * figure into the table an accountant reconciles against a bank are
     * different-sized mistakes, and a deployment that wants one credential for
     * both now has to say so rather than get it by default.
     *
     * **The amount may be sent as minor units or as a decimal string, and one
     * of the two is required.** A caller holding `"19.99"` off an invoice
     * should not have to multiply it, because multiplying is where the money
     * goes wrong: `19.99 * 100` cast to an integer is `1998`, since `19.99` is
     * not representable in binary floating point and the cast truncates what is
     * left. The conversion the module publishes is string arithmetic — split on
     * the point, pad the fraction to the currency's exponent, concatenate — and
     * it cannot lose a penny because no float is ever constructed. A value more
     * precise than the currency is refused rather than rounded, so the rounding
     * stays a decision somebody made.
     *
     * Nothing caps the amount, here or in the module, and that is deliberate: a
     * cap would be `line price × quantity`, and this module holds no line
     * prices. Whoever knows what something cost decides what goes back.
     */
    public function refund(Request $request, string $number, RecordRefund $action): JsonResponse
    {
        $actor = $this->actor($request);
        $return = $this->find($number);

        $this->mayAct($actor, $return, 'refund', $return->status->allowsRefund());

        $input = $request->validate([
            'kind' => ['nullable', 'string', Rule::enum(RefundKind::class)],
            'amount_minor' => ['required_without:amount_decimal', 'prohibits:amount_decimal', 'integer', 'min:1'],
            'amount_decimal' => ['required_without:amount_minor', 'string', 'regex:/^\d+(?:\.\d+)?$/'],
            'tax_minor' => ['nullable', 'integer', 'min:0'],
            'tax_rate_bp' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'reference' => self::REFERENCE,
        ]);

        $action->handle(
            $return,
            isset($input['amount_minor'])
                ? (int) $input['amount_minor']
                : MinorUnits::fromDecimalString((string) $input['amount_decimal'], (int) $return->currency_exponent),
            isset($input['kind']) ? RefundKind::from((string) $input['kind']) : RefundKind::Tender,
            $input['reference'] ?? null,
            isset($input['tax_minor']) ? (int) $input['tax_minor'] : null,
            isset($input['tax_rate_bp']) ? (int) $input['tax_rate_bp'] : null,
            $this->actorId($actor),
        );

        return $this->payload($this->wire($this->find($number)), 201);
    }

    /**
     * The three moves this endpoint publishes, each with the ability that
     * governs it.
     *
     * A map rather than a `match`, because the validation rule and the
     * authorization lookup have to be the same list or one of them is wrong.
     *
     * @return array<string, string>
     */
    private static function closures(): array
    {
        return [
            ReturnStatus::Refused->value => 'refuse',
            ReturnStatus::Cancelled->value => 'cancel',
            ReturnStatus::Resolved->value => 'resolve',
        ];
    }

    /**
     * Authorization, asked so that a refusal from the module is answered by the
     * module.
     *
     * `view` is always asked first, and a failure there is a miss rather than a
     * 403 — see the class docblock.
     *
     * The specific ability is asked whenever its *domain* precondition holds,
     * which is the case where its answer can only be about the deployment. A
     * host that has narrowed one of the seven to a second pair of eyes keeps
     * that narrowing, which is what the abilities are separate for.
     *
     * When the precondition does not hold, the ability would be false for a
     * reason the module states far better a moment later — this return has
     * taken delivery of nothing, or that move is not one it has. Answering 403
     * there would tell a client its credential is wrong when its credential is
     * fine, and send it looking for a bigger one.
     */
    private function mayAct(Authenticatable $actor, object $return, string $ability, bool $domainAllows): void
    {
        $this->mustSee($actor, $return);

        if ($domainAllows) {
            Gate::forUser($actor)->authorize($ability, $return);
        }
    }

    /** Seeing it at all. Not seeing it is indistinguishable from it not existing. */
    private function mustSee(Authenticatable $actor, object $return): void
    {
        if (! Gate::forUser($actor)->allows('view', $return)) {
            $this->miss();
        }
    }

    /** One return by its number, or the one answer to every miss. */
    private function find(string $number): object
    {
        $return = $this->returns->byNumber($number);

        if ($return === null) {
            $this->miss();
        }

        return $return;
    }

    /**
     * The operator's projection, with the refunds this module has recorded.
     *
     * @return array<string, mixed>
     */
    private function wire(object $return): array
    {
        $return->load(['lines', 'refunds']);

        return Wire::staffReturn(
            ReturnData::from($return),
            array_values(array_map(RefundData::from(...), $return->refunds->all())),
        );
    }

    /**
     * The team the actor is working in, which is the tenant the policy scopes
     * to. Null when they are in none, and `viewAny` has already refused that
     * case, so no listing ever runs without one.
     */
    private function teamOf(Authenticatable $actor): ?int
    {
        $teamId = data_get($actor, 'current_team_id');

        return $teamId === null ? null : (int) $teamId;
    }
}

<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Returns\Api\Http;

use Illuminate\Http\Request;
use Liberu\Ecommerce\Returns\Data\ReturnLineInput;
use Liberu\Ecommerce\Returns\Data\ReturnRequestInput;
use Liberu\Ecommerce\Returns\Enums\ReturnReason;

/**
 * What the host has already worked out about this request, and the only place
 * this package gets any of it.
 *
 * **Whether a unit may come back is `delivered − already returned`, and both of
 * those counters live in the module that owns order lines.** The Returns module
 * refuses to look them up and takes the answer as an input; this transport is
 * the same rule one layer out. A caller sending `"returnable_quantity": 99` is
 * a caller writing its own eligibility policy, and that is the whole of the
 * attack: a shopper who can state what is returnable can start a return for
 * goods that were never delivered and set the merchant's refund arithmetic
 * going against it.
 *
 * So it arrives on the request, put there by middleware the deployment writes,
 * with everything else that decides *whose* return this is:
 *
 *     returns.customer_id   whose it is
 *     returns.order_id      which order it is against
 *     returns.currency      what the order was agreed in
 *     returns.team_id       the tenant, defaulting to configuration
 *     returns.store_id      the store, defaulting to configuration
 *     returns.eligibility   a list of order lines, each with what is left
 *
 * **A line the host did not resolve is a line with nothing returnable**, not a
 * line this package invents a number for. The domain then refuses it and says
 * why, in its own words, so no rule about eligibility is written here at all.
 * The consequence is worth stating plainly: a deployment that publishes the
 * customer group and resolves nothing publishes a surface that accepts no
 * return. That is the direction a mistake here should fail in.
 *
 * `note` is absent from everything this class builds, and that is deliberate.
 * The domain has a free-text field on a return line; nothing in this package
 * writes it. See `docs/domain.md` §5.
 */
final readonly class Eligibility
{
    /**
     * @param  array<int, array<string, mixed>>  $lines  keyed by order line id
     */
    private function __construct(
        public ?int $customerId,
        public ?int $orderId,
        public ?int $teamId,
        public ?int $storeId,
        public string $currency,
        public int $currencyExponent,
        private array $lines,
    ) {}

    public static function forRequest(Request $request): self
    {
        $lines = [];

        /** @var array<int, mixed> $resolved */
        $resolved = (array) $request->attributes->get('returns.eligibility', []);

        foreach ($resolved as $line) {
            if (! is_array($line) || ! isset($line['order_line_id'])) {
                continue;
            }

            $lines[(int) $line['order_line_id']] = $line;
        }

        return new self(
            customerId: self::integer($request, 'returns.customer_id'),
            orderId: self::integer($request, 'returns.order_id'),
            teamId: self::integer($request, 'returns.team_id') ?? self::configured('returns-api.tenant.team_id'),
            storeId: self::integer($request, 'returns.store_id') ?? self::configured('returns-api.tenant.store_id'),
            currency: (string) ($request->attributes->get('returns.currency') ?? config('returns-api.currency', 'GBP')),
            currencyExponent: (int) ($request->attributes->get('returns.currency_exponent') ?? config('returns-api.currency_exponent', 2)),
            lines: $lines,
        );
    }

    /**
     * Whether there is a shopper and an order to file this against.
     *
     * Both or neither: a return filed against no customer is a return no
     * shopper can ever read back, because the read is scoped to the customer
     * the host resolved. Refusing here is better than writing a row nobody
     * owns.
     */
    public function isResolved(): bool
    {
        return $this->customerId !== null && $this->orderId !== null;
    }

    /**
     * The whole request, as the domain's own input shape.
     *
     * @param  list<array{order_line_id: int, quantity: int, reason: string}>  $requested
     */
    public function requestInput(array $requested): ReturnRequestInput
    {
        return new ReturnRequestInput(
            orderId: (int) $this->orderId,
            lines: array_map(fn (array $line): ReturnLineInput => $this->lineInput($line), $requested),
            currency: $this->currency,
            currencyExponent: $this->currencyExponent,
            teamId: $this->teamId,
            storeId: $this->storeId,
            customerId: $this->customerId,
        );
    }

    /**
     * One line, with the shopper's two facts and the host's five.
     *
     * The shopper says which line and how many, and picks a reason from a
     * closed set. Everything else — what is left to return, what the thing is
     * called, its code, its product and variant — comes from the resolution,
     * because the shopper is not a source for any of it. A label read off a
     * body is a label a client can lie about, and it is printed on the sheet a
     * receiving desk works from.
     *
     * @param  array{order_line_id: int, quantity: int, reason: string}  $line
     */
    private function lineInput(array $line): ReturnLineInput
    {
        $resolved = $this->lines[$line['order_line_id']] ?? [];

        return new ReturnLineInput(
            orderLineId: (int) $line['order_line_id'],
            quantity: (int) $line['quantity'],
            reason: ReturnReason::from($line['reason']),
            returnableQuantity: (int) ($resolved['returnable_quantity'] ?? 0),
            name: (string) ($resolved['name'] ?? ''),
            sku: isset($resolved['sku']) ? (string) $resolved['sku'] : null,
            productId: isset($resolved['product_id']) ? (int) $resolved['product_id'] : null,
            variantId: isset($resolved['variant_id']) ? (int) $resolved['variant_id'] : null,
        );
    }

    private static function integer(Request $request, string $attribute): ?int
    {
        $value = $request->attributes->get($attribute);

        return is_numeric($value) ? (int) $value : null;
    }

    private static function configured(string $setting): ?int
    {
        $value = config($setting);

        return is_numeric($value) ? (int) $value : null;
    }
}

<?php

declare(strict_types=1);

namespace Liberu\Ecommerce\Returns\Api\Http\Resources;

use Liberu\Ecommerce\Returns\Data\Money;
use Liberu\Ecommerce\Returns\Data\RefundData;
use Liberu\Ecommerce\Returns\Data\ReturnData;
use Liberu\Ecommerce\Returns\Data\ReturnLineData;

/**
 * The module's read models, as this transport publishes them.
 *
 * A thin layer that would be tempting to skip — the read models already
 * serialise themselves — and three differences make it worth its file.
 *
 * **Money is an object here.** The read models carry `*_minor` integers, which
 * is the right storage and the wrong wire format: a consumer handed `1999` has
 * to know the currency's exponent before it can render an amount, and the one
 * place that knowledge reliably goes missing is a client written by somebody
 * else. So every amount goes out as
 * `{"minor": 1999, "currency": "GBP", "exponent": 2, "decimal": "19.99"}`, with
 * `decimal` a **string** because a JSON number is a float in most parsers and
 * `19.99` does not exist as one.
 *
 * **There are two projections of a return, and the smaller one is the shopper's.**
 * It is not the operator's response with a field or two blanked; it is a
 * different set of fields, built by a different method, so that adding
 * something to the operator's view cannot leak it to a shopper by default. What
 * a shopper does not get: the row id, the tenant, the store, their own customer
 * id echoed back, the inspection dispositions, and — the one that matters — the
 * **refund reference**, which names a movement in whatever actually holds the
 * money.
 *
 * **A refund is an amount and a reference, and neither is computed here.** No
 * balance, no "remaining refundable", no total the module did not state. The
 * module holds no line prices and therefore cannot know what "fully refunded"
 * would be, and a figure invented at the edge is exactly the figure somebody
 * would go on to refund against.
 *
 * The free-text field a return line can carry is absent from both projections,
 * because it is absent from the read model this reads and nothing here goes
 * looking for it.
 */
final class Wire
{
    /**
     * The operator's view: everything the module publishes about a return.
     *
     * @param  list<RefundData>  $refunds
     * @return array<string, mixed>
     */
    public static function staffReturn(ReturnData $return, array $refunds): array
    {
        return [
            'id' => $return->id,
            'number' => $return->number,
            'order_id' => $return->orderId,
            'status' => $return->status->value,
            'team_id' => $return->teamId,
            'store_id' => $return->storeId,
            'customer_id' => $return->customerId,
            'currency' => $return->currency,
            'exponent' => $return->currencyExponent,
            'goods_due_by' => $return->goodsDueBy,
            'received_quantity' => $return->receivedQuantity(),
            'restockable_quantity' => $return->restockableQuantity(),
            'refunded' => self::money($return->refunded()),
            'lines' => array_map(self::line(...), $return->lines),
            'refunds' => array_map(self::refund(...), $refunds),
        ];
    }

    /**
     * The shopper's view.
     *
     * Their own return, told back to them in the terms they asked in: what they
     * sent, how much of it the merchant agreed to, how much has arrived, and
     * what has been recorded as going back. Everything else on this record is
     * the merchant's working.
     *
     * @return array<string, mixed>
     */
    public static function customerReturn(ReturnData $return): array
    {
        return [
            'number' => $return->number,
            'order_id' => $return->orderId,
            'status' => $return->status->value,
            'currency' => $return->currency,
            'exponent' => $return->currencyExponent,
            'goods_due_by' => $return->goodsDueBy,
            'refunded' => self::money($return->refunded()),
            'lines' => array_map(self::customerLine(...), $return->lines),
        ];
    }

    /**
     * A line, in full.
     *
     * All six quantities and all three derived counts, exactly as the module
     * computes them. Nothing here subtracts anything: `outstanding`,
     * `uninspected` and `shortfall` are carried rather than recomputed
     * precisely so that no consumer — including this one — derives one and gets
     * it wrong.
     *
     * @return array<string, mixed>
     */
    public static function line(ReturnLineData $line): array
    {
        return [
            'id' => $line->id,
            'order_line_id' => $line->orderLineId,
            'name' => $line->name,
            'sku' => $line->sku,
            'product_id' => $line->productId,
            'variant_id' => $line->variantId,
            'reason' => $line->reason->value,
            'returnable_quantity' => $line->returnableQuantity,
            'requested_quantity' => $line->requestedQuantity,
            'approved_quantity' => $line->approvedQuantity,
            'received_quantity' => $line->receivedQuantity,
            'restockable_quantity' => $line->restockableQuantity,
            'rejected_quantity' => $line->rejectedQuantity,
            'outstanding_quantity' => $line->outstandingQuantity(),
            'uninspected_quantity' => $line->uninspectedQuantity(),
            'shortfall_quantity' => $line->shortfallQuantity(),
        ];
    }

    /**
     * A line, as the shopper who sent it sees it.
     *
     * The two inspection counters are absent on purpose. A disposition is the
     * merchant's judgement about goods somebody sent back, reached at a desk
     * and often before anyone has spoken to the shopper; publishing "two of
     * yours were rejected" to a self-service page as it is typed makes that
     * conversation happen in the wrong order. The merchant tells them, and this
     * API is not the merchant.
     *
     * `returnable_quantity` is absent for a different reason: it is the host's
     * own eligibility figure, echoed back it would read as a promise about a
     * window this module does not own.
     *
     * @return array<string, mixed>
     */
    public static function customerLine(ReturnLineData $line): array
    {
        return [
            'order_line_id' => $line->orderLineId,
            'name' => $line->name,
            'sku' => $line->sku,
            'reason' => $line->reason->value,
            'requested_quantity' => $line->requestedQuantity,
            'approved_quantity' => $line->approvedQuantity,
            'received_quantity' => $line->receivedQuantity,
            'outstanding_quantity' => $line->outstandingQuantity(),
        ];
    }

    /**
     * Money that went back: what it was, how much, and the host's own handle on
     * the movement.
     *
     * There is no status on it, because a row exists only when the money moved,
     * and no provider, because the module names none.
     *
     * @return array<string, mixed>
     */
    public static function refund(RefundData $refund): array
    {
        return [
            'id' => $refund->id,
            'kind' => $refund->kind->value,
            'amount' => self::money($refund->amount()),
            'tax' => $refund->taxMinor === null
                ? null
                : self::money(new Money($refund->taxMinor, $refund->currency, $refund->currencyExponent)),
            'tax_rate_bp' => $refund->taxRateBp,
            'reference' => $refund->reference,
            'actor_id' => $refund->actorId,
        ];
    }

    /** @return array{minor: int, currency: string, exponent: int, decimal: string} */
    public static function money(Money $money): array
    {
        return [
            'minor' => $money->minor,
            'currency' => $money->currency,
            'exponent' => $money->exponent,
            'decimal' => $money->decimal(),
        ];
    }
}

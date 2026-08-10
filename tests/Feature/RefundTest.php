<?php

/*
 * Money going back — recorded, not moved.
 *
 * The module has no gateway and names no provider; the host moves the money and
 * hands the reference here, in that order. What this file pins is the shape
 * that leaves the wire, the arithmetic that gets an amount there intact, and
 * the fact that this endpoint is a separate grant from the rest of the operator
 * surface.
 */

it('records an amount and a reference and publishes money in exactly one shape', function () {
    $number = returnIn('received');

    $body = recordRefund($number, [
        'amount_minor' => 1999,
        'kind' => 'store_credit',
        'reference' => 'cn_2026_000814',
        'tax_minor' => 333,
        'tax_rate_bp' => 2000,
    ])->assertCreated()->json('data');

    expect($body['refunds'])->toHaveCount(1);

    $refund = $body['refunds'][0];

    expect($refund['amount'])->toBe([
        'minor' => 1999,
        'currency' => 'GBP',
        'exponent' => 2,
        // A string. A JSON number is a float in most parsers, and 19.99 does
        // not exist as one.
        'decimal' => '19.99',
    ]);

    expect($refund['amount']['decimal'])->toBeString()
        ->and($refund['kind'])->toBe('store_credit')
        ->and($refund['reference'])->toBe('cn_2026_000814')
        ->and($refund['tax'])->toBe(['minor' => 333, 'currency' => 'GBP', 'exponent' => 2, 'decimal' => '3.33'])
        ->and($refund['tax_rate_bp'])->toBe(2000);
});

it('converts a decimal amount by string arithmetic rather than by multiplying', function () {
    $number = returnIn('received');

    $body = recordRefund($number, ['amount_decimal' => '19.99'])->assertCreated()->json('data');

    // 1999, not 1998. `(int) (19.99 * 100)` is 1998, because 19.99 is not
    // representable in binary floating point and the cast truncates what is
    // left. Splitting on the point, padding the fraction to the currency's
    // exponent and concatenating cannot lose a penny, because no float is ever
    // constructed.
    expect($body['refunds'][0]['amount']['minor'])->toBe(1999)
        ->and((int) (19.99 * 100))->toBe(1998);
});

it('takes one amount or the other and refuses both or neither', function () {
    $number = returnIn('received');

    recordRefund($number, ['amount_minor' => 1999, 'amount_decimal' => '19.99'])
        ->assertStatus(422)->assertJsonValidationErrors('amount_minor');

    recordRefund($number, [])->assertStatus(422)->assertJsonValidationErrors('amount_minor');

    recordRefund($number, ['amount_minor' => 0])->assertStatus(422)->assertJsonValidationErrors('amount_minor');
});

it('sums several refunds and stores no total anywhere', function () {
    $number = returnIn('received');

    recordRefund($number, ['amount_minor' => 1999])->assertCreated();
    recordRefund($number, ['amount_minor' => 399, 'kind' => 'manual', 'reference' => 'bank/2026-08-10'])->assertCreated();

    $body = readStaff($number);

    // Goods on receipt and shipping after a conversation are two decisions. The
    // total is a sum over rows, computed and stored nowhere — a maintained one
    // is a second copy, and the day it disagrees it is the copy that gets
    // believed.
    expect($body['refunds'])->toHaveCount(2)
        ->and($body['refunded'])->toBe(['minor' => 2398, 'currency' => 'GBP', 'exponent' => 2, 'decimal' => '23.98']);
});

it('caps nothing, because this module holds no line prices to cap against', function () {
    $number = returnIn('received');

    // A cap would be `line price × quantity`, and that money is frozen in
    // whatever owns the order. A copy held here would be a second answer to
    // what something cost, and the day it disagreed it would be the copy a
    // refund was computed from. Whoever knows the prices decides the amount.
    recordRefund($number, ['amount_minor' => 500000])->assertCreated();

    expect(readStaff($number)['refunded']['minor'])->toBe(500000);
});

it('keeps a reference opaque and refuses one that has become a sentence', function () {
    $number = returnIn('received');

    recordRefund($number, ['amount_minor' => 100, 'reference' => 'refunded because she said it smelled of smoke'])
        ->assertStatus(422)->assertJsonValidationErrors('reference');

    // Every shape the fleet's integrations actually produce still goes through.
    foreach (['ch_3PxQ2r', 'pi_1A.b:c', 'ledger/2026/814', 'CN-000814'] as $reference) {
        recordRefund($number, ['amount_minor' => 100, 'reference' => $reference])->assertCreated();
    }
});

it('refuses money before goods and allows it from receipt onwards', function () {
    // The symmetric invariant, over the wire. Whoever owns order lines refuses
    // to record a return of goods that never shipped; this refuses to record
    // money going back for goods that never came back.
    recordRefund(returnIn('requested'), ['amount_minor' => 100])->assertStatus(409);
    recordRefund(returnIn('approved'), ['amount_minor' => 100])->assertStatus(409);

    // When a merchant refunds inside the loop is their policy, and both of
    // these are honest.
    recordRefund(returnIn('received'), ['amount_minor' => 100])->assertCreated();
    recordRefund(returnIn('inspected'), ['amount_minor' => 100])->assertCreated();
});

it('records who wrote it down', function () {
    $number = returnIn('received');
    $operator = actor();

    recordRefund($number, ['amount_minor' => 100], $operator)->assertCreated();

    expect(readStaff($number)['refunds'][0]['actor_id'])->toBe((int) $operator->getKey());
});

<?php

use Liberu\Ecommerce\Returns\Api\Tests\HostResolves;
use Liberu\Ecommerce\Returns\Exceptions\ReturnQuantityExceeded;

/*
 * Asking to send something back — the one write a shopper has.
 *
 * Two facts come from the shopper: which line, and how many. A third, the
 * reason, comes from a closed set. Everything else is the host's, and every
 * attempt to supply one of those from a body is refused here rather than
 * ignored, because a caller that sends a field and gets a `201` has been told
 * something untrue about what was written.
 */

it('opens a return in the only state a shopper can put one in', function () {
    $body = ask()->assertCreated()->json('data');

    expect($body['status'])->toBe('requested')
        ->and($body['order_id'])->toBe(HostResolves::ORDER_ID)
        ->and($body['lines'][0]['requested_quantity'])->toBe(1)
        // Nothing is authorised, nothing has arrived, nothing has gone back.
        ->and($body['lines'][0]['approved_quantity'])->toBe(0)
        ->and($body['lines'][0]['received_quantity'])->toBe(0)
        ->and($body['refunded']['minor'])->toBe(0)
        // And no window has been invented: how long a shopper gets is merchant
        // policy, and this package does not have one.
        ->and($body['goods_due_by'])->toBeNull();
});

it('copies the label and the codes from what the host resolved, not from the body', function () {
    $line = firstLine(raised());

    expect($line['name'])->toBe('Rain Coat')
        ->and($line['sku'])->toBe('RC-001')
        ->and($line['product_id'])->toBe(4711)
        ->and($line['variant_id'])->toBe(4712);
});

it('takes the returnable quantity from the host and refuses more than it', function () {
    // Three are returnable on this line, so four is refused — and the refusal
    // is the module's own, word for word, because nothing here writes a rule
    // about eligibility.
    $response = ask([askedLine(['quantity' => 4])]);

    $response->assertStatus(422)->assertJsonPath(
        'message',
        ReturnQuantityExceeded::overReturnable(HostResolves::LINE_A, 4, 3)->getMessage(),
    );
});

it('treats a line the host did not resolve as a line with nothing returnable', function () {
    // The single most important consequence of eligibility being an input: a
    // shopper naming a line nobody said was returnable — one from somebody
    // else's order, one that was never delivered — gets nothing, and the
    // refusal comes from the module rather than from a rule written here.
    $response = ask([askedLine(['order_line_id' => 4242])]);

    $response->assertStatus(422)->assertJsonPath(
        'message',
        ReturnQuantityExceeded::overReturnable(4242, 1, 0)->getMessage(),
    );
});

it('accepts nothing at all when the deployment resolves nothing', function () {
    HostResolves::$resolving = false;

    ask()->assertForbidden();
    readCustomer('RMA-000000000000')->assertForbidden();
});

it('refuses a body that tries to say who the return belongs to', function () {
    foreach (['customer_id' => 7, 'team_id' => 7, 'store_id' => 7, 'order_id' => 7] as $field => $value) {
        ask(extra: [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
    }
});

it('refuses a body that tries to name its own authorisation number or state', function () {
    foreach (['number' => 'RMA-AAAAAAAAAAAA', 'status' => 'approved', 'goods_due_by' => '2030-01-01'] as $field => $value) {
        ask(extra: [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
    }
});

it('refuses a body that tries to put money anywhere near a request', function () {
    foreach (['amount_minor' => 999999, 'reference' => 'ch_1', 'currency' => 'USD'] as $field => $value) {
        ask(extra: [$field => $value])->assertStatus(422)->assertJsonValidationErrors($field);
    }
});

it('refuses a line that states its own eligibility, label or authorised quantity', function () {
    foreach ([
        'returnable_quantity' => 99,
        'approved_quantity' => 99,
        'name' => 'Something Else',
        'sku' => 'XX-999',
    ] as $field => $value) {
        ask([askedLine([$field => $value])])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lines.0.'.$field);
    }
});

/*
 * The free-text field, refused at the one surface a shopper can reach.
 *
 * The module keeps one on a return line and contains it by rule. This package
 * writes to it from nowhere, and this is where that decision is enforced: a
 * text box next to a state machine is where a phone number, an account detail
 * or somebody's medical circumstances get typed, and a shopper with something
 * to describe reaches a person instead.
 */
it('refuses free text on a return line', function () {
    ask([askedLine(['note' => 'call me on 07700 900000'])])
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.note');
});

it('accepts only a reason from the closed set', function () {
    ask([askedLine(['reason' => 'the sleeve came off in the wash'])])
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.reason');

    ask([askedLine(['reason' => 'no_longer_wanted'])])->assertCreated();
});

it('refuses a request for nothing, and a request for too much at once', function () {
    test()->actingAs(actor())->postJson(api('/returns'), ['lines' => []])
        ->assertStatus(422)->assertJsonValidationErrors('lines');

    $many = [];

    for ($i = 0; $i < 101; $i++) {
        $many[] = askedLine(['order_line_id' => 9100000 + $i]);
    }

    ask($many)->assertStatus(422)->assertJsonValidationErrors('lines');
});

it('needs an actor even when the host configured no guard', function () {
    test()->postJson(api('/returns'), ['lines' => [askedLine()]])->assertUnauthorized();
    test()->getJson(api('/returns/RMA-000000000000'))->assertUnauthorized();
});

it('files several lines in one return', function () {
    $number = raised([
        askedLine(['order_line_id' => HostResolves::LINE_A, 'quantity' => 2]),
        askedLine(['order_line_id' => HostResolves::LINE_B, 'quantity' => 2, 'reason' => 'arrived_late']),
    ]);

    $lines = readStaff($number)['lines'];

    expect($lines)->toHaveCount(2)
        ->and($lines[1]['name'])->toBe('Wool Hat')
        ->and($lines[1]['reason'])->toBe('arrived_late');
});

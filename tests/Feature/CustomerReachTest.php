<?php

use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Returns\Api\Tests\HostResolves;
use Liberu\Ecommerce\Returns\Api\Tests\TokenActor;

/*
 * **The most important file in this package.**
 *
 * The module behind it records money: an amount and a reference to a movement
 * somebody else made. So the question that decides whether a customer-reachable
 * API over it is safe is not "is each endpoint authorized" but *which of the
 * clocks can a shopper advance at all* — and the answer is one, the first.
 *
 * Every other clock is refused here by name, and refused twice over: there is
 * no route in the shopper's group that could reach it, and the route that does
 * exist needs a scope no shopper credential is issued. One test per refusal, so
 * that adding an endpoint later cannot quietly widen the answer.
 */

/** A credential of the kind a shopper's session or first-party token carries. */
function shopperToken(): TokenActor
{
    return tokenActor(['returns:customer.read', 'returns:customer.write']);
}

it('publishes two shopper operations and no others', function () {
    $customerRoutes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (str_contains($name, '.customer.')) {
            $customerRoutes[] = $name;
        }
    }

    sort($customerRoutes);

    expect($customerRoutes)->toBe([
        'returns.api.v1.customer.returns.show',
        'returns.api.v1.customer.returns.store',
    ]);
});

it('lets a shopper start the first clock and stamps nothing else', function () {
    $shopper = shopperToken();

    $body = ask(as: $shopper)->assertCreated()->json('data');

    expect($body['status'])->toBe('requested')
        ->and($body['refunded']['minor'])->toBe(0);
});

it('refuses a shopper the approval clock', function () {
    $number = returnIn('requested');

    approve($number, [], shopperToken())->assertForbidden();
});

it('refuses a shopper the receipt clock', function () {
    $number = returnIn('approved');

    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]], shopperToken())
        ->assertForbidden();
});

it('refuses a shopper the inspection clock', function () {
    $number = returnIn('received');

    inspect($number, [['order_line_id' => HostResolves::LINE_A, 'restockable' => 1]], shopperToken())
        ->assertForbidden();
});

it('refuses a shopper the resolution clock', function () {
    $number = returnIn('inspected');

    moveTo($number, 'resolved', shopperToken())->assertForbidden();
});

it('refuses a shopper the refusal and cancellation clocks', function () {
    $number = returnIn('requested');

    moveTo($number, 'refused', shopperToken())->assertForbidden();
    moveTo($number, 'cancelled', shopperToken())->assertForbidden();
});

/*
 * The one that would cost real money.
 *
 * Recording a refund is not merely outside the shopper's group — it is behind a
 * scope that the whole of the operator grant does not include, so there is no
 * credential a shopper could be over-issued that reaches it by accident.
 */
it('refuses a shopper the refund record, and refuses an operator without the money scope too', function () {
    $number = returnIn('received');

    recordRefund($number, ['amount_minor' => 1999], shopperToken())->assertForbidden();

    $operator = tokenActor(['returns:staff.read', 'returns:staff.write']);

    recordRefund($number, ['amount_minor' => 1999], $operator)->assertForbidden();

    // And nothing was written by either attempt.
    expect(readStaff($number)['refunded']['minor'])->toBe(0);
});

it('publishes no expiry over HTTP at all', function () {
    $number = returnIn('approved');

    // Refused by name in the validation rule, not merely denied by a policy —
    // the module publishes no ability for it, and an endpoint over an ability
    // nobody granted is an endpoint whose answer nobody chose. Expiry is a fact
    // about elapsed time that a host's sweep discovers.
    moveTo($number, 'expired')->assertStatus(422)->assertJsonValidationErrors('to');

    expect(readStaff($number)['status'])->toBe('approved');
});

it('refuses the three moves that have numbers attached from the transitions endpoint', function () {
    $number = returnIn('requested');

    foreach (['approved', 'received', 'inspected'] as $to) {
        moveTo($number, $to)->assertStatus(422)->assertJsonValidationErrors('to');
    }
});

/*
 * A shopper reads their own return and nothing else, and every way that can
 * fail produces the same answer.
 */
it('shows a shopper their own return, narrowed to what is theirs to see', function () {
    $shopper = actor();
    $number = raised(as: $shopper);

    $body = readCustomer($number, $shopper)->assertOk()->json('data');

    expect(array_keys($body))->toBe([
        'number', 'order_id', 'status', 'currency', 'exponent', 'goods_due_by', 'refunded', 'lines',
    ]);

    expect(array_keys($body['lines'][0]))->toBe([
        'order_line_id', 'name', 'sku', 'reason', 'requested_quantity',
        'approved_quantity', 'received_quantity', 'outstanding_quantity',
    ]);
});

it('answers a miss, another shopper and another tenant identically', function () {
    $shopper = actor();
    $mine = raised(as: $shopper);

    $stranger = actor();
    $theirs = raised(as: $stranger);

    $missing = readCustomer('RMA-000000000000', $shopper);
    $somebodyElses = readCustomer($theirs, $shopper);

    $missing->assertNotFound();
    $somebodyElses->assertNotFound();

    // Byte for byte. A differing answer turns a guess into an oracle: walk the
    // number space, keep the hits.
    expect($somebodyElses->getContent())->toBe($missing->getContent())
        ->and($somebodyElses->getStatusCode())->toBe($missing->getStatusCode());

    // And the one that is theirs still reads.
    readCustomer($mine, $shopper)->assertOk();
});

it('never publishes a refund reference to a shopper', function () {
    $shopper = actor();
    $number = returnIn('received', $shopper);

    recordRefund($number, ['amount_minor' => 1999, 'reference' => 'ch_3PxQ.internal'])->assertCreated();

    $body = readCustomer($number, $shopper)->assertOk()->json('data');

    // The amount, yes — it is their money. The handle on the movement inside
    // whatever actually holds it, no.
    expect($body['refunded']['minor'])->toBe(1999)
        ->and(json_encode($body))->not->toContain('ch_3PxQ');
});

it('never publishes a disposition to a shopper', function () {
    $shopper = actor();
    $number = raised(as: $shopper);

    approve($number)->assertOk();
    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]])->assertOk();
    inspect($number, [['order_line_id' => HostResolves::LINE_A, 'restockable' => 0, 'rejected' => 1]])->assertOk();

    $line = readCustomer($number, $shopper)->assertOk()->json('data.lines.0');

    // A merchant tells somebody their return was rejected. A self-service page
    // is not the merchant, and finding out this way puts the conversation in
    // the wrong order.
    expect($line)->not->toHaveKey('rejected_quantity')
        ->and($line)->not->toHaveKey('restockable_quantity');

    // The operator's view still carries both.
    expect(firstLine($number)['rejected_quantity'])->toBe(1);
});

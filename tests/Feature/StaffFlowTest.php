<?php

use Liberu\Ecommerce\Returns\Api\Tests\HostResolves;
use Liberu\Ecommerce\Returns\Api\Tests\TestCase;

/*
 * The five clocks, walked end to end over the wire.
 *
 * Every fixture here is reached through legal moves only. A return that arrived
 * at `inspected` without anything having been received is a fixture that cannot
 * happen, and a test standing on one proves nothing about the invariant it is
 * there to check.
 */

it('walks a return from asked to finished', function () {
    $number = raised([askedLine(['quantity' => 3])]);

    expect(readStaff($number)['status'])->toBe('requested');

    approve($number, ['quantities' => [HostResolves::LINE_A => 2], 'goods_due_by' => '2030-01-01T00:00:00+00:00'])
        ->assertOk();

    $body = readStaff($number);

    expect($body['status'])->toBe('approved')
        ->and($body['goods_due_by'])->toStartWith('2030-01-01')
        // Requested and approved are separate facts, and both are kept.
        ->and($body['lines'][0]['requested_quantity'])->toBe(3)
        ->and($body['lines'][0]['approved_quantity'])->toBe(2);

    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]])->assertOk();

    expect(readStaff($number)['status'])->toBe('received');

    // A second parcel is another receipt, not another state, and its quantity
    // is a delta rather than a new total.
    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]])->assertOk();

    $line = firstLine($number);

    expect($line['received_quantity'])->toBe(2)
        ->and($line['outstanding_quantity'])->toBe(0);

    inspect($number, [['order_line_id' => HostResolves::LINE_A, 'restockable' => 1, 'rejected' => 1]])->assertOk();

    $body = readStaff($number);

    expect($body['status'])->toBe('inspected')
        ->and($body['restockable_quantity'])->toBe(1)
        ->and($body['lines'][0]['rejected_quantity'])->toBe(1)
        ->and($body['lines'][0]['uninspected_quantity'])->toBe(0);

    moveTo($number, 'resolved', reason: 'refund-issued')->assertOk();

    expect(readStaff($number)['status'])->toBe('resolved');
});

it('invents no returns window when the merchant supplies none', function () {
    $number = returnIn('approved');

    // Thirty days is a policy, and a package that defaulted to it would have
    // written somebody's returns policy into a constant. With none supplied the
    // return simply never appears in the host's expiry sweep.
    expect(readStaff($number)['goods_due_by'])->toBeNull();
});

it('allows a short receipt and keeps the shortfall visible', function () {
    $number = raised([askedLine(['quantity' => 3])]);

    approve($number)->assertOk();
    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 2]])->assertOk();

    $line = firstLine($number);

    // Two arriving against three authorised is what a courier does. Nothing is
    // refused and nothing is topped up.
    expect($line['received_quantity'])->toBe(2)
        ->and($line['shortfall_quantity'])->toBe(1);
});

it('refuses to finish a return whose goods never came', function () {
    $number = returnIn('approved');

    // The illegal move that matters most: resolving straight from approved is a
    // refund for a parcel nobody has, and it is exactly the move an impatient
    // support queue would like to make.
    moveTo($number, 'resolved')->assertStatus(409);

    expect(readStaff($number)['status'])->toBe('approved');
});

it('refuses a move out of a terminal state, and writes nothing when it does', function () {
    $number = returnIn('cancelled');

    moveTo($number, 'resolved')->assertStatus(409);

    $body = readStaff($number);

    expect($body['status'])->toBe('cancelled');
});

it('refuses a no-op rather than stamping a timestamp twice', function () {
    $number = returnIn('requested');

    moveTo($number, 'cancelled')->assertOk();
    moveTo($number, 'cancelled')->assertStatus(409);
});

it('lists only the open returns of the actor\'s own team', function () {
    $mine = returnIn('requested');
    $finished = returnIn('cancelled');

    // A return filed by another business entirely.
    HostResolves::$teamId = TestCase::OTHER_TEAM_ID;
    $theirs = raised();
    HostResolves::$teamId = TestCase::TEAM_ID;

    $numbers = array_column((array) test()->actingAs(actor())->getJson(api('/staff/returns'))->assertOk()->json('data'), 'number');

    expect($numbers)->toContain($mine)
        ->and($numbers)->not->toContain($finished)
        ->and($numbers)->not->toContain($theirs);
});

it('pages the listing and refuses a page bigger than the ceiling', function () {
    returnIn('requested');

    test()->actingAs(actor())->getJson(api('/staff/returns?per_page=1'))
        ->assertOk()
        ->assertJsonPath('per_page', 1);

    test()->actingAs(actor())->getJson(api('/staff/returns?per_page=10000'))
        ->assertStatus(422)
        ->assertJsonValidationErrors('per_page');
});

it('keeps a reason to a slug so nothing that needs redacting reaches the event log', function () {
    $number = returnIn('requested');

    moveTo($number, 'cancelled', reason: 'shopper said their email is bob@example.test')
        ->assertStatus(422)
        ->assertJsonValidationErrors('reason');

    moveTo($number, 'cancelled', reason: 'shopper-changed-mind')->assertOk();
});

it('needs an actor on every operator route even when the host configured no guard', function () {
    // No fixture is built first, deliberately: `actingAs` persists for the rest
    // of a test, so a suite that raised a return here would be asserting that an
    // *authenticated* request is refused, which is not the claim.
    $number = 'RMA-000000000000';

    test()->getJson(api('/staff/returns'))->assertUnauthorized();
    test()->getJson(api('/staff/returns/'.$number))->assertUnauthorized();
    test()->postJson(api('/staff/returns/'.$number.'/approval'))->assertUnauthorized();
    test()->postJson(api('/staff/returns/'.$number.'/transitions'), ['to' => 'refused'])->assertUnauthorized();
    test()->postJson(api('/staff/returns/'.$number.'/receipts'), [])->assertUnauthorized();
    test()->postJson(api('/staff/returns/'.$number.'/inspection'), [])->assertUnauthorized();
    test()->postJson(api('/staff/returns/'.$number.'/refunds'), [])->assertUnauthorized();
});

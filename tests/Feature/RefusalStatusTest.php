<?php

use Liberu\Ecommerce\Returns\Api\Http\Refusals;
use Liberu\Ecommerce\Returns\Api\Tests\HostResolves;
use Liberu\Ecommerce\Returns\Enums\ReturnStatus;
use Liberu\Ecommerce\Returns\Exceptions\IllegalReturnTransition;
use Liberu\Ecommerce\Returns\Exceptions\ReturnNotRefundable;
use Liberu\Ecommerce\Returns\Exceptions\ReturnQuantityExceeded;
use Liberu\Ecommerce\Returns\Exceptions\UnexpectedReturnLine;

/*
 * Every refusal the module can state, held against the status this transport
 * answers with — and against the module's own message factory.
 *
 * The module publishes two classes for the two opposite failures a receiving
 * desk sees, which is the design the fleet asked for and it is why most of the
 * mapping is a plain `instanceof`. But two of those classes each still cover
 * conditions on **both sides** of the line between "your request is wrong" and
 * "the resource refuses it", and getting that wrong costs a client either way:
 * told to retry something that can never succeed, or told to give up on
 * something an operator could have fixed in a second.
 *
 * So each side is pinned twice over — the status, and the exact message the
 * module's own factory produces for those arguments. If the module rewords a
 * refusal, **this suite goes red**, which is a build somebody fixes; the
 * alternative is a client silently receiving the other tier's advice.
 */

it('answers a request for more than the host said was returnable as a correctable body', function () {
    ask([askedLine(['quantity' => 4])])
        ->assertStatus(422)
        ->assertJsonPath('message', ReturnQuantityExceeded::overReturnable(HostResolves::LINE_A, 4, 3)->getMessage());
});

it('answers an authorisation larger than the request as a conflict', function () {
    $number = returnIn('requested');

    approve($number, ['quantities' => [HostResolves::LINE_A => 5]])
        ->assertStatus(409)
        ->assertJsonPath('message', ReturnQuantityExceeded::overRequested(HostResolves::LINE_A, 5, 1)->getMessage());
});

it('answers goods beyond what was authorised as a conflict, because an operator can raise it', function () {
    $number = returnIn('approved');

    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 3]])
        ->assertStatus(409)
        ->assertJsonPath('message', ReturnQuantityExceeded::overApproved(HostResolves::LINE_A, 3, 1)->getMessage());
});

it('answers a disposition beyond what arrived as a conflict', function () {
    $number = raised([askedLine(['quantity' => 2])]);

    approve($number)->assertOk();
    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]])->assertOk();

    inspect($number, [['order_line_id' => HostResolves::LINE_A, 'restockable' => 2]])
        ->assertStatus(409)
        ->assertJsonPath('message', ReturnQuantityExceeded::overReceived(HostResolves::LINE_A, 2, 1)->getMessage());
});

it('answers goods naming a line this return never asked for as a correctable body', function () {
    $number = returnIn('approved');

    // Permanent for *this* return: no amendment makes the parcel belong to it.
    // The remedy is a new request, which is a different body.
    receive($number, [['order_line_id' => 4242, 'quantity' => 1]])
        ->assertStatus(422)
        ->assertJsonPath('message', UnexpectedReturnLine::notRequested($number, 4242)->getMessage());
});

it('answers goods against a return that is not open to them as a conflict', function () {
    $number = returnIn('requested');

    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]])
        ->assertStatus(409)
        ->assertJsonPath('message', UnexpectedReturnLine::notOpenToGoods($number, 'requested')->getMessage());
});

it('answers an inspection of goods that never arrived as a correctable body', function () {
    $number = raised([
        askedLine(['order_line_id' => HostResolves::LINE_A]),
        askedLine(['order_line_id' => HostResolves::LINE_B]),
    ]);

    approve($number)->assertOk();
    receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]])->assertOk();

    inspect($number, [['order_line_id' => HostResolves::LINE_B, 'restockable' => 1]])
        ->assertStatus(422)
        ->assertJsonPath('message', UnexpectedReturnLine::nothingToInspect($number, HostResolves::LINE_B)->getMessage());
});

it('answers money against a return that has taken delivery of nothing as a conflict', function () {
    $number = returnIn('approved');

    recordRefund($number, ['amount_minor' => 1999])
        ->assertStatus(409)
        ->assertJsonPath('message', ReturnNotRefundable::nothingReceived($number, 'approved')->getMessage());
});

it('answers an illegal move as a conflict and never as a server error', function () {
    $number = returnIn('approved');

    moveTo($number, 'resolved')
        ->assertStatus(409)
        ->assertJsonPath('message', IllegalReturnTransition::from(ReturnStatus::Approved, ReturnStatus::Resolved)->getMessage());
});

it('answers an amount more precise than its currency as a correctable body', function () {
    $number = returnIn('received');

    // Refused rather than rounded, so the rounding stays a decision somebody
    // made rather than one a transport made on a refund.
    recordRefund($number, ['amount_decimal' => '19.995'])->assertStatus(422);
});

/*
 * The three refusals HTTP cannot reach, because validation answers first.
 *
 * They are still classified, because a rule at the edge is a thing somebody
 * relaxes and the classification must not be the thing that then goes wrong.
 */
it('classifies the refusals validation gets to first', function () {
    expect(Refusals::statusFor(UnexpectedReturnLine::nothingToReturn()))->toBe(422)
        ->and(Refusals::statusFor(ReturnQuantityExceeded::notPositive(0)))->toBe(422)
        ->and(Refusals::statusFor(ReturnNotRefundable::notPositive(-1)))->toBe(422)
        ->and(Refusals::statusFor(ReturnNotRefundable::currencyMismatch('GBP', 'USD')))->toBe(422);
});

it('falls back to a conflict for a refusal it cannot recognise', function () {
    // What a reworded message would do until somebody fixes this package: a
    // client that gives up on a state refusal has lost nothing it could have
    // fixed by editing its body, which is the safer of the two wrong answers.
    expect(Refusals::statusFor(new RuntimeException('something nobody has written yet')))->toBe(409);
});

it('never answers a refusal with a server error', function () {
    $number = returnIn('approved');

    foreach ([
        fn () => moveTo($number, 'resolved'),
        fn () => receive($number, [['order_line_id' => 4242, 'quantity' => 1]]),
        fn () => receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 9]]),
        fn () => recordRefund($number, ['amount_minor' => 1]),
        fn () => inspect($number, [['order_line_id' => HostResolves::LINE_A, 'restockable' => 1]]),
    ] as $attempt) {
        expect($attempt()->getStatusCode())->toBeLessThan(500);
    }
});

<?php

use Liberu\Ecommerce\Returns\Api\Tests\TestCase;

/*
 * The authorisation number, treated as capability-adjacent.
 *
 * A return authorisation is a claim on goods and on a decision about money. Its
 * number is read down a telephone, written on a box and typed into a
 * self-service page, so it cannot be a secret — but it is the handle everything
 * about a return is reached by, and a guessable one is a claim anybody can
 * make. Three properties are what keep it honest, and each is pinned here: the
 * module mints it, a client never chooses it, and a guess learns nothing from
 * having been wrong.
 */

it('mints a number a client never supplied, from something other than a counter', function () {
    $numbers = [];

    for ($i = 0; $i < 12; $i++) {
        $numbers[] = raised();
    }

    foreach ($numbers as $number) {
        expect($number)->toMatch('/^RMA-[0-9A-F]{12}$/');
    }

    // Twelve hex characters is forty-eight bits from the platform's random
    // source. Distinctness is the observable part of that; the shape above is
    // the rest.
    expect(array_unique($numbers))->toHaveCount(12);

    // And it is not a counter with a prefix: consecutive returns are not
    // consecutive numbers, so holding one tells you nothing about the next.
    expect($numbers[1])->not->toBe($numbers[0]);
});

it('refuses a number a client chose rather than filing under it', function () {
    ask(extra: ['number' => 'RMA-AAAAAAAAAAAA'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('number');

    readCustomer('RMA-AAAAAAAAAAAA')->assertNotFound();
});

it('answers an operator the same way for a number that is missing and one that is another tenant\'s', function () {
    // A staff surface is a shared support queue, and telling one team's
    // operator that another team's number is real turns it into an enumeration
    // surface. This is stricter than the fleet's sibling package over orders,
    // and the difference is that a number here is minted to be quoted.
    $theirs = raised();

    $stranger = actor(TestCase::OTHER_TEAM_ID);

    $missing = readStaffResponse('RMA-000000000000', $stranger);
    $crossTenant = readStaffResponse($theirs, $stranger);

    $missing->assertNotFound();
    $crossTenant->assertNotFound();

    expect($crossTenant->getContent())->toBe($missing->getContent());
});

it('answers every write against a number an operator cannot see the same way as a miss', function () {
    $theirs = returnIn('approved');

    $stranger = actor(TestCase::OTHER_TEAM_ID);

    // Not 403. A refusal that distinguishes "not yours" from "not there" is the
    // same oracle wearing a different status.
    approve($theirs, [], $stranger)->assertNotFound();
    moveTo($theirs, 'cancelled', $stranger)->assertNotFound();
    receive($theirs, [['order_line_id' => 1, 'quantity' => 1]], $stranger)->assertNotFound();
    recordRefund($theirs, ['amount_minor' => 1], $stranger)->assertNotFound();
});

it('keeps a malformed number away from the database entirely', function () {
    // The route segment is constrained, so a scanner walking the path space is
    // refused by the router rather than by a query.
    test()->actingAs(actor())
        ->getJson(api('/staff/returns/'.str_repeat('x', 40)))
        ->assertNotFound();
});

it('still answers 403 where the refusal is about the credential and not about a number', function () {
    // The counterpart to everything above. An actor in no team is refused the
    // listing outright, and that answer names no return, so there is nothing
    // for it to confirm. Hiding it as a 404 would be worse: it would tell an
    // operator whose team assignment is broken that the queue is empty.
    raised();

    test()->actingAs(actor(null))->getJson(api('/staff/returns'))->assertForbidden();

    test()->actingAs(actor())->getJson(api('/staff/returns'))->assertOk();
});

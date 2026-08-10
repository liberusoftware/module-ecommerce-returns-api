<?php

use Illuminate\Testing\TestResponse;
use Liberu\Ecommerce\Returns\Api\Tests\HostResolves;
use Liberu\Ecommerce\Returns\Api\Tests\NoGroupsTestCase;
use Liberu\Ecommerce\Returns\Api\Tests\StaffOnlyTestCase;
use Liberu\Ecommerce\Returns\Api\Tests\TestCase;
use Liberu\Ecommerce\Returns\Api\Tests\TokenActor;
use Liberu\PackageTestbench\TestUser;
use Liberu\PackageTestbench\UsesTestUser;

uses(TestCase::class, UsesTestUser::class)->in(__DIR__.'/Feature');

/*
 * Its own directory rather than its own `uses()` line: Pest binds one test case
 * per folder, and a file claiming a second one inside a folder that already has
 * one is a hard error.
 */
uses(StaffOnlyTestCase::class, UsesTestUser::class)->in(__DIR__.'/OptIn');

uses(NoGroupsTestCase::class, UsesTestUser::class)->in(__DIR__.'/None');

/**
 * An actor working in a team.
 *
 * `current_team_id` is set in memory rather than migrated onto the users table:
 * the policy reads it as a property and nothing here persists the user again,
 * so a column would be a fixture pretending to be a schema.
 *
 * The default team is {@see TestCase::TEAM_ID}, which is nine million and
 * change rather than `1` so that it cannot collide with an id the user factory
 * handed out — a collision there makes a cross-tenant test pass for the wrong
 * reason.
 */
function actor(?int $teamId = TestCase::TEAM_ID): TestUser
{
    $user = TestUser::factory()->create();
    $user->current_team_id = $teamId;

    return $user;
}

/**
 * The same actor, holding a token that grants exactly these scopes.
 *
 * Created through {@see TestUser}'s factory and re-read as the subclass,
 * because the factory builds the model it is bound to and the two share a
 * table. What matters to the middleware is the `tokenCan()` answer, not the
 * class.
 *
 * @param  list<string>  $abilities
 */
function tokenActor(array $abilities, ?int $teamId = TestCase::TEAM_ID): TokenActor
{
    $token = TokenActor::query()->findOrFail(TestUser::factory()->create()->getKey());
    $token->current_team_id = $teamId;
    $token->abilities = $abilities;

    return $token;
}

/*
 * Every fixture in this suite is built through the API itself.
 *
 * That is deliberate for an adapter: a return raised by a `POST` is a return a
 * client can actually reach, and a fixture a factory forced into a shape no
 * request can produce would prove nothing about the transport.
 */

/** The base path both groups hang off. */
function api(string $path = ''): string
{
    return '/api/v1'.$path;
}

/**
 * One line a shopper asks to send back.
 *
 * Two fields and a slug. Everything else about the line — what is left to
 * return, what it is called, its code — is the host's, and a body that carried
 * any of it would be refused.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function askedLine(array $overrides = []): array
{
    return array_replace([
        'order_line_id' => HostResolves::LINE_A,
        'quantity' => 1,
        'reason' => 'faulty',
    ], $overrides);
}

/**
 * Ask to send something back.
 *
 * @param  list<array<string, mixed>>|null  $lines
 * @param  array<string, mixed>  $extra  fields a caller has no business sending
 */
function ask(?array $lines = null, ?TestUser $as = null, array $extra = []): TestResponse
{
    return test()->actingAs($as ?? actor())
        ->postJson(api('/returns'), array_replace(['lines' => $lines ?? [askedLine()]], $extra));
}

/** The number of a return that has just been asked for. */
function raised(?array $lines = null, ?TestUser $as = null): string
{
    return (string) ask($lines, $as)->assertCreated()->json('data.number');
}

function readCustomer(string $number, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())->getJson(api('/returns/'.$number));
}

function readStaffResponse(string $number, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())->getJson(api('/staff/returns/'.$number));
}

/** @return array<string, mixed> */
function readStaff(string $number, ?TestUser $as = null): array
{
    return (array) readStaffResponse($number, $as)->assertOk()->json('data');
}

/** @return array<string, mixed> */
function firstLine(string $number): array
{
    /** @var array<string, mixed> $line */
    $line = readStaff($number)['lines'][0];

    return $line;
}

/** @param  array<string, mixed>  $body */
function approve(string $number, array $body = [], ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())->postJson(api('/staff/returns/'.$number.'/approval'), $body);
}

/** @param  list<array<string, mixed>>  $receipts */
function receive(string $number, array $receipts, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())
        ->postJson(api('/staff/returns/'.$number.'/receipts'), ['receipts' => $receipts]);
}

/** @param  list<array<string, mixed>>  $dispositions */
function inspect(string $number, array $dispositions, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())
        ->postJson(api('/staff/returns/'.$number.'/inspection'), ['dispositions' => $dispositions]);
}

function moveTo(string $number, string $to, ?TestUser $as = null, ?string $reason = null): TestResponse
{
    return test()->actingAs($as ?? actor())->postJson(
        api('/staff/returns/'.$number.'/transitions'),
        $reason === null ? ['to' => $to] : ['to' => $to, 'reason' => $reason],
    );
}

/** @param  array<string, mixed>  $body */
function recordRefund(string $number, array $body, ?TestUser $as = null): TestResponse
{
    return test()->actingAs($as ?? actor())->postJson(api('/staff/returns/'.$number.'/refunds'), $body);
}

/**
 * A return sitting in a given state, reached only through legal moves.
 *
 * There is no factory shortcut here on purpose: a return that arrived at
 * `inspected` without anything having been received is a fixture that cannot
 * happen, and a test standing on one proves nothing about the invariant it is
 * there to check.
 */
function returnIn(string $status, ?TestUser $shopper = null): string
{
    $number = raised(null, $shopper);
    $staff = actor();

    foreach (match ($status) {
        'requested' => [],
        'approved' => ['approve'],
        'received' => ['approve', 'receive'],
        'inspected' => ['approve', 'receive', 'inspect'],
        'resolved' => ['approve', 'receive', 'inspect', 'resolved'],
        'refused' => ['refused'],
        'cancelled' => ['cancelled'],
    } as $step) {
        match ($step) {
            'approve' => approve($number, [], $staff)->assertOk(),
            'receive' => receive($number, [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]], $staff)->assertOk(),
            'inspect' => inspect($number, [['order_line_id' => HostResolves::LINE_A, 'restockable' => 1]], $staff)->assertOk(),
            default => moveTo($number, $step, $staff)->assertOk(),
        };
    }

    return $number;
}

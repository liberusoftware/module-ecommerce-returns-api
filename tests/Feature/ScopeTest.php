<?php

use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Returns\Api\Http\Scopes;
use Liberu\Ecommerce\Returns\Api\Tests\HostResolves;

/*
 * A token may only do what it was issued for.
 *
 * A narrowing, never a widening: the module's policy still runs and still
 * decides on every operator route, and a token carrying every scope gets
 * exactly the access its owner has.
 */

it('issues a scope for every route it registers, and issues only scopes it publishes', function () {
    $seen = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (! str_starts_with($name, 'returns.api.')) {
            continue;
        }

        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }

            $scope = Scopes::forRoute($name, $method);

            expect($scope)->not->toBeNull($name.' has no scope')
                ->and($scope)->toBeIn(Scopes::ALL);

            $seen[] = $scope;
        }
    }

    // And nothing is published that nothing enforces: a scope with no route
    // behind it is a promise to a token issuer that nothing checks.
    sort($seen);
    $seen = array_values(array_unique($seen));
    $all = Scopes::ALL;
    sort($all);

    expect($seen)->toBe($all);
});

it('answers a route that is not this package\'s with no scope at all', function () {
    expect(Scopes::forRoute('somebody.else.route', 'GET'))->toBeNull()
        ->and(Scopes::forRoute('', 'POST'))->toBeNull();
});

it('reads the audience off the name and the tier off the method', function () {
    expect(Scopes::forRoute('returns.api.v1.customer.returns.show', 'GET'))->toBe('returns:customer.read')
        ->and(Scopes::forRoute('returns.api.v1.customer.returns.store', 'POST'))->toBe('returns:customer.write')
        ->and(Scopes::forRoute('returns.api.v1.staff.returns.index', 'GET'))->toBe('returns:staff.read')
        ->and(Scopes::forRoute('returns.api.v1.staff.approval.store', 'POST'))->toBe('returns:staff.write')
        // The one that earns the file: recording money is a third audience.
        ->and(Scopes::forRoute('returns.api.v1.refunds.store', 'POST'))->toBe('returns:refunds.write');
});

it('is unaffected by a host that renames the version segment', function () {
    // The version is configuration and a host may set it to anything, including
    // something with a dot in it. Matching on the audience segment rather than
    // on position is what keeps that from shifting the answer.
    expect(Scopes::forRoute('returns.api.2026.03.1.staff.returns.index', 'GET'))->toBe('returns:staff.read');
});

it('refuses a token that is missing the scope, and names the one it wanted', function () {
    $number = returnIn('requested');

    $response = approve($number, [], tokenActor(['returns:staff.read']));

    $response->assertForbidden();

    expect((string) $response->json('message'))->toContain('returns:staff.write');
});

it('lets a token through when it carries the scope', function () {
    $number = returnIn('requested');

    approve($number, [], tokenActor(['returns:staff.write']))->assertOk();
});

it('governs a session actor by the policy alone, because there is no token to narrow', function () {
    // A first-party caller with a session carries no scope list. That is not a
    // hole: the policy still answers, and the OpenAPI document says so.
    $number = returnIn('requested');

    approve($number, [], actor())->assertOk();
});

it('narrows a shopper token to the shopper surface and nothing else', function () {
    $shopper = tokenActor(['returns:customer.read', 'returns:customer.write']);

    ask(as: $shopper)->assertCreated();

    test()->actingAs($shopper)->getJson(api('/staff/returns'))->assertForbidden();

    receive(returnIn('approved'), [['order_line_id' => HostResolves::LINE_A, 'quantity' => 1]], $shopper)
        ->assertForbidden();
});

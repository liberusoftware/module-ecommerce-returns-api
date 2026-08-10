<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Liberu\Ecommerce\Returns\Api\Http\Scopes;
use Liberu\Ecommerce\Returns\Enums\RefundKind;
use Liberu\Ecommerce\Returns\Enums\ReturnReason;
use Liberu\Ecommerce\Returns\Enums\ReturnStatus;

/*
 * The document and the routes, held against each other.
 *
 * A hand-written specification with no test like this is a specification that
 * is wrong within a month — the drift is silent, and the first person to notice
 * is a consumer who wrote a client against it. So every registered route must
 * have an operation and every operation a route, in both directions; the scope
 * an operation advertises must be the one the middleware enforces; and the
 * transition table the document publishes must be the one the enumeration
 * enforces. A documented control that does not exist is worse than an absent
 * one.
 */

/** @return array<string, mixed> */
function document(): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2).'/resources/openapi/returns.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    return $decoded;
}

/**
 * Every registered operation, as `method /path`, mapped to its route name.
 *
 * The prefix is stripped because the document's paths are relative to the
 * `servers` entry, which is where the configurable prefix and version live.
 *
 * @return array<string, string>
 */
function registeredOperations(): array
{
    $prefix = config('returns-api.prefix').'/'.config('returns-api.version').'/';
    $operations = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $name = (string) $route->getName();

        if (! str_starts_with($name, 'returns.api.')) {
            continue;
        }

        foreach ($route->methods() as $method) {
            // Laravel registers HEAD alongside every GET. The document
            // describes GET, and OpenAPI says HEAD follows it.
            if ($method === 'HEAD') {
                continue;
            }

            $operations[strtolower($method).' /'.Str::after($route->uri(), $prefix)] = $name;
        }
    }

    return $operations;
}

/**
 * An operation's documented statuses, as strings.
 *
 * Cast back deliberately: a JSON object keyed `"409"` decodes into a PHP array
 * keyed by the *integer* 409, and comparing those against the codes as written
 * would fail for reasons that have nothing to do with the document.
 *
 * @param  array<string, mixed>  $operation
 * @return list<string>
 */
function statusesOf(array $operation): array
{
    return array_map(strval(...), array_keys($operation['responses']));
}

it('describes every route it registers, and registers every route it describes', function () {
    $described = [];

    foreach (document()['paths'] as $path => $methods) {
        foreach (array_keys($methods) as $method) {
            $described[] = $method.' '.$path;
        }
    }

    $registered = array_keys(registeredOperations());

    sort($described);
    sort($registered);

    expect($described)->toBe($registered);
});

it('gives every operation a stable, unique identifier', function () {
    $ids = [];

    foreach (document()['paths'] as $methods) {
        foreach ($methods as $operation) {
            expect($operation['operationId'])->toBeString()->not->toBeEmpty();
            $ids[] = $operation['operationId'];
        }
    }

    expect($ids)->toHaveCount(count(array_unique($ids)));
});

it('carries deprecation metadata on every operation before anything is deprecated', function () {
    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            expect($operation['deprecated'])->toBeBool("{$method} {$path} declares no deprecated flag")
                ->and($operation['x-liberu-deprecation'])->toHaveKeys(['since', 'sunset', 'successor']);
        }
    }
});

it('advertises exactly the scope the middleware enforces', function () {
    $routes = registeredOperations();

    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $advertised = $operation['security'][0]['returnsToken'];
            $enforced = Scopes::forRoute($routes[$method.' '.$path], $method);

            expect($advertised)->toBe([$enforced], "{$method} {$path} advertises a scope it does not enforce");
        }
    }
});

it('names only scopes the security scheme declares', function () {
    $declared = array_keys(document()['components']['securitySchemes']['returnsToken']['flows']['clientCredentials']['scopes']);

    expect($declared)->toBe(Scopes::ALL);
});

it('tags every operation with the route group that has to be opted in for it to exist', function () {
    $routes = registeredOperations();

    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $group = $operation['x-liberu-route-group'];
            $name = $routes[$method.' '.$path];

            expect($group)->toBeIn(['customer', 'staff']);

            // The shopper group's routes all carry the audience in their name;
            // the operator group's are everything else, including the one whose
            // name deliberately sits outside that segment so that recording
            // money is its own grant.
            expect(str_contains($name, '.customer.'))
                ->toBe($group === 'customer', "{$method} {$path} is tagged with the wrong group");
        }
    }
});

/*
 * This package publishes no anonymous operation at all, and a consumer must be
 * able to see that without running the code.
 *
 * Every path either records something about somebody's order or reads it, and
 * one of them writes an amount of money into an accounting record. All of them
 * need somebody to be answerable.
 */
it('states on every operation that it needs an actor, and documents the refusal', function () {
    foreach (document()['paths'] as $path => $methods) {
        foreach ($methods as $method => $operation) {
            $statuses = statusesOf($operation);

            expect($operation['x-liberu-anonymous'])->toBeFalse("{$method} {$path} claims to need no actor");

            // `toContain` is variadic, so a message passed to it becomes another
            // value it looks for. The membership test carries the message
            // instead.
            expect(in_array('401', $statuses, true))
                ->toBeTrue("{$method} {$path} does not document its 401");

            expect(in_array('429', $statuses, true))
                ->toBeTrue("{$method} {$path} does not document the rate limiter's refusal");
        }
    }
});

it('is an OpenAPI 3.1 document at the version this package ships', function () {
    $manifest = json_decode(
        (string) file_get_contents(dirname(__DIR__, 2).'/module.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );

    expect(document()['openapi'])->toStartWith('3.1.')
        ->and(document()['info']['version'])->toBe($manifest['version']);
});

/*
 * The transition table, published so a client does not have to discover it by
 * being refused — and checked against the enumeration, so it cannot quietly go
 * stale.
 */
it('publishes the legal transitions, and publishes the ones the module actually allows', function () {
    $documented = document()['paths']['/staff/returns/{number}/transitions']['post']['x-liberu-transitions'];

    $actual = [];

    foreach (ReturnStatus::cases() as $status) {
        $actual[$status->value] = array_map(
            fn (ReturnStatus $next): string => $next->value,
            $status->allowedTransitions(),
        );
    }

    expect($documented)->toBe($actual);

    // Eight legal moves out of fifty-six ordered pairs. A document that listed
    // more would be promising a move the module throws on.
    expect(array_sum(array_map(count(...), $documented)))->toBe(8);
});

/*
 * What this endpoint will accept is a strict subset of what the module allows,
 * and the document has to say which — otherwise a client reads the table above
 * and writes an integration against a destination no route publishes.
 */
it('publishes only the three destinations this endpoint accepts, and not expiry', function () {
    $operation = document()['paths']['/staff/returns/{number}/transitions']['post'];

    $publishable = $operation['x-liberu-publishable-transitions'];

    expect($publishable)->toBe(['refused', 'cancelled', 'resolved'])
        // Approval, receipt and inspection each carry numbers and have their
        // own operation; expiry is a fact about elapsed time that a host's
        // sweep discovers, and the module publishes no ability for it.
        ->and($publishable)->not->toContain(ReturnStatus::Expired->value)
        ->and($publishable)->not->toContain(ReturnStatus::Approved->value)
        ->and($publishable)->not->toContain(ReturnStatus::Received->value)
        ->and($publishable)->not->toContain(ReturnStatus::Inspected->value);

    // Every one of them is a state the module has.
    foreach ($publishable as $status) {
        expect(ReturnStatus::tryFrom($status))->not->toBeNull();
    }
});

it('documents a conflict wherever a state can refuse, and never a five hundred', function () {
    foreach ([
        '/staff/returns/{number}/transitions',
        '/staff/returns/{number}/receipts',
        '/staff/returns/{number}/refunds',
    ] as $path) {
        expect(in_array('409', statusesOf(document()['paths'][$path]['post']), true))
            ->toBeTrue("{$path} does not document its conflict");
    }

    foreach (document()['paths'] as $methods) {
        foreach ($methods as $operation) {
            foreach (statusesOf($operation) as $status) {
                expect((int) $status)->toBeLessThan(500);
            }
        }
    }
});

it('publishes money in exactly one shape', function () {
    $money = document()['components']['schemas']['Money'];

    expect($money['required'])->toBe(['minor', 'currency', 'exponent', 'decimal'])
        ->and($money['properties']['minor']['type'])->toBe('integer')
        // A string, because a JSON number is a float in most parsers and 19.99
        // does not exist as one.
        ->and($money['properties']['decimal']['type'])->toBe('string')
        ->and($money['additionalProperties'])->toBeFalse();
});

it('publishes the closed sets as the module defines them', function () {
    $reasons = document()['components']['schemas']['ReturnReason']['enum'];
    $kinds = document()['components']['schemas']['RefundKind']['enum'];

    expect($reasons)->toBe(array_column(ReturnReason::cases(), 'value'))
        ->and($kinds)->toBe(array_column(RefundKind::cases(), 'value'));
});

/*
 * Both projections, documented exactly as they are serialised.
 *
 * Held against a real response rather than against a list typed twice, because
 * two hand-maintained lists drift in opposite directions and both look right.
 */
it('documents the operator projection as the endpoints actually serialise it', function () {
    $number = returnIn('received');
    recordRefund($number, ['amount_minor' => 100, 'reference' => 'cn_1'])->assertCreated();

    $documented = document()['components']['schemas']['StaffReturn'];
    $line = document()['components']['schemas']['StaffLine'];
    $refund = document()['components']['schemas']['Refund'];

    $body = readStaff($number);

    expect(array_keys($documented['properties']))->toBe(array_keys($body))
        ->and(array_keys($line['properties']))->toBe(array_keys($body['lines'][0]))
        ->and(array_keys($refund['properties']))->toBe(array_keys($body['refunds'][0]))
        ->and($documented['additionalProperties'])->toBeFalse();
});

it('documents the shopper projection as the endpoint actually serialises it', function () {
    $shopper = actor();
    $number = raised(as: $shopper);

    $documented = document()['components']['schemas']['CustomerReturn'];
    $line = document()['components']['schemas']['CustomerLine'];

    $body = (array) readCustomer($number, $shopper)->assertOk()->json('data');

    expect(array_keys($documented['properties']))->toBe(array_keys($body))
        ->and(array_keys($line['properties']))->toBe(array_keys($body['lines'][0]))
        ->and($documented['additionalProperties'])->toBeFalse();
});

it('refuses in the document what the shopper endpoint refuses in the body', function () {
    $request = document()['components']['schemas']['ReturnRequest'];
    $line = document()['components']['schemas']['ReturnRequestLine'];

    expect($request['additionalProperties'])->toBeFalse()
        ->and($line['additionalProperties'])->toBeFalse();

    // Nothing a shopper is not entitled to state has a home in the schema.
    foreach (['team_id', 'store_id', 'customer_id', 'order_id', 'number', 'status', 'currency'] as $field) {
        expect($request['properties'])->not->toHaveKey($field);
    }

    foreach (['returnable_quantity', 'name', 'sku', 'note', 'approved_quantity'] as $field) {
        expect($line['properties'])->not->toHaveKey($field);
    }

    expect(array_keys($line['properties']))->toBe(['order_line_id', 'quantity', 'reason']);
});

it('publishes no field for a fact this module does not own', function () {
    $encoded = (string) json_encode(document()['components']['schemas']);

    // No gateway, no provider, no consent, no shipment, no stock level. Each is
    // another module's, and a schema field here would be a promise this API
    // cannot keep — this one records that money went back and publishes what an
    // inspection concluded; it moves neither money nor stock.
    //
    // `tender` survives as a *kind* of refund, and only as one: it means "back
    // the way it came, and the host holds the reference for that". It does not
    // mean anything here knows what a capture is.
    foreach (['gateway', 'provider', 'consent', 'shipment', 'tracking_number', 'stock_level'] as $absent) {
        expect($encoded)->not->toContain($absent);
    }
});

<?php

use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

/*
 * One structured line per operation, and what is deliberately not in it.
 *
 * The authorisation number is the handle everything about a return is reached
 * by, and this package answers every failed guess at one identically so that
 * guessing learns nothing. Writing the number into a log stream would undo
 * that from the other end: a log aggregator's readers are a much wider audience
 * than a returns desk, and the line is written for the failures as well as the
 * hits.
 */

/**
 * Everything logged while a request runs.
 *
 * A long closure with a reference, not an arrow function: an arrow function
 * captures by value at the point it is defined, so `fn () => $records` hands
 * back the empty array it started with.
 *
 * @return list<array<string, mixed>>
 */
function capturedLines(callable $work): array
{
    $records = [];

    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$records): void {
        $records[] = $event->context;
    });

    $work();

    return $records;
}

it('writes one line per operation, with the route pattern rather than the URL', function () {
    $number = returnIn('requested');

    $lines = capturedLines(fn () => readStaffResponse($number)->assertOk());

    expect($lines)->toHaveCount(1);

    expect($lines[0])->toHaveKeys(['request_id', 'actor_id', 'operation', 'method', 'route', 'status', 'outcome'])
        ->and($lines[0]['operation'])->toBe('returns.api.v1.staff.returns.show')
        ->and($lines[0]['route'])->toBe('api/v1/staff/returns/{number}')
        ->and($lines[0]['status'])->toBe(200)
        ->and($lines[0]['outcome'])->toBe('success');
});

it('never writes an authorisation number, on a hit or on a miss', function () {
    $number = returnIn('requested');

    $lines = capturedLines(function () use ($number): void {
        readStaffResponse($number)->assertOk();
        readStaffResponse('RMA-000000000000')->assertNotFound();
    });

    foreach ($lines as $line) {
        expect(json_encode($line))->not->toContain($number)
            ->and(json_encode($line))->not->toContain('RMA-');
    }
});

it('never writes anything from a body, including a refund reference', function () {
    $number = returnIn('received');

    $lines = capturedLines(function () use ($number): void {
        recordRefund($number, ['amount_minor' => 1999, 'reference' => 'ch_3PxQ2r'])->assertCreated();
    });

    foreach ($lines as $line) {
        $encoded = (string) json_encode($line);

        expect($encoded)->not->toContain('ch_3PxQ2r')
            ->and($encoded)->not->toContain('1999')
            ->and($encoded)->not->toContain('amount');
    }
});

it('records a refusal as a failure, so the interesting requests are the findable ones', function () {
    $number = returnIn('approved');

    $lines = capturedLines(fn () => moveTo($number, 'resolved')->assertStatus(409));

    expect($lines[0]['status'])->toBe(409)
        ->and($lines[0]['outcome'])->toBe('failure');
});

it('keeps the caller\'s request id and gives one back when they sent none', function () {
    $number = returnIn('requested');

    $mine = test()->actingAs(actor())
        ->getJson(api('/staff/returns/'.$number), ['X-Request-Id' => 'trace-000814']);

    expect($mine->headers->get('X-Request-Id'))->toBe('trace-000814');

    $theirs = readStaffResponse($number);

    expect($theirs->headers->get('X-Request-Id'))->not->toBeEmpty();
});

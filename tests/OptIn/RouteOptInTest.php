<?php

use Illuminate\Support\Facades\Route;

/*
 * Installing this package must not publish an API, and enabling the module must
 * not publish all of it.
 *
 * The composition pinned here is the likely one, and the safest: a host whose
 * returns are raised by its own pages — an in-process call, not an HTTP
 * one — wants staff to be able to work them and wants nothing able to open a
 * return over the wire. That is the difference between "the shopper route is
 * denied" and "the shopper route does not exist". A route that is not
 * registered has no policy to get wrong, no scope to mis-derive and no
 * controller to reach.
 */

it('registers only the groups the host opted in to', function () {
    expect(Route::has('returns.api.v1.staff.returns.index'))->toBeTrue()
        ->and(Route::has('returns.api.v1.staff.approval.store'))->toBeTrue()
        ->and(Route::has('returns.api.v1.refunds.store'))->toBeTrue()
        ->and(Route::has('returns.api.v1.customer.returns.store'))->toBeFalse()
        ->and(Route::has('returns.api.v1.customer.returns.show'))->toBeFalse();
});

it('answers the group it was given', function () {
    test()->actingAs(actor())->getJson(api('/staff/returns'))->assertOk();
});

it('does not answer a group it was not given', function () {
    // 404, not 403. There is no such route, so there is nothing to be denied
    // by — and nothing an authentication mistake could accidentally admit.
    test()->actingAs(actor())->postJson(api('/returns'), ['lines' => [askedLine()]])->assertNotFound();

    test()->actingAs(actor())->getJson(api('/returns/RMA-000000000000'))->assertNotFound();
});

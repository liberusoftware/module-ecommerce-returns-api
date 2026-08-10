<?php

use Illuminate\Support\Facades\Route;

/*
 * Installing an API package must not publish an API.
 *
 * The deployment decides which operations it is prepared to answer for, and a
 * package that starts accepting returns from shoppers — or writing figures into
 * an accounting record — because Composer ran has made that commitment on the
 * operator's behalf. So the shipped default is the one pinned here: enabled,
 * booted, and answering nothing.
 */

it('publishes no route until the host names a group', function () {
    expect(Route::has('returns.api.v1.customer.returns.store'))->toBeFalse()
        ->and(Route::has('returns.api.v1.staff.returns.index'))->toBeFalse()
        ->and(Route::has('returns.api.v1.refunds.store'))->toBeFalse();

    test()->actingAs(actor())->postJson(api('/returns'), ['lines' => [askedLine()]])->assertNotFound();

    test()->actingAs(actor())->getJson(api('/staff/returns'))->assertNotFound();
});

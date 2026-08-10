<?php

namespace Liberu\Ecommerce\Returns\Api\Tests;

/**
 * A deployment that publishes the operator's surface and no shopper surface.
 *
 * The most likely composition in the fleet, and the safest: returns are raised
 * by the host's own pages — an in-process call, not an HTTP one — and staff
 * work them over the wire. The shopper routes are then not merely denied, they
 * are not registered, so there is no surface to find a hole in.
 *
 * Not `final`: Pest subclasses the case it binds to a directory.
 */
class StaffOnlyTestCase extends TestCase
{
    /** @return list<string> */
    protected function enabledGroups(): array
    {
        return ['staff'];
    }
}

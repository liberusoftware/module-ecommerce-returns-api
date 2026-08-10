<?php

namespace Liberu\Ecommerce\Returns\Api\Tests;

/**
 * A deployment that installed the package and named no group — which is the
 * shape every deployment starts in, because `returns-api.groups` is empty in
 * the shipped config.
 *
 * Not `final`: Pest subclasses the case it binds to a directory.
 */
class NoGroupsTestCase extends TestCase
{
    /** @return list<string> */
    protected function enabledGroups(): array
    {
        return [];
    }
}

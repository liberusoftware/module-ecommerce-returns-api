<?php

namespace Liberu\Ecommerce\Returns\Api\Tests;

use Liberu\Ecommerce\Returns\ReturnsServiceProvider;
use Liberu\PackageTestbench\PackageTestCase;
use Monolog\Handler\NullHandler;

/**
 * Boots the presented module alongside this one.
 *
 * `PackageTestCase` finds sibling providers through `extra.laravel.providers`
 * and through `require-dev` manifests. Neither reaches a module declared in
 * `require`, and by design: a runtime requirement is not a statement that the
 * module should boot. Here it has to — this package is an adapter over that
 * module's actions, queries and policies, and without it there is nothing to
 * adapt.
 *
 * Both route groups are enabled, because the interesting question in almost
 * every test is what an endpoint does rather than whether it exists. The two
 * tests about opt-in bring their own cases.
 *
 * **No module that owns orders is installed and none is required.** Every
 * return in this suite is raised over line ids nothing in the database has
 * heard of, against eligibility a stand-in for the host's own middleware
 * resolves — which is exactly the shape the boundary rule requires.
 */
abstract class TestCase extends PackageTestCase
{
    /**
     * The tenant every fixture in this suite is filed under.
     *
     * Nine million and change, and not `1`, on purpose: `TestUser::factory()`
     * hands out small incrementing ids, and a team id that collides with a user
     * id makes an authorization test pass for the wrong reason — a stranger's
     * return becomes the actor's own and the assertion still goes green.
     */
    public const TEAM_ID = 9000001;

    /** Another business entirely. Same reasoning, one apart. */
    public const OTHER_TEAM_ID = 9000002;

    public const STORE_ID = 9000010;

    protected function setUp(): void
    {
        parent::setUp();

        // The stand-in for the host's own resolution carries static state, so
        // that a test can say "this deployment resolves nothing" without
        // rebooting the application to re-register middleware.
        HostResolves::reset();
    }

    /** @return list<string> */
    protected function enabledGroups(): array
    {
        return ['customer', 'staff'];
    }

    /** @return array<int, class-string> */
    protected function getPackageProviders($app): array
    {
        return array_values(array_unique([
            ReturnsServiceProvider::class,
            ...parent::getPackageProviders($app),
        ]));
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('returns-api.groups', $this->enabledGroups());

        // What a deployment has to write for itself: the eligibility, the
        // shopper and the order this module refuses to look up.
        $app['config']->set('returns-api.customer_middleware', [HostResolves::class]);

        // A configured single-tenant deployment, which is the composition the
        // staff group needs: the module's policy matches on `team_id`, so a
        // return filed under nobody is visible to no actor at all.
        $app['config']->set('returns-api.tenant.team_id', self::TEAM_ID);
        $app['config']->set('returns-api.tenant.store_id', self::STORE_ID);

        // The rate limiter needs a cache, and an in-memory one is the only kind
        // that starts empty for every test.
        $app['config']->set('cache.default', 'array');

        // A null log channel still fires `MessageLogged`, so the observability
        // test sees every line while nothing writes a file into a skeleton
        // application that exists for the length of one test.
        $app['config']->set('logging.default', 'null');
        $app['config']->set('logging.channels.null', ['driver' => 'monolog', 'handler' => NullHandler::class]);
    }
}

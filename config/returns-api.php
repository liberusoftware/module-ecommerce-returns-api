<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Route groups
    |--------------------------------------------------------------------------
    |
    | Empty by design. Installing an API package must not publish an API — the
    | deployment decides which operations it is prepared to answer for, and a
    | package over a module that records refund amounts should not start
    | answering for either of them because Composer ran.
    |
    | Recognised groups:
    |
    |   customer  two operations, and they are the whole shopper surface: start
    |             a return, and read one back. Nothing here approves anything,
    |             receives anything, inspects anything or records any money.
    |   staff     the operator's surface over the five clocks: list the returns
    |             open for work, read one, authorise it, take delivery, record
    |             an inspection, refuse or cancel or resolve it, and record a
    |             refund that has already been paid.
    |
    | They are separate groups because they are different-sized commitments, and
    | the customer one is the dangerous one: it is reachable by whoever holds a
    | shopper session. See `docs/domain.md` §2 for exactly which of the module's
    | clocks a shopper may advance and why the answer is one.
    |
    | Neither group is reachable anonymously.
    |
    */

    'groups' => array_values(array_filter(array_map(
        trim(...),
        explode(',', (string) env('RETURNS_API_GROUPS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Version and prefix
    |--------------------------------------------------------------------------
    |
    | Routes are registered under `{prefix}/{version}` and named
    | `returns.api.{version}.*`, so a host serving two versions at once
    | publishes this file twice over rather than renaming anybody's routes.
    |
    */

    'prefix' => env('RETURNS_API_PREFIX', 'api'),

    'version' => env('RETURNS_API_VERSION', 'v1'),

    /*
    |--------------------------------------------------------------------------
    | Middleware — staff
    |--------------------------------------------------------------------------
    |
    | Your guard for the operator's surface. Empty by default because this
    | package has no opinion on whether you authenticate with Sanctum, Passport
    | or something of your own. A typical composition sets
    | `['api', 'auth:sanctum']`.
    |
    | Authentication is still required with none configured — every endpoint
    | resolves the actor itself and answers 401 without one. This list is how
    | you say *which* mechanism, not whether.
    |
    */

    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Middleware — customer
    |--------------------------------------------------------------------------
    |
    | Its own list, because the callers are different: a shopper with a session
    | or a first-party token, not an operator.
    |
    | **This is also where the host resolves the request.** Everything that
    | decides whose return this is and what may come back is read from request
    | attributes your middleware sets, and never from the body:
    |
    |     $request->attributes->set('returns.customer_id', $request->user()?->id);
    |     $request->attributes->set('returns.order_id', $order->id);
    |     $request->attributes->set('returns.currency', $order->currency);
    |     $request->attributes->set('returns.team_id', $order->team_id);
    |     $request->attributes->set('returns.store_id', $order->store_id);
    |     $request->attributes->set('returns.eligibility', [
    |         ['order_line_id' => 91, 'returnable_quantity' => 2, 'name' => 'Rain Coat', 'sku' => 'RC-001'],
    |     ]);
    |
    | **Eligibility is an input to the Returns module and never a lookup**, and
    | a shopper is not entitled to state it. So it arrives here, from whoever
    | owns the order lines, and a line your middleware did not resolve is a line
    | with nothing returnable — the domain refuses it and says so. A deployment
    | that wires the customer group and resolves nothing therefore publishes a
    | surface that accepts no return at all, which is the safe direction for a
    | mistake to fail in.
    |
    | See `docs/adoption.md` for the middleware written out in full.
    |
    */

    'customer_middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | Which team and store a return is filed into. Read from
    | `returns.team_id` / `returns.store_id` request attributes when your
    | middleware sets them, and from here otherwise.
    |
    | **Neither is ever read from a body.** A create that accepts a tenant id is
    | a create that files somebody else's business's return.
    |
    | Null throughout is legal and means a return belonging to no team. Note
    | what that costs the staff group: the module's policy matches on `team_id`
    | and a return with none is nobody's, so it is visible to no operator at
    | all. A deployment that wants the staff surface must set a team.
    |
    */

    'tenant' => [

        'team_id' => env('RETURNS_API_TEAM_ID') === null ? null : (int) env('RETURNS_API_TEAM_ID'),

        'store_id' => env('RETURNS_API_STORE_ID') === null ? null : (int) env('RETURNS_API_STORE_ID'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    |
    | The currency a return is opened in, when your middleware has not set
    | `returns.currency` for the order in question. A single-currency shop sets
    | it once here; anything else resolves it per request, because it is the
    | currency the *order* was agreed in and a refund recorded later is checked
    | against it.
    |
    | This module converts nothing and holds no rates.
    |
    */

    'currency' => env('RETURNS_API_CURRENCY', 'GBP'),

    'currency_exponent' => (int) env('RETURNS_API_CURRENCY_EXPONENT', 2),

    /*
    |--------------------------------------------------------------------------
    | Rate limiting
    |--------------------------------------------------------------------------
    |
    | `limiter` names the limiter applied to every route group. The package
    | registers a per-actor, per-minute limiter under the default name, but only
    | if nothing else has claimed that name — so a deployment with an opinion
    | registers its own `RateLimiter::for('returns-api', …)` and this one steps
    | aside. Set `limiter` empty to apply none at all.
    |
    | **This limit is a security control here, not a capacity one.** A return's
    | authorisation number is the handle a support desk takes over a telephone,
    | and every failed read of one is answered identically so that a guess
    | confirms nothing. Identical answers make guessing uninformative; the
    | limiter is what makes it slow. Lower it before you raise it.
    |
    | Responses carry `X-RateLimit-Limit` and `X-RateLimit-Remaining`, and a
    | refusal carries `Retry-After`. Laravel's own throttle middleware does that
    | and nothing here reimplements it.
    |
    */

    'rate_limit' => [

        'limiter' => env('RETURNS_API_RATE_LIMITER', 'returns-api'),

        'per_minute' => (int) env('RETURNS_API_RATE_LIMIT_PER_MINUTE', 30),

    ],

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    |
    | The staff listing only. `per_page` is a caller-chosen page size and
    | `max_per_page` is the ceiling it is validated against.
    |
    */

    'pagination' => [

        'per_page' => (int) env('RETURNS_API_PER_PAGE', 25),

        'max_per_page' => (int) env('RETURNS_API_MAX_PER_PAGE', 100),

    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | One structured line per operation — request id, actor, operation, method,
    | route pattern, status, outcome. Null uses the application's default
    | channel, which is almost always what you want: this is the host's log
    | pipeline, not a second one.
    |
    | **Three things are deliberately never written.** The authorisation number,
    | because it is the handle a support surface takes and a log aggregator's
    | readers are a wider audience than a returns desk; the refund reference,
    | because it names a movement in whatever actually holds the money; and
    | anything from a body at all. The logged path is the route's *pattern*,
    | `staff/returns/{number}`, never the URL as it arrived.
    |
    */

    'log_channel' => env('RETURNS_API_LOG_CHANNEL'),

];

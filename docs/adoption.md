# Adoption

Wiring this package into a host, in the order the decisions actually get made.

---

## 1. Composer

Neither this package nor the module it presents is on Packagist. Composer
honours `repositories` **only from the root manifest**, so a package declaring
its dependency's VCS entry does not help its consumer — it works for this
package's own CI, because the package is root there, and it does nothing for
you. Both entries go in **your** `composer.json`:

```json
{
  "repositories": [
    { "type": "vcs", "url": "https://github.com/liberusoftware/module-ecommerce-returns" },
    { "type": "vcs", "url": "https://github.com/liberusoftware/module-ecommerce-returns-api" }
  ]
}
```

```bash
composer require liberusoftware/ecommerce-returns-api:^0.1
```

Remove both entries once the packages are published.

---

## 2. Enabling, which is two decisions and not one

The package ships no `extra.laravel.providers`, so installing it boots nothing.

```dotenv
MODULES_ENABLED=ecommerce-returns,ecommerce-returns-api
```

That registers the provider. It still publishes **no route**:

```dotenv
RETURNS_API_GROUPS=staff
```

Recognised groups are `customer` and `staff`. Start with `staff`. Adding
`customer` is a separate, later decision, and §4 is what it costs.

```bash
php artisan vendor:publish --tag=returns-api-config
```

---

## 3. The operator group

```php
// config/returns-api.php
'middleware' => ['api', 'auth:sanctum'],
```

Authentication is required with none configured — every endpoint resolves the
actor itself and answers `401` — so this list says *which* mechanism, not
whether.

Two things the operator surface needs:

**A team.** The module's policy matches on `team_id`, and a return filed under
nobody is visible to no actor at all. Either set a default:

```dotenv
RETURNS_API_TEAM_ID=1
RETURNS_API_STORE_ID=1
```

…or resolve it per request from your own middleware (§4), which wins over the
default.

**Scopes, if your tokens carry them.** Five are published:

| Scope | Grants |
| --- | --- |
| `returns:customer.read` | reading a return the host resolved this shopper as owning |
| `returns:customer.write` | starting a return |
| `returns:staff.read` | the queue, and any return by number |
| `returns:staff.write` | approve, refuse, cancel, receive, inspect, resolve |
| `returns:refunds.write` | **writing down that money went back** |

Issue the last one separately and to fewer credentials than the fourth. That is
the whole reason it is separate: a warehouse scanner or a bulk approver has no
business writing rows an accountant reconciles against a bank.

An actor with no `tokenCan()` — a first-party session — carries no scope list and
is governed by the policy alone.

---

## 4. The shopper group, and the middleware it requires

`returns-api.groups=customer` publishes two operations, and **neither works
until you write the resolution.**

Whether a unit may come back is `delivered − already returned`, and both counters
live in whatever owns order lines. This module refuses to look them up; so does
this package. A shopper who could state what is returnable could start a return
for goods that were never delivered, so the answer arrives on the request:

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Liberu\Ecommerce\Orders\Queries\OrderQuery;

final class ResolveReturnEligibility
{
    public function __construct(private readonly OrderQuery $orders) {}

    public function handle(Request $request, Closure $next)
    {
        $shopper = $request->user();

        // The order is named in your own route or body and is checked against
        // the shopper here. Nothing downstream re-checks it, because nothing
        // downstream can.
        $order = $this->orders->byNumber((string) $request->route('order'));

        if ($shopper === null || $order === null || $order->customer_id !== $shopper->getKey()) {
            // Resolve nothing. The surface then accepts nothing, which is the
            // direction this should fail in.
            return $next($request);
        }

        $request->attributes->set('returns.customer_id', $shopper->getKey());
        $request->attributes->set('returns.order_id', $order->id);
        $request->attributes->set('returns.currency', $order->currency);
        $request->attributes->set('returns.team_id', $order->team_id);
        $request->attributes->set('returns.store_id', $order->store_id);

        $request->attributes->set('returns.eligibility', $this->orders->lines($order)
            ->map(fn ($line) => [
                'order_line_id' => $line->id,
                'returnable_quantity' => $line->returnableQuantity(),
                'name' => $line->name,
                'sku' => $line->sku,
                'product_id' => $line->productId,
                'variant_id' => $line->variantId,
            ])
            ->values()
            ->all());

        return $next($request);
    }
}
```

```php
// config/returns-api.php
'customer_middleware' => ['api', 'auth:sanctum', \App\Http\Middleware\ResolveReturnEligibility::class],
```

Three things to hold on to:

- **A line you did not resolve is a line with nothing returnable.** The module
  refuses it, in its own words, with a `422`. Nothing is invented.
- **Resolve nothing and the surface accepts nothing.** A `403` on both
  operations. That is the safe failure and it is deliberate.
- **`returnableQuantity()` is computed by whoever owns the line.** Do not
  subtract anything yourself; the line contract carries the derived count for
  exactly this reason.

---

## 5. The listener the host has to write

Goods coming back have to raise the *returned* counter on the order line they
came from, and that counter belongs to another module. **Neither this package nor
the one it presents reaches sideways to do it.** The module publishes an event
and you subscribe:

```php
use Liberu\Ecommerce\Orders\Actions\AccountForLine;
use Liberu\Ecommerce\Orders\Enums\LineAccount;
use Liberu\Ecommerce\Orders\Queries\OrderQuery;
use Liberu\Ecommerce\Returns\Events\ReturnGoodsReceived;

Event::listen(function (ReturnGoodsReceived $event) {
    foreach ($event->receipts as $receipt) {
        $line = app(OrderQuery::class)->line($receipt->orderLineId);

        if ($line !== null) {
            app(AccountForLine::class)->handle($line, LineAccount::Returned, $receipt->quantity);
        }
    }
});
```

The receipts are **deltas**. A return that comes back in two parcels dispatches
this twice, with two and then three — never with two and then five. The counter
on the far side is append-only as well, and a total posted twice is double the
goods.

Stock is the same shape: subscribe to `ReturnInspected` and hand the dispositions
to whatever owns the ledger. This module publishes what is saleable again and
writes no stock, because a warehouse that quarantines returns for a week and one
that restocks at the desk are both correct.

---

## 6. Migrations and tables

Every table belongs to the module, not to this package, and every one carries the
module prefix: `ecommerce_returns_requests`, `_lines`, `_status_changes`,
`_refunds`. This package ships no migration and no table.

**If your application already has a `returns` or `refunds` table of its own**,
they are not these. The module invents its own and does not adopt yours. Either
leave yours alone and treat this module as the system of record from a cut-over
date, or backfill. If you backfill a `decimal(10,2)` refund amount into
`amount_minor`, convert it with the module's `MinorUnits::fromDecimalString()`
and not by multiplying — `(int) (19.99 * 100)` is `1998`, and at scale that is a
penny per row in the merchant's favour on roughly half of them.

---

## 7. Rate limiting

```dotenv
RETURNS_API_RATE_LIMITER=returns-api
RETURNS_API_RATE_LIMIT_PER_MINUTE=30
```

On this API the limiter is a **security control**, not a capacity one. Every
failed lookup of an authorisation number answers identically so that guessing
learns nothing; the limiter is what makes guessing slow. Thirty a minute per
actor is the shipped default. Lower it before you raise it.

A deployment with its own opinion registers `RateLimiter::for('returns-api', …)`
and this package leaves it alone. Set the name empty to apply none.

---

## 8. Logging

```dotenv
RETURNS_API_LOG_CHANNEL=stack
```

One structured line per operation, through your own logger. Three things are
never written: the authorisation number, the refund reference, and anything from
a body. The logged path is the route's pattern, `staff/returns/{number}`, never
the URL as it arrived.

---

## 9. Checklist

- [ ] both VCS repositories in your root `composer.json`
- [ ] `MODULES_ENABLED` names `ecommerce-returns` **and** `ecommerce-returns-api`
- [ ] `RETURNS_API_GROUPS` names only the groups you mean to answer for
- [ ] a guard in `middleware` (and in `customer_middleware`, if you use it)
- [ ] a team, from configuration or from your middleware
- [ ] `returns:refunds.write` issued to fewer credentials than `returns:staff.write`
- [ ] eligibility resolution written, if the `customer` group is on
- [ ] the `ReturnGoodsReceived` listener registered
- [ ] the expiry sweep scheduled — see [`runbook.md`](runbook.md)

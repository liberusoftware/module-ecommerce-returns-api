# Runbook

What runs on a schedule, what to look at when a number disagrees, and the four
failures worth having an answer ready for.

---

## 1. The expiry sweep — the one thing you must schedule

A return that was authorised and whose goods never came has to be closed, or it
sits open forever and every count of returns in progress is wrong. **There is no
endpoint for this** — see `domain.md` §6 — and nothing in either package runs on
a timer.

```php
// routes/console.php
use Liberu\Ecommerce\Returns\Actions\TransitionReturn;
use Liberu\Ecommerce\Returns\Enums\ReturnStatus;
use Liberu\Ecommerce\Returns\Queries\ReturnQuery;

Schedule::call(function (ReturnQuery $returns, TransitionReturn $transition) {
    $returns->awaitingGoodsSince(now())->each(
        fn ($return) => $transition->handle($return, ReturnStatus::Expired, null, 'goods-never-arrived'),
    );
})->hourly();
```

Only returns with a `goods_due_by` are ever overdue. A return approved without a
window never appears here, which is the honest behaviour for a merchant who has
not decided — and it is why `goods_due_by` is worth supplying on approval.

Run it hourly, not by the minute. A parcel that arrives an hour after its window
closed is a support conversation; a return expired forty seconds early because a
courier scan was late is a shopper who has to start again.

---

## 2. Reconciling with whoever owns order lines

Two counters are supposed to agree: what this module has taken delivery of
against an order line, and the *returned* counter on that line. They agree
because the host raises the second from this module's own receipt event.

When they do not:

```php
app(ReturnQuery::class)->receivedForOrderLine($lineId);   // this module's answer
app(OrderQuery::class)->line($lineId)->returnedQuantity;  // the other module's
```

**This module's number is the physical one.** It is what a receiving desk
scanned. A gap means the listener did not run, or ran twice.

- **The far counter is *lower*.** The listener failed — a queue worker died, an
  exception escaped. Post the difference through the other module's counter
  action once, by hand, and find out why. Do not replay the event: it dispatches
  from an action that would write a second receipt.
- **The far counter is *higher*.** The listener ran twice, or somebody posted a
  total where a delta was expected. That is the failure the delta rule exists to
  prevent, and it is worth reading the listener before correcting the number.

Either way the correction goes in the *other* module. Nothing in this package
adjusts a counter it does not own.

---

## 3. Four failures with a ready answer

### A shopper says "I can't return this"

The surface answers `422` for anything the host did not resolve as returnable.
Check, in this order:

1. Is `customer_middleware` wired, and does it actually set
   `returns.eligibility`? A deployment that resolves nothing accepts nothing, by
   design — and the symptom is a blanket `403`, not a `422`.
2. Does the resolved line carry a `returnable_quantity` above zero? That comes
   from the line contract's own derived count. If it is zero, the goods either
   never shipped or have already come back.
3. Is the shopper asking for more than is left? The message says the number.

None of these is a bug in this package unless the message came from somewhere
other than the module.

### An operator says "that number doesn't exist"

Every failed lookup answers identically on purpose, so "doesn't exist" and "isn't
yours" look the same from the outside. Check the actor's `current_team_id`
against the return's `team_id` before assuming the return is missing. A team
assignment that is null or wrong presents exactly as a missing return.

### A refund was recorded twice

There is no idempotency key on this endpoint, and that is a decision: several
refunds per return are ordinary — goods on receipt and shipping after a
conversation are two decisions — so a second row is not self-evidently a
mistake. Read the references. Two rows with the same reference are a
double-submit; two with different references are two movements.

Nothing here can un-record one. The row is a statement that money moved, and the
correction belongs wherever the money is.

### A parcel arrived after the return was inspected

It is refused, loudly, with a `409`. That is the module's one-way door: once a
disposition is recorded the merchant has priced the outcome, and a third parcel
would land against arithmetic that has already been settled. Quarantine the goods
and raise a new request with its own authorisation.

---

## 4. What to watch

Every operation writes one structured line: `request_id`, `actor_id`,
`operation`, `method`, `route`, `status`, `outcome`. Nothing else — no
authorisation number, no refund reference, nothing from a body.

Worth an alert:

| Signal | Why |
| --- | --- |
| a rise in `404` on `returns.api.*.customer.returns.show` | somebody is walking the number space |
| any `403` on `returns.api.*.refunds.store` | a credential is trying to write money it was not issued for |
| a rise in `409` on `receipts.store` | a receiving desk is out of step with what was authorised |
| any `5xx` at all | there should be none; every refusal in this package has a status |

The first two are the ones that matter. The identical-answer rule makes guessing
uninformative and the limiter makes it slow, but neither makes it visible — the
log line is what does that.

---

## 5. Turning it off

```dotenv
RETURNS_API_GROUPS=staff
```

Dropping `customer` unregisters the shopper routes entirely. They answer `404`
rather than `403`, and there is no controller left to reach. Emptying the value
unregisters both groups and leaves the module itself running, which is the
configuration to reach for if this API is ever the thing that is wrong.

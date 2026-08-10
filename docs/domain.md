# Domain

What this transport decides, what it refuses to decide, and where every
judgement call landed.

The module behind it owns the rules. This package owns exactly four things: who
is asking, what they are entitled to say, which status a refusal comes back as,
and which fields leave the building. Everything below is one of those four.

---

## 1. Why this package is the careful one

Every `-api` package in the fleet presents a module. This one presents the module
that records **an amount of money and a reference to a movement of it**, and it
is the only one whose natural audience includes a shopper.

A returns API that gets authorisation wrong does not leak a listing. It authorises
goods nobody agreed to take back, and then a refund is computed against them.

So the question this package is designed around is not "is each endpoint
authorized". It is:

> **Which of the module's clocks can a shopper advance?**

---

## 2. The answer: one, and the refusals are by name

The module has five clocks and three ways it stops.

```
requested ──▶ approved ──▶ received ──▶ inspected ──▶ resolved
    │             │
    ├──▶ refused  └──▶ expired
    └──▶ cancelled
```

| Clock | Reachable with a shopper credential | Why |
| --- | --- | --- |
| **requested** | **yes** | Asking is the shopper's part. It authorises nothing, expects nothing, and records no money. |
| approved | no | Authorisation is the merchant deciding what may come back and how much, and it is what a label is issued against. A shopper who could approve their own return could authorise five of something they bought one of. |
| received | no | A receipt is a statement that goods are physically in a building. It is made by whoever is holding them. |
| inspected | no | A disposition says what is saleable again, and it is what a merchant prices the outcome from. |
| resolved | no | The last thing that happens before nobody looks at it again. |
| refused | no | The merchant declining. |
| cancelled | no | The merchant, or the shopper *through* the merchant, calling it off. |
| expired | **nobody, over HTTP** | See §6. |

Each of those refusals is pinned by its own test in
`tests/Feature/CustomerReachTest.php`, and each is refused twice over: there is
no route in the shopper's group that reaches it, and the route that does exist
needs a scope no shopper credential is issued.

**Cancelling deserves a word**, because a shopper changing their mind is real and
this API does not let them do it. Cancellation is a merchant-visible closure of a
workflow that may already have a label out against it, and the module's policy
publishes `cancel` as a staff ability. A shopper who has changed their mind tells
the merchant, and the merchant cancels — which is what happens today anyway,
because the parcel is the thing that decides. Publishing a self-service cancel
would mean a shopper closing a return whose goods are, at that moment, in a van.

---

## 3. The refund endpoint has its own grant

`returns:refunds.write` is not part of `returns:staff.write`.

Authorising a return and writing a figure into the record an accountant
reconciles against a bank are different-sized mistakes. An integration issued the
whole operator surface — a warehouse scanner, a support tool, a bulk
approver — has no business writing refund rows, and until this was separated the
only way to say so was to not issue the credential at all.

A deployment that wants one credential for both issues both scopes. One that does
not now has somewhere to say so, and `tests/Feature/CustomerReachTest.php` pins
that an operator token without the money scope is refused and **writes nothing**.

The endpoint records; it does not refund. The host moves the money and hands the
reference here, in that order. Nothing in this package calls anything.

---

## 4. The authorisation number is treated as capability-adjacent

It cannot be a secret: it is read down a telephone, written on a box and typed
into a self-service page. But it is the handle everything about a return is
reached by, so a guessable one is a claim anybody can make.

Three properties, each pinned in `tests/Feature/NumberTest.php`:

1. **The module mints it** — `RMA-` and twelve hex characters, forty-eight bits
   from the platform's random source, not a counter with a prefix.
2. **A client never chooses one.** A body naming `number` is a `422`, not an
   ignored key.
3. **Every failed lookup answers identically.** A number that names nothing, one
   that names another shopper's return, and one that names another team's
   produce the same status and the same bytes — on reads *and* on writes.

That third one is stricter than the fleet's sibling API over orders, which
answers `403` for another team's order. The difference is what the identifier is
for. An order is addressed by an actor and a team policy; a return's number is
minted to be quoted, so a differing answer turns a shared support queue into an
enumeration surface.

`403` survives where the refusal is about the **credential** rather than about a
number: a missing scope, an ability the deployment has not granted, an actor in
no team. Those name no return, so they confirm nothing about one.

Identical answers make guessing uninformative. The rate limiter is what makes it
slow, and it is on by default at thirty a minute — a security control here rather
than a capacity one. Lower it before you raise it.

---

## 5. There is no free text in this API

The module keeps exactly one free-text field, `note` on a return line, and
contains it by rule: never in a read model, never in an event, never in a log
line.

**This package writes to it from nowhere and reads it from nowhere.** A body
carrying `lines[].note` is a `422`.

That is a stronger position than the module's own, and it is the right one for
this layer. The shopper surface is the highest-volume path to that field, and a
text box next to a state machine is where a phone number, an account detail or
somebody's medical circumstances get typed. A shopper with a fault to describe
reaches a person.

So, exhaustively, where caller-supplied text can end up:

| Field | Constraint | Where it ends up |
| --- | --- | --- |
| `lines[].reason` | one of seven slugs | stored on the line, carried on the module's events, copied into its telemetry when a deployment turns that on |
| `reason` on approval and transitions | slug, ≤ 64 characters, `^[a-z0-9]+(?:[-_][a-z0-9]+)*$` | stored on the history row and copied into the module's event log |
| `reference` on a refund | ≤ 191 characters, `^[A-Za-z0-9_.:/-]+$` — **no whitespace** | stored on the refund row; visible to operators; **never** published to a shopper and never written to a log line |

The reference pattern admits every shape the fleet's payment integrations
produce and admits no spaces, which is what stops it becoming the free-text box
by the back door. A note typed into a reference is a note in an accounting
export.

---

## 6. Expiry is not publishable over HTTP

A return that was authorised and whose goods never came **expires**. It is the
reason the module has seven states rather than six, and without it every count
of returns in progress is wrong.

There is no endpoint for it, and that is a decision rather than an omission:

- **The module publishes no ability for it.** Its policy names seven — approve,
  refuse, cancel, receive, inspect, refund, resolve — and an endpoint over an
  ability nobody granted is an endpoint whose authorization answer nobody chose.
- **It is the wrong shape for a request.** Expiry is a fact about elapsed time,
  discovered by reading the module's overdue query on a schedule. A button is how
  a queue under pressure closes a return whose parcel is two days late and
  arriving.

`POST /staff/returns/{number}/transitions` therefore publishes three
destinations, `refused`, `cancelled` and `resolved`, and answers `422` on the
field for anything else — including `approved`, `received` and `inspected`, which
have their own operations because each carries numbers with it. The document
carries both lists: `x-liberu-transitions` is the module's whole table, and
`x-liberu-publishable-transitions` is what this operation accepts.

The sweep is in [`runbook.md`](runbook.md).

---

## 7. Two tiers of refusal, and how the two-sided classes are told apart

- **409** — the request is fine and the *resource* is in a state that refuses
  it. Nothing in the body fixes it.
- **422** — the request is well-formed and the rules say no, and a different
  body would be accepted.

An illegal transition is a `409` and nothing else. The body was valid and there
is nothing in it to correct; the module refused on purpose and wrote
nothing — not the status, not the timestamp, not a history row, not an event — so
it is certainly not a `500`.

The module publishes two classes for the two opposite receipt failures, which is
what lets most of this be a plain `instanceof`. But two of those classes each
still cover conditions on both sides of the line:

| Refusal | Remedy | Status |
| --- | --- | --- |
| more asked back than the host said was returnable | ask for fewer | 422 |
| more authorised than was requested | authorise fewer | 409 |
| more delivered than was authorised | an operator raises the authorisation | 409 |
| more disposed of than arrived | dispose of fewer | 409 |
| goods against a return not open to them | the return's state refuses it | 409 |
| a line this return never named | quarantine it, raise a new request | 422 |
| money against a return that has taken delivery of nothing | the state refuses it | 409 |
| an amount that is not positive, or in the wrong currency | send a different one | 422 |

`src/Http/Refusals.php` tells them apart by **asking the module's own message
factories**: each is called with sentinel values, everything up to the last
sentinel is discarded, and the invariant tail that remains identifies the
refusal. Nothing of the module's wording is copied into this package.

That is brittle in one direction on purpose. If the module rewords a message the
tails stop matching and **this package's suite goes red**, which is a build
somebody fixes. A substring copied here would go quietly wrong instead, and the
first party to notice would be a client that had been told to retry something
that can never succeed. Both sides are pinned in
`tests/Feature/RefusalStatusTest.php`, each against the factory that produces the
message.

An unrecognised message falls back to `409`, because a client that gives up on a
state refusal has lost nothing it could have fixed by editing its body.

---

## 8. Money

`{"minor": 1999, "currency": "GBP", "exponent": 2, "decimal": "19.99"}`, all
four, and `decimal` is a **string**. A JSON number is a float in most parsers and
`19.99` does not exist as one.

An amount arrives as `amount_minor` **or** `amount_decimal`, exactly one of the
two. A caller holding `"19.99"` off an invoice should not have to multiply it,
because multiplying is where the money goes wrong: `(int) (19.99 * 100)` is
`1998`. The module's conversion is string arithmetic — split on the point, pad
the fraction to the currency's exponent, concatenate — and cannot lose a penny
because no float is ever constructed. A value more precise than its currency is
**refused rather than rounded**, so the rounding stays a decision somebody made.

**Nothing caps the amount**, here or in the module. A cap would be
`line price × quantity`, and this module holds no line prices; a copy it kept
would be a second answer to what something cost, and the day it disagreed it
would be the copy a refund was computed from. Whoever knows the prices decides
the amount. Several refunds per return are ordinary and the total is a sum over
rows, stored nowhere.

Tax is an input in the strongest sense: a rate in basis points, an
already-computed amount, both, or neither. Nothing is derived and no
jurisdiction is known.

---

## 9. Two projections, not one with fields blanked

`Wire::staffReturn()` and `Wire::customerReturn()` are separate methods over
separate schemas, so that adding a field to the operator's view cannot leak it to
a shopper by default.

A shopper does not get:

| Absent | Why |
| --- | --- |
| `id` | The number is the handle. A row id in a shopper's hands is a second one. |
| `team_id`, `store_id`, `customer_id` | The merchant's filing, and their own id echoed back is not information. |
| `restockable_quantity`, `rejected_quantity` | A disposition is the merchant's judgement, reached at a desk and often before anyone has spoken to the shopper. Finding out from a self-service page puts that conversation in the wrong order. |
| `returnable_quantity` | The host's own eligibility figure. Echoed back it reads as a promise about a window this module does not own. |
| a refund's `reference` and `actor_id` | The reference names a movement inside whatever actually holds the money. |

They do get the refunded **amount**, because it is their money.

---

## 10. What this package refuses to own

- **Eligibility.** Not a window, not a policy, not a rule. It arrives resolved or
  the answer is nothing returnable.
- **A returns window.** `goods_due_by` is supplied per approval. A default of
  thirty days would have written somebody's returns policy into a constant.
- **Stock.** An inspection publishes what is saleable; the host's ledger takes
  the movement.
- **Money movement.** Recorded, never taken.
- **A second listing.** The module publishes four other queries and none of them
  takes a team. Exposing one would mean writing the tenancy filter here, and the
  first mistake in a second copy of a tenancy rule is a cross-tenant listing.
- **A shopper's list of their own returns.** One more query whose scoping has to
  be right, for a page the host already has.

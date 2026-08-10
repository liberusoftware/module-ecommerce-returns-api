# Changelog

All notable changes to `liberusoftware/ecommerce-returns-api` are documented
here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and this package adheres to [Semantic Versioning](https://semver.org/).

## [0.1.0] - 2026-08-10

First release. An optional HTTP presentation for
`liberusoftware/ecommerce-returns`, adding no rule of its own.

### Added

- **A shopper group of two operations** — `POST /returns` and
  `GET /returns/{number}` — which between them advance exactly one of the
  module's clocks. Approving, receiving, inspecting, refusing, cancelling,
  resolving and recording money are each refused by name, with a test apiece.
- **An operator group** over approval, transitions, receipts, inspection and
  refunds, addressed by the return's number throughout and never by a row id.
- **Eligibility as a resolved input.** What is still returnable, whose the return
  is, and which order it is against are read from request attributes the host's
  own middleware sets. A body carrying any of them is refused rather than
  ignored, and a line the host did not resolve has nothing returnable.
- **A separate token scope for recording money**, `returns:refunds.write`, which
  the operator grant does not include.
- **Identical answers for every failed lookup** — no such return, another
  shopper's, another team's — on reads and on writes, with a per-actor limiter on
  by default.
- **Two projections of a return**, built by separate methods over separate
  schemas, so a field added to the operator's view cannot leak to a shopper.
- **Refusals classified against the module's own message factories**, so the two
  classes that cover conditions on both sides of the 409/422 line are told apart
  without a word of the module's prose being copied here.
- **Money as `{minor, currency, exponent, decimal}` with `decimal` a string**,
  and refund amounts accepted as minor units or as a decimal string converted by
  string arithmetic.
- **No free text anywhere**: reasons are slugs from a closed set, transition
  reasons are slugs of at most 64 characters, references admit no whitespace, and
  the module's one free-text field is written by nothing here.
- **Per-group route opt-in.** Installing the package publishes no API and
  enabling the module publishes none either.
- An OpenAPI 3.1 fragment held against the registered routes, the enforced
  scopes and the module's own transition table by a parity test.

[0.1.0]: https://github.com/liberusoftware/module-ecommerce-returns-api/releases/tag/0.1.0

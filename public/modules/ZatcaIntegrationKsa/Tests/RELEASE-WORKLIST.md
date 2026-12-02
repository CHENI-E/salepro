# ZATCA release worklist

Updated 2026-09-26. **Not approved for production release.** This is the
long-term all-feature worklist; PRODUCT-READINESS.md holds detailed evidence.
The owner now accepts a limited first release followed by module updates. Its
separate, binding scope and exit checks are in V1-PILOT-RELEASE-PLAN.md. The
items below are not all first-release blockers when explicitly deferred there.

## 1. Complete fiscal pricing and immutable transactions

- [ ] Explicit zero/exempt/out-of-scope classification throughout sale preview,
  stored pricing, discounts/coupons/charges, XML, credit entitlements and print.
  Configuration and category-aware item discount/credit/XML/QR candidates exist.
  Separate default-off sale/return gates now freeze locked product tax mappings
  in v3 sale pricing, schema-4 invoice snapshots, versioned v3 credits and
  schema-5 credit snapshots. Preview/save, cash refund, stock, journal, replay,
  XML and module print have isolated tests. Existing v1/v2 history remains
  versioned. The v4 mapped-standard-charge plan is now connected behind a
  separate default-off gate to mixed-category checkout, immutable sale
  persistence, schema-6 invoice snapshots, XML and module print. Its combined
  item/charge credits now have a separately default-off stored return/HTTP
  preview/save path with synthetic full-credit, refund, stock, journal, XML and
  print checks. A separately default-off v5 categorized item-credit path now
  persists ordered 50%/50% cent allocations, requires exact preview consent,
  rejects legacy/v5 history mixing and passes synthetic HTTP refund, stock,
  tax-split journal, rollback, XML and module A4/80mm/58mm print tests. The
  category-sale gate also gives new standard-only sales frozen v3 pricing when
  explicitly opened; all these gates remain off by default. Complete
  charge-bearing fractional credits, old-version return continuity,
  broader combinations, buyer/export cases, remaining entry points,
  host/tenant/physical-printer verification and final-build Simulation evidence.
- [ ] Buyer-dependent tax reasons and export information, without invented identity.
- [x] Nonzero Order Tax is a documented, owner-approved Phase 2 exclusion for
  this release; the safe adapter remains deferred.
  SalePro currently adds the Order Tax selector's amount on top of product VAT;
  this cannot be silently relabeled as product VAT or a taxable charge. Phase 2
  checkout now explains the limit in the shared Add Sale/POS review panel and
  rejects the extra tax before saving. A fiscal calculation and XML mapping
  that preserves both the buyer payable and valid line/category VAT remains
  unimplemented; the warning is not feature support. Do not remove the guard
  or advertise nonzero Order Tax support.
- [ ] Existing Add Sale/POS/edit/import/API/addon entry-point matrix; same pre-save
  validation, rollback and fiscal identity at each supported entry. Legacy CSV
  import now fails closed in Phase 2 because it bypasses fiscal pricing; this is
  a temporary safety guard, not support for the owner's all-feature release.
  Legacy sale edit/draft finalization also fails closed in Phase 2, but must
  gain a fiscal-aware transactional implementation before full-feature release.
  The direct public-menu pending-order path now fails closed before customer,
  sale, line or journal writes in Phase 2; this is a temporary safety guard,
  not completed online-order support. Its eventual fiscal-aware order creation
  and completion transition still need implementation and tests. Social
  Commerce fallback checkout and WooCommerce order import likewise fail closed
  before sale writes in Phase 2; their reviewed fiscal implementations remain
  required for the owner's all-feature release. Ecommerce storefront order
  creation and provider payment start/completion also fail closed in Phase 2,
  including old pending storefront payments; this is not storefront support.
  The optional Ecommerce schema was prepared only in `salepro_testing`, and its
  order/payment suites passed after fixing an isolated USD test fixture; a real
  Phase 2 storefront implementation and acceptance tests still remain.
  Repair job-to-sale synchronization
  is now blocked at its shared write boundary in Phase 2, but a reviewed Repair
  invoice/payment/transition workflow remains required. Legacy Packing Slip,
  Challan and Restaurant kitchen status transitions now refuse to promote a
  sale without an issuable fiscal document. These are safety guards, not
  fiscal-aware fulfillment/payment support; the full status-transition and
  channel matrix still needs implementation and acceptance.
- [ ] Remaining payment, report and ordinary SalePro print consumers agree with
  the frozen fiscal plan; module absence/disable and upgrade regressions pass.
  Sales-list and POS details popups formerly offered a printable generic QR.
  They now direct Phase 2/fiscal-history printing to the verified invoice route
  and label the popup as a non-fiscal preview; other print consumers still need
  inventory and real device verification.
  A missing/disabled module now fails closed for new transactions when the
  current database still selects Phase 2; the synthetic availability and
  unaffected Disabled/Phase 1 paths have tests, but a physical removal/upgrade
  deployment check is still required. A combined SalePro regression now passes
  44 tests after isolated fixture repairs, and the module suite passes 440
  tests; these do not establish final-build external acceptance.

Exit: all supported workflows have executable save/return/rollback/print tests;
no feature is declared supported merely because invalid cases are blocked.

## 2. Delivery, tenant and deployment verification

- [x] Count failed signing attempts; cap automated processing and show exhaustion.
- [x] Recheck retry eligibility after acquiring the warehouse lock.
- [x] Scan past backoff candidates to reach a later due document.
- [x] Synthetic lost-response retry retains payload/identity without another sale,
  refund or journal. This does not prove the authority's duplicate-response behavior.
- [ ] Real response-loss/restart tests against Simulation; reconcile ambiguous
  authority outcomes without declaring them accepted from assumptions.
- [ ] Separate SaaS tenant databases and credentials, worker/scheduler contexts,
  optional-module and representative standalone deployment verification.
- [ ] Independent-process concurrency, shared lock expiry/outage, long interruption
  and recovery checks on the intended deployment topology.

Exit: no cross-tenant effects or duplicate fiscal identity/financial effects;
unattended scheduler and operator recovery verified on deployment.

## 3. Release-build acceptance and client go-live

- [ ] Fresh B2B/B2C sales and applicable credit/discount/charge/mixed-tax cases
  accepted on Simulation using the final build; warnings reviewed individually.
- [ ] A4/80mm/58mm, Arabic and long invoices, physical QR scans; direct hardware
  printing verified before advertising it as supported.
- [ ] Target host platform/HTTPS/clock/storage/secret/lock/scheduler checks.
- [ ] Client-authorized production onboarding with their own company data and
  credentials, followed by controlled go-live checks. Never reuse test identities.

## Timing and scope discipline

There is no verified completion date while block 1 remains incomplete. Passing
unit tests or the old basic Simulation cases cannot establish one. Give a revised
estimate after block 1's workflow inventory and implementation are complete;
blocks 2–3 also depend on host/tenant/printer access and client authorization.
Do not promise a two-day release or silently narrow the owner's required scope.
Do not add new financial workflows (such as operational debit notes) solely to
extend the checklist; first establish whether SalePro already exposes them or
the product actually advertises them.

Keep changes in scoped, tested checkpoints, with one final combined regression
per checkpoint. Do not repeat onboarding or rebuild completed components just
to increase the test count. No live migration or production switch is implied
by this worklist.

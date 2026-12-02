# ZATCA Phase 2 limited first-release plan

Updated 2026-09-26. **Plan only; not a production approval or switch.** The owner
has changed the first-release scope: an explicitly limited, useful SalePro
release is acceptable, with unsupported operations blocked and completed in a
later module update. This plan is for standalone SalePro first; SaaS tenants,
multi-node hosting and raw hardware printing are not part of this first release.

## 1. Advertised scope for the first release

- Online Add Sale and POS checkout, using one active EGS for the selected
  warehouse, with reviewed server-side totals and an idempotency key.
- SAR, standard 15% VAT product/service lines, ordinary line-level discounts,
  B2C simplified reporting and B2B standard clearance. Buyer details must be
  genuine when a real client onboards; no dummy identity in Production.
- A basic full or partial sale return/credit note referencing an accepted
  original invoice, provided the exact first-release return path is rechecked
  on the final build in Simulation. Refund/payments need separate accounting
  and rollback checks before advertising cash-refund support.
- The accepted fiscal XML, immutable document log, QR and browser-printable
  A4/80mm/58mm layouts. The unverified direct hardware-printer adapter remains
  unavailable. Physical paper/QR checks are required on each advertised size.
- Draft creation and draft-to-draft edits are allowed; a draft is not an
  invoice. Draft finalization through legacy Edit stays blocked. Complete it
  through a reviewed fiscal checkout only after a dedicated workflow exists.
- Phase 1 and Disabled continue to use their existing non-Phase-2 behavior.

## 2. Explicitly deferred, fail-closed in Phase 2

- Nonzero Order Tax (owner-approved exclusion), order discount, coupon,
  shipping/service charges, zero/exempt/out-of-scope tax categories, and
  unreviewed mixed-tax/rounding combinations. Never relabel these amounts as
  standard VAT or silently discard them.
- CSV import, legacy sale finalization/editing, public-menu, Social Commerce,
  WooCommerce, Ecommerce storefront/provider checkout, Repair-to-sale, Sale
  Exchange and any other sale/return writer that does not use the reviewed
  fiscal transaction path.
  Each must be blocked before a financial or stock write, including when the
  optional module is missing but Phase 2 remains selected.
- Unverified operational debit notes, raw/offline POS issue, automatic
  hardware-printer output and any direct QR/details-popup print bypass.
- SaaS tenants and multi-node/shared-host deployment until separately tested.

These exclusions must appear in the release notes and relevant UI. A blocked
workflow is **not** a supported feature. Existing pending sales, returns and
documents must be assessed before switching a site from Phase 1 to Phase 2.

## 3. Non-negotiable exit checks for this limited release

1. Run the complete ZATCA suite plus focused SalePro checkout, return,
   payment, warehouse and print regression on an isolated testing database.
   Verify rollback, idempotency and absence of a fiscal bypass for every
   advertised entry point. Do not use a production database for tests.
2. On the final unchanged build, obtain fresh Simulation acceptance for a B2C
   sale/report, B2B sale/clearance, one line-discount case, a simplified full
   credit and a standard partial credit. Record UUID, invoice hash, response,
   warning/error review, XML/QR and print evidence. Old accepted records from
   2026-09-22 are regression history, not final-build acceptance.
3. Perform a real browser Add Sale and POS walkthrough. Scan printed QR on
   actual A4, 80mm and 58mm devices before advertising those sizes. If one
   format is not tested, omit that format from the advertised first release.
4. On the intended single-server host, check HTTPS/TLS, Saudi clock/timezone,
   app key/secret protection, persistent lock storage, writable storage,
   automatic scheduler every minute, retry/restart behavior and monitoring.
   Simulate an interrupted submission without generating a duplicate fiscal
   identity or duplicate accounting/stock entry.
5. A notified/eligible client's authorized Production FATOORA account must
   onboard **their own** VAT identity and EGS, pass compliance, then confirm
   Production CSID, active warehouse assignment and a controlled first real
   B2C/B2B invoice. Never reuse Sandbox/Simulation certificates, dummy buyer
   identity or test invoices in Production. Keep Production disabled until the
   preceding checks and client authorization are recorded.

## Current evidence and remaining blockers

- After the 2026-09-26 dependency update and checkout fixes, the complete
  module regression passed **449 tests / 4,778 assertions** on `salepro_testing`.
  JUnit: `storage/app/zatca-release-module-final.xml`. The last historical
  Exchange visibility-scope refinement was subsequently checked in the focused
  **17 tests / 105 assertions** run, including ordinary Exchange parity, Void,
  Delete and print/fulfillment guards; `storage/app/zatca-final-history-guards.xml`.
  This focused run is not a second complete module run. Selected
  SalePro sale/void/exchange/print/fulfillment regressions passed **44 tests /
  158 assertions** (with non-failing PHPUnit deprecation notices). This is
  local evidence only. The monolithic full-project run exhausted its 512 MB
  PHP memory limit and did **not** pass. The bounded, isolated release-check
  runner now supports discovery plus JUnit completion checks; its Unit-only
  run passed **147 tests / 2,214 assertions**, with planned=executed=147.
  This partial run is not a full-project pass. Reports are in
  `storage/app/release-check-20260926-081058-f1f9c4e2`.
- The [2026-09-26 current-build Simulation log](SIMULATION-RESULTS-2026-09-26.md)
  records accepted Add Sale B2C/B2B, full/partial credit and POS B2C examples.
  Records 9–13 predate the dependency/guard changes. Fresh post-update B2C
  document 14 was Reported; corrected Add Sale B2B document 18 was Cleared;
  final SAR POS document 19 was Reported, partial credit 20 Cleared and full
  credit 21 Reported. Warnings/errors were empty. Failed USD test Sale 526 is
  explicitly excluded; its discovered pre-save gap now has an early guard
  and a passing no-financial-effects regression. None is host or Production
  approval. Focused core checkout/payment/return/warehouse regression also
  passed **100 / 370**; overlapping test groups are not additive.
- The latest entry-point review found Sale Exchange directly mutating an
  existing sale's total/payment/stock without a fiscal credit/reissue. Phase 2
  now blocks its form, POST and domain service before writes, with a clear
  return-then-new-sale instruction. Its focused HTTP/domain regression passed
  **1 test / 11 assertions**; existing Exchange controller parity passed
  **1 / 6**. A subsequent historical-mode review found that the same guard
  must survive switching Phase 2 off. Exchange now checks the header sale and
  linked return-line source sales under row locks before writes, even when the
  module is unavailable. Ordinary non-fiscal Exchange remains covered by its
  existing parity regression.
- The same review found Sale Void could reverse stock/accounting and delete a
  fiscal sale without a credit note. Its locked domain service now rejects any
  Phase 2 sale or historically source-locked fiscal sale before mutations. The
  focused Phase 2 guard passed **1 test / 4 assertions**, and the full existing
  Sale Void suite passed **9 tests / 40 assertions**. The added historical
  mode-switch fixture now checks Void and Delete against a document-only fiscal
  lock in both Phase 1 and Disabled with the optional module unavailable; stock,
  sale, document, payments and journals remain unchanged. This is not an
  authority acceptance test.
- The ordinary deletion controller had an early fiscal check outside its
  transaction. Its shared deletion guard now rechecks current Phase 2 and
  historical source locks after locking the sale row, closing a check/write
  gap. Focused locked-guard regression passed **1 test / 8 assertions** and
  existing Phase 1 payment/deletion regression passed **9 / 27**.
- Broad default-off adjusted/category/charge gates remain off. Production is
  also off by default. No flag should be flipped solely because a local test
  passes. The scoped [entry-point and print review](V1-ENTRYPOINT-REVIEW-2026-09-26.md)
  now records the checked boundaries, historical-mode correction and unverified
  delivery/addon limits; it is not an independent security audit. Target-host
  and physical print evidence are absent.
  **The exit checks are not yet met.**
- Follow [V1-DEPLOYMENT-HANDOFF.md](V1-DEPLOYMENT-HANDOFF.md) for the exact
  single-server migration, runtime, scheduler, print and client sign-off steps.
- The 2026-09-26 security checkpoint updated **56 locked packages** and
  removed one obsolete transitive package. `composer install`,
  `composer check-platform-reqs` and `composer audit --locked --no-dev` now
  pass locally; Composer reports **no listed security advisories** for this
  lockfile. Re-audit immediately before distribution and on the target host;
  zero current advisories is not a security or Production approval.

Official references: [ZATCA invoice specifications](https://zatca.gov.sa/en/E-Invoicing/SystemsDevelopers/Pages/E-Invoice-specifications.aspx), [Developer Portal manual](https://www.zatca.gov.sa/en/E-Invoicing/SystemsDevelopers/ComplianceEnablementToolbox/Documents/Developer%20Portal%20User%20Manual.pdf), and [SDK conditions](https://www.zatca.gov.sa/en/E-Invoicing/SystemsDevelopers/ComplianceEnablementToolbox/Pages/DownloadSDK.aspx). The SDK itself says passing its verification does not constitute ZATCA approval.

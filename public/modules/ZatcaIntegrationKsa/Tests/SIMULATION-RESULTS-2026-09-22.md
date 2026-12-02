# Shop 1 Simulation test evidence — 2026-09-22

This is development/Simulation evidence, not production certification. Production activation remains locked. No real customer invoice was sent. Test payments are local test records, not real cash receipts.

| Test | Sale / Document | Reference | Observed API outcome |
| --- | --- | --- | --- |
| Anonymous B2C after identity fix | 517 / 3 | ZATCA-SIM-SHOP1-20260921-B2C-02 | Reported; no warnings/errors; one attempt |
| Original B2B regression | 518 / 4 | ZATCA-SIM-SHOP1-20260921-B2B-01 | Rejected, BR-CL-KSA-14; preserved unchanged |
| B2B after QR fix | 519 / 5 | ZATCA-SIM-SHOP1-20260922-B2B-02 | Cleared; no warnings/errors; one attempt |
| B2C full return of sale 517 | Return 11 / Document 6 | rr-20260922-103213 | Simplified credit note Reported; no warnings/errors; one attempt |
| B2B partial return of sale 519 | Return 12 / Document 7 | rr-20260922-103719 | Standard credit note Cleared; no warnings/errors; one attempt |
| B2B two-line discount/rounding and retry | Sale 520 / Document 8 | ZATCA-SIM-SHOP1-20260922-B2B-MULTI-RETRY | Cleared; no warnings/errors; two attempts including an injected pre-transport timeout |

The accepted tests used Shop 1's active Simulation EGS, one service test item, SAR 100 net + SAR 15 VAT = SAR 115, no discounts or shipping. B2B uses the explicitly labeled dummy customer, not a verified taxpayer identity. Do not use this customer in Production.

The full return is quantity 1, VAT SAR 15, total SAR 115. The partial return is quantity 0.5, VAT SAR 7.50, total SAR 57.50. Both were created through SalePro's return form with Issue Refund unchecked; no real refund was made. Document Log and stored responses both confirm their acceptance. Browser timeouts were checked against existing records before any further action; no duplicate return was submitted.

## Fixes and verification

- Anonymous simplified invoices no longer invent an optional buyer national ID. The package previously supplied NAT 1000000000, causing BR-KSA-F-13.
- Standard operational clearance XML now omits the package's empty QR reference before hashing/signing. Inspection of rejected document 4 found a zero-length QR, despite the API's generic maximum-length error message. ZATCA generates the standard invoice QR during clearance.
- Compliance XML still uses the original placeholder so compliance signing can populate it. B2C signing/QR flow is unchanged by the clearance fix.
- Returned cleared XML for document 5 is stored, includes a 420-character QR, and hashes to the original invoice hash. Saved totals are VAT 15 and grand total 115. The visible document log also shows Cleared.
- Package compatibility tests: 9 tests / 60 assertions passed; onboarding tests: 6 tests / 32 assertions passed. These are targeted tests, not a claim that the complete project suite passes.
- No vendor files or Production credentials were changed. Older warning/rejection records were not deleted or rewritten.
- Invoice printing now gives a clear HTTP 409 pending/error page for an unavailable fiscal invoice, without a Print button. The QR resolver already rejected uncleared standard invoices; the missing explicit controller response was an error-handling/source-contract gap, not proof that the previous path actually printed them. Rejected sale 518 was checked in the browser and is blocked.
- Standard invoices require cleared XML and QR. Existing fiscal records retain the Phase 2 print guard even if the global mode changes. Simplified signed invoices can remain printable during reporting retry, but rejected documents cannot.
- The five invoice templates now use the frozen seller name, VAT, registration and address from the stored XML, show a TEST ONLY banner outside Production, and do not allow the QR to be hidden through invoice settings. A4 was inspected in the browser. Physical print/scanner and all paper-layout acceptance checks are still pending.
- Direct raw hardware-printer output is deliberately blocked for Phase 2 until it supports the same fiscal identity/QR guarantees. The guarded browser invoice route remains available; Phase 1 printing is not intentionally changed.
- Credit notes require an accepted original invoice and retain its invoice reference, buyer snapshot and subtype. Cross-environment returns are blocked. Unsupported operational document types fail explicitly rather than silently becoming invoices.
- Fixed return-create row subtotal display: the stored unit total already includes VAT, so the UI must not add VAT twice. Verified the unsaved 0.5-quantity preview shows row subtotal and grand total SAR 57.50 with tax SAR 7.50. No extra return was saved for this preview.

## Automated/local verification

- `php vendor/bin/phpunit Modules/ZatcaIntegrationKsa/Tests/Unit`: 30 tests, 158 assertions passed.
- `php vendor/bin/phpunit tests/Unit/SaleReturnQuantityFrontendContractTest.php`: 6 tests, 38 assertions passed.
- Retry tests use an isolated mocked engine: timeout then acceptance retains UUID, ICV, signed XML and invoice hash; an accepted document is not resubmitted; HTTP 400 validation rejection is not automatically retried. These do not prove actual server queue, network outage or concurrent-process behavior.
- Local multi-line/rounding total validation passed for SAR 141.83 including VAT SAR 18.50. Unmapped order discount/charge totals are blocked. This is not live API evidence for those scenarios.
- Seven edited PHP application/service files passed syntax checks. Eight affected Blade views were compiled and their generated PHP checked for syntax (not a complete rendering/printing certification).

## Still required before client handover

- A two-line B2B discount/rounding case now has live acceptance (details below). More client-specific scenarios remain. Order-level discounts, shipping, service charges and order tax are not mapped when they make totals differ from product lines; zero-rated/exempt/out-of-scope cases and non-SAR transactions also remain unsupported. Agree the client's required scope before handover.
- Operational debit-note issuance is not implemented/tested. Onboarding's six sample checks do not substitute for application workflows. Additional return variants and failure/recovery cases remain to be exercised.
- Validate real queue/scheduler execution, retries during network outages, duplicate/concurrent requests, tenant isolation and deployment configuration on the target server.
- Frozen buyer identity/full address have now been added to all five invoice layouts and rendered checks passed. Physical print layout, QR scanning, credit-note print output and direct hardware printing remain unverified. These changes are not full invoice-print certification.
- Perform authorized Production onboarding with the client's verified data only after the outstanding implementation, scenario and deployment checks are completed. Production remains disabled; the accepted Simulation cases are not production certification.

Official reference: [ZATCA Developer Portal User Manual](https://www.zatca.gov.sa/en/E-Invoicing/SystemsDevelopers/ComplianceEnablementToolbox/Documents/Developer%20Portal%20User%20Manual.pdf) describes the clearance API returning XML with ZATCA's cryptographic stamp and QR after successful validation.

## Second test stage — 2026-09-22

### Persistent locking and scheduled retry

- Runtime inspection found application cache `array` and queue `sync`. Array locks cannot protect concurrent PHP processes. ZATCA now selects its own persistent atomic lock store (`ZATCA_LOCK_STORE`, default `file`) and rejects array/non-lock-capable stores. The application's global cache and `.env` were not changed.
- Two actual PHP processes contended for an isolated probe key using the new helper: the second could not acquire while the first held it; acquisition succeeded after release. Unit tests also check separate tenant/warehouse keys. This is single-server lock evidence, not a multi-node/SaaS certification.
- `schedule:list` shows `zatca:retry-pending` every minute. This module runs a scheduled command, not queued jobs; queue environment variables do not enable it. No permanent OS scheduler was installed or proved running.
- The global schedule previously contained `reset:db`, which drops every table and imports a demo SQL dump. It is now absent from `schedule:list` by default. Its registration requires local/testing environment plus `SALEPRO_DEMO_RESET_ENABLED=true`; its command independently requires that flag and `--force`. A no-force invocation was verified to stop before any cache/database mutation. Never set that flag on a client server.
- Stale `signing` documents are now included in retry selection, alongside pending/signed/submitting states, so a worker exiting before XML persistence is not permanently skipped. This selection has a regression assertion; a real mid-signing process crash has not been injected.

### Live multiple-item, line discount, rounding and retry evidence

- Created sale 520 through the same `SaleDomainService::createSale` used by the controller, with its authoritative pricing/accounting logic and an idempotency key. This was an automated application-service test, not a browser checkout test. It uses the existing labeled dummy customer and two service items (154 and the new test-only rounding item 155); no stock items, payment, or notification dispatch were involved. Local test sale/accounting records remain for audit.
- Line 1: price SAR 100, quantity 1, line discount SAR 10, taxable SAR 90, VAT SAR 13.50, total SAR 103.50.
- Line 2: price SAR 33.33, quantity 1, VAT rounded to SAR 5, total SAR 38.33.
- Combined: taxable SAR 123.33, VAT SAR 18.50, grand total SAR 141.83, paid SAR 0.
- A temporary test-only engine signed the real document, then injected a timeout before any HTTP send. Stored status became `retryable_failure`, attempt 1. This does NOT simulate ZATCA accepting a request while its response is lost, nor does it disconnect the network.
- After the normal backoff elapsed, two scoped retry commands were launched concurrently. One processed and accepted the document; the other processed zero. Final state: `cleared`, attempts 2, warnings/errors empty. These commands used the normal Simulation client and did not run unrelated scheduled jobs.
- UUID `3b13ce12-4fdb-4e3c-99ec-1fd512af0a89`, ICV 7, invoice hash and signed XML SHA-256 `090315152b5d2d9463fe2c8d2a3e1728ebe405c8595506cd11fe98abc05cb6f5` were unchanged across recovery. A further accepted-sale processing call retained the same document/attempt count and did not allocate a duplicate.

### Print refinements and regression results

- Fiscal buyer name, VAT, registration and complete address now come from stored XML rather than the mutable customer profile, independently of hide-customer settings. Anonymous simplified buyers are labeled as individuals rather than inventing identity.
- All five layouts rendered with buyer address/VAT intact after changing an in-memory copy of the current customer profile. The database customer was unchanged. Amount-in-words checks explicitly enabled that optional display on an in-memory settings copy.
- A4 Phase 2 taxable subtotals now exclude VAT; the line-discount label states that the discount is already included. Both A4 variants are updated. The amount in words includes the fractional amount (`83/100`) instead of silently truncating it. Browser invoice 520 verified SAR 90 and SAR 33.33 taxable line subtotals and the corrected amount in words.
- Phase 2 QR on the 58mm template no longer forces the dense QR into 30 pixels; it uses a bounded natural-size image. Physical scanning at actual printer resolution still requires testing.
- Accepted fiscal documents in the ZATCA Document Log now have a browser Print action. It is intentionally separate from SalePro's live-sale/hardware printer path and renders only from accepted XML plus immutable snapshot. The accepted B2B partial credit note document 7 rendered successfully with its original invoice number, SAR 57.50 total, SAR 7.50 VAT and QR. It does not submit, retry or alter a fiscal document when printed.
- Latest focused suites: **36 tests / 185 assertions passed** (35 ZATCA module tests plus demo-reset safety test). All five invoice layouts rendered successfully with the frozen buyer and fractional amount checks. These are targeted checks, not a complete-project test pass or production approval.
- Production remained disabled throughout. Test fault injection and inspection scripts were temporary and removed after testing; signed fiscal evidence was preserved.

## Reusable-product follow-up: print choices and hosting diagnostics

- The accepted fiscal-document/credit-note print route now has A4, 80mm and 58mm choices. Thermal output uses stacked item details rather than squeezing seven table columns onto narrow paper. QR proportions stay square. This does not enable the separately blocked raw hardware printing path.
- Rendered accepted Simulation document 7 at all three sizes with unchanged SAR 57.50 total, SAR 7.50 VAT, TEST ONLY marking and QR. Browser screenshots inspected for all three layouts. At 58mm the content did not overflow its sheet (189px content/client width); QR loaded square at approximately 143.6px. At 80mm content/client width was 272px. Physical printing and decoding are still unverified.
- Standard fiscal print now requires cleared XML instead of falling back to signed XML.
- Added dashboard checks for PHP version/extensions, live/debug settings, TLS verification configuration, writable directories, persistent lock configuration and recent completed-retry observation. They explicitly do not certify deployment, test network access, or prove cron is installed. Browser verified the local environment and missing retry heartbeat warnings.
- Retry command completion records a tenant-database-scoped cache heartbeat. Monitoring failure only emits a warning; it does not invalidate submitted documents. No retry command or network submission was run in this follow-up.
- Replaced the misleading EGS display label `Production ready` with environment-specific `Sandbox/Simulation/Production credentials ready`, without changing stored lifecycle state or credentials.
- Latest module suite: **39 tests / 191 assertions passed**. PHP syntax checks passed for modified controller, command and health service; scoped module diff whitespace check passed. No new sale, return, payment, credential or Production setting was created/changed.
- Remaining general-product release work is tracked in `PRODUCT-READINESS.md`. The temporary read-only rendering helper was removed after verification.

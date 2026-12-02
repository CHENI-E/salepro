# Current-build local Simulation evidence — 2026-09-26

This is engineering evidence for the standalone SalePro checkout build tested
earlier on 2026-09-26, not
ZATCA certification or permission to issue Production invoices. Shop 1 used its
active **Simulation** EGS. The B2B buyer was explicitly labeled dummy; no real
customer document or payment was sent. Production remained disabled.

| Path | Local record / reference | UUID | ZATCA result |
| --- | --- | --- | --- |
| Add Sale, B2C, 15% VAT | Sale 521, document 9; `sr-20260926-011725` | `d9ca1391-4089-4bb7-b649-5bfc4db87c58` | Simplified reported, 1 attempt, ICV 8 |
| Add Sale, B2B, SAR 10 line discount | Sale 522, document 10; `sr-20260926-013311` | `bf90cfd7-5b90-4d1d-93dc-13a3d2540f1f` | Standard cleared, 1 attempt, ICV 9 |
| Full B2C return, no refund | Return 14, document 11; `rr-20260926-014052` | `73a67fdc-52da-446f-9c89-7b2b5f22b4f8` | Simplified credit reported, 1 attempt, ICV 10 |
| Half-quantity B2B return, no refund | Return 15, document 12; `rr-20260926-014309` | `38310d3f-0b4c-4f6c-8c2a-5cb6e38b9edd` | Standard credit cleared, 1 attempt, ICV 11 |
| POS cash test, WhatsApp and auto-print off | Document 13; `posr-20260926-015451` | `fc1b110a-a652-416e-92a9-e9a3dc252b6f` | Simplified reported, 1 attempt, ICV 12 |

The browser's document log displayed each result. A read-only database check
found empty warning/error arrays, a stored invoice hash, accepted timestamp and
QR for all five; both standard documents also had returned cleared XML.
The B2B discounted sale's
fiscal print showed SAR 90 taxable, SAR 13.50 VAT and SAR 103.50 payable. Its
half-quantity credit showed SAR 51.75 payable and SAR 6.75 VAT, with the
original invoice reference and return reason. The POS fiscal print showed
SAR 100 taxable, SAR 15 VAT and SAR 115 payable, with a QR. The test watermark
was present. The print UI offered A4, 80 mm and 58 mm; browser rendering was
inspected, but **no physical paper or QR scan has been verified**.

The Add Sale B2B browser workflow exposed two defects before the accepted
case: a manual line discount was overwritten by async discount refresh, and
the Phase 2 domain request double-applied the discount. Both were corrected
before the accepted sale; browser and server preview then agreed on SAR
103.50/13.50. The global alert auto-dismiss also hid the fiscal review panel;
it was excluded from auto-dismiss and the script URL cache-busted. POS review
was repeated after changing its print/WhatsApp options because those changes
invalidate the preview token. These are current-build UI checks, not a
substitute for a broader automated checkout regression.

The complete module suite passed **444 tests / 4,721 assertions** on the
isolated `salepro_testing` database. Local application-schema migrations needed
for this walkthrough were applied additively to the local development DB;
that does not verify a fresh or upgraded client deployment. Historical
rejected/warning documents remain in the immutable log and were not erased.

Remaining release gates: inspect all limited-release entry points and
payments for bypasses, verify process-crash/retry behavior on the target host,
install and observe the unattended scheduler, test TLS/clock/secret/lock
requirements, physically print and scan each advertised format, and perform
client-authorized Production onboarding with that client's own identity and
credentials. Until these are done, this document does **not** call the module
production-ready.

Later on 2026-09-26, Phase 2 guards were added for Sale Exchange, Sale Void and
locked sale deletion. They do not intentionally alter the Add Sale/POS/return
fiscal calculation, but the accepted records above now predate those code
changes. Repeat the advertised Simulation scenarios on the frozen release
build before treating them as final-build evidence.

## Post-security-update checkpoint

After the dependency update and exchange/void/deletion guards, the complete
ZATCA suite passed **446 tests / 4,740 assertions**. Focused core regressions
passed **44 / 158**. Unit tests passed **147 / 2,214**, including the bounded
release-check runner's planned/executed count check. The monolithic full
project run exhausted PHP's 512 MB memory limit and is **not** a pass.
Composer reported no listed production-dependency advisories; this does not
certify the application or the target host. Production remained disabled.

The Add Sale/POS fiscal-print error notifications and EGS confirmation forms
now use SalePro's shared toast/dialog UI, rather than native alert/confirm.
Notification UX regression passed **3 / 23**, and Blade compilation passed.

Fresh current-build B2C evidence: Sale **524**, document **14**, reference
`ZATCA-SIM-SEC-20260926-B2C`, UUID
`ebf57276-e2aa-4913-abab-cb952bbbc660`, ICV **13**. The document log displayed
**Reported**, one attempt. The browser invoice showed SAR 100 taxable,
SAR 15 VAT, SAR 115 payable, with the Simulation-only watermark. This test
record's Cash payment is explicitly labeled as simulated; no money was
received. Screenshot: `storage/app/zatca-simulation-document14.png`.
The log UI alone does not replace detailed response/XML/hash review.

Read-only response review subsequently confirmed documents 14–17 are all
Simulation, accepted in one attempt, with empty warning/error arrays, stored
hash and QR. Standard documents also have returned cleared XML:

| Path | Local record | UUID | Result |
| --- | --- | --- | --- |
| B2B, SAR 10 line discount | Sale 525 / document 15; `ZATCA-SIM-SEC-20260926-B2B` | `53739429-96fc-4e2b-857d-b17df8e3152d` | Cleared; payable 103.50, VAT 13.50 |
| Half B2B credit, no refund | Return 16 / document 16; `rr-20260926-083015` | `3129aba3-9d1d-4af0-a1b0-2afa98e003dc` | Cleared; payable 51.75, VAT 6.75 |
| Full B2C credit, no refund | Return 17 / document 17; `rr-20260926-083216` | `fbaa2ef2-13d4-4b14-b32c-90098ed01b97` | Reported; payable 115.00, VAT 15.00 |

Additional focused checkout/payment/return/warehouse/print regression passed
**100 tests / 370 assertions** (`storage/app/zatca-release-checkout-regression.xml`).
Currency/parity/bilingual-print regression passed **33 / 82** with 18 existing
non-failing PHPUnit deprecations. These groups overlap earlier runs and must
not be added together as a unique test count.

## Final UI corrections during the walkthrough

- Add Sale currency changes were adding line VAT to an already pre-discount
  Phase 2 price and calling an undefined POS-only `couponDiscount` helper.
  The Phase 2 handler now converts stored base-unit price and discount once,
  without adding tax or repeating customer markup. Four isolated JavaScript
  cases pass, including same-rate changes, multiple rows and preserved legacy
  non-Phase-2 routing. Browser recheck retained unit price 100 / VAT 15 /
  payable 115 after adding the item before switching to SAR.
- POS changes to print/payment preferences invalidate the review fingerprint.
  A review button and synchronized result now appear inside the payment modal,
  so users can review after making their final choices without reopening the
  modal. The same server token and all original invalidation rules remain.
  The browser-preview JavaScript regression covers both review surfaces.

These final changes are confined to checkout UI; earlier stored acceptance
evidence is retained. Post-correction checkout references are recorded below
instead of presenting earlier records as an unchanged-build certification.

The corrected Add Sale currency/discount case produced Sale **527**, document
**18**, reference `ZATCA-SIM-FINAL-20260926-B2B`, UUID
`6dfa26dd-0b8b-4168-8182-71f0bdaed753`, ICV 17: **Cleared**, one attempt,
no warnings/errors, hash/QR/cleared XML and accepted timestamp present.
Taxable 90.00 / VAT 13.50 / payable 103.50 remained correct after changing
currency and after reselecting SAR with a manual line discount.

### Failed POS test retained, not acceptance evidence

Sale **526**, `posr-20260926-083955`, used the local POS default **USD**.
The sale persisted but snapshot creation refused non-SAR currency, so it has
**no accepted fiscal document**. It is a Simulation-only test accounting entry,
not a valid invoice, and has deliberately not been deleted or relabeled.
Do not retry by silently changing its stored currency or treat it as a pass.

This exposed a preflight gap in ordinary (non-adjusted) sales. The module now
checks SAR at both the preview and pre-save boundaries. An HTTP regression
checks that a foreign-currency preview and save (even with an earlier SAR
token) return 422 without sale/payment/journal/document/stock effects. Browser
POS preview now visibly rejects USD with a SAR-only instruction. Adjusted
checkout already had its own explicit SAR check. POS currency changes now
also convert canonical prices once; six Add Sale/POS JavaScript cases pass.

The seeded-suite rerun exposed settings and permission test isolation issues:
timestamped canonical settings masked raw Phase 2 fixture inserts, and seeded
Admin role permissions survived direct user permission revocation. The module
test class now isolates settings transactionally, and the two negative
permission tests remove inherited permission within their test transaction.
No live settings or permissions were changed. The three focused currency/
permission tests passed **3 / 55**; complete-suite results are recorded after
the final run, not inferred from this focused pass.

## Final verified checkpoint (09:00 local)

The complete module suite on the final application changes passed **447 tests /
4,754 assertions**, no failures/errors. JUnit evidence:
`storage/app/zatca-final-module-regression.xml`. This includes the new early
currency rejection and seeded-fixture corrections. The six currency JavaScript
cases and mounted preview/controller checks also passed. A fresh Composer
production-dependency audit reported no security vulnerability advisories.

| Post-correction scenario | Record / reference | UUID | Result |
| --- | --- | --- | --- |
| SAR POS, 1 item, cash simulation, print/WhatsApp off | Sale 528 / document 19; `posr-20260926-085553` | `382b0892-e85f-4381-97a2-2dcc4ab0bb9a` | Reported, ICV 18; total 115.00 / VAT 15.00 |
| Half credit of final B2B Sale 527, no refund | Return 18 / document 20; `rr-20260926-085738` | `9843463f-47a0-44f1-b8ad-86dc7d96f70e` | Cleared, ICV 19; total 51.75 / VAT 6.75 |
| Full credit of final POS Sale 528, no refund | Return 19 / document 21; `rr-20260926-085857` | `a04cfa79-ee09-4865-8a82-46001a36d138` | Reported, ICV 20; total 115.00 / VAT 15.00 |

Read-only DB verification: all three are **simulation**, one attempt,
warnings/errors empty, accepted timestamp and hash/QR present; document 20
has returned cleared XML. These are test accounting/stock records, not real
money movement. Do not ship this local database as a client's Production DB.

No real Production enablement/onboarding or physical printing occurred.
Target-host unattended retry/restart, production settings/TLS/clock/locks,
physical paper/QR, deployment migration rehearsal and client go-live sign-off
remain required. The all-project monolithic suite is still NOT certified;
module and focused core passes must not be advertised as a full-project pass.

## Follow-up release-boundary verification

The historical fiscal-record review added a document-only fixture proving
that Void/Delete remain blocked after switching to Phase 1 or Disabled with
the optional module unavailable. It also found and fixed a historical Exchange
bypass: linked fiscal header/return-line source sales are now locked and
checked before exchange writes. A visibility scope cannot hide a fiscal source
from this safety lookup. Ordinary non-fiscal Exchange parity still passes.

- Complete module run: **449 tests / 4,778 assertions**, no failures/errors;
  `storage/app/zatca-release-module-final.xml`.
- The last visibility-scope hardening/test refinement happened while that
  broad run was already in progress. It was then verified in a fresh focused
  run: **17 tests / 105 assertions**, no failures/errors;
  `storage/app/zatca-final-history-guards.xml`. Do not describe the broad run as
  having reloaded the later source edit, or add overlapping counts together.
- Six JavaScript currency tests and the mounted preview/controller check pass.
  Syntax checks pass for both modified services and the two changed PHP tests.
- A seeded Phase 2 Void fixture initially read a timestamped Phase 1 settings
  row. The fixture now owns settings within its rollback transaction and asserts
  the effective Phase 2 mode explicitly. No live settings were changed.
- Read-only runtime bootstrap still reports `production_enabled=false`.
  `schedule:list` shows the every-minute ZATCA retry task; that is not evidence
  of unattended execution. The demo `reset:db` entry remains unchanged; no
  `schedule:run` or database reset was executed.

No new authority submission was made for these Exchange/Void guard changes;
the accepted records above remain the dated Simulation evidence. Repeat the
agreed final-build acceptance on the intended staging host before go-live.
The scoped inventory is in `V1-ENTRYPOINT-REVIEW-2026-09-26.md`; deployment and
physical-print/client gates remain in `V1-DEPLOYMENT-HANDOFF.md`.

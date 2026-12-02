# Limited-release entry-point review — 2026-09-26

This is a scoped source/test inventory for standalone SalePro, not an independent
security assessment, ZATCA approval or certification of every optional module.
The broader all-feature worklist is not the limited v1 release scope.

| Boundary | Current implementation / evidence | Release treatment |
| --- | --- | --- |
| Add Sale / POS | `SaleController::store`, `SaleDomainService`, core ZATCA bridge; reviewed token, request key, early SAR check; module database tests and current Simulation records | Supported only within the limited standard-15%-SAR scope |
| Legacy sale import / finalization | Phase 2 CSV guard and legacy finalization guard; negative HTTP tests | Blocked, not advertised as supported |
| Public menu / Social / WooCommerce | Explicit Phase 2 guards at their sale-writing paths; negative module tests | Deferred |
| Ecommerce order / payment provider | `assertStorefrontCheckoutAvailable` at the shared service/provider boundaries; negative tests | Deferred |
| Repair sale synchronization | Explicit Phase 2 guard in `ServiceJob::syncToSale` | Deferred; not a verified fiscal Repair workflow |
| Packing Slip / Challan / Kitchen | Existing-sale fiscal-status guard before promotion; fulfillment regression tests | Not a substitute for reviewed fiscal checkout |
| Exchange | Current Phase 2 blocked; historical header and linked return-line sale IDs checked under sale locks in `ExchangeDomainService` | Deferred; use an authorized credit-note workflow, then a new sale |
| Void / Delete | Current mode and durable source locks checked after locking the sale; historical document-only fixture with Phase 1/Disabled and module unavailable | Preserve original fiscal identity and accounting/stock history |
| Full / partial return | Original accepted sale, server preview, idempotency and transactional return plan; latest Simulation full/partial credits accepted | Basic verified paths only; payment/refund claims require their own evidence |
| Sales/POS details popup | `fiscal_invoice_required` routes printing to guarded invoice URL; non-fiscal preview label | Not a fiscal print source |
| Last receipt / normal invoice | Last receipt redirects to `sale.invoice`; `qrForSale` retains historical fiscal lookup even after global mode changes | No fallback to generic/Phase 1 QR for a fiscal sale |
| Module document print | Accepted-state check, XML presence and QR/XML consistency before rendering | Accepted fiscal source; physical paper remains unverified |
| Raw hardware print | Explicit Phase 2 refusal in `genInvoice` | Deferred |

## Historical Exchange correction

The prior guard checked only today's global mode. With Phase 2 switched off,
Exchange could change an older fiscal sale's total/payment/stock. The shared
service now rechecks current mode inside its transaction and checks durable
fiscal locks on the header sale and every linked `product_sale_id` source sale
before creating an exchange. Omitting the header cannot evade the line-source
check. No original invoice, stock or accounting record should be rewritten.

Regression fixtures deliberately simulate an unavailable optional module and a
Disabled global mode while retaining a fiscal document. They are synthetic,
transaction-rolled-back database checks, not new authority submissions.

## Boundaries this review does not certify

- Legacy Sale Details / Return Details email templates are ordinary business
  summaries, not the accepted fiscal document. Do not advertise these emails,
  generic SMS/notification templates or WhatsApp provider delivery as verified
  Phase 2 invoice delivery. Customer delivery/physical output requires a
  deployment walkthrough using the guarded fiscal document.
- Customer opening-balance rows are bookkeeping, not new sales invoices.
  Demo builders, maintenance scripts and certification commands are not
  supported fiscal entry points and must not be exposed to client operators.
- Arbitrary SQL, third-party imports, optional-addon upgrades and direct database
  edits cannot be made safe by a checkout guard. Re-review these before adding
  them to the advertised release. Keep the broader feature gates closed.
- This local source pass does not provide unattended target-host retry/restart,
  actual printer scans or client-owned Production onboarding evidence.

Use `V1-PILOT-RELEASE-PLAN.md` and `V1-DEPLOYMENT-HANDOFF.md` for the remaining
release gates. Do not convert this inventory into a claim that all SalePro
features, all deployment types or real Production invoicing have been approved.

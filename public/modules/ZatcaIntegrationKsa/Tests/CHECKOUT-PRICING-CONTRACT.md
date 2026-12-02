# Phase 2 checkout pricing contract — implementation boundary

Updated 2026-09-24. This describes verified current behavior and the requirements
for the pending adjustment integration. It does not enable that integration.

## Verified current SalePro behavior

- `TaxCalculationService::reconcileSaleTotals` calculates product line totals
  including VAT. `total_price` is the sum of those gross line totals.
- Add Sale's `calculateGrandTotal` subtracts flat order discount from that gross
  subtotal; a percentage discount is also based on the gross subtotal. Coupon
  discount reduces the final payable amount. These inputs are not net allowances.
- Shipping adds to payable without an explicit fiscal tax-category/rate mapping.
  Service charge is not included by the inspected core reconciliation formula,
  although other entry points may supply it. Order-level tax is computed again
  over the gross subtotal minus order discount. None of these behaviors can be
  copied blindly into Saudi document allowances/charges.
- The Phase 2 snapshot reconstructs net price from final line gross less line VAT,
  divided by quantity. Existing per-line discounts are already included there;
  applying them again as document allowances would double-discount.

## Required semantic decisions for the implementation

Preserve the existing gross discount entered by the cashier; do not silently
increase/decrease the customer's payment by relabeling it as a net discount.
Allocate that gross reduction to eligible tax groups and lines, then derive
the net allowance and category VAT together. VAT category/reason mapping must
be explicit. Do not infer a shipping/service tax treatment merely from its name.

Example with a single standard-rated 15% category:

| Value | Before discount | After gross discount of SAR 11.50 |
| --- | --- | --- |
| Taxable amount | 100.00 | 90.00 |
| VAT | 15.00 | 13.50 |
| Total due | 115.00 | 103.50 |
| Document net allowance | 0.00 | 10.00 |

This example illustrates arithmetic for an explicitly selected category, not a
decision about which supplies legally belong to that category. It follows the
[ZATCA XML calculation relationships, sections 9.2–9.3 and BR-CO-13–17](https://www.zatca.gov.sa/ar/E-Invoicing/SystemsDevelopers/Documents/20230519_ZATCA_Electronic_Invoice_XML_Implementation_Standard_%20vF.pdf).

Dividing every gross discount independently by 1.15 is not a complete solution:
multiple rates, small monetary values, category rounding, sequential discounts,
and repeated partial returns require a reconciled allocation. Do not hide a
discrepancy as a made-up fee or silently use a different tax rate.

## Required atomic rollout

1. Obtain authorized catalog prices, quantities and tax categories server-side;
   establish the gross input contract in each checkout UI and entry point.
2. Produce a versioned pricing result containing original line values, each
   adjustment's type/reason/gross/net/tax category and allocation by source line,
   category VAT, final payable and any explicitly supported rounding treatment.
3. Persist that result in the same sale transaction, using actual product-sale
   IDs, with totals used by payments, accounting and credit limits. Do not rebuild
   an old invoice's allocations from mutable product/customer configuration.
4. Build snapshot, XML, QR and all print formats from the persisted result. The
   cashier preview and saved amounts must agree before payment is authorized.
5. Return previews and server validation must use the original allocations plus
   locked prior returns, including pending fiscal submissions. Define which
   charges are refundable; never assume all shipping/service charges are refunded.
6. Exercise standalone/SaaS, normal/POS/edit/import/addon entry points, then obtain
   fresh Simulation evidence for the supported combinations.

## Active protections added before rollout

`ZatcaInvoiceArithmetic` now checks the currently supported unadjusted transaction
contract at sale pre-save, return pre-save, snapshot construction and engine build.
It rejects missing/overprecision/non-finite amounts, per-line VAT mismatches,
category-level rounding mismatches, unreconstructable prices and even one-halala
header mismatches. Unsupported adjustments remain blocked, including offsetting
legacy discount/charge amounts whose net effect on the grand total is zero.

The module XML generator retains up to six decimals for unit price and quantity;
ordinary two-decimal prices retain their existing representation. The local XML
validator independently recomputes each line from its serialized price, quantity,
base quantity and allowances/charges using exact rational cent rounding.

These guards fail safely; they do not implement all currently blocked checkout
combinations or replace official validation. No Production readiness is implied.

## Implemented plan and gated checkout/accounting consumer (not enabled live)

`ZatcaGrossDiscountPlan` version 1 accepts invoice-wide gross order/coupon
discounts and explicit standard-rated original lines. Its result contains frozen
inputs, net document allowances, VAT reductions, per-source-line allocations and
totals. Unsupported cent-rounding cases fail explicitly. Shipping, service charges,
restricted coupons and zero/exempt categories are outside this version's scope.

`ZatcaPricingPlanStore` writes only within the source sale transaction, validates
persisted headers/lines, and refuses replacement. Its new module table migration
is applied only in the isolated `salepro_testing` database, not the live database.
The shared `SaleDomainService::createSale` now creates plans for order-discount
and coupon-discount sales through the default-false `adjusted_sales_enabled` gate. The bridge discards
client-supplied internal plans. Core catalog reconciliation runs first, then the
fiscal adapter verifies SAR, active tax-split accounting/mappings, the gross
discount and payable. When provided, Flat/Percentage UI values must match the
actual discount. Applied payments must be non-negative, cent-precise and not exceed
payable; tender/change remains separate. Coupon redemption/eligibility now has the
gated adapter below. Charges and order-level tax remain blocked in this adapter.

Temporary positional line IDs are used only during preparation, then remapped to
the actual product-sale IDs for immutable storage in the same sale transaction.
Header VAT is adjusted; original line amounts remain frozen for document allowance
generation. Plan persistence precedes payment and sale journals. Both must be
posted, not silently skipped; late failure rolls back stock, sale, plan, payment
and journals. Payment status is recalculated from the adjusted payable.

For a planned sale, `TaxAccountingComponentService` now reads the frozen adjusted
VAT/revenue through the optional module bridge instead of insisting adjusted
header VAT equal the original pre-document-discount line VAT. Planned sales cannot
use legacy gross-revenue posting. No plan preserves the current accounting path;
a missing module on an existing plan is an error, not permission to guess amounts.

Domain and actual `/sales` route tests now exercise these boundaries, including
payment and replay, flat/percentage discounts, inclusive two-line amounts and
partial payment. A new checkout sale feeds the real snapshot/XML/print-amount
validator. External fiscal dispatch is a test double; these are not new Simulation
acceptances. The checkout UI preview now has the gated implementation below.
Other payment methods, alternate sale entry points, complete report/print
consumers and real tenant switching remain gates.
Do not enable checkout merely because its server-side tests pass. No live
deployment settings were changed.

### Cashier review and stale-preview protection (gated)

`POST /zatca-ksa/sales/preview` uses the sale request's `sales-add` authorization,
the tenant middleware, warehouse authorization, and the same locked catalog/stock
resolution and tax reconciliation used by sale creation. It does not generate a
sale reference, deduct stock, create payments/journals or issue a fiscal document.
It returns public subtotal/discount/VAT/payable plus an encrypted ten-minute token;
internal plans and customer data are not returned. Responses prohibit caching.

The token binds the plan and source identities to the authenticated user and active
connection/host/database context. Save recomputes the authoritative plan before
checking the token: missing, tampered, expired, wrong-context or changed-plan tokens
reject before sale/stock/payment writes. This is pricing acknowledgement, not an
inventory reservation or financial idempotency key. Existing committed replay uses
the separate sale idempotency boundary.

Add Sale and new-sale POS include an optional SalePro-styled review panel. Ordinary
non-adjusted/draft sales do not require it; existing-sale edit paths are not newly
enabled. The browser rejects stale form state, ignores superseded responses,
times out failed requests and renders messages as text. Empty upload timestamps and
payment controls merely becoming enabled do not cause false stale-state failures.
Discounted fiscal sales cannot be queued offline by this path. Server validation
remains mandatory if JavaScript is absent or bypassed.

HTTP/database and offline JavaScript checks exist, but actual graphical browser
interaction, every POS/alternate entry path, and target-host acceptance remain
unverified. The adjusted-sales flag remains false; charge support and
full-feature release are not enabled by this preview work.

### Coupon eligibility and redemption (gated)

`ZatcaSaleCoupon` resolves a selected ID or an unambiguous exact code from the
active database under a row lock. It verifies active state, available usage count,
expiry through the current application-calendar day, recognized fixed/percentage
type and positive discount not exceeding the amount after order discount.
Percentage coupons use that remaining gross amount. Fixed coupons and their
minimums use the same base-to-sale currency conversion; base currency is read from
the active database, not shared cache, and a base-currency sale requires rate one.
This follows the existing invoice-wide coupon model, not new product/customer-
restricted promotions. Percentage coupons follow the existing no-minimum rule.

Browser-submitted discount must match the server calculation; a mismatched amount
is rejected rather than silently changing the customer's payable. The preview
binds the chosen coupon and its pricing configuration as well as the fiscal plan.
It displays the combined order/coupon discount, does not consume a usage, and is
not a coupon reservation. Capacity and eligibility are checked again at save.
The POS coupon field now serializes rounded monetary values instead of float
artifacts such as `10.350000000000001`.

Migration `2026_09_24_000011` adds one immutable redemption receipt per sale. The
coupon usage increment, receipt, pricing plan, stock, payment and accounting share
the sale transaction. Late failure rolls everything back; matching committed sale
replay does not redeem again. Refunds do not automatically restore coupon capacity.
Only the owned local test database received this migration. Deploy it to each
applicable database before enabling coupon checkout; do not bypass missing-schema
errors. Existing non-fiscal coupon paths were not retroactively reconciled.

Tests cover HTTP preview/save/replay, coupon-only and order-plus-coupon pricing,
fixed minimum/conversion, invalid/expired/exhausted selections, stale selection,
forged internal data and late rollback. New sale amounts also pass local snapshot,
XML, fiscal print and full-return calculation checks. No external authority call,
physical print, graphical POS acceptance, real tenant switch or independent-worker
concurrency was performed. Other payment/entry/print consumers and fresh final-build
Simulation remain release gates; this is not full-feature release approval.

## Discounted return calculation contract (not enabled for live returns)

`ZatcaDiscountedReturnPlan::calculate` takes the accepted original schema-2
snapshot, a list of original sale-line IDs/quantities, and cumulative history
keyed by those IDs (`qty`, `tax`, `total`). History is a trusted service input,
never a browser field: callers must lock the original sale and include
all persisted returns, including pending submissions, before calling it. Empty
history is valid only when storage proves no prior returns exist.

The result contains normalized requests/history, discounted credit lines,
totals and cumulative credited balances. Restoring JSON replays those inputs;
it cannot detect a caller omitting actual history. `ZatcaReturnPlanStore` therefore
loads complete locked history and matches plans to actual product-return rows.

The original invoice-wide discount is already reflected in the credit's net
unit price and VAT. Do not attach the original allowances again. The result's
source IDs are **original product-sale IDs**, not newly created product-return IDs;
the real persistence/snapshot adapter must preserve this distinction explicitly.

Every proposed credit and its full uncredited remainder must pass the shared
line/category rounding checks. Some fractional splits therefore remain blocked.
The calculator does not create invoices, authorize a cash refund, decide refund
of charges, post journals or replace the original-document/environment checks.
The existing live adjusted-return guard remains until those consumers agree.

### Persisted return boundary and gated save orchestration

`ZatcaReturnPlanStore::prepare($sale, $requests)` must run inside the source sale
transaction. It reads/replays locked stored return history instead of accepting
browser-provided history. After authoritative return headers/product-return rows
and source returned-quantity counters have been written in that same transaction,
`save($return, $plan)` verifies every row and stores the immutable plan. Do not catch
and ignore a save failure: the caller must roll back the whole return transaction.
It must also enforce existing payment/refund authorization and stock identity rules.

The return-plan migration is applied only in `salepro_testing`. Snapshot and
accounting consumers are implemented for these stored plans. Original sale-line
IDs and actual return-line IDs are kept separately. Missing or inconsistent plans
cannot fall back to ordinary snapshot/accounting values. Controller/domain save
hooks and a read-only Add Return preview now exist, behind the default-false
`zatcaintegrationksa.adjusted_returns_enabled` gate. Server save recomputes the
plan and rejects stale submitted amounts. Client internal plans are discarded.
Refund/return journals must be posted in the same transaction, not skipped.

Isolated domain-service and actual HTTP controller/request tests prove standard
stock restoration, exact journals, refund collection limits and rollback after
a later journal failure. The Add Return page renders through its actual layout.
HTTP tests enforce return permission, source warehouse restrictions, missing-module
safety and the disabled release gate. External dispatch and the unrelated India
GST hook are test doubles, not evidence of ZATCA/addon acceptance.

Standard stock products with variant, batch, serial and combined identities now
have HTTP/domain integration coverage. Planned returns use the exact locked
original tuple and validated original unit conversion; serial membership and
quantity are verified by the shared serial service. Other product types, including
combos, are explicitly blocked by this gated path pending their own verification.
Add Return now provides an editable serial field for selected serial-tracked rows.

### Durable request key and dispatch recovery

Fiscal return callers must supply a UUID `zatca_request_key`. The controller and
domain service begin the request record before quantity/stock/refund mutations,
under the original-sale lock. They complete it with the return ID in the same
transaction as the plan, stock, refund and journals. Same-key/same-user/same-source
and same-business-payload replay returns the existing result before checking the
now-used quantity; changed data is not a new operation. A genuinely new return
needs a new key. Never generate a replacement key to bypass an uncertain result.

The payload hash, not buyer/notes/file contents, is stored in the request table.
Financial failure rolls back its key. Missing saved results fail for review rather
than silently repeating the mutation. Ordinary returns without the optional module
do not acquire this fiscal request boundary.

Deploy both request migrations (`2026_09_23_000009` / `000010`) to each applicable
database before enabling fiscal return saves. Only the isolated test database has
received them during development. Previously open forms require a refresh.

The existing retry command additionally recovers aged committed fiscal requests
that lack a document. It never repeats the return/refund operation. Retry delays,
attempt caps and warehouse locks apply; exhausted/missing-document requests need
operator review and remain visible in hosting diagnostics. Mode must be Phase 2
for this recovery. Re-enabling/switching fiscal environment is not an automatic
remedy: the original-document/environment validation must still pass.

Sequential duplicate HTTP/domain requests and injected missing-dispatch states now
have database tests. Actual post-commit process crashes, independent concurrent
workers, lost authority responses, graphical interaction, attachments/rewards/addons,
historical unit changes and real SaaS deployment remain unverified. These checks
and coordinated checkout/print integration are required before enabling this flow
or creating adjusted live sales. The owner requires all SalePro features before
release; guards alone are not completion.

## Version 2 charge checkout and explicit credit boundary

The gated charge adapter treats the entered shipping/service amount as gross,
including VAT. The operator must select an applicable active tax in database-local
charge settings; no 15% default is inferred. This version supports positive
standard rates only. Zero/exempt/out-of-scope charges need a separate reason map.
`adjusted_sales_enabled` and `adjusted_charges_enabled` remain false by default.

Calculation order is original item lines, gross item order discount, gross charges,
then invoice-wide coupon. Coupon shares are tracked separately for real product
source IDs and named charges. XML stores net document charges and allowances; the
entered gross payable must remain exact. The server preview and final sale use the
same restaurant/retail normalization. Service amounts are explicitly included by
the fiscal adapter because core reconciliation omits them; retail strips stale
restaurant fields. Tax mapping is read under the sale transaction and its resolved
values are frozen in the plan. A changed mapping invalidates stale pricing.

Deploy migrations `2026_09_24_000012` and `000013` in each applicable database
before eventual rollout, not by using the isolated test helper on a client DSN.
Missing schema is a validation failure. Saving tax configuration does not open
the feature gate. Nonzero service amounts now participate in request identity;
reconcile older uncertain results instead of bypassing a conflict with a new key.

`ZatcaChargeRefundPlan` is the arithmetic helper, not a refund authorization.
Each original charge requires an explicit gross selection, including zero. Caps
use the original post-coupon entitlement, not today's tax/configuration or the
original pre-coupon charge. Persisted previous credits, including pending ones,
must supply its net/VAT/gross history under the original sale lock. The helper
cannot detect an omitted history supplied by an untrusted caller on its own.
Both the proposed credit and remaining balance must preserve VAT arithmetic;
combined item/charge tax groups must also reconcile. It never creates stock rows.

`ZatcaDiscountedReturnPlan::calculateWithCharges` combines that explicit selection
with the existing cumulative item entitlements; its version 2 result can be
restored deterministically. Its item-only `calculate` entry still rejects implicit
charge returns. The store now calls the explicit method with complete locked
charge history, persists a version 2 envelope and revalidates it on replay/load.
Both current credit and the combined remaining item/charge category must balance.

The gated HTTP/domain adapter accepts `zatca_charge_refunds` keyed by original
charge source. The default-false `adjusted_charge_returns_enabled` gate is required
in addition to adjusted returns. The form includes explicit gross refund fields,
preview invalidation and reviewed-header comparison; durable request identity
includes the selections. Stored return headers contain the whole credit total,
while real product rows contain only their own amounts and stock quantities.
Charge refunds stay in the immutable plan; never insert synthetic inventory rows.

Schema 3 credit snapshots include the minimum frozen original pricing evidence,
versioned return plan, actual return/original line links and document charges.
The snapshot validator restores and cross-checks those values before XML/print.
Accounting reconciles product VAT plus stored charge VAT and still limits total
credit VAT against the original recognized Output Tax. Save/refund/stock/plan/
journal rollback and request replay have real isolated HTTP/database tests.

Charge-only credits still need an actual operational workflow; creating a dummy
item is not a supported shortcut. Graphical and external acceptance remain open.
These changes do not enable charge checkout or establish Production readiness.

## Explicit tax categories — configuration boundary

`zatca_tax_category_mappings` maps an active SalePro tax ID to S/Z/E/O and, for
non-standard categories, an explicit compatible reason code and explanation.
The active database's current tax rate must agree with that classification.
Zero rate or tax name alone is never sufficient. Use separate tax records for
different category/reason treatments. Configuration changes are prospective;
future checkout integration must freeze the normalized definition under its
financial transaction and preserve it through credits and printing.

The configuration UI is not the checkout adapter. Existing version 1/2 pricing
plans, schema 1/2 sale and schema 3 charged-credit support remain standard-only.
Do not reinterpret old snapshots or relax these guards merely because a mapping
exists. EDU/HEA reasons also need appropriate buyer identity validation.
The local XML validator checks tax-group coverage, reason compatibility and
basic category/line arithmetic, not full schema or all ZATCA business rules.

## Order-tax adapter constraint

Core `TaxCalculationService::reconcileSaleLines` and Add Sale currently compute
order tax on `total_price - order_discount`; `total_price` already includes item
VAT. Shipping is added afterward and coupon is subtracted afterward. A fiscal
adapter must not silently present compounded item-plus-order VAT as ordinary
product VAT or invent a charge to absorb it. Distinguish an explicitly selected
order-level product VAT (where items have no competing fiscal treatment), show
the exact resulting allocation/payable in preview, freeze it, and reconcile
returns/accounting/print before enabling support. This adapter is not implemented.

## Categorized item candidate — not connected to checkout

`ZatcaCategorizedPricingPlan` uses a separate version 3 candidate with an explicit
normalized category/rate/reason on every original line and entitlement. Gross
order discounts then coupons are allocated deterministically across full tax
definitions, including distinct reasons/explanations, and then original line IDs.
There is no inference from zero percent. Net/VAT/gross and return remainders must
reconcile without silently altering the requested payable. Charges are rejected
by this item-only candidate, not silently assigned a category. An O breakdown
with a non-O document allowance is rejected (BR-O-13).

`ZatcaCategorizedReturnPlan` accepts original identity/quantity selections only.
It reconstructs cumulative discounted entitlement from frozen original pricing,
checks prior amounts, prevents over-return and preserves the original reason.
Discounts are not subtracted a second time. Callers must eventually supply the
complete locked persisted history; an arithmetic candidate cannot prove that
a caller has not omitted a previous return. A digest/recalculation checks
consistency, not authenticity or authorization.

`ZatcaCategorizedInvoice` binds cloned source IDs, quantities, categories, rates
and amounts to the restored candidate and rechecks before producing totals.
The separate module XML branch uses the frozen reason code/explanation, not the
pinned package's flawed exemption enum. Standard-only legacy adjustments retain
their previous behavior. One category/rate with distinct reasons is preserved
in arithmetic but explicitly blocked at XML adaptation pending a verified
representation; never merge or discard reasons to make a test pass.

The default-off `categorized_sales_enabled` gate now routes zero-rate items
through locked product tax mappings. It freezes v3 sale pricing on the source
connection and checks actual sale rows, immutable replay, schema-4 snapshots,
XML and module print. Preview binds the frozen mapping, so a change before save
invalidates it. Historical invoice reads use frozen evidence rather than today's
mapping. The pre-save rule blocks multiple reasons within one category/rate and
buyer/export dependent codes that still lack transaction-specific validation.

The separate default-off `categorized_returns_enabled` gate now admits v3
originals through the existing locked sale/return request transaction. The
return store reconstructs every earlier credit from the accepted original,
verifies original/return row identity and cumulative quantity, then persists
versioned v3 credit evidence. Schema-5 credit snapshots include a minimal
frozen original and explicit return-line links. Validation reconstructs the
credit from its original discounted entitlements; XML uses return-line IDs
without applying discounts twice. Module print, cash refund, stock and tax-split
journal consumers are exercised with rollback and replay tests. Historical v1/v2
envelopes and schema-3 charged credits retain their own validation branches.

Both categorized gates remain off while category-aware charges, buyer/export
cases, broader return combinations, ordinary print/report consumers and final
Simulation/deployment acceptance are unfinished. Do not confuse v3 categorized
pricing with the existing schema-3 charged-credit snapshot.

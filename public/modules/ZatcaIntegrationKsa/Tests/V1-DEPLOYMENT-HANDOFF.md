# Standalone SalePro Phase 2 limited-release handoff

Updated 2026-09-26. This is an operator checklist for the explicitly limited
scope in [V1-PILOT-RELEASE-PLAN.md](V1-PILOT-RELEASE-PLAN.md), **not** a claim
that this installation is approved for Production. Keep
`ZATCA_PRODUCTION_ENABLED=false` until every applicable gate below is signed
off by the operator and client.

## Build and database on the intended single server

1. Deploy the complete matching application tree, including `Modules`, `app`,
   `resources`, `config`, `database`, `public`, `routes`, `bootstrap`,
   `composer.json` and `composer.lock`. Do not copy a local `vendor` folder in
   place of installing the locked dependencies on the target PHP runtime.
   Preserve the client's `.env`, application key, database and fiscal records;
   never copy local Simulation credentials or test data into Production.
   Exclude the temporary `zatca-composer-security-stage-20260926` folder,
   local `storage/app` test reports/screenshots and test database exports from
   the client package. Preserve release notes/tests in the development source;
   they are engineering history, not client credentials or Production data.
2. With the production PHP binary, run `composer install --no-dev
   --prefer-dist --optimize-autoloader` and `composer check-platform-reqs`.
   Also run `composer audit --locked --no-dev`; triage any newly reported
   vulnerabilities before distribution. Resolve failures before proceeding.
   Confirm PHP 8.3+ (within the supported 8.x range), required extensions and
   web/CLI PHP agreement. The updated 2026-09-26 local lockfile has no listed
   production dependency advisories, but target-host and pre-release re-audits
   are still required. Do not treat platform success as a security audit pass.
3. Review the pending migrations and their data effects on a staging copy of
   the client's database. Then apply `php artisan migrate --force` during a
   controlled deployment. Verify `php artisan migrate:status` shows the ZATCA
   migrations as Ran. Do not run `migrate:fresh`, `db:wipe` or `reset:db`.
4. Confirm HTTPS, `APP_ENV=production`, `APP_DEBUG=false`, verified outbound
   TLS, protected `.env`/`APP_KEY`, writable `storage` and `bootstrap/cache`,
   correct server clock, and a persistent atomic lock store shared by every
   invoice process. The release plan only covers a single server. The ZATCA
   dashboard checks some web-PHP settings, but does not prove CLI/network
   behavior. Do not put secrets or OTPs in screenshots or support tickets.
5. Run `php artisan schedule:list`; `zatca:retry-pending` must appear every
   minute and the demo-only `reset:db` must be absent from the client build.
   Install the host's unattended
   every-minute `php artisan schedule:run` job using the correct PHP binary,
   project path and user. Observe multiple unattended runs and the dashboard's
   retry heartbeat. A manual run alone is not sufficient evidence.

## Fiscal acceptance and printing

6. On the **unchanged release build** and in a non-live environment, repeat
   the advertised B2C, B2B, line-discount, full-credit, partial-credit and POS
   paths. Record document reference/UUID, status, warning/error review,
   payable/VAT, hash/QR and print output. The local 2026-09-26 Simulation
   results are engineering evidence, not target-host acceptance.
7. Print real samples from the accepted fiscal document, in each paper size
   the seller will advertise. Check Arabic, long descriptions, totals and
   scannable QR on the actual device. If A4/80 mm/58 mm was not physically
   checked, do not advertise that size. Do not use the blocked raw hardware
   print path or deliver a pending/rejected invoice as a valid fiscal copy.
8. Confirm the excluded Phase 2 workflows in the release plan display their
   clear block message before stock, payment or customer-facing delivery.
   In particular, nonzero Order Tax, order-level discount/coupon/charges,
   zero/exempt items, Sale Exchange, direct Sale Void, offline checkout and
   legacy import/addon sale creation are not supported by this limited release.
   In POS, expand the currency control and explicitly select **SAR** before
   reviewing; the local demo's default currency is USD. Do not change a client's
   accounting base currency merely to pass a test. Non-SAR Phase 2 preview/save
   now fails early. The payment popup has its own **Review ZATCA totals** button;
   use it after changing payment, print or WhatsApp options.

## Client-owned Production onboarding and go-live

9. An authorized client representative verifies their actual VAT/registration,
   legal name, address, warehouse/EGS and buyer data. Use their own FATOORA
   Production access and OTP; never reuse Simulation EGS, dummy buyer or test
   invoices. Complete required compliance checks and Production CSID through
   the normal onboarding workflow. The client controls credentials/OTP.
10. Only after host, printer and client gates pass, explicitly authorize and
    enable the Production gate, assign the correct Production EGS, and make one
    controlled real B2C and B2B invoice. Check the authority response, fiscal
    document log, customer copy, QR and payment/accounting result. Monitor
    retry failures and do not recreate a sale to handle an ambiguous response.

Stop and keep Production disabled if any check fails or cannot be evidenced.
The local dashboard currently reports development server settings and no
observed unattended retry run. The target host, physical printers and client
Production portal are not available in this workspace, so they cannot be
signed off here.

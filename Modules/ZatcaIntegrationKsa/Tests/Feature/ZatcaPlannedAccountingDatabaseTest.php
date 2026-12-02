<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Feature;

use App\Models\{AccountMapping, AccountingAccount, AccountingConfig, Currency, Customer, JournalEntry, Product_Sale, Sale, Warehouse};
use App\Services\{AccountingService, OutputTaxProvisioningService, TaxAccountingComponentService, ZatcaIntegrationService};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{DB, Http, Mail, Notification};
use Modules\ZatcaIntegrationKsa\Services\{ZatcaGrossDiscountPlan, ZatcaPricingPlanStore};
use Modules\ZatcaIntegrationKsa\Services\{CorecaveZatcaEngine, SaleProUblGenerator, SaleProXmlValidator, ZatcaAdjustedInvoice, ZatcaSaleSnapshotFactory};
use Modules\ZatcaIntegrationKsa\Services\ZatcaFiscalPrintAmounts;
use Modules\ZatcaIntegrationKsa\Services\ZatcaDiscountedReturnPlan;
use Modules\ZatcaIntegrationKsa\Services\ZatcaReturnPlanStore;
use App\Models\{Returns, ProductReturn};
use Modules\ZatcaIntegrationKsa\Entities\{ZatcaDocument, ZatcaEgsUnit};
use Tests\TestCase;

/** Isolated MySQL transactions; synthetic EGS credentials, never authority/network evidence. */
class ZatcaPlannedAccountingDatabaseTest extends TestCase
{
    use DatabaseTransactions;

    private Customer $customer;
    private Warehouse $warehouse;
    private Currency $currency;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSame('salepro_testing', DB::selectOne('SELECT DATABASE() AS name')->name);
        // This class owns its settings fixture inside DatabaseTransactions.
        // A canonical preseed has a timestamped settings row; raw fixture
        // inserts below have null timestamps, so latest() would otherwise read
        // the seed's Phase 1 mode instead of the test's intended Phase 2 mode.
        DB::table('general_settings')->delete();
        Http::preventStrayRequests();
        Mail::fake();
        Notification::fake();
        config(['zatcaintegrationksa.production_enabled' => false, 'accounting.tax_split_v2_new_activation_enabled' => true]);
        $this->actingAs($this->createIsolatedAdminUser());
        $this->currency = Currency::create(['name' => 'Saudi Riyal', 'code' => 'SAR', 'symbol' => 'SAR', 'exchange_rate' => 1, 'is_active' => true]);
        cache()->put('general_setting', (object) ['currency' => $this->currency->id]);
        foreach ([['1100', 'Accounts Receivable', 'asset', AccountingService::ROLE_ACCOUNTS_RECEIVABLE],
            ['4100', 'Sales Revenue', 'revenue', AccountingService::ROLE_SALES_REVENUE],
            ['4200', 'Sales Returns', 'revenue', AccountingService::ROLE_SALES_RETURNS]] as [$code, $name, $type, $role]) {
            $account = AccountingAccount::updateOrCreate(['code' => $code], ['name' => $name, 'account_type' => $type, 'is_active' => true]);
            AccountMapping::updateOrCreate(['mapped_type' => $role, 'mapped_id' => 0], ['accounting_account_id' => $account->id]);
        }
        AccountingConfig::updateOrCreate(['id' => 1], ['enabled' => true, 'status' => 'active', 'start_date' => '2000-01-01',
            'sales_tax_policy_version' => null, 'sales_tax_policy_effective_at' => null]);
        app(OutputTaxProvisioningService::class)->apply();
        $this->warehouse = Warehouse::create(['name' => 'ZATCA DB TEST ONLY', 'phone' => '1', 'email' => 'test@example.test', 'address' => 'Fixture', 'is_active' => true]);
        $group = DB::table('customer_groups')->insertGetId(['name' => 'ZATCA DB TEST ONLY', 'percentage' => 0, 'is_active' => true]);
        $this->customer = Customer::create(['customer_group_id' => $group, 'name' => 'ZATCA Synthetic Buyer', 'phone_number' => '1', 'is_active' => true]);
        self::assertTrue(app(ZatcaIntegrationService::class)->moduleIsAvailable(), 'The optional module must be enabled for this integration test.');
    }

    private function configurePhase2ForEntryGuard(): void
    {
        DB::table('general_settings')->insert(['site_title' => 'ZATCA ENTRY GUARD TEST',
            'currency' => $this->currency->id, 'currency_position' => 'prefix',
            'staff_access' => 'all', 'date_format' => 'd-m-Y', 'theme' => 'default.css',
            'is_zatca' => true, 'zatca_mode' => 'phase2']);
    }

    private function plannedSale(array $charges = []): array
    {
        $sale = Sale::create(['reference_no' => uniqid('ZATCA-DB-ONLY-'), 'user_id' => auth()->id(), 'customer_id' => $this->customer->id,
            'warehouse_id' => $this->warehouse->id, 'biller_id' => 1, 'currency_id' => $this->currency->id, 'exchange_rate' => 1,
            'item' => 1, 'total_qty' => 1, 'total_discount' => 0, 'total_tax' => 13.50, 'total_price' => 115,
            'order_tax' => 0, 'order_tax_rate' => 0, 'order_discount' => 11.50, 'coupon_discount' => 0,
            'shipping_cost' => 0, 'grand_total' => 103.50, 'paid_amount' => 0, 'sale_status' => 1, 'payment_status' => 1]);
        $line = Product_Sale::create(['sale_id' => $sale->id, 'product_id' => 1, 'qty' => 1, 'sale_unit_id' => 0,
            'net_unit_price' => 100, 'discount' => 0, 'tax_rate' => 15, 'tax' => 15, 'total' => 115]);
        $plan = (new ZatcaGrossDiscountPlan)->calculate([['source_line_id' => (string) $line->id, 'quantity' => '1',
            'taxable_amount' => '100', 'vat_amount' => '15', 'vat_rate' => '15', 'line_total' => '115']], ['order_discount' => '11.50'], $charges);
        if ($charges !== []) {
            $sale->update(['grand_total' => $plan['totals']['tax_inclusive_amount'], 'total_tax' => $plan['totals']['vat_total'],
                'shipping_cost' => $charges['shipping_cost']['gross_amount'] ?? 0, 'service_charge' => $charges['service_charge']['gross_amount'] ?? 0]);
        }
        (new ZatcaPricingPlanStore)->save($sale, $plan);
        return [$sale, $plan];
    }

    private function journals(Sale $sale): int
    {
        return JournalEntry::where('source_type', Sale::class)->where('source_id', $sale->id)->count();
    }

    /** Synthetic accepted-state fixture, not evidence of authority acceptance. */
    private function originalForStoredReturns(bool $withStock = false, string $stockKind = 'standard', array $charges = []): array
    {
        [$sale] = $this->plannedSale($charges);
        if ($withStock) {
            $unit = \App\Models\Unit::create(['unit_code' => 'TEST', 'unit_name' => uniqid('Test unit '), 'operator' => '*', 'operation_value' => 1, 'is_active' => true]);
            $product = \App\Models\Product::create(['name' => 'SYNTHETIC STOCK', 'code' => uniqid('TEST-'), 'type' => 'standard',
                'barcode_symbology' => 'C128', 'category_id' => 1, 'unit_id' => $unit->id, 'purchase_unit_id' => $unit->id,
                'sale_unit_id' => $unit->id, 'cost' => 0, 'price' => 100, 'qty' => 10, 'is_active' => true]);
            Product_Sale::where('sale_id', $sale->id)->update(['product_id' => $product->id, 'sale_unit_id' => $unit->id]);
            \App\Models\Product_Warehouse::create(['product_id' => $product->id, 'warehouse_id' => $sale->warehouse_id, 'qty' => 10]);
            $source = Product_Sale::where('sale_id', $sale->id)->sole();
            $stock = \App\Models\Product_Warehouse::where('product_id', $product->id)->sole();
            if (str_contains($stockKind, 'variant')) {
                $variant = \App\Models\Variant::create(['name' => 'TEST RED']);
                $pv = \App\Models\ProductVariant::create(['product_id' => $product->id, 'variant_id' => $variant->id,
                    'position' => 1, 'item_code' => uniqid('VAR-'), 'additional_cost' => 0, 'additional_price' => 0, 'qty' => 10]);
                $product->update(['is_variant' => true]);
                $source->variant_id = $variant->id;
                $source->product_variant_id = $pv->id;
                $stock->variant_id = $variant->id;
            }
            if (str_contains($stockKind, 'batch')) {
                $batch = \App\Models\ProductBatch::create(['product_id' => $product->id, 'batch_no' => uniqid('BATCH-'), 'expired_date' => '2030-01-01', 'qty' => 10]);
                $product->update(['is_batch' => true]);
                $source->product_batch_id = $batch->id;
                $stock->product_batch_id = $batch->id;
            }
            if (str_contains($stockKind, 'imei')) {
                $product->update(['is_imei' => true]);
                $source->imei_number = 'SOLD-001';
                $stock->imei_number = 'STOCK-001';
            }
            $source->save();
            $stock->save();
        }
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        $egs = ZatcaEgsUnit::create(['warehouse_id' => $sale->warehouse_id, 'environment' => 'simulation',
            'egs_uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_name' => 'DB TEST ONLY',
            'organization_unit_name' => 'Synthetic branch', 'common_name' => 'Test', 'vat_number' => '300000000000003',
            'seller_name' => 'DB TEST ONLY', 'crn' => '1234567890', 'business_category' => 'Test',
            'street' => 'Test Street', 'building_number' => '1234', 'district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214']);
        $document = ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id, 'source_type' => 'sale', 'source_id' => $sale->id,
            'invoice_number' => $sale->reference_no, 'document_type' => 'invoice', 'invoice_subtype' => $snapshot['invoice_subtype'],
            'environment' => 'simulation', 'icv' => 1, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot,
            'status' => $snapshot['invoice_subtype'] === 'standard' ? 'cleared' : 'reported']);
        return [$sale, $document];
    }

    private function returnRows(Sale $sale, array $plan): Returns
    {
        $return = Returns::create(['reference_no' => uniqid('DB-RETURN-ONLY-'), 'sale_id' => $sale->id,
            'user_id' => auth()->id(), 'customer_id' => $sale->customer_id, 'warehouse_id' => $sale->warehouse_id,
            'biller_id' => $sale->biller_id, 'currency_id' => $sale->currency_id, 'exchange_rate' => $sale->exchange_rate,
            'item' => count($plan['lines']), 'total_qty' => array_sum(array_column($plan['lines'], 'quantity')),
            'total_discount' => 0, 'order_tax' => 0, 'order_tax_rate' => 0,
            'total_tax' => $plan['totals']['vat_total'], 'total_price' => $plan['totals']['grand_total'],
            'grand_total' => $plan['totals']['grand_total'], 'return_note' => 'Synthetic return only']);
        foreach ($plan['lines'] as $line) {
            $source = Product_Sale::findOrFail($line['source_line_id']);
            ProductReturn::create(['return_id' => $return->id, 'product_sale_id' => $source->id,
                'product_id' => $source->product_id, 'sale_unit_id' => $source->sale_unit_id,
                'qty' => $line['quantity'], 'net_unit_price' => $line['unit_price'], 'discount' => 0,
                'tax_rate' => $line['vat_rate'], 'tax' => $line['vat_amount'], 'total' => $line['line_total']]);
            DB::table('product_sales')->where('id', $source->id)->update(['return_qty' => bcadd((string) ($source->return_qty ?? 0), $line['quantity'], 6)]);
        }
        return $return;
    }

    private function halfRequest(Sale $sale): array
    {
        return [['source_line_id' => Product_Sale::where('sale_id', $sale->id)->value('id'), 'quantity' => '0.5']];
    }

    /** Synthetic accepted-state fixture for the v3 original / v5 partial-credit boundary. */
    private function fractionalCategorizedOriginal(): Sale
    {
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $tax = \App\Models\Tax::create(['name' => 'SYNTHETIC FRACTIONAL STANDARD', 'rate' => 15, 'is_active' => true]);
        $settings->save($tax->id, ['category' => 'S'], auth()->id());
        $product = \App\Models\Product::create(['name' => 'SYNTHETIC FRACTIONAL ITEM', 'code' => uniqid('FRAC-'),
            'type' => 'standard', 'barcode_symbology' => 'C128', 'category_id' => 1, 'unit_id' => 1,
            'purchase_unit_id' => 1, 'sale_unit_id' => 1, 'cost' => 0, 'price' => 100,
            'qty' => 10, 'is_active' => true, 'tax_id' => $tax->id]);
        $sale = Sale::create(['reference_no' => uniqid('FRAC-DB-ONLY-'), 'user_id' => auth()->id(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id, 'biller_id' => 1,
            'currency_id' => $this->currency->id, 'exchange_rate' => 1, 'item' => 1, 'total_qty' => 1,
            'total_discount' => 0, 'total_tax' => 12.15, 'total_price' => 115,
            'order_tax' => 0, 'order_tax_rate' => 0, 'order_discount' => 11.50,
            'coupon_discount' => 10.35, 'shipping_cost' => 0, 'grand_total' => 93.15,
            'paid_amount' => 0, 'sale_status' => 1, 'payment_status' => 1]);
        $row = Product_Sale::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'qty' => 1,
            'sale_unit_id' => 0, 'net_unit_price' => 100, 'discount' => 0, 'tax_rate' => 15,
            'tax' => 15, 'total' => 115]);
        $plan = (new \Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedPricingPlan)->calculate([[
            'source_line_id' => (string) $row->id, 'quantity' => '1', 'taxable_amount' => '100',
            'vat_amount' => '15', 'line_total' => '115', 'tax' => $settings->resolve($tax->id),
        ]], ['order_discount' => '11.50', 'coupon_discount' => '10.35']);
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true,
            'zatcaintegrationksa.categorized_sales_enabled' => true]);
        (new ZatcaPricingPlanStore)->save($sale, $plan);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        $egs = ZatcaEgsUnit::create(['warehouse_id' => $sale->warehouse_id, 'environment' => 'simulation',
            'egs_uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_name' => 'DB TEST ONLY',
            'organization_unit_name' => 'Synthetic branch', 'common_name' => 'Test', 'vat_number' => '300000000000003',
            'seller_name' => 'DB TEST ONLY', 'crn' => '1234567890', 'business_category' => 'Test',
            'street' => 'Test Street', 'building_number' => '1234', 'district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214']);
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => $snapshot['invoice_subtype'],
            'environment' => 'simulation', 'icv' => 1, 'previous_hash' => 'TEST-ONLY',
            'snapshot' => $snapshot, 'status' => 'reported']);
        return $sale;
    }

    /** Frozen v4 invoice for exercising v6 partial item-and-charge credits in MySQL. */
    private function fractionalCategorizedChargedOriginal(): Sale
    {
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $tax = \App\Models\Tax::create(['name' => 'SYNTHETIC CHARGED STANDARD', 'rate' => 15, 'is_active' => true]);
        $settings->save($tax->id, ['category' => 'S'], auth()->id());
        (new \Modules\ZatcaIntegrationKsa\Services\ZatcaChargeTaxSettings)
            ->save(['shipping_cost' => $tax->id], auth()->id());
        $unit = \App\Models\Unit::create(['unit_code' => 'FCH', 'unit_name' => uniqid('Fractional unit '),
            'operator' => '*', 'operation_value' => 1, 'is_active' => true]);
        $product = \App\Models\Product::create(['name' => 'SYNTHETIC CHARGED ITEM', 'code' => uniqid('FRAC-CHG-'),
            'type' => 'standard', 'barcode_symbology' => 'C128', 'category_id' => 1, 'unit_id' => $unit->id,
            'purchase_unit_id' => $unit->id, 'sale_unit_id' => $unit->id, 'cost' => 0, 'price' => 100,
            'qty' => 10, 'is_active' => true, 'tax_id' => $tax->id]);
        \App\Models\Product_Warehouse::create(['product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id, 'qty' => 10]);
        $sale = Sale::create(['reference_no' => uniqid('FRAC-CHG-DB-'), 'user_id' => auth()->id(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id, 'biller_id' => 1,
            'currency_id' => $this->currency->id, 'exchange_rate' => 1, 'item' => 1, 'total_qty' => 1,
            'total_discount' => 0, 'total_tax' => 16.35, 'total_price' => 115,
            'order_tax' => 0, 'order_tax_rate' => 0, 'order_discount' => 0,
            'coupon_discount' => 0, 'shipping_cost' => 10.35, 'grand_total' => 125.35,
            'paid_amount' => 0, 'sale_status' => 1, 'payment_status' => 1]);
        $row = Product_Sale::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'qty' => 1,
            'sale_unit_id' => $unit->id, 'net_unit_price' => 100, 'discount' => 0, 'tax_rate' => 15,
            'tax' => 15, 'total' => 115]);
        $plan = (new \Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedChargePricingPlan)->calculate([[
            'source_line_id' => (string) $row->id, 'quantity' => '1', 'taxable_amount' => '100',
            'vat_amount' => '15', 'line_total' => '115', 'tax' => $settings->resolve($tax->id),
        ]], [], ['shipping_cost' => ['gross_amount' => '10.35', 'vat_category' => 'S', 'vat_rate' => '15.00']]);
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true,
            'zatcaintegrationksa.categorized_sales_enabled' => true,
            'zatcaintegrationksa.adjusted_charges_enabled' => true,
            'zatcaintegrationksa.categorized_charges_enabled' => true]);
        (new ZatcaPricingPlanStore)->save($sale, $plan);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame(6, $snapshot['schema_version']);
        $egs = ZatcaEgsUnit::create(['warehouse_id' => $sale->warehouse_id, 'environment' => 'simulation',
            'egs_uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_name' => 'DB TEST ONLY',
            'organization_unit_name' => 'Synthetic branch', 'common_name' => 'Test', 'vat_number' => '300000000000003',
            'seller_name' => 'DB TEST ONLY', 'crn' => '1234567890', 'business_category' => 'Test',
            'street' => 'Test Street', 'building_number' => '1234', 'district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214', 'invoice_types' => '1100', 'country_code' => 'SA']);
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => $snapshot['invoice_subtype'],
            'environment' => 'simulation', 'icv' => 1, 'previous_hash' => 'TEST-ONLY',
            'snapshot' => $snapshot, 'status' => 'reported']);
        return $sale;
    }

    public function test_fractional_categorized_charge_store_replays_two_consented_halves_with_frozen_history(): void
    {
        $sale = $this->fractionalCategorizedChargedOriginal();
        $store = new ZatcaReturnPlanStore;
        $request = $this->halfRequest($sale);
        try {
            $store->prepare($sale, $request, ['shipping_cost' => '5.18']);
            self::fail('Closed v6 gate allowed a fractional charged credit.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Categorized charge credits need', $error->getMessage());
        }
        config(['zatcaintegrationksa.fractional_categorized_charge_returns_enabled' => true]);
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->isPosted());
        $grossSum = $vatSum = '0.00';
        foreach ([['5.18', '62.69', '8.18'], ['5.17', '62.66', '8.17']] as $index => [$shipping, $gross, $vat]) {
            $plan = $store->prepare($sale, $request, ['shipping_cost' => $shipping]);
            self::assertSame(6, $plan['version']);
            self::assertSame($gross, $plan['totals']['grand_total']);
            self::assertSame($vat, $plan['totals']['vat_total']);
            $return = $this->returnRows($sale, $plan);
            $store->save($return, $plan);
            $store->save($return, $plan);
            self::assertSame($plan, $store->load($return)['plan']);
            $snapshot = $store->snapshot($return);
            self::assertSame(9, $snapshot['schema_version']);
            self::assertSame($gross, $snapshot['totals']['grand_total']);
            $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
            $document = new ZatcaDocument(['document_type' => 'credit_note',
                'invoice_subtype' => $snapshot['invoice_subtype'],
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'invoice_number' => $return->reference_no, 'icv' => $index + 2,
                'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
            $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
                ->invoke(new CorecaveZatcaEngine, $document, $egs);
            $xml = (new SaleProUblGenerator)->generate($invoice);
            self::assertTrue((new SaleProXmlValidator)->validate($xml));
            $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note');
            self::assertSame($gross, $amounts['tax_inclusive_amount']);
            self::assertSame($vat, $amounts['vat_total']);
            $document->id = 99000 + $index;
            $document->qr_code = base64_encode('SYNTHETIC QR ONLY');
            foreach (['a4' => 'size:A4', '80mm' => 'width:72mm', '58mm' => 'width:50mm'] as $paper => $layout) {
                $html = view('zatcaintegrationksa::fiscal_document', [
                    'document' => $document, 'snapshot' => $snapshot, 'paper' => $paper,
                    'amounts' => $amounts,
                    'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation'),
                ])->render();
                self::assertStringContainsString($layout, $html);
                self::assertStringContainsString($gross.' SAR', $html);
                self::assertStringContainsString('VAT</span><strong>'.$vat.' SAR', $html);
                self::assertStringContainsString('Shipping charge refund', $html);
                self::assertStringContainsString('ZATCA QR code', $html);
                self::assertStringContainsString('TEST ONLY', $html);
            }
            $accounting = app(AccountingService::class)->recordSaleReturn($return);
            self::assertTrue($accounting->isPosted(), $accounting->error ?? 'Fractional charged credit accounting failed.');
            $grossSum = bcadd($grossSum, $gross, 2);
            $vatSum = bcadd($vatSum, $vat, 2);
        }
        self::assertSame('125.35', $grossSum);
        self::assertSame('16.35', $vatSum);
        config(['zatcaintegrationksa.fractional_categorized_charge_returns_enabled' => false]);
        self::assertSame(6, $store->load($return)['version']);
        self::assertSame(9, $store->snapshot($return)['schema_version']);
        try {
            $store->prepare($sale, $request, ['shipping_cost' => '0.00']);
            self::fail('Closed v6 gate allowed another return.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('awaiting release verification', $error->getMessage());
        }
        self::assertSame(2, Returns::where('sale_id', $sale->id)->count());
        Http::assertNothingSent();
    }

    public function test_fractional_categorized_charge_workflow_requires_exact_preview_consent_before_save(): void
    {
        $sale = $this->fractionalCategorizedChargedOriginal();
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->isPosted());
        config(['zatcaintegrationksa.adjusted_returns_enabled' => true,
            'zatcaintegrationksa.adjusted_charge_returns_enabled' => true,
            'zatcaintegrationksa.fractional_categorized_charge_returns_enabled' => true]);
        $line = Product_Sale::where('sale_id', $sale->id)->sole();
        $data = ['product_sale_id' => [$line->id], 'product_id' => [$line->product_id],
            'qty' => ['0.5'], 'zatca_charge_refunds' => ['shipping_cost' => '5.18']];
        $workflow = new \Modules\ZatcaIntegrationKsa\Services\ZatcaAdjustedReturnWorkflow;
        $preview = $workflow->prepare($sale, $data, true);
        $plan = $preview['_zatca_return_plan'];
        self::assertSame('62.69', $plan['totals']['grand_total']);
        self::assertSame('8.18', $plan['totals']['vat_total']);
        self::assertSame('charge', $plan['rounding_adjustments'][0]['kind']);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        $egs->update(['is_active' => true, 'status' => 'production_ready', 'current_icv' => 1,
            'activation_at' => now()->subMinute(), 'certificate_expires_at' => now()->addDay(),
            'production_certificate' => 'SYNTHETIC', 'production_secret' => 'SYNTHETIC',
            'private_key' => 'SYNTHETIC']);
        $this->instance(\Modules\ZatcaIntegrationKsa\Services\ZatcaModeService::class,
            new class extends \Modules\ZatcaIntegrationKsa\Services\ZatcaModeService {
                public function isPhase2(): bool { return true; }
            });
        DB::table('general_settings')->insert(['site_title' => 'ZATCA HTTP TEST', 'currency' => $this->currency->id,
            'currency_position' => 'prefix', 'staff_access' => 'all', 'date_format' => 'd-m-Y',
            'theme' => 'default.css', 'is_zatca' => true, 'zatca_mode' => 'phase2',
            'without_stock' => 'no', 'decimal' => 2, 'modules' => '']);
        cache()->put('general_setting', \App\Models\GeneralSetting::latest('id')->first());
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        $httpPreview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $data)->assertOk()->json();
        self::assertSame($plan['rounding_adjustments'], $httpPreview['rounding_adjustments']);
        self::assertSame('62.69', $httpPreview['totals']['grand_total']);
        self::assertNotEmpty($httpPreview['rounding_consent_token']);
        $submitted = $data + [
            'tax_rate' => array_column($plan['lines'], 'vat_rate'),
            'tax' => array_column($plan['lines'], 'vat_amount'),
            'subtotal' => array_column($plan['lines'], 'line_total'),
            'net_unit_price' => array_column($plan['lines'], 'unit_price'),
            'grand_total' => $plan['totals']['grand_total'], 'total_tax' => $plan['totals']['vat_total'],
        ];
        try {
            $workflow->prepare($sale, $submitted);
            self::fail('Return save accepted an undisclosed one-halala adjustment.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            self::assertArrayHasKey('zatca_return', $error->errors());
        }
        $token = $httpPreview['rounding_consent_token'];
        $submitted['zatca_rounding_consent'] = '1';
        $submitted['zatca_rounding_token'] = $token;
        $defaultConnection = config('database.default');
        config(['database.connections.zatca_return_other' => config('database.connections.'.$defaultConnection),
            'database.default' => 'zatca_return_other']);
        try {
            try {
                $workflow->prepare($sale, $submitted);
                self::fail('The return workflow accepted a mismatched active connection.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                self::assertArrayHasKey('zatca_return', $error->errors());
            }
            $otherSale = clone $sale;
            $otherSale->setConnection('zatca_return_other');
            (new \Modules\ZatcaIntegrationKsa\Services\ZatcaReturnRoundingConsent)
                ->verifySubmission($otherSale, $plan, $submitted);
            self::fail('The return consent token crossed active connection context.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('current rounding adjustment', $error->getMessage());
        } finally {
            config(['database.default' => $defaultConnection]);
            DB::purge('zatca_return_other');
        }
        $saved = $workflow->prepare($sale, $submitted);
        self::assertSame($plan, $saved['_zatca_return_plan']);
        self::assertSame('62.69', $saved['grand_total']);
        self::assertSame('8.18', $saved['total_tax']);
        $submitted['zatca_charge_refunds']['shipping_cost'] = '5.17';
        try {
            $workflow->prepare($sale, $submitted);
            self::fail('Stale consent accepted a changed shipping refund.');
        } catch (\Illuminate\Validation\ValidationException $error) {
            self::assertArrayHasKey('zatca_return', $error->errors());
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        Http::assertNothingSent();
    }

    public function test_fractional_categorized_charge_print_route_requires_accepted_immutable_evidence(): void
    {
        $sale = $this->fractionalCategorizedChargedOriginal();
        config(['zatcaintegrationksa.fractional_categorized_charge_returns_enabled' => true]);
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale), ['shipping_cost' => '5.18']);
        $returned = $this->returnRows($sale, $plan);
        $store->save($returned, $plan);
        $snapshot = $store->snapshot($returned);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        $draft = new ZatcaDocument(['document_type' => 'credit_note',
            'invoice_subtype' => $snapshot['invoice_subtype'],
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'invoice_number' => $returned->reference_no, 'icv' => 2,
            'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $draft, $egs);
        $xml = (new SaleProUblGenerator)->addQrCode(
            (new SaleProUblGenerator)->generate($invoice), base64_encode('SYNTHETIC QR ONLY'));
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        $record = ZatcaDocument::create(['uuid' => $draft->uuid, 'egs_unit_id' => $egs->id,
            'warehouse_id' => $sale->warehouse_id, 'source_type' => 'return', 'source_id' => $returned->id,
            'invoice_number' => $returned->reference_no, 'document_type' => 'credit_note',
            'invoice_subtype' => $snapshot['invoice_subtype'], 'environment' => 'simulation',
            'icv' => 2, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot,
            'signed_xml' => $xml, 'qr_code' => base64_encode('SYNTHETIC QR ONLY'), 'status' => 'pending']);
        DB::table('general_settings')->insert(['site_title' => 'ZATCA PRINT TEST', 'currency' => $this->currency->id,
            'currency_position' => 'prefix', 'staff_access' => 'all', 'date_format' => 'd-m-Y',
            'theme' => 'default.css', 'is_zatca' => true, 'zatca_mode' => 'phase2',
            'without_stock' => 'no', 'decimal' => 2, 'modules' => '']);
        cache()->put('general_setting', \App\Models\GeneralSetting::latest('id')->first());
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('zatca.documents', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        $route = route('zatca.ksa.documents.print', $record);
        $this->get($route)->assertStatus(409);
        $record->update(['status' => 'cleared']);
        $this->get($route)->assertStatus(409);
        $record->update(['status' => 'reported']);
        foreach (['a4' => 'size:A4', '80mm' => 'width:72mm', '58mm' => 'width:50mm'] as $paper => $layout) {
            $this->get($route.'?paper='.$paper)->assertOk()
                ->assertSee($layout, false)->assertSee('62.69 SAR', false)
                ->assertSee('Shipping charge refunded', false)->assertSee('ZATCA QR code', false)
                ->assertSee('SIMULATION', false);
        }
        $record->update(['qr_code' => null]);
        $this->get($route)->assertStatus(409);
        $record->update(['qr_code' => base64_encode('DIFFERENT QR')]);
        $this->get($route)->assertStatus(409);
        $record->update(['qr_code' => base64_encode('SYNTHETIC QR ONLY'), 'signed_xml' => null]);
        $this->get($route)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_fractional_categorized_charge_http_return_saves_only_after_consented_preview(): void
    {
        $sale = $this->fractionalCategorizedChargedOriginal();
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->isPosted());
        config(['zatcaintegrationksa.adjusted_returns_enabled' => true,
            'zatcaintegrationksa.adjusted_charge_returns_enabled' => true,
            'zatcaintegrationksa.fractional_categorized_charge_returns_enabled' => true]);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        $egs->update(['is_active' => true, 'status' => 'production_ready', 'current_icv' => 1,
            'activation_at' => now()->subMinute(), 'certificate_expires_at' => now()->addDay(),
            'production_certificate' => 'SYNTHETIC', 'production_secret' => 'SYNTHETIC',
            'private_key' => 'SYNTHETIC']);
        DB::table('general_settings')->insert(['site_title' => 'ZATCA HTTP TEST', 'currency' => $this->currency->id,
            'currency_position' => 'prefix', 'staff_access' => 'all', 'date_format' => 'd-m-Y',
            'theme' => 'default.css', 'is_zatca' => true, 'zatca_mode' => 'phase2',
            'without_stock' => 'no', 'decimal' => 2, 'modules' => '']);
        cache()->put('general_setting', \App\Models\GeneralSetting::latest('id')->first());
        $this->app->forgetInstance(\Modules\ZatcaIntegrationKsa\Services\ZatcaModeService::class);
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        if (class_exists(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class)) {
            $this->mock(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class,
                fn ($mock) => $mock->shouldReceive('recordSaleReturnSnapshot')->andReturnNull());
        }
        $bridge = \Mockery::mock(app(ZatcaIntegrationService::class))->makePartial();
        $bridge->shouldReceive('processReturn')->twice()->andReturnUsing(function (Returns $saved): void {
            self::assertSame(6, (new ZatcaReturnPlanStore)->load($saved)['version']);
        });
        $this->instance(ZatcaIntegrationService::class, $bridge);
        $line = Product_Sale::where('sale_id', $sale->id)->sole();
        $product = \App\Models\Product::findOrFail($line->product_id);
        $input = ['sale_id' => $sale->id, 'reference_no' => uniqid('FCH-HTTP-CREDIT-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(),
            'product_sale_id' => [$line->id], 'product_id' => [$line->product_id],
            'qty' => ['0.5'], 'product_code' => [$product->code],
            'sale_unit' => [\App\Models\Unit::findOrFail($line->sale_unit_id)->unit_name],
            'zatca_charge_refunds' => ['shipping_cost' => '5.18'], 'refund' => 0];
        $preview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $input)->assertOk()->json();
        self::assertSame('62.69', $preview['totals']['grand_total']);
        self::assertSame('charge', $preview['rounding_adjustments'][0]['kind']);
        $submit = array_replace($input, ['selected_items' => [$line->id],
            'tax' => array_column($preview['lines'], 'vat_amount'),
            'tax_rate' => array_column($preview['lines'], 'vat_rate'),
            'net_unit_price' => array_column($preview['lines'], 'unit_price'),
            'subtotal' => array_column($preview['lines'], 'line_total'),
            'discount' => ['0.00'], 'total_sale_discount' => '0', 'order_tax_rate' => '0',
            'change_sale_status' => 0, 'grand_total' => '62.69', 'total_tax' => '8.18']);
        $this->postJson('/return-sale', $submit)->assertUnprocessable()->assertJsonValidationErrors('zatca_return');
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertEquals(10, $product->fresh()->qty);
        $submit['zatca_rounding_consent'] = '1';
        $submit['zatca_rounding_token'] = $preview['rounding_consent_token'];
        $account = $this->collectSyntheticPayment($sale, '125.35');
        $submit = array_replace($submit, ['refund' => 'on', 'refund_amount' => '62.69',
            'paying_method' => 'Cash', 'account_id' => $account->id]);
        $beforeJournals = JournalEntry::count();
        $failingAccounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $failingAccounting->shouldReceive('recordSaleReturn')->once()
            ->andReturn(\App\Services\AccountingResult::failed('Injected fractional charge journal failure'));
        try {
            (new \App\Services\Domain\ReturnDomainService(null, $failingAccounting))
                ->createReturn($this->previewData($sale, $submit));
            self::fail('Late fractional charge journal failure committed the refund.');
        } catch (\App\Exceptions\AccountingException $error) {
            self::assertSame('Injected fractional charge journal failure', $error->getMessage());
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
        self::assertSame($beforeJournals, JournalEntry::count());
        self::assertEquals(10, $product->fresh()->qty);
        self::assertEquals(0, $line->fresh()->return_qty);
        $this->post('/return-sale', $submit)->assertRedirect('/return-sale')->assertSessionHasNoErrors();
        $saved = Returns::where('sale_id', $sale->id)->sole();
        self::assertSame(6, (new ZatcaReturnPlanStore)->load($saved)['version']);
        self::assertSame(9, (new ZatcaReturnPlanStore)->snapshot($saved)['schema_version']);
        self::assertTrue(JournalEntry::where('source_type', Returns::class)->where('source_id', $saved->id)->exists());
        self::assertSame('62.69', bcadd((string) \App\Models\Payment::where('return_id', $saved->id)->sole()->amount, '0', 2));
        self::assertEquals(10.5, $product->fresh()->qty);
        self::assertEquals(0.5, $line->fresh()->return_qty);
        $this->post('/return-sale', $submit)->assertRedirect('/return-sale')
            ->assertSessionHas('message', 'This return was already saved. No additional stock change or refund was made.');
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(1, \App\Models\Payment::where('return_id', $saved->id)->count());
        self::assertEquals(10.5, $product->fresh()->qty);
        $second = array_replace($input, ['reference_no' => uniqid('FCH-HTTP-CREDIT-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(),
            'zatca_charge_refunds' => ['shipping_cost' => '5.17']]);
        $secondPreview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $second)->assertOk()->json();
        self::assertSame('62.66', $secondPreview['totals']['grand_total']);
        self::assertSame('8.17', $secondPreview['totals']['vat_total']);
        $secondSubmit = array_replace($submit, $second, [
            'tax' => array_column($secondPreview['lines'], 'vat_amount'),
            'tax_rate' => array_column($secondPreview['lines'], 'vat_rate'),
            'net_unit_price' => array_column($secondPreview['lines'], 'unit_price'),
            'subtotal' => array_column($secondPreview['lines'], 'line_total'),
            'change_sale_status' => 1, 'grand_total' => '62.66', 'total_tax' => '8.17',
            'refund' => 'on', 'refund_amount' => '62.66',
            'zatca_rounding_token' => $secondPreview['rounding_consent_token'],
        ]);
        $this->post('/return-sale', $secondSubmit)->assertRedirect('/return-sale')->assertSessionHasNoErrors();
        $last = Returns::where('sale_id', $sale->id)->orderByDesc('id')->firstOrFail();
        self::assertSame(2, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(6, (new ZatcaReturnPlanStore)->load($last)['version']);
        self::assertSame('62.66', bcadd((string) \App\Models\Payment::where('return_id', $last->id)->sole()->amount, '0', 2));
        self::assertSame('125.35', bcadd((string) Returns::where('sale_id', $sale->id)->sum('grand_total'), '0', 2));
        self::assertSame('16.35', bcadd((string) Returns::where('sale_id', $sale->id)->sum('total_tax'), '0', 2));
        self::assertEquals(11, $product->fresh()->qty);
        self::assertEquals(1, $line->fresh()->return_qty);
        Http::assertNothingSent();
    }

    public function test_fractional_categorized_store_replays_two_consented_halves_without_mixing_legacy_history(): void
    {
        $sale = $this->fractionalCategorizedOriginal();
        $store = new ZatcaReturnPlanStore;
        $request = $this->halfRequest($sale);
        config(['zatcaintegrationksa.categorized_returns_enabled' => true]);
        try {
            $store->prepare($sale, $request);
            self::fail('Unrepresentable legacy half-credit was accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        }
        config(['zatcaintegrationksa.fractional_categorized_returns_enabled' => true]);
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->isPosted());
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        $egs->invoice_types = '1100';
        $egs->country_code = 'SA';
        $gross = $vat = '0.00';
        foreach ([['46.59', '6.08'], ['46.56', '6.07']] as $index => [$expectedGross, $expectedVat]) {
            $plan = $store->prepare($sale, $request);
            self::assertSame(5, $plan['version']);
            self::assertSame($expectedGross, $plan['totals']['grand_total']);
            self::assertSame($expectedVat, $plan['totals']['vat_total']);
            self::assertCount($index === 0 ? 1 : 0, $plan['rounding_adjustments']);
            $return = $this->returnRows($sale, $plan);
            $store->save($return, $plan);
            $store->save($return, $plan);
            $loaded = $store->load($return);
            self::assertSame(5, $loaded['version']);
            self::assertSame($plan, $store->load($return)['plan']);
            $snapshot = $store->snapshot($return);
            self::assertSame(8, $snapshot['schema_version']);
            self::assertSame($expectedGross, $snapshot['totals']['grand_total']);
            $document = new ZatcaDocument(['document_type' => 'credit_note',
                'invoice_subtype' => $snapshot['invoice_subtype'],
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'invoice_number' => $return->reference_no, 'icv' => $index + 2,
                'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
            $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
                ->invoke(new CorecaveZatcaEngine, $document, $egs);
            $xml = (new SaleProUblGenerator)->generate($invoice);
            self::assertTrue((new SaleProXmlValidator)->validate($xml));
            $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note');
            self::assertSame($expectedGross, $amounts['tax_inclusive_amount']);
            self::assertSame($expectedVat, $amounts['vat_total']);
            $document->id = 98000 + $index;
            $document->qr_code = base64_encode('PRINT TEST ONLY');
            foreach (['a4', '80mm', '58mm'] as $paper) {
                $html = view('zatcaintegrationksa::fiscal_document', ['document' => $document,
                    'snapshot' => $snapshot, 'paper' => $paper, 'amounts' => $amounts,
                    'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation')])->render();
                self::assertStringContainsString($expectedGross.' SAR', $html);
                self::assertStringContainsString('Standard (15.00%)', $html);
            }
            $accounting = app(AccountingService::class)->recordSaleReturn($return);
            self::assertTrue($accounting->isPosted(), $accounting->error ?? 'Synthetic fractional journal failed.');
            $gross = bcadd($gross, $expectedGross, 2);
            $vat = bcadd($vat, $expectedVat, 2);
            if ($index === 0) {
                config(['zatcaintegrationksa.fractional_categorized_returns_enabled' => false]);
                self::assertSame(8, $store->snapshot($return)['schema_version']);
                try {
                    $store->prepare($sale, $request);
                    self::fail('A closed fractional gate accepted the second credit.');
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString('awaiting release verification', $error->getMessage());
                }
                config(['zatcaintegrationksa.fractional_categorized_returns_enabled' => true]);
            }
        }
        self::assertSame('93.15', $gross);
        self::assertSame('12.15', $vat);
        self::assertSame('1.000000', (new \Modules\ZatcaIntegrationKsa\Services\ZatcaInvoiceArithmetic)
            ->decimal(Product_Sale::where('sale_id', $sale->id)->value('return_qty'), 6));
        self::assertCount(2, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->get());
        Http::assertNothingSent();
    }

    public function test_http_fractional_credit_requires_exact_preview_consent_then_saves_two_matching_refunds(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(1);
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $settings->save($product->tax_id, ['category' => 'S'], auth()->id());
        config(['zatcaintegrationksa.categorized_sales_enabled' => true,
            'zatcaintegrationksa.adjusted_returns_enabled' => true,
            'zatcaintegrationksa.categorized_returns_enabled' => true,
            'zatcaintegrationksa.fractional_categorized_returns_enabled' => true]);
        $coupon = $this->checkoutCoupon();
        $data = array_replace($data, ['coupon_id' => $coupon->id, 'coupon_discount' => '10.35',
            'grand_total' => '93.15', 'paid_amount' => ['93.15']]);
        unset($data['zatca_sale_preview']);
        $salePreview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk()->json();
        self::assertSame('93.15', $salePreview['totals']['payable']);
        $data['zatca_sale_preview'] = $salePreview['token'];
        $sale = Sale::findOrFail($this->postJson('/sales', $data)->assertOk()->json());
        self::assertSame(3, (new ZatcaPricingPlanStore)->load($sale)['version']);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => 'simplified', 'environment' => $egs->environment,
            'icv' => 2, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot, 'status' => 'reported']);
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        $line = Product_Sale::where('sale_id', $sale->id)->sole();
        $input = ['sale_id' => $sale->id, 'reference_no' => uniqid('FRAC-HTTP-CREDIT-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(),
            'product_sale_id' => [$line->id], 'product_id' => [$line->product_id],
            'qty' => ['0.5'], 'product_code' => [$product->code],
            'sale_unit' => [$data['sale_unit'][0]], 'refund' => 'on',
            'refund_amount' => '46.59', 'paying_method' => 'Cash', 'account_id' => $data['account_id']];
        if (class_exists(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class)) {
            $this->mock(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class,
                fn ($mock) => $mock->shouldReceive('recordSaleReturnSnapshot')->andReturnNull());
        }
        $bridge = app(ZatcaIntegrationService::class);
        $bridge->shouldReceive('processReturn')->twice()->andReturnUsing(function (Returns $saved): void {
            self::assertSame(5, (new ZatcaReturnPlanStore)->load($saved)['version']);
        });
        $this->instance(ZatcaIntegrationService::class, $bridge);
        $gross = $vat = '0.00';
        foreach ([['46.59', '6.08'], ['46.56', '6.07']] as $index => [$expectedGross, $expectedVat]) {
            if ($index === 1) {
                $input['reference_no'] = uniqid('FRAC-HTTP-CREDIT-');
                $input['zatca_request_key'] = (string) \Illuminate\Support\Str::uuid();
                $input['refund_amount'] = $expectedGross;
            }
            $review = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $input)->assertOk()->json();
            self::assertSame($expectedGross, $review['totals']['grand_total']);
            self::assertSame($expectedVat, $review['totals']['vat_total']);
            $submit = array_replace($input, ['selected_items' => [$line->id],
                'tax' => array_column($review['lines'], 'vat_amount'),
                'tax_rate' => array_column($review['lines'], 'vat_rate'),
                'net_unit_price' => array_column($review['lines'], 'unit_price'),
                'subtotal' => array_column($review['lines'], 'line_total'),
                'discount' => ['0.00'], 'total_sale_discount' => '0', 'order_tax_rate' => '0',
                'change_sale_status' => $index === 1 ? 1 : 0,
                'grand_total' => $expectedGross, 'total_tax' => $expectedVat]);
            if ($index === 0) {
                self::assertSame('0.01', $review['rounding_adjustments'][0]['rounding_adjustment']);
                self::assertNotEmpty($review['rounding_consent_token']);
                $this->postJson('/return-sale', $submit)->assertUnprocessable()->assertJsonValidationErrors('zatca_return');
                self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
                $submit['zatca_rounding_consent'] = '1';
                $submit['zatca_rounding_token'] = $review['rounding_consent_token'];
            } else {
                self::assertSame([], $review['rounding_adjustments']);
                self::assertNull($review['rounding_consent_token']);
                $failingAccounting = \Mockery::mock(app(AccountingService::class))->makePartial();
                $failingAccounting->shouldReceive('recordSaleReturn')->once()->andReturn(
                    \App\Services\AccountingResult::failed('Injected fractional credit journal failure'));
                try {
                    (new \App\Services\Domain\ReturnDomainService(null, $failingAccounting))
                        ->createReturn($this->previewData($sale, $submit));
                    self::fail('Failed fractional journal committed the second refund.');
                } catch (\App\Exceptions\AccountingException) {
                    self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
                    self::assertSame(1, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
                    self::assertEquals(9.5, $product->fresh()->qty);
                    self::assertEquals(0.5, $line->fresh()->return_qty);
                }
            }
            $this->post('/return-sale', $submit)->assertRedirect('/return-sale')->assertSessionHasNoErrors();
            $saved = Returns::where('sale_id', $sale->id)->orderByDesc('id')->firstOrFail();
            self::assertSame(5, (new ZatcaReturnPlanStore)->load($saved)['version']);
            self::assertSame(8, (new ZatcaSaleSnapshotFactory)->makeReturn($saved)['schema_version']);
            self::assertSame($expectedGross, bcadd((string) $saved->grand_total, '0', 2));
            self::assertSame($expectedGross, bcadd((string) \App\Models\Payment::where('return_id', $saved->id)->sole()->amount, '0', 2));
            self::assertTrue(JournalEntry::where('source_type', Returns::class)->where('source_id', $saved->id)->exists());
            if ($index === 0) {
                $this->post('/return-sale', $submit)->assertRedirect('/return-sale')
                    ->assertSessionHas('message', 'This return was already saved. No additional stock change or refund was made.');
                self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
                self::assertSame(1, \App\Models\Payment::where('return_id', $saved->id)->count());
            }
            $gross = bcadd($gross, $expectedGross, 2);
            $vat = bcadd($vat, $expectedVat, 2);
        }
        self::assertSame('93.15', $gross);
        self::assertSame('12.15', $vat);
        self::assertEquals(10, $product->fresh()->qty);
        self::assertEquals(1, $line->fresh()->return_qty);
        self::assertSame(2, Returns::where('sale_id', $sale->id)->count());
        Http::assertNothingSent();
    }

    public static function chargedCreditTypes(): array { return ['B2C' => [false], 'B2B' => [true]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('chargedCreditTypes')]
    public function test_charged_return_store_replays_locked_history_and_builds_credit_xml_print_and_journal(bool $business): void
    {
        if ($business) {
            $this->customer->update(['tax_no' => '310000000000003', 'company_name' => 'Synthetic charge B2B buyer',
                'zatca_registration_scheme' => 'CRN', 'zatca_registration_number' => '1234567891',
                'address' => 'Buyer Test Street', 'zatca_building_number' => '4321', 'zatca_district' => 'Test District',
                'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']);
        }
        [$sale, $original] = $this->originalForStoredReturns(charges: ['shipping_cost' => [
            'gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15']]);
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->isPosted());
        $store = new ZatcaReturnPlanStore;
        $egs = ZatcaEgsUnit::findOrFail($original->egs_unit_id);
        $egs->invoice_types = '1100';
        $egs->country_code = 'SA';
        for ($i = 0; $i < 2; $i++) {
            $plan = $store->prepare($sale, $this->halfRequest($sale), ['shipping_cost' => '5.75']);
            self::assertSame('57.50', $plan['totals']['grand_total']);
            self::assertSame('7.50', $plan['totals']['vat_total']);
            $return = $this->returnRows($sale, $plan);
            $store->save($return, $plan);
            $store->save($return, $plan);
            self::assertSame(2, $store->load($return)['version']);
            self::assertSame($plan, $store->load($return)['plan']);
            $snapshot = (new ZatcaSaleSnapshotFactory)->makeReturn($return);
            self::assertSame(3, $snapshot['schema_version']);
            self::assertSame($business ? 'standard' : 'simplified', $snapshot['invoice_subtype']);
            $document = new ZatcaDocument(['document_type' => 'credit_note', 'invoice_subtype' => $snapshot['invoice_subtype'],
                'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => $return->reference_no,
                'icv' => $i + 2, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
            $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))->invoke(new CorecaveZatcaEngine, $document, $egs);
            self::assertInstanceOf(ZatcaAdjustedInvoice::class, $invoice);
            $xml = $business ? (new SaleProUblGenerator)->generateForClearance($invoice) : (new SaleProUblGenerator)->generate($invoice);
            (new SaleProXmlValidator)->validate($xml);
            $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note');
            self::assertSame('50.00', $amounts['tax_exclusive_amount']);
            self::assertSame('5.00', $amounts['charge_total']);
            self::assertSame('57.50', $amounts['tax_inclusive_amount']);
            self::assertSame('5.75', $amounts['gross_charge_total']);
            self::assertStringContainsString($original->invoice_number, $xml);
            $document->id = 99001 + $i;
            $document->qr_code = base64_encode('PRINT TEST ONLY');
            foreach (['a4', '80mm', '58mm'] as $paper) {
                $html = view('zatcaintegrationksa::fiscal_document', ['document' => $document, 'snapshot' => $snapshot,
                    'paper' => $paper, 'amounts' => $amounts, 'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation')])->render();
                self::assertStringContainsString('57.50 SAR', $html);
                self::assertStringContainsString('Shipping charge refund', $html);
            }
            $journal = app(AccountingService::class)->recordSaleReturn($return);
            self::assertTrue($journal->isPosted(), $journal->error ?? 'Charged credit journal was not posted.');
            self::assertSame('57.5000', bcadd((string) $journal->journalEntry->lines()->sum('credit'), '0', 4));
            $taxAccount = AccountingAccount::where('code', OutputTaxProvisioningService::CODE)->value('id');
            self::assertSame('7.5000', bcadd((string) $journal->journalEntry->lines()->where('accounting_account_id', $taxAccount)->sum('debit'), '0', 4));
        }
        self::assertSame('11.50', $plan['charge_refund_plan']['cumulative']['shipping_cost']['gross_amount']);
        self::assertSame('0.00', $plan['charge_refund_plan']['remaining']['shipping_cost']['gross_amount']);
        self::assertSame(2, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        Http::assertNothingSent();
    }

    public function test_charged_return_store_rejects_stale_charge_history_and_rolls_back_candidate(): void
    {
        [$sale] = $this->originalForStoredReturns(charges: ['shipping_cost' => [
            'gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15']]);
        $store = new ZatcaReturnPlanStore;
        $first = $store->prepare($sale, $this->halfRequest($sale), ['shipping_cost' => '5.75']);
        $return = $this->returnRows($sale, $first);
        $store->save($return, $first);
        $second = $store->prepare($sale, $this->halfRequest($sale), ['shipping_cost' => '5.75']);
        // Consistent item history but stale charge history must not pass.
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        $stale = (new ZatcaDiscountedReturnPlan)->calculateWithCharges($snapshot, $second['requests'],
            ['shipping_cost' => '5.75'], $second['history'], []);
        DB::beginTransaction();
        try {
            $candidate = $this->returnRows($sale, $stale);
            $store->save($candidate, $stale);
            self::fail('Omitted stored charge history passed.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('stale', $error->getMessage());
        } finally { DB::rollBack(); }
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertSame('0.500000', bcadd((string) Product_Sale::where('sale_id', $sale->id)->value('return_qty'), '0', 6));
        self::assertSame($first, $store->load($return)['plan']);
        $this->expectException(\InvalidArgumentException::class);
        $store->prepare($sale, $this->halfRequest($sale), ['shipping_cost' => '11.50']);
    }

    public function test_charged_credit_snapshot_rejects_modified_totals_lines_links_or_frozen_evidence(): void
    {
        [$sale] = $this->originalForStoredReturns(charges: ['shipping_cost' => [
            'gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15']]);
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale), ['shipping_cost' => '0']);
        $return = $this->returnRows($sale, $plan);
        $store->save($return, $plan);
        $snapshot = $store->snapshot($return);
        self::assertSame([], $snapshot['document_adjustments']);
        foreach (['totals.grand_total' => '99.00', 'lines.0.line_total' => '99.00', 'lines.0.name' => 'Altered',
            'return_pricing.line_links.0.product_return_id' => 999999, 'return_pricing.version' => 1,
            'original_pricing_snapshot.totals.shipping_cost' => '0.00', 'original_pricing_snapshot.schema_version' => 3,
            'return_pricing.line_links.0' => 'invalid'] as $path => $value) {
            $modified = $snapshot;
            data_set($modified, $path, $value);
            try { (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($modified, 'credit_note'); self::fail('Altered credit passed.'); }
            catch (\InvalidArgumentException $error) { self::assertNotEmpty($error->getMessage()); }
        }
        $this->expectException(\InvalidArgumentException::class);
        (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($snapshot, 'invoice');
    }

    private function workflowFixture(string $stockKind = 'standard', array $charges = []): array
    {
        [$sale, $document] = $this->originalForStoredReturns(true, $stockKind, $charges);
        config(['zatcaintegrationksa.adjusted_returns_enabled' => true]);
        $this->instance(\Modules\ZatcaIntegrationKsa\Services\ZatcaModeService::class,
            new class extends \Modules\ZatcaIntegrationKsa\Services\ZatcaModeService {
                public function isPhase2(): bool { return true; }
            });
        ZatcaEgsUnit::findOrFail($document->egs_unit_id)->update(['is_active' => true, 'status' => 'production_ready',
            'current_icv' => $document->icv,
            'activation_at' => now()->subMinute(), 'certificate_expires_at' => now()->addDay(),
            'production_certificate' => 'SYNTHETIC', 'production_secret' => 'SYNTHETIC', 'private_key' => 'SYNTHETIC']);
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->isPosted());
        $line = Product_Sale::where('sale_id', $sale->id)->firstOrFail();
        $input = ['sale_id' => $sale->id, 'reference_no' => uniqid('OFFLINE-RETURN-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(),
            'product_sale_id' => [$line->id], 'product_id' => [$line->product_id], 'qty' => ['0.5'],
            'product_code' => [\App\Models\ProductVariant::where('product_id', $line->product_id)->value('item_code')
                ?? \App\Models\Product::findOrFail($line->product_id)->code],
            'sale_unit' => [\App\Models\Unit::findOrFail($line->sale_unit_id)->unit_name], 'refund' => 0];
        return [$sale, $input, $line];
    }

    private function adjustedCheckoutFixture(bool $paid = false): array
    {
        [$original, , $line] = $this->workflowFixture();
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true, 'india-gst.enabled' => false]);
        $this->customer->update(['credit_limit' => null, 'type' => 'regular']);
        $tax = \App\Models\Tax::create(['name' => 'TEST VAT', 'rate' => 15, 'is_active' => true]);
        $product = \App\Models\Product::findOrFail($line->product_id);
        $product->update(['tax_id' => $tax->id, 'tax_method' => 1]);
        $data = ['reference_no' => uniqid('CHECKOUT-TEST-'), 'idempotency_key' => (string) \Illuminate\Support\Str::uuid(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id, 'biller_id' => 1,
            'currency_id' => $this->currency->id, 'exchange_rate' => 1, 'sale_status' => 1,
            'product_id' => [$product->id], 'product_code' => [$product->code], 'qty' => ['1'],
            'sale_unit' => [\App\Models\Unit::findOrFail($line->sale_unit_id)->unit_name],
            'net_unit_price' => ['100'], 'discount' => ['0'], 'order_discount' => '11.50',
            'order_discount_value' => '10', 'order_discount_type' => 'Percentage',
            'grand_total' => '103.50', 'paid_amount' => $paid ? ['103.50'] : 0, 'paid_by_id' => [1]];
        if ($paid) {
            $account = $this->collectSyntheticPayment($original);
            $data['account_id'] = $account->id;
        }
        return [$this->withFiscalPreview($data), $product];
    }

    private function withFiscalPreview(array $data): array
    {
        $prepared = app(\App\Services\Domain\SaleDomainService::class)->previewFiscalSale($data, auth()->user());
        $prepared = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaAdjustedSaleWorkflow::class)->prepare($prepared, true);
        $data['zatca_sale_preview'] = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaSalePreview::class)->issue($prepared)['token'];
        return $data;
    }

    public function test_categorized_checkout_requires_its_gate_then_persists_previewed_exempt_sale_once(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $tax = \App\Models\Tax::findOrFail($product->tax_id);
        $tax->update(['rate' => 0]);
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings::class)
            ->save($tax->id, ['category' => 'E', 'reason_code' => 'VATEX-SA-29',
                'reason_text' => 'Synthetic service for local test only'], auth()->id());
        $data['grand_total'] = '90.00';
        $data['order_discount'] = '10.00';
        $data['paid_amount'] = ['90.00'];
        unset($data['zatca_sale_preview']);
        $before = Sale::count();
        $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertUnprocessable();
        self::assertSame($before, Sale::count());
        config(['zatcaintegrationksa.categorized_sales_enabled' => true]);
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings::class)
            ->save($tax->id, ['category' => 'Z', 'reason_code' => 'VATEX-SA-32',
                'reason_text' => 'Buyer export details are not implemented'], auth()->id());
        $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertUnprocessable();
        self::assertSame($before, Sale::count());
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings::class)
            ->save($tax->id, ['category' => 'E', 'reason_code' => 'VATEX-SA-29',
                'reason_text' => 'Synthetic service for local test only'], auth()->id());
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        self::assertSame('90.00', $preview->json('totals.payable'));
        self::assertSame('0.00', $preview->json('totals.vat'));
        $data['zatca_sale_preview'] = $preview->json('token');
        DB::table('zatca_tax_category_mappings')->where('tax_id', $tax->id)
            ->update(['reason_text' => 'Changed after preview']);
        $this->postJson('/sales', $data)->assertUnprocessable();
        self::assertSame($before, Sale::count());
        self::assertEquals(10, $product->fresh()->qty);
        DB::table('zatca_tax_category_mappings')->where('tax_id', $tax->id)
            ->update(['reason_text' => 'Synthetic service for local test only']);
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        self::assertSame(3, (new ZatcaPricingPlanStore)->load($sale)['version']);
        self::assertEquals(90, $sale->grand_total);
        self::assertEquals(0, $sale->total_tax);
        self::assertEquals(9, $product->fresh()->qty);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame('E', $snapshot['lines'][0]['tax']['category']);
        self::assertSame(4, $snapshot['schema_version']);
        self::assertSame($sale->id, app(\App\Services\Domain\SaleDomainService::class)->createSale($data)->id);
        self::assertSame($before + 1, Sale::count());
        self::assertEquals(9, $product->fresh()->qty);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => 'simplified', 'environment' => $egs->environment,
            'icv' => 2, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot, 'status' => 'reported']);
        config(['zatcaintegrationksa.adjusted_returns_enabled' => true]);
        $sourceLine = Product_Sale::where('sale_id', $sale->id)->sole();
        $returnData = ['sale_id' => $sale->id, 'reference_no' => uniqid('CATEGORY-RETURN-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(),
            'product_sale_id' => [$sourceLine->id], 'product_id' => [$sourceLine->product_id],
            'qty' => ['0.5'], 'product_code' => [$product->code],
            'sale_unit' => [\App\Models\Unit::findOrFail($sourceLine->sale_unit_id)->unit_name],
            'refund' => 'on', 'refund_amount' => '45.00', 'paying_method' => 'Cash',
            'account_id' => $data['account_id']];
        try { $this->previewData($sale, $returnData); self::fail('Closed categorized return gate allowed a credit.'); }
        catch (\Illuminate\Validation\ValidationException) {
            self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
            self::assertEquals(9, $product->fresh()->qty);
        }
        config(['zatcaintegrationksa.categorized_returns_enabled' => true]);
        $reviewed = $this->previewData($sale, $returnData);
        self::assertSame('45.00', $reviewed['grand_total']);
        $savedReturn = app(\App\Services\Domain\ReturnDomainService::class)->createReturn($reviewed);
        self::assertSame($savedReturn->id, app(\App\Services\Domain\ReturnDomainService::class)->createReturn($reviewed)->id);
        self::assertEquals(9.5, $product->fresh()->qty);
        self::assertEquals(0.5, $sourceLine->fresh()->return_qty);
        self::assertSame(3, (new ZatcaReturnPlanStore)->load($savedReturn)['version']);
        self::assertSame(5, (new ZatcaSaleSnapshotFactory)->makeReturn($savedReturn)['schema_version']);
        self::assertSame('45.0000', app(TaxAccountingComponentService::class)->saleReturn($savedReturn)['gross']);
        self::assertSame(1, \App\Models\Payment::where('return_id', $savedReturn->id)->count());
        self::assertSame(1, JournalEntry::where('source_type', Returns::class)->where('source_id', $savedReturn->id)->count());
        $secondRequest = array_replace($returnData, ['reference_no' => uniqid('CATEGORY-RETURN-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid()]);
        $secondReviewed = $this->previewData($sale, $secondRequest);
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSaleReturn')->once()->andReturn(
            \App\Services\AccountingResult::failed('Injected categorized credit journal failure'));
        $this->instance(AccountingService::class, $accounting);
        try {
            app(\App\Services\Domain\ReturnDomainService::class)->createReturn($secondReviewed);
            self::fail('Failed categorized credit journal committed a return.');
        } catch (\App\Exceptions\AccountingException) {
            self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
            self::assertSame(1, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
            self::assertEquals(9.5, $product->fresh()->qty);
            self::assertEquals(0.5, $sourceLine->fresh()->return_qty);
            self::assertSame(1, \App\Models\Payment::where('return_id', $savedReturn->id)->count());
        }
        Http::assertNothingSent();
    }

    public function test_unadjusted_zero_vat_checkout_requires_category_preview_and_persists_frozen_plan(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(1);
        $tax = \App\Models\Tax::findOrFail($product->tax_id);
        $tax->update(['rate' => 0]);
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings::class)
            ->save($tax->id, ['category' => 'E', 'reason_code' => 'VATEX-SA-29',
                'reason_text' => 'Synthetic service for local test only'], auth()->id());
        $data['order_discount'] = '0';
        $data['order_discount_value'] = '0';
        $data['grand_total'] = '100.00';
        $data['paid_amount'] = ['100.00'];
        unset($data['zatca_sale_preview']);
        $before = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()];
        $this->postJson('/sales', $data)->assertUnprocessable();
        self::assertSame($before, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()]);
        config(['zatcaintegrationksa.categorized_sales_enabled' => true]);
        $this->postJson('/sales', $data)->assertUnprocessable()->assertJsonValidationErrors('zatca_sale_preview');
        self::assertSame($before, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()]);
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        self::assertSame('100.00', $preview->json('totals.payable'));
        self::assertSame('0.00', $preview->json('totals.vat'));
        $data['zatca_sale_preview'] = $preview->json('token');
        $sale = Sale::findOrFail($this->postJson('/sales', $data)->assertOk()->json());
        $plan = (new ZatcaPricingPlanStore)->load($sale);
        self::assertSame(3, $plan['version']);
        self::assertSame('E', $plan['original_lines'][0]['tax']['category']);
        self::assertEquals(100, $sale->grand_total);
        self::assertEquals(0, $sale->total_tax);
        self::assertEquals(9, $product->fresh()->qty);
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
    }

    public function test_ordinary_phase_two_sale_requires_short_lived_online_preview_without_adjusted_gate(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $bridge = \Mockery::mock(ZatcaIntegrationService::class)->makePartial();
        $bridge->shouldReceive('processSale')->once()->andReturnUsing(function (Sale $sale) {
            self::assertNull((new ZatcaPricingPlanStore)->load($sale));
        });
        $this->instance(ZatcaIntegrationService::class, $bridge);
        config(['zatcaintegrationksa.adjusted_sales_enabled' => false]);
        $data['order_discount'] = '0';
        $data['order_discount_value'] = '0';
        $data['grand_total'] = '115.00';
        $data['paid_amount'] = ['115.00'];
        unset($data['zatca_sale_preview']);
        $before = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()];
        $missingKey = $data;
        unset($missingKey['idempotency_key']);
        $this->postJson(route('zatca.ksa.sales.preview'), $missingKey)
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->postJson('/sales', $missingKey)
            ->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');
        $this->postJson('/sales', $data)->assertUnprocessable()->assertJsonValidationErrors('zatca_sale_preview');
        self::assertSame($before, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()]);
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        self::assertSame('115.00', $preview->json('totals.payable'));
        self::assertSame('15.00', $preview->json('totals.vat'));
        $data['zatca_sale_preview'] = $preview->json('token');
        $this->postJson('/sales', array_replace($data, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('zatca_sale_preview');
        $this->postJson('/sales', array_replace($data, ['qty' => ['2']]))->assertUnprocessable();
        self::assertSame($before, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()]);
        $sale = Sale::findOrFail($this->postJson('/sales', $data)->assertOk()->json());
        self::assertNull((new ZatcaPricingPlanStore)->load($sale));
        self::assertEquals(115, $sale->grand_total);
        self::assertEquals(15, $sale->total_tax);
        self::assertEquals(9, $product->fresh()->qty);
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mixedCategorizedTaxCases')]
    public function test_mixed_standard_and_nonstandard_checkout_and_partial_credit_keep_tax_stock_and_refund_together(string $category, string $reason): void
    {
        [$data, $standard] = $this->adjustedHttpCheckoutFixture(1);
        config(['zatcaintegrationksa.categorized_sales_enabled' => true,
            'zatcaintegrationksa.adjusted_returns_enabled' => true,
            'zatcaintegrationksa.categorized_returns_enabled' => true]);
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $settings->save($standard->tax_id, ['category' => 'S'], auth()->id());
        $exemptTax = \App\Models\Tax::create(['name' => 'SYNTHETIC EXEMPT MIX', 'rate' => 0, 'is_active' => true]);
        $settings->save($exemptTax->id, ['category' => $category, 'reason_code' => $reason,
            'reason_text' => 'Synthetic mixed-transaction test only'], auth()->id());
        $exempt = $standard->replicate();
        $exempt->name = 'SYNTHETIC EXEMPT ITEM';
        $exempt->code = uniqid('EXEMPT-MIX-');
        $exempt->tax_id = $exemptTax->id;
        $exempt->save();
        \App\Models\Product_Warehouse::create(['product_id' => $exempt->id,
            'warehouse_id' => $this->warehouse->id, 'qty' => 10]);
        foreach (['product_id' => $exempt->id, 'product_code' => $exempt->code,
            'qty' => '1', 'sale_unit' => $data['sale_unit'][0], 'net_unit_price' => '100',
            'discount' => '0'] as $field => $value) { $data[$field][] = $value; }
        $data['order_discount'] = '21.50';
        $data['grand_total'] = '193.50';
        $data['paid_amount'] = ['193.50'];
        unset($data['zatca_sale_preview']);
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        self::assertSame('193.50', $preview->json('totals.payable'));
        self::assertSame('13.50', $preview->json('totals.vat'));
        $data['zatca_sale_preview'] = $preview->json('token');
        $sale = Sale::findOrFail($this->postJson('/sales', $data)->assertOk()->json());
        self::assertEquals(193.50, $sale->grand_total);
        self::assertEquals(13.50, $sale->total_tax);
        self::assertSame(3, (new ZatcaPricingPlanStore)->load($sale)['version']);
        self::assertEquals(9, $standard->fresh()->qty);
        self::assertEquals(9, $exempt->fresh()->qty);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame(['S', $category], array_column(array_column($snapshot['lines'], 'tax'), 'category'));
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => 'simplified', 'environment' => $egs->environment,
            'icv' => 2, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot, 'status' => 'reported']);
        $sourceRows = Product_Sale::where('sale_id', $sale->id)->orderBy('id')->get();
        $input = ['sale_id' => $sale->id, 'reference_no' => uniqid('MIX-CREDIT-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(),
            'product_sale_id' => $sourceRows->pluck('id')->all(),
            'product_id' => $sourceRows->pluck('product_id')->all(),
            'qty' => ['0.5', '0.5'], 'product_code' => [$standard->code, $exempt->code],
            'sale_unit' => [$data['sale_unit'][0], $data['sale_unit'][0]],
            'refund' => 'on', 'refund_amount' => '96.75', 'paying_method' => 'Cash',
            'account_id' => $data['account_id']];
        $reviewed = $this->previewData($sale, $input);
        self::assertSame('96.75', $reviewed['grand_total']);
        self::assertSame('6.75', $reviewed['total_tax']);
        $return = app(\App\Services\Domain\ReturnDomainService::class)->createReturn($reviewed);
        self::assertSame(3, (new ZatcaReturnPlanStore)->load($return)['version']);
        self::assertEquals(9.5, $standard->fresh()->qty);
        self::assertEquals(9.5, $exempt->fresh()->qty);
        self::assertEquals(0.5, $sourceRows[0]->fresh()->return_qty);
        self::assertEquals(0.5, $sourceRows[1]->fresh()->return_qty);
        self::assertSame('96.7500', app(TaxAccountingComponentService::class)->saleReturn($return)['gross']);
        self::assertSame(1, \App\Models\Payment::where('return_id', $return->id)->count());
        self::assertSame(1, JournalEntry::where('source_type', Returns::class)->where('source_id', $return->id)->count());
        $creditSnapshot = (new ZatcaSaleSnapshotFactory)->makeReturn($return);
        self::assertSame(5, $creditSnapshot['schema_version']);
        self::assertSame(['S', $category], array_column(array_column($creditSnapshot['lines'], 'tax'), 'category'));
        $creditDocument = new ZatcaDocument(['document_type' => 'credit_note', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => 'SYNTHETIC-MIXED-CREDIT',
            'icv' => 3, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $creditSnapshot]);
        $creditInvoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $creditDocument, $egs);
        $creditXml = (new SaleProUblGenerator)->generate($creditInvoice);
        self::assertTrue((new SaleProXmlValidator)->validate($creditXml));
        self::assertStringContainsString($reason, $creditXml);
        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($creditSnapshot, $creditXml, 'credit_note');
        self::assertSame('96.75', $amounts['tax_inclusive_amount']);
        self::assertSame('6.75', $amounts['vat_total']);
        $creditDocument->id = 997;
        $creditDocument->qr_code = base64_encode('PRINT TEST ONLY');
        foreach (['a4', '80mm', '58mm'] as $paper) {
            $html = view('zatcaintegrationksa::fiscal_document', ['document' => $creditDocument,
                'snapshot' => $creditSnapshot, 'paper' => $paper, 'amounts' => $amounts,
                'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($creditXml, 'simulation')])->render();
            self::assertStringContainsString($reason, $html);
            self::assertStringContainsString('96.75 SAR', $html);
        }
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        if (class_exists(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class)) {
            $this->mock(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class,
                fn ($mock) => $mock->shouldReceive('recordSaleReturnSnapshot')->andReturnNull());
        }
        $bridge = app(ZatcaIntegrationService::class);
        $bridge->shouldReceive('processReturn')->once()->andReturnUsing(function (Returns $saved): void {
            self::assertSame(3, (new ZatcaReturnPlanStore)->load($saved)['version']);
            self::assertTrue(JournalEntry::where('source_type', Returns::class)->where('source_id', $saved->id)->exists());
        });
        $this->instance(ZatcaIntegrationService::class, $bridge);
        $second = array_replace($input, ['reference_no' => uniqid('MIX-CREDIT-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid()]);
        $secondPreview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $second)->assertOk()->json();
        self::assertSame('96.75', $secondPreview['totals']['grand_total']);
        $second = array_replace($second, ['selected_items' => $sourceRows->pluck('id')->all(),
            'tax' => array_column($secondPreview['lines'], 'vat_amount'),
            'tax_rate' => array_column($secondPreview['lines'], 'vat_rate'),
            'net_unit_price' => array_column($secondPreview['lines'], 'unit_price'),
            'subtotal' => array_column($secondPreview['lines'], 'line_total'),
            'discount' => ['0.00', '0.00'], 'total_sale_discount' => '0', 'order_tax_rate' => '0',
            'change_sale_status' => 1, 'grand_total' => $secondPreview['totals']['grand_total'],
            'total_tax' => $secondPreview['totals']['vat_total']]);
        $this->post('/return-sale', $second)->assertRedirect('/return-sale')->assertSessionHasNoErrors()->assertSessionHas('message');
        self::assertSame(2, Returns::where('sale_id', $sale->id)->count());
        self::assertEquals(10, $standard->fresh()->qty);
        self::assertEquals(10, $exempt->fresh()->qty);
        self::assertEquals(1, $sourceRows[0]->fresh()->return_qty);
        self::assertEquals(1, $sourceRows[1]->fresh()->return_qty);
        $this->post('/return-sale', $second)->assertRedirect('/return-sale')
            ->assertSessionHas('message', 'This return was already saved. No additional stock change or refund was made.');
        self::assertSame(2, Returns::where('sale_id', $sale->id)->count());
        Http::assertNothingSent();
    }

    public static function mixedCategorizedTaxCases(): array
    {
        return [
            'standard and exempt' => ['E', 'VATEX-SA-29'],
            'standard and zero-rated' => ['Z', 'VATEX-SA-34-1'],
        ];
    }

    public function test_mixed_tax_shipping_checkout_requires_its_gate_and_persists_frozen_charge_plan(): void
    {
        [$data, $standard] = $this->adjustedHttpCheckoutFixture(1);
        config(['zatcaintegrationksa.categorized_sales_enabled' => true,
            'zatcaintegrationksa.adjusted_charges_enabled' => true]);
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $settings->save($standard->tax_id, ['category' => 'S'], auth()->id());
        $exemptTax = \App\Models\Tax::create(['name' => 'SYNTHETIC CHECKOUT EXEMPT', 'rate' => 0, 'is_active' => true]);
        $settings->save($exemptTax->id, ['category' => 'E', 'reason_code' => 'VATEX-SA-29',
            'reason_text' => 'Synthetic mixed charge checkout only'], auth()->id());
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaChargeTaxSettings::class)
            ->save(['shipping_cost' => $standard->tax_id], auth()->id());
        $exempt = $standard->replicate();
        $exempt->name = 'SYNTHETIC CHECKOUT EXEMPT ITEM';
        $exempt->code = uniqid('EXEMPT-CHG-');
        $exempt->tax_id = $exemptTax->id;
        $exempt->save();
        \App\Models\Product_Warehouse::create(['product_id' => $exempt->id,
            'warehouse_id' => $this->warehouse->id, 'qty' => 10]);
        foreach (['product_id' => $exempt->id, 'product_code' => $exempt->code,
            'qty' => '1', 'sale_unit' => $data['sale_unit'][0], 'net_unit_price' => '100',
            'discount' => '0'] as $field => $value) { $data[$field][] = $value; }
        $data['order_discount'] = '21.50';
        $data['shipping_cost'] = '11.50';
        $data['grand_total'] = '205.00';
        $data['paid_amount'] = ['205.00'];
        unset($data['zatca_sale_preview']);
        $before = Sale::count();
        $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertUnprocessable();
        self::assertSame($before, Sale::count());
        config(['zatcaintegrationksa.categorized_charges_enabled' => true]);
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        self::assertSame('205.00', $preview->json('totals.payable'));
        self::assertSame('15.00', $preview->json('totals.vat'));
        self::assertSame('11.50', $preview->json('totals.charges'));
        $data['zatca_sale_preview'] = $preview->json('token');
        $sale = Sale::findOrFail($this->postJson('/sales', $data)->assertOk()->json());
        self::assertSame(4, (new ZatcaPricingPlanStore)->load($sale)['version']);
        self::assertEquals(205, $sale->grand_total);
        self::assertEquals(15, $sale->total_tax);
        self::assertEquals(9, $standard->fresh()->qty);
        self::assertEquals(9, $exempt->fresh()->qty);
        self::assertSame('205.0000', app(TaxAccountingComponentService::class)->sale($sale)['gross']);
        self::assertSame(6, (new ZatcaSaleSnapshotFactory)->make($sale)['schema_version']);
        self::assertSame($sale->id, Sale::findOrFail($this->postJson('/sales', $data)
            ->assertOk()->assertHeader('X-Idempotent-Replay', 'true')->json())->id);
        self::assertSame($before + 1, Sale::count());
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => 'simplified', 'environment' => $egs->environment,
            'icv' => 2, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot, 'status' => 'reported']);
        config(['zatcaintegrationksa.adjusted_returns_enabled' => true,
            'zatcaintegrationksa.adjusted_charge_returns_enabled' => true,
            'zatcaintegrationksa.categorized_charge_returns_enabled' => true]);
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        $sourceRows = Product_Sale::where('sale_id', $sale->id)->orderBy('id')->get();
        $input = ['sale_id' => $sale->id, 'reference_no' => uniqid('MIX-CHARGE-CREDIT-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(),
            'product_sale_id' => $sourceRows->pluck('id')->all(),
            'product_id' => $sourceRows->pluck('product_id')->all(),
            'qty' => ['0.4', '0.4'], 'product_code' => [$standard->code, $exempt->code],
            'sale_unit' => [$data['sale_unit'][0], $data['sale_unit'][0]],
            'zatca_charge_refunds' => ['shipping_cost' => '4.60'],
            'refund' => 'on', 'refund_amount' => '82.00', 'paying_method' => 'Cash',
            'account_id' => $data['account_id']];
        $returnPreview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $input)->assertOk()->json();
        self::assertSame('82.00', $returnPreview['totals']['grand_total']);
        self::assertSame('6.00', $returnPreview['totals']['vat_total']);
        if (class_exists(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class)) {
            $this->mock(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class,
                fn ($mock) => $mock->shouldReceive('recordSaleReturnSnapshot')->andReturnNull());
        }
        $bridge = app(ZatcaIntegrationService::class);
        $bridge->shouldReceive('processReturn')->twice()->andReturnUsing(function (Returns $saved): void {
            self::assertSame(4, (new ZatcaReturnPlanStore)->load($saved)['version']);
        });
        $this->instance(ZatcaIntegrationService::class, $bridge);
        $submitted = array_replace($input, ['selected_items' => $sourceRows->pluck('id')->all(),
            'tax' => array_column($returnPreview['lines'], 'vat_amount'),
            'tax_rate' => array_column($returnPreview['lines'], 'vat_rate'),
            'net_unit_price' => array_column($returnPreview['lines'], 'unit_price'),
            'subtotal' => array_column($returnPreview['lines'], 'line_total'),
            'discount' => ['0.00', '0.00'], 'total_sale_discount' => '0', 'order_tax_rate' => '0',
            'change_sale_status' => 0, 'grand_total' => '82.00', 'total_tax' => '6.00']);
        $this->post('/return-sale', $submitted)->assertRedirect('/return-sale')->assertSessionHasNoErrors()->assertSessionHas('message');
        $savedReturn = Returns::where('sale_id', $sale->id)->sole();
        self::assertSame(4, (new ZatcaReturnPlanStore)->load($savedReturn)['version']);
        self::assertEquals(9.4, $standard->fresh()->qty);
        self::assertEquals(9.4, $exempt->fresh()->qty);
        self::assertSame(1, \App\Models\Payment::where('return_id', $savedReturn->id)->count());
        self::assertTrue(JournalEntry::where('source_type', Returns::class)->where('source_id', $savedReturn->id)->exists());
        $this->post('/return-sale', $submitted)->assertRedirect('/return-sale')
            ->assertSessionHas('message', 'This return was already saved. No additional stock change or refund was made.');
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(1, \App\Models\Payment::where('return_id', $savedReturn->id)->count());
        $next = array_replace($input, ['reference_no' => uniqid('MIX-CHARGE-CREDIT-'),
            'zatca_request_key' => (string) \Illuminate\Support\Str::uuid(), 'qty' => ['0.6', '0.6'],
            'zatca_charge_refunds' => ['shipping_cost' => '6.90'], 'refund_amount' => '123.00']);
        $nextPreview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $next)->assertOk()->json();
        self::assertSame('123.00', $nextPreview['totals']['grand_total']);
        self::assertSame('9.00', $nextPreview['totals']['vat_total']);
        $next['selected_items'] = $sourceRows->pluck('id')->all();
        $next['tax'] = array_column($nextPreview['lines'], 'vat_amount');
        $next['tax_rate'] = array_column($nextPreview['lines'], 'vat_rate');
        $next['net_unit_price'] = array_column($nextPreview['lines'], 'unit_price');
        $next['subtotal'] = array_column($nextPreview['lines'], 'line_total');
        $next['discount'] = ['0.00', '0.00'];
        $next['total_sale_discount'] = $next['order_tax_rate'] = '0';
        $next['change_sale_status'] = 1;
        $next['grand_total'] = '123.00';
        $next['total_tax'] = '9.00';
        $beforeJournals = JournalEntry::count();
        $failingAccounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $failingAccounting->shouldReceive('recordSaleReturn')->once()
            ->andReturn(\App\Services\AccountingResult::failed('Injected categorized charge credit failure'));
        try {
            (new \App\Services\Domain\ReturnDomainService(null, $failingAccounting))
                ->createReturn($this->previewData($sale, $next));
            self::fail('Late categorized charge credit journal failure did not roll back.');
        } catch (\App\Exceptions\AccountingException) { self::assertTrue(true); }
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertSame($beforeJournals, JournalEntry::count());
        self::assertEquals(9.4, $standard->fresh()->qty);
        self::assertEquals(9.4, $exempt->fresh()->qty);
        self::assertSame(1, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        $this->post('/return-sale', $next)->assertRedirect('/return-sale')->assertSessionHasNoErrors()->assertSessionHas('message');
        self::assertSame(2, Returns::where('sale_id', $sale->id)->count());
        self::assertEquals(10, $standard->fresh()->qty);
        self::assertEquals(10, $exempt->fresh()->qty);
        self::assertSame('11.50', (new ZatcaReturnPlanStore)->load(Returns::where('sale_id', $sale->id)
            ->orderByDesc('id')->firstOrFail())['plan']['charge_refund_plan']['cumulative']['shipping_cost']['gross_amount']);
        Http::assertNothingSent();
    }

    public function test_phase2_csv_import_blocks_before_any_sale_or_stock_write(): void
    {
        [, $product] = $this->adjustedHttpCheckoutFixture(0);
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('sales-import', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        $this->get('/sales/sale_by_csv')->assertOk()
            ->assertSee('CSV sale import is unavailable in ZATCA Phase 2')
            ->assertSee('disabled aria-disabled="true"', false);
        $before = [Sale::count(), Product_Sale::count(), JournalEntry::count(),
            DB::table('zatca_sale_pricing_plans')->count()];
        $stock = $product->fresh()->qty;
        $this->from('/sales/import')->post(route('sale.import'), [])
            ->assertRedirect('/sales/import')
            ->assertSessionHas('not_permitted', function ($message): bool {
                return str_contains((string) $message, 'ZATCA Phase 2');
            });
        self::assertSame($before, [Sale::count(), Product_Sale::count(), JournalEntry::count(),
            DB::table('zatca_sale_pricing_plans')->count()]);
        self::assertEquals($stock, $product->fresh()->qty);
        Http::assertNothingSent();
    }

    public function test_phase2_public_menu_order_blocks_before_customer_sale_or_journal_write(): void
    {
        $this->configurePhase2ForEntryGuard();
        $before = [\App\Models\Customer::count(), Sale::count(), Product_Sale::count(), JournalEntry::count()];
        $this->postJson(route('public.menu.placeOrder'), [
            'billing_name' => 'Synthetic prospective buyer', 'billing_phone' => '5550000000',
            'warehouse_id' => $this->warehouse->id, 'cart' => [['id' => 1, 'qty' => 1, 'price' => 100]],
        ])->assertUnprocessable()->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Public menu orders are not yet available in ZATCA Phase 2. Please ask the seller to create a reviewed SalePro sale.');
        self::assertSame($before, [\App\Models\Customer::count(), Sale::count(), Product_Sale::count(), JournalEntry::count()]);
        Http::assertNothingSent();
    }

    public function test_phase2_social_fallback_and_woocommerce_sync_block_before_order_writes(): void
    {
        $this->configurePhase2ForEntryGuard();
        $before = [Customer::count(), Sale::count(), Product_Sale::count(), JournalEntry::count()];

        $this->from('/social/1')->post(route('socialcommerce.public.order', ['product' => 1]), [
            'customer_name' => 'Synthetic buyer', 'phone' => '5550000000', 'qty' => 1,
        ])->assertRedirect('/social/1')->assertSessionHas('error', function ($message): bool {
            return str_contains((string) $message, 'ZATCA Phase 2');
        });

        // The newer WooCommerce controller requires a factory even when its
        // module is disabled in this test. The Phase 2 guard returns before use.
        app()->bind(\Modules\Woocommerce\Contracts\WooCommerceClientFactory::class,
            \Modules\Woocommerce\Services\Legacy\AutomatticWooCommerceClientFactory::class);
        $result = app(\Modules\Woocommerce\Http\Controllers\WoocommerceController::class)->syncOrders();
        self::assertSame(0, $result['success']);
        self::assertStringContainsString('ZATCA Phase 2', $result['msg']);
        self::assertSame($before, [Customer::count(), Sale::count(), Product_Sale::count(), JournalEntry::count()]);
        Http::assertNothingSent();
    }

    public function test_phase2_storefront_order_and_provider_payment_block_before_writes(): void
    {
        auth()->logout();
        $this->configurePhase2ForEntryGuard();
        $before = [Customer::count(), Sale::count(), Product_Sale::count(),
            \App\Models\Payment::count(), JournalEntry::count(),
            DB::table('ecommerce_payment_attempts')->count()];

        foreach ([
            fn () => app(\Modules\Ecommerce\Http\Controllers\OrdersController::class)->create(
                \Illuminate\Http\Request::create('/place-order', 'POST'),
                app(\Modules\Ecommerce\Services\StorefrontCheckoutService::class),
                app(\Modules\Ecommerce\Services\StorefrontOrderService::class),
                app(\Modules\Ecommerce\Services\StorefrontPaymentService::class)),
            fn () => app(\Modules\Ecommerce\Services\StorefrontOrderService::class)->create([], []),
            fn () => app(\Modules\Ecommerce\Services\StorefrontPaymentService::class)->start(0, 'Stripe'),
            fn () => app(\Modules\Ecommerce\Services\StorefrontPaymentService::class)
                ->completeVerified('synthetic', 'synthetic', 1, 'SAR', ['verified' => true]),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Phase 2 storefront operation was not blocked.');
            } catch (\App\Exceptions\ZatcaPhase2WorkflowUnavailable $exception) {
                self::assertStringContainsString('ZATCA Phase 2', $exception->getMessage());
                $request = \Illuminate\Http\Request::create('/place-order', 'POST');
                $request->headers->set('Accept', 'application/json');
                $response = app(\App\Exceptions\Handler::class)->render($request, $exception);
                self::assertSame(422, $response->getStatusCode());
            }
        }

        self::assertSame($before, [Customer::count(), Sale::count(), Product_Sale::count(),
            \App\Models\Payment::count(), JournalEntry::count(),
            DB::table('ecommerce_payment_attempts')->count()]);
        Http::assertNothingSent();
    }

    public function test_configured_phase2_fails_closed_when_optional_module_is_unavailable(): void
    {
        $this->configurePhase2ForEntryGuard();
        $bridge = new class extends ZatcaIntegrationService {
            public function moduleIsAvailable(): bool { return false; }
        };
        $this->instance(ZatcaIntegrationService::class, $bridge);
        $before = [Sale::count(), Returns::count(), \App\Models\Payment::count(), JournalEntry::count()];

        $storeRequest = \App\Http\Requests\Sale\StoreSaleRequest::create('/sales', 'POST');
        $storeRequest->headers->set('Accept', 'application/json');
        $storeResponse = app(\App\Http\Controllers\SaleController::class)->store($storeRequest);
        self::assertSame(422, $storeResponse->getStatusCode());
        self::assertArrayHasKey('zatca_mode', json_decode($storeResponse->getContent(), true, 512, JSON_THROW_ON_ERROR)['errors']);
        $this->postJson(route('public.menu.placeOrder'), [])->assertUnprocessable()
            ->assertJsonPath('success', false);

        foreach ([
            fn () => app(\App\Services\Domain\SaleDomainService::class)->createSale(['sale_status' => 1]),
            fn () => $bridge->prepareSaleData(['sale_status' => 1]),
            fn () => $bridge->prepareReturnData(new Sale, []),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('A missing Phase 2 module allowed a fiscal transaction path.');
            } catch (\App\Exceptions\SaleValidationException $exception) {
                self::assertStringContainsString('missing or disabled', $exception->getMessage());
            }
        }
        try {
            $bridge->assertStorefrontCheckoutAvailable();
            self::fail('A missing Phase 2 module allowed storefront checkout.');
        } catch (\App\Exceptions\ZatcaPhase2WorkflowUnavailable $exception) {
            self::assertStringContainsString('ZATCA Phase 2', $exception->getMessage());
        }
        self::assertSame($before, [Sale::count(), Returns::count(), \App\Models\Payment::count(), JournalEntry::count()]);

        DB::table('general_settings')->orderByDesc('id')->limit(1)->update(['zatca_mode' => 'phase1']);
        $bridge->assertConfiguredPhase2ModuleAvailable();
        self::assertTrue(true);
        Http::assertNothingSent();
    }

    public function test_phase2_repair_sync_blocks_before_sale_or_journal_write(): void
    {
        $this->configurePhase2ForEntryGuard();
        $before = [Sale::count(), Product_Sale::count(), JournalEntry::count()];

        try {
            (new \Modules\Repair\Entities\ServiceJob)->syncToSale();
            self::fail('Phase 2 Repair sync should be rejected before writing.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('ZATCA Phase 2', $exception->getMessage());
        }

        self::assertSame($before, [Sale::count(), Product_Sale::count(), JournalEntry::count()]);
        Http::assertNothingSent();
    }

    public function test_phase2_sale_exchange_blocks_form_post_and_domain_before_writes(): void
    {
        $this->configurePhase2ForEntryGuard();
        cache()->put('general_setting', DB::table('general_settings')->orderByDesc('id')->first());
        $before = [Sale::count(), \App\Models\SaleExchange::count(),
            \App\Models\ProductExchange::count(), \App\Models\Payment::count(), JournalEntry::count()];

        $this->get(route('exchange.create'))->assertRedirect('/exchange')
            ->assertSessionHas('not_permitted', fn ($message) => str_contains((string) $message, 'ZATCA Phase 2'));
        $this->from('/exchange/create')->post(route('exchange.store'), [])
            ->assertRedirect('/exchange/create')
            ->assertSessionHas('not_permitted', fn ($message) => str_contains((string) $message, 'ZATCA Phase 2'));

        try {
            app(\App\Services\Domain\ExchangeDomainService::class)->createExchange([]);
            self::fail('Direct Phase 2 exchange service call bypassed the fiscal guard.');
        } catch (\App\Exceptions\ZatcaPhase2WorkflowUnavailable $exception) {
            self::assertStringContainsString('ZATCA Phase 2', $exception->getMessage());
        }

        self::assertSame($before, [Sale::count(), \App\Models\SaleExchange::count(),
            \App\Models\ProductExchange::count(), \App\Models\Payment::count(), JournalEntry::count()]);
        Http::assertNothingSent();
    }

    public function test_sale_deletion_guard_rechecks_fiscal_lock_inside_transaction(): void
    {
        [$sale] = $this->plannedSale();
        // A saved fiscal pricing plan remains source-locked after the global
        // mode is changed; the ordinary Delete controller cannot be bypassed
        // by a direct service call.
        try {
            DB::transaction(fn () => app(\App\Services\SaleDeletionGuard::class)->lockAndValidate($sale->id));
            self::fail('A saved fiscal sale passed the locked deletion guard.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertStringContainsString('credit note', $exception->getMessage());
        }
        self::assertNotNull($sale->fresh());
        self::assertNull($sale->fresh()->deleted_at);

        $this->configurePhase2ForEntryGuard();
        $ordinary = Sale::create(['reference_no' => uniqid('PHASE2-DELETE-'), 'user_id' => auth()->id(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'biller_id' => 1, 'currency_id' => $this->currency->id, 'exchange_rate' => 1,
            'item' => 0, 'total_qty' => 0, 'total_discount' => 0, 'total_tax' => 0,
            'total_price' => 0, 'grand_total' => 0, 'paid_amount' => 0,
            'sale_status' => 1, 'payment_status' => 1]);
        try {
            DB::transaction(fn () => app(\App\Services\SaleDeletionGuard::class)->lockAndValidate($ordinary->id));
            self::fail('A Phase 2 completed sale passed the locked deletion guard.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertStringContainsString('credit note', $exception->getMessage());
        }
        self::assertNotNull($ordinary->fresh());
        Http::assertNothingSent();
    }

    public function test_historical_fiscal_sale_cannot_be_voided_or_deleted_after_mode_change_without_module(): void
    {
        [$sale, $document] = $this->originalForStoredReturns(true);
        // Exercise the durable document lock alone, not the pricing-plan lock.
        DB::table('zatca_sale_pricing_plans')->where('sale_id', $sale->id)->delete();
        $this->configurePhase2ForEntryGuard();
        auth()->user()->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('sales-delete', 'web'));
        $bridge = new class extends ZatcaIntegrationService {
            public function moduleIsAvailable(): bool { return false; }
        };
        $this->app->instance(ZatcaIntegrationService::class, $bridge);
        $state = fn () => [
            $sale->fresh()->getAttributes(),
            Product_Sale::where('sale_id', $sale->id)->firstOrFail()->getAttributes(),
            \App\Models\Product_Warehouse::where('warehouse_id', $sale->warehouse_id)->get()->toArray(),
            \App\Models\Product::findOrFail(Product_Sale::where('sale_id', $sale->id)->value('product_id'))->getAttributes(),
            $document->fresh()->getAttributes(),
            \App\Models\Payment::count(), JournalEntry::count(), \App\Models\ActivityLog::count(),
        ];
        $before = $state();
        foreach (['phase1', 'disabled'] as $mode) {
            DB::table('general_settings')->update(['zatca_mode' => $mode, 'is_zatca' => $mode === 'phase1']);
            self::assertFalse($bridge->isPhase2Configured());
            self::assertFalse($bridge->moduleIsAvailable());
            self::assertTrue($bridge->isSourceLocked('sale', $sale->id));
            foreach ([
                fn () => app(\App\Services\SaleVoidService::class)->void($sale->id, auth()->user(), 'Test historical fiscal guard'),
                fn () => DB::transaction(fn () => app(\App\Services\SaleDeletionGuard::class)->lockAndValidate($sale->id)),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('A historical fiscal sale bypassed the credit-note requirement.');
                } catch (\Illuminate\Validation\ValidationException $exception) {
                    self::assertStringContainsString('credit note', $exception->getMessage());
                }
                self::assertSame($before, $state());
            }
        }
        Http::assertNothingSent();
    }

    public function test_historical_fiscal_exchange_is_blocked_by_header_or_return_line_without_module(): void
    {
        [$sale, $document] = $this->originalForStoredReturns(true);
        DB::table('zatca_sale_pricing_plans')->where('sale_id', $sale->id)->delete();
        $this->configurePhase2ForEntryGuard();
        DB::table('general_settings')->update(['zatca_mode' => 'disabled', 'is_zatca' => false]);
        $this->app->instance(ZatcaIntegrationService::class, new class extends ZatcaIntegrationService {
            public function moduleIsAvailable(): bool { return false; }
        });
        $line = Product_Sale::where('sale_id', $sale->id)->firstOrFail();
        $state = fn () => [$sale->fresh()->getAttributes(), $document->fresh()->getAttributes(),
            $line->fresh()->getAttributes(), \App\Models\Product::findOrFail($line->product_id)->getAttributes(),
            \App\Models\Product_Warehouse::where('warehouse_id', $sale->warehouse_id)->get()->toArray(),
            \App\Models\SaleExchange::count(), \App\Models\ProductExchange::count(),
            \App\Models\Payment::count(), JournalEntry::count()];
        $before = $state();
        foreach ([['sale_id' => $sale->id], ['product_sale_id' => [$line->id]]] as $source) {
            // Simulate a visibility scope hiding this sale. Safety checks must
            // still reject a forged link to a fiscal source, not silently skip it.
            Sale::addGlobalScope('zatca_test_hidden_source', fn ($query) => $query->whereRaw('1 = 0'));
            try {
                app(\App\Services\Domain\ExchangeDomainService::class)->createExchange($source + [
                    'customer_id' => $sale->customer_id, 'warehouse_id' => $sale->warehouse_id,
                    'reference_no' => uniqid('BLOCKED-HISTORICAL-EXCHANGE-'),
                    'product_id' => [$line->product_id], 'qty' => [1], 'type' => ['return'],
                ]);
                self::fail('Historical fiscal exchange must require a credit note.');
            } catch (\App\Exceptions\ZatcaPhase2WorkflowUnavailable $exception) {
                self::assertStringContainsString('Sale Return', $exception->getMessage());
            } finally {
                Sale::clearBootedModels();
            }
            self::assertSame($before, $state());
        }
        Http::assertNothingSent();
    }

    public function test_phase2_repair_unavailable_exception_renders_clear_422(): void
    {
        $before = [Sale::count(), Product_Sale::count(), JournalEntry::count()];
        $request = \Illuminate\Http\Request::create('/repair/service/1/update-charges', 'POST');
        $request->headers->set('Accept', 'application/json');
        $response = app(\App\Exceptions\Handler::class)->render($request,
            new \App\Exceptions\ZatcaPhase2WorkflowUnavailable('Repair sale sync is not yet available in ZATCA Phase 2. No SalePro sale was created or updated.'));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['success' => false,
            'message' => 'Repair sale sync is not yet available in ZATCA Phase 2. No SalePro sale was created or updated.'],
            json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($before, [Sale::count(), Product_Sale::count(), JournalEntry::count()]);
        Http::assertNothingSent();
    }

    public function test_future_fractional_return_consent_binds_exact_plan_sale_and_user(): void
    {
        [$sale] = $this->plannedSale();
        $consent = new \Modules\ZatcaIntegrationKsa\Services\ZatcaReturnRoundingConsent;
        $plan = ['version' => 5, 'rounding_adjustments' => [[
            'source_line_id' => '1', 'ideal_gross' => '46.58', 'gross' => '46.59',
            'rounding_adjustment' => '0.01',
        ]], 'totals' => ['grand_total' => '46.59']];
        $token = $consent->issue($sale, $plan)['token'];
        $consent->verify($sale, $plan, $token);
        self::assertTrue(true);
        foreach ([[], ['zatca_rounding_consent' => '1'], ['zatca_rounding_consent' => '1', 'zatca_rounding_token' => 'forged']] as $data) {
            try { $consent->verifySubmission($sale, $plan, $data); self::fail('Rounded return lacked accepted, bound consent.'); }
            catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
        $consent->verifySubmission($sale, $plan, ['zatca_rounding_consent' => '1', 'zatca_rounding_token' => $token]);
        self::assertTrue(true);
        $consent->verifySubmission($sale, ['version' => 4], []);
        self::assertTrue(true);

        foreach ([$plan + ['extra' => 'tampered'],
            array_replace_recursive($plan, ['totals' => ['grand_total' => '46.58']])] as $changed) {
            try { $consent->verify($sale, $changed, $token); self::fail('Altered rounded credit was accepted.'); }
            catch (\InvalidArgumentException $exception) { self::assertStringContainsString('Review and accept', $exception->getMessage()); }
        }
        try { $consent->verify($sale, $plan, 'forged'); self::fail('Forged consent was accepted.'); }
        catch (\InvalidArgumentException) { self::assertTrue(true); }
        $otherSale = clone $sale;
        $otherSale->id = $sale->id + 1;
        try { $consent->verify($otherSale, $plan, $token); self::fail('Consent for another sale was accepted.'); }
        catch (\InvalidArgumentException) { self::assertTrue(true); }
        auth()->logout();
        try { $consent->verify($sale, $plan, $token); self::fail('Consent for another user was accepted.'); }
        catch (\InvalidArgumentException) { self::assertTrue(true); }
        Http::assertNothingSent();
    }

    public function test_phase2_legacy_draft_finalization_blocks_before_any_sale_or_stock_write(): void
    {
        [, $product] = $this->adjustedHttpCheckoutFixture(0);
        $draft = Sale::create(['reference_no' => uniqid('PHASE2-DRAFT-'), 'user_id' => auth()->id(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'biller_id' => 1, 'currency_id' => $this->currency->id, 'exchange_rate' => 1,
            'item' => 0, 'total_qty' => 0, 'total_discount' => 0, 'total_tax' => 0,
            'total_price' => 0, 'grand_total' => 0, 'sale_status' => 3, 'payment_status' => 1]);
        $before = [Sale::count(), Product_Sale::count(), JournalEntry::count(),
            DB::table('zatca_sale_pricing_plans')->count()];
        $stock = $product->fresh()->qty;
        $this->from('/sales/'.$draft->id.'/edit')->put('/sales/'.$draft->id, ['sale_status' => 1])
            ->assertRedirect('/sales/'.$draft->id.'/edit')
            ->assertSessionHas('not_permitted', function ($message): bool {
                return str_contains((string) $message, 'ZATCA Phase 2');
            });
        self::assertEquals(3, $draft->fresh()->sale_status);
        self::assertSame($before, [Sale::count(), Product_Sale::count(), JournalEntry::count(),
            DB::table('zatca_sale_pricing_plans')->count()]);
        self::assertEquals($stock, $product->fresh()->qty);
        Http::assertNothingSent();
    }

    public function test_phase2_draft_can_be_edited_without_issuing_or_moving_stock(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        $this->configurePhase2ForEntryGuard();
        cache()->put('general_setting', \App\Models\GeneralSetting::latest('id')->first());
        $draft = Sale::create(['reference_no' => uniqid('PHASE2-EDIT-DRAFT-'), 'user_id' => auth()->id(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id,
            'biller_id' => 1, 'currency_id' => $this->currency->id, 'exchange_rate' => 1,
            'item' => 0, 'total_qty' => 0, 'total_discount' => 0, 'total_tax' => 0,
            'total_price' => 0, 'grand_total' => 0, 'sale_status' => 3, 'payment_status' => 1]);
        $stock = $product->fresh()->qty;
        $before = [\App\Models\Payment::count(), JournalEntry::count(), ZatcaDocument::count(),
            DB::table('zatca_sale_pricing_plans')->count()];
        $data = array_replace($data, [
            'reference_no' => $draft->reference_no, 'sale_status' => 3,
            'order_discount' => 0, 'order_discount_value' => 0,
            'grand_total' => 115, 'paid_amount' => [0], 'payment_status' => 1,
            'tax_rate' => [15], 'tax' => [15], 'subtotal' => [115],
            'product_batch_id' => [null], 'imei_number' => [null],
            'item' => 1, 'total_qty' => 1, 'total_price' => 115, 'total_tax' => 15,
        ]);
        unset($data['zatca_sale_preview']);

        $this->putJson('/sales/'.$draft->id, $data)->assertOk();

        self::assertSame(3, (int) $draft->fresh()->sale_status);
        self::assertEquals(1, Product_Sale::where('sale_id', $draft->id)->sole()->qty);
        self::assertEquals($stock, $product->fresh()->qty);
        self::assertSame($before, [\App\Models\Payment::count(), JournalEntry::count(), ZatcaDocument::count(),
            DB::table('zatca_sale_pricing_plans')->count()]);
        Http::assertNothingSent();
    }

    public function test_adjusted_checkout_persists_discount_vat_plan_stock_and_tax_split_journal(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        self::assertEquals(103.50, $sale->grand_total);
        self::assertEquals(13.50, $sale->total_tax);
        self::assertEquals(115, $sale->total_price);
        self::assertEquals(9, $product->fresh()->qty);
        $plan = (new ZatcaPricingPlanStore)->load($sale);
        self::assertSame('11.50', $plan['inputs']['order_discount']);
        self::assertSame((string) Product_Sale::where('sale_id', $sale->id)->sole()->id, $plan['original_lines'][0]['source_line_id']);
        (new ZatcaPricingPlanStore)->assertMatchesSale($sale, $plan);
        self::assertSame(['gross' => '103.5000', 'tax' => '13.5000', 'revenue' => '90.0000'],
            array_intersect_key(app(TaxAccountingComponentService::class)->sale($sale), array_flip(['gross', 'tax', 'revenue'])));
        self::assertSame('tax_split_v2', JournalEntry::where('source_type', Sale::class)->where('source_id', $sale->id)->sole()->accounting_policy_version);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame(2, $snapshot['schema_version']);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        $document = new ZatcaDocument(['document_type' => 'invoice', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => $sale->reference_no,
            'icv' => 2, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))->invoke(new CorecaveZatcaEngine, $document, $egs);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
        self::assertSame('13.50', $amounts['vat_total']);
        self::assertSame('103.50', $amounts['tax_inclusive_amount']);
    }

    public function test_adjusted_checkout_cash_payment_and_replay_use_the_same_payable(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture(true);
        $service = app(\App\Services\Domain\SaleDomainService::class);
        $sale = $service->createSale($data);
        $replay = $service->createSale($data);
        self::assertSame($sale->id, $replay->id);
        self::assertEquals(103.50, $sale->paid_amount);
        self::assertEquals(4, $sale->payment_status);
        self::assertEquals(9, $product->fresh()->qty);
        $payment = \App\Models\Payment::where('sale_id', $sale->id)->sole();
        self::assertEquals(103.50, $payment->amount);
        self::assertSame(1, JournalEntry::where('source_type', \App\Models\Payment::class)->where('source_id', $payment->id)->count());
        self::assertSame(1, $this->journals($sale));
    }

    public function test_adjusted_checkout_failure_or_skipped_payment_journal_rolls_back_every_effect(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture(true);
        $counts = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()];
        foreach ([\App\Services\AccountingResult::failed('Injected payment failure'), \App\Services\AccountingResult::skippedPreActivation()] as $result) {
            $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
            $accounting->shouldReceive('recordPayment')->once()->andReturn($result);
            $service = new \App\Services\Domain\SaleDomainService(accountingService: $accounting);
            try { $service->createSale($data); self::fail('Unposted fiscal payment must fail.'); }
            catch (\App\Exceptions\SaleValidationException $exception) { self::assertStringContainsString('payment accounting', $exception->getMessage()); }
            self::assertSame($counts, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()]);
            self::assertEquals(10, $product->fresh()->qty);
        }
    }

    public function test_adjusted_checkout_late_sale_journal_failure_rolls_back_posted_cash_payment(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture(true);
        $counts = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()];
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSale')->once()->andReturn(\App\Services\AccountingResult::failed('Injected late sale failure'));
        try { (new \App\Services\Domain\SaleDomainService(accountingService: $accounting))->createSale($data); self::fail('Late failure must abort sale.'); }
        catch (\App\Exceptions\SaleValidationException $exception) { self::assertStringContainsString('sale accounting', $exception->getMessage()); }
        self::assertSame($counts, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()]);
        self::assertEquals(10, $product->fresh()->qty);
    }

    public function test_adjusted_checkout_gate_and_unsupported_inputs_fail_before_stock_or_sale_writes(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        $before = Sale::count();
        config(['zatcaintegrationksa.adjusted_sales_enabled' => false]);
        try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Closed gate must reject.'); }
        catch (\App\Exceptions\SaleValidationException $exception) { self::assertStringContainsString('awaiting release', $exception->getMessage()); }
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true]);
        foreach ([['shipping_cost' => '1'], ['coupon_discount' => '1'], ['coupon_id' => 1], ['order_tax_rate' => 15],
            ['paid_amount' => '-1'], ['paid_amount' => '115'], ['paid_amount' => '103.501'],
            ['order_discount_value' => 11], ['order_discount' => '-1'], ['order_discount' => '116', 'order_discount_value' => '116', 'order_discount_type' => 'Flat']] as $override) {
            try { app(\App\Services\Domain\SaleDomainService::class)->createSale(array_replace($data, $override)); self::fail('Unsupported input must reject.'); }
            catch (\App\Exceptions\SaleValidationException $exception) { self::assertNotSame('', $exception->getMessage()); }
        }
        self::assertSame($before, Sale::count());
        self::assertEquals(10, $product->fresh()->qty);
    }

    public function test_adjusted_checkout_uses_catalog_tax_and_rejects_inactive_accounting(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        // Posted browser totals and internal plans are not authoritative inputs.
        $data['tax_rate'] = [0];
        $data['total_tax'] = 0;
        $data['grand_total'] = 1;
        $data['_zatca_sale_plan'] = ['forged' => true];
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        self::assertEquals(103.50, $sale->grand_total);
        self::assertEquals(13.50, $sale->total_tax);
        $data['idempotency_key'] = (string) \Illuminate\Support\Str::uuid();
        AccountingConfig::where('id', 1)->update(['enabled' => false]);
        try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Inactive accounting must fail.'); }
        catch (\App\Exceptions\SaleValidationException $exception) { self::assertStringContainsString('tax-split accounting', $exception->getMessage()); }
        self::assertEquals(9, $product->fresh()->qty);
    }

    public function test_adjusted_checkout_flat_inclusive_multi_line_discount_and_partial_payment(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture(true);
        $product->update(['tax_method' => 2, 'price' => 115]);
        foreach (['product_id', 'product_code', 'qty', 'sale_unit', 'discount'] as $field) { $data[$field][] = $data[$field][0]; }
        $data['net_unit_price'] = ['115', '115'];
        $data['order_discount'] = $data['order_discount_value'] = '23.00';
        $data['order_discount_type'] = 'Flat';
        $data['paid_amount'] = ['100.00'];
        $data['payment_status'] = 4;
        $data = $this->withFiscalPreview($data);
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        self::assertEquals(207, $sale->grand_total);
        self::assertEquals(27, $sale->total_tax);
        self::assertEquals(2, $sale->payment_status);
        self::assertEquals(8, $product->fresh()->qty);
        $plan = (new ZatcaPricingPlanStore)->load($sale);
        self::assertCount(2, $plan['original_lines']);
        self::assertSame('23.00', $plan['gross_discount_total']);
        (new ZatcaPricingPlanStore)->assertMatchesSale($sale, $plan);
    }

    private function adjustedHttpCheckoutFixture(int $dispatches): array
    {
        [$data, $product] = $this->adjustedCheckoutFixture(true);
        // Let the server generate reference_no so form uniqueness does not reject replay first.
        unset($data['reference_no']);
        $data['item'] = 1;
        $data['payment_status'] = 4;
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('sales-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        DB::table('general_settings')->insert(['site_title' => 'ZATCA CHECKOUT TEST', 'currency' => $this->currency->id,
            'currency_position' => 'prefix', 'staff_access' => 'all', 'date_format' => 'd-m-Y', 'theme' => 'default.css',
            'is_zatca' => true, 'zatca_mode' => 'phase2', 'without_stock' => 'no', 'decimal' => 2, 'modules' => '']);
        cache()->put('general_setting', \App\Models\GeneralSetting::latest('id')->first());
        $level = DB::transactionLevel();
        $bridge = \Mockery::mock(app(ZatcaIntegrationService::class))->makePartial();
        $bridge->shouldReceive('processSale')->times($dispatches)->andReturnUsing(function (Sale $sale) use ($level) {
            self::assertSame($level, DB::transactionLevel());
            self::assertNotNull((new ZatcaPricingPlanStore)->load($sale));
            self::assertSame(1, $this->journals($sale));
        });
        $this->instance(ZatcaIntegrationService::class, $bridge);
        return [$data, $product];
    }

    public function test_phase_two_server_rejects_marked_browser_offline_replay_before_sale_writes(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $before = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), ZatcaDocument::count()];
        $this->postJson('/sales', array_replace($data, ['zatca_offline_replay' => '1']))
            ->assertUnprocessable()->assertJsonValidationErrors('zatca_offline_replay');
        $ordinary = array_replace($data, ['order_discount' => '0', 'order_discount_value' => '0',
            'grand_total' => '115.00', 'paid_amount' => ['115.00'], 'zatca_offline_replay' => '1']);
        unset($ordinary['zatca_sale_preview']);
        $this->postJson('/sales', $ordinary)
            ->assertUnprocessable()->assertJsonValidationErrors('zatca_offline_replay');
        self::assertSame($before, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), ZatcaDocument::count()]);
        self::assertEquals(10, $product->fresh()->qty);
        app(ZatcaIntegrationService::class)->validateOfflineReplay(['sale_status' => 3, 'zatca_offline_replay' => '1']);
    }

    public function test_http_adjusted_checkout_commits_plan_payment_before_dispatch_and_replays_once(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(1);
        $response = $this->postJson('/sales', $data)->assertOk();
        $sale = Sale::findOrFail($response->json());
        self::assertEquals(103.50, $sale->grand_total);
        self::assertEquals(13.50, $sale->total_tax);
        $replay = $this->postJson('/sales', $data)->assertOk()->assertHeader('X-Idempotent-Replay', 'true');
        self::assertSame($response->json(), $replay->json());
        self::assertEquals(9, $product->fresh()->qty);
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
    }

    private function chargedHttpReturnFixture(int $submissions = 1): array
    {
        [$sale, $payload, $line] = $this->httpReturnFixture($submissions, charges: ['shipping_cost' => [
            'gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15']]);
        $payload['zatca_charge_refunds']['shipping_cost'] = '5.75';
        $preview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $payload)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->json();
        $payload['grand_total'] = $preview['totals']['grand_total'];
        $payload['total_tax'] = $preview['totals']['vat_total'];
        self::assertSame('57.50', $payload['grand_total']);
        self::assertSame('7.50', $payload['total_tax']);
        return [$sale, $payload, $line];
    }

    public function test_http_charged_return_form_preview_cash_refund_save_and_replay(): void
    {
        [$sale, $payload, $line] = $this->chargedHttpReturnFixture();
        $this->get('/return-sale/create?'.http_build_query(['reference_no' => $sale->reference_no]))->assertOk()
            ->assertSee('Original invoice charge refunds')->assertSee('name="zatca_charge_refunds[shipping_cost]"', false);
        $account = $this->collectSyntheticPayment($sale);
        $payload = array_replace($payload, ['refund' => 'on', 'refund_amount' => '57.50', 'paying_method' => 'Cash', 'account_id' => $account->id,
            'zatca_rounding_token' => '']);
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')->assertSessionHas('message');
        $return = Returns::where('sale_id', $sale->id)->sole();
        self::assertEquals(57.50, $return->grand_total);
        self::assertEquals(7.50, $return->total_tax);
        self::assertEquals(57.50, \App\Models\Payment::where('return_id', $return->id)->sole()->amount);
        self::assertSame(2, (new ZatcaReturnPlanStore)->load($return)['version']);
        self::assertSame(3, (new ZatcaSaleSnapshotFactory)->makeReturn($return)['schema_version']);
        $this->post('/return-sale', array_replace($payload, ['zatca_rounding_token' => 'synthetic-expiring-proof-2']))
            ->assertRedirect('/return-sale')->assertSessionHas('message');
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(1, \App\Models\Payment::where('return_id', $return->id)->count());
        self::assertEquals(0.5, $line->fresh()->return_qty);
        self::assertEquals(10.5, \App\Models\Product::findOrFail($line->product_id)->qty);
        $payload['zatca_charge_refunds']['shipping_cost'] = '0.00';
        $this->postJson('/return-sale', $payload)->assertUnprocessable();
    }

    public function test_http_charged_return_rejects_stale_or_invalid_choices_and_disabled_gate_before_writes(): void
    {
        [$sale, $payload, $line] = $this->chargedHttpReturnFixture(0);
        foreach ([['zatca_charge_refunds' => ['shipping_cost' => '11.50']], ['zatca_charge_refunds' => ['service_charge' => '1']],
            ['zatca_charge_refunds' => ['shipping_cost' => '5.751']], ['zatca_charge_refunds' => ['shipping_cost' => '-1']],
            ['zatca_charge_refunds' => ['shipping_cost' => '99']], ['grand_total' => '57.51'], ['total_tax' => '6.75'],
            ['grand_total' => '51.75', '_zatca_submitted_return_totals' => ['grand_total' => '57.50', 'total_tax' => '7.50']]] as $change) {
            $this->postJson('/return-sale', array_replace($payload, $change))->assertUnprocessable();
        }
        $missing = $payload;
        unset($missing['zatca_charge_refunds']);
        $this->postJson('/return-sale', $missing)->assertUnprocessable();
        config(['zatcaintegrationksa.adjusted_charge_returns_enabled' => false]);
        $this->postJson('/return-sale', $payload)->assertUnprocessable()->assertJsonValidationErrors('zatca_return');
        $this->postJson(route('zatca.ksa.returns.preview', $sale->id), $payload)->assertUnprocessable();
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_requests')->where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        self::assertEquals(0, $line->fresh()->return_qty);
    }

    public function test_http_charged_return_rolls_back_earlier_refund_and_stock_if_credit_journal_fails(): void
    {
        [$sale, $payload, $line] = $this->chargedHttpReturnFixture(0);
        $account = $this->collectSyntheticPayment($sale);
        $before = JournalEntry::count();
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSaleReturn')->once()->andReturn(\App\Services\AccountingResult::failed('Injected charged credit failure'));
        $this->instance(AccountingService::class, $accounting);
        $payload = array_replace($payload, ['refund' => 'on', 'refund_amount' => '57.50', 'paying_method' => 'Cash', 'account_id' => $account->id]);
        $this->from('/return-sale/create')->post('/return-sale', $payload)->assertRedirect('/return-sale/create')->assertSessionHas('not_permitted');
        self::assertSame($before, JournalEntry::count());
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_requests')->where('sale_id', $sale->id)->count());
        self::assertEquals(0, $line->fresh()->return_qty);
        self::assertEquals(10, \App\Models\Product::findOrFail($line->product_id)->qty);
    }

    public function test_charged_return_domain_uses_frozen_service_tax_and_persists_full_credit(): void
    {
        [$sale, $input, $line] = $this->workflowFixture(charges: ['service_charge' => [
            'gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15']]);
        config(['zatcaintegrationksa.adjusted_charge_returns_enabled' => true]);
        $input['qty'] = ['1'];
        $input['zatca_charge_refunds'] = ['service_charge' => '11.50'];
        $data = $this->previewData($sale, $input);
        self::assertSame('115.00', $data['grand_total']);
        self::assertSame('15.00', $data['total_tax']);
        $domain = app(\App\Services\Domain\ReturnDomainService::class);
        $return = $domain->createReturn($data);
        self::assertSame($return->id, $domain->createReturn($data)->id);
        self::assertSame('11.50', (new ZatcaReturnPlanStore)->load($return)['plan']['totals']['service_charge']);
        self::assertEquals(4, $sale->fresh()->sale_status);
        self::assertEquals(1, $line->fresh()->return_qty);
        self::assertEquals(11, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertSame(3, (new ZatcaSaleSnapshotFactory)->makeReturn($return)['schema_version']);
    }

    public function test_http_adjusted_checkout_keeps_closed_gate_and_validation_errors_non_mutating(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $before = Sale::count();
        config(['zatcaintegrationksa.adjusted_sales_enabled' => false]);
        $this->postJson('/sales', $data)->assertUnprocessable();
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true]);
        $this->postJson('/sales', array_replace($data, ['shipping_cost' => '10']))->assertUnprocessable();
        self::assertSame($before, Sale::count());
        self::assertEquals(10, $product->fresh()->qty);
    }

    public function test_http_adjusted_checkout_without_sale_permission_cannot_change_stock_or_financial_records(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $counts = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()];
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->revokePermissionTo('sales-add');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->postJson('/sales', $data)->assertForbidden();
        self::assertSame($counts, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()]);
        self::assertEquals(10, $product->fresh()->qty);
        auth()->logout();
        $this->postJson('/sales', $data)->assertUnauthorized();
    }

    public function test_sale_preview_endpoint_is_read_only_and_its_token_allows_the_reviewed_sale(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(1);
        unset($data['zatca_sale_preview']);
        $counts = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()];
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk()->json();
        $html = view('backend.sale.partials.zatca_preview')->render();
        self::assertStringContainsString('Review ZATCA totals', $html);
        self::assertStringContainsString('name="zatca_sale_preview"', $html);
        self::assertSame(['subtotal' => '115.00', 'discount' => '11.50', 'vat' => '13.50', 'payable' => '103.50', 'charges' => '0.00'], $preview['totals']);
        self::assertSame(['token', 'expires_at', 'totals'], array_keys($preview));
        self::assertSame($counts, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()]);
        self::assertEquals(10, $product->fresh()->qty);
        $data['zatca_sale_preview'] = $preview['token'];
        $this->postJson('/sales', $data)->assertOk();
        self::assertEquals(9, $product->fresh()->qty);
    }

    public function test_ordinary_phase2_foreign_currency_fails_at_preview_and_save_before_writes(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $data['order_discount'] = $data['order_discount_value'] = '0';
        $data['grand_total'] = $data['paid_amount'][0] = '115.00';
        unset($data['zatca_sale_preview']);
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk()->json();
        $foreign = Currency::create(['name' => 'Foreign test currency', 'code' => 'USD',
            'symbol' => '$', 'exchange_rate' => 1, 'is_active' => true]);
        $data['currency_id'] = $foreign->id;
        $data['zatca_sale_preview'] = $preview['token'];
        $before = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), ZatcaDocument::count()];
        $this->postJson(route('zatca.ksa.sales.preview'), $data)
            ->assertUnprocessable()->assertJsonValidationErrors('currency_id');
        $this->postJson('/sales', $data)
            ->assertUnprocessable()->assertJsonValidationErrors('currency_id');
        self::assertSame($before, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), ZatcaDocument::count()]);
        self::assertEquals(10, $product->fresh()->qty);
    }

    public function test_sale_preview_missing_tampered_expired_or_changed_sale_tokens_cannot_save(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $data['order_discount_type'] = 'Flat';
        $data['order_discount_value'] = '11.50';
        $data = $this->withFiscalPreview($data);
        $before = Sale::count();
        foreach (['', 'not-a-valid-preview'] as $token) {
            $this->postJson('/sales', array_replace($data, ['zatca_sale_preview' => $token]))->assertUnprocessable();
        }
        $this->postJson('/sales', array_replace($data, ['idempotency_key' => (string) \Illuminate\Support\Str::uuid()]))
            ->assertUnprocessable()->assertJsonValidationErrors('zatca_sale_preview');
        $this->postJson('/sales', array_replace($data, ['qty' => ['2']]))->assertUnprocessable();
        // A changed catalog rate must require another preview even without a changed request.
        $tax = \App\Models\Tax::findOrFail($product->tax_id);
        $tax->update(['rate' => 10]);
        $this->postJson('/sales', $data)->assertUnprocessable();
        $tax->update(['rate' => 15]);
        $originalUser = auth()->user();
        $this->actingAs($this->createIsolatedAdminUser());
        $this->postJson('/sales', $data)->assertUnprocessable();
        $this->actingAs($originalUser);
        $this->travel(11)->minutes();
        try { $this->postJson('/sales', $data)->assertUnprocessable(); }
        finally { $this->travelBack(); }
        self::assertSame($before, Sale::count());
        self::assertEquals(10, $product->fresh()->qty);
    }

    public function test_sale_preview_permission_warehouse_and_disabled_gate_are_enforced(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $route = route('zatca.ksa.sales.preview');
        config(['zatcaintegrationksa.adjusted_sales_enabled' => false]);
        $this->postJson($route, $data)->assertUnprocessable();
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true]);
        $role = \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id);
        $role->revokePermissionTo('sales-add');
        $this->postJson($route, $data)->assertForbidden();
        $role->givePermissionTo('sales-add');
        $other = Warehouse::create(['name' => 'OTHER PREVIEW WAREHOUSE', 'address' => 'Test', 'is_active' => true]);
        $roleId = max(6, (int) DB::table('roles')->max('id') + 1);
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'Scoped Sale Preview', 'guard_name' => 'web', 'is_active' => true]);
        $scoped = \Spatie\Permission\Models\Role::findOrFail($roleId);
        $scoped->givePermissionTo('sales-add');
        $user = auth()->user();
        $user->forceFill(['role_id' => $roleId, 'warehouse_id' => $other->id])->save();
        $user->syncRoles([$scoped]);
        $this->actingAs($user->fresh());
        $this->postJson($route, $data)->assertForbidden();
        self::assertEquals(10, $product->fresh()->qty);
        auth()->logout();
        $this->postJson($route, $data)->assertUnauthorized();
    }

    public function test_sale_preview_token_rejects_a_different_active_connection_context(): void
    {
        [$data] = $this->adjustedCheckoutFixture();
        $prepared = app(\App\Services\Domain\SaleDomainService::class)->previewFiscalSale($data, auth()->user());
        $prepared = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaAdjustedSaleWorkflow::class)->prepare($prepared, true);
        $default = config('database.default');
        config(['database.connections.zatca_preview_other' => config('database.connections.'.$default), 'database.default' => 'zatca_preview_other']);
        try {
            app(\Modules\ZatcaIntegrationKsa\Services\ZatcaSalePreview::class)->verify($prepared);
            self::fail('Preview must be bound to its active database context.');
        } catch (\App\Exceptions\SaleValidationException $exception) {
            self::assertSame('zatca_sale_preview', $exception->getField());
        } finally { config(['database.default' => $default]); DB::purge('zatca_preview_other'); }
    }

    private function checkoutCoupon(array $attributes = []): \App\Models\Coupon
    {
        return \App\Models\Coupon::create(array_replace(['code' => uniqid('TEST-ONLY-'), 'type' => 'percentage',
            'amount' => 10, 'minimum_amount' => 0, 'quantity' => 1, 'used' => 0, 'expired_date' => now()->toDateString(),
            'user_id' => auth()->id(), 'is_active' => true], $attributes));
    }

    public function test_coupon_only_http_preview_does_not_redeem_and_save_replay_redeems_once(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(1);
        $coupon = $this->checkoutCoupon();
        $data = array_replace($data, ['order_discount' => '0', 'order_discount_value' => '0',
            'coupon_id' => $coupon->id, 'coupon_discount' => '11.50']);
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        self::assertSame('11.50', $preview->json('totals.discount'));
        self::assertSame('13.50', $preview->json('totals.vat'));
        self::assertSame('103.50', $preview->json('totals.payable'));
        self::assertEquals(0, $coupon->fresh()->used);
        self::assertSame(0, DB::table('zatca_sale_coupon_redemptions')->count());
        $data['zatca_sale_preview'] = $preview->json('token');
        $response = $this->postJson('/sales', $data)->assertOk();
        $sale = Sale::findOrFail($response->json());
        self::assertEquals(13.50, $sale->total_tax);
        self::assertEquals(103.50, $sale->grand_total);
        self::assertEquals($coupon->id, $sale->coupon_id);
        self::assertEquals($sale->id, $this->postJson('/sales', $data)->assertOk()->json());
        self::assertEquals(1, $coupon->fresh()->used);
        self::assertSame(1, DB::table('zatca_sale_coupon_redemptions')->count());
        self::assertEquals(9, $product->fresh()->qty);
        self::assertSame(1, $this->journals($sale));
    }

    public function test_order_then_percentage_coupon_flows_through_snapshot_xml_print_and_return_calculation(): void
    {
        [$data] = $this->adjustedCheckoutFixture();
        $coupon = $this->checkoutCoupon();
        $data = $this->withFiscalPreview(array_replace($data, ['coupon_id' => $coupon->id, 'coupon_discount' => '10.35', 'grand_total' => '93.15']));
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        self::assertEquals(93.15, $sale->grand_total);
        self::assertEquals(12.15, $sale->total_tax);
        self::assertSame(['gross' => '93.1500', 'tax' => '12.1500', 'revenue' => '81.0000'],
            array_intersect_key(app(TaxAccountingComponentService::class)->sale($sale), array_flip(['gross', 'tax', 'revenue'])));
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        $document = new ZatcaDocument(['document_type' => 'invoice', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => $sale->reference_no,
            'icv' => 2, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))->invoke(new CorecaveZatcaEngine, $document, $egs);
        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, (new SaleProUblGenerator)->generate($invoice), 'invoice');
        self::assertSame('93.15', $amounts['tax_inclusive_amount']);
        self::assertSame('12.15', $amounts['vat_total']);
        $return = (new ZatcaDiscountedReturnPlan)->calculate($snapshot,
            [['source_line_id' => Product_Sale::where('sale_id', $sale->id)->sole()->id, 'quantity' => '1']], []);
        self::assertSame('93.15', $return['totals']['grand_total']);
        self::assertSame('12.15', $return['totals']['vat_total']);
    }

    public function test_fixed_coupon_uses_remaining_amount_minimum_and_active_database_currency(): void
    {
        [$data] = $this->adjustedHttpCheckoutFixture(0);
        $coupon = $this->checkoutCoupon(['type' => 'fixed', 'amount' => 11.5, 'minimum_amount' => 103.5]);
        $data = array_replace($data, ['coupon_id' => $coupon->id, 'coupon_discount' => '11.50', 'paid_amount' => 0, 'grand_total' => '92.00']);
        // An unrelated shared-cache currency must not alter fiscal coupon conversion.
        cache()->put('general_setting', (object) ['currency' => 999999]);
        $service = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaSaleCoupon::class);
        $selection = $service->prepare($data, '103.50');
        self::assertSame('11.50', $selection['discount']);
        self::assertEquals(0, $coupon->fresh()->used);
        $coupon->update(['minimum_amount' => 103.51]);
        try { $service->prepare($data, '103.50'); self::fail('Minimum applies after order discount.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('minimum', $error->getMessage()); }
        $coupon->update(['minimum_amount' => 103.5]);
        $data['exchange_rate'] = 2;
        try { $service->prepare($data, '103.50'); self::fail('Base currency cannot use a non-unit exchange rate.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('exchange rate', $error->getMessage()); }
        $data['exchange_rate'] = 1;
        cache()->put('general_setting', \App\Models\GeneralSetting::latest('id')->first());
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($this->withFiscalPreview($data));
        self::assertEquals(92, $sale->grand_total);
        self::assertEquals(12, $sale->total_tax);
        self::assertEquals(1, $coupon->fresh()->used);
    }

    public function test_invalid_coupon_eligibility_never_consumes_stock_or_a_redemption(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        $coupon = $this->checkoutCoupon();
        $data = array_replace($data, ['coupon_id' => $coupon->id, 'coupon_discount' => '10.35']);
        $count = Sale::count();
        $original = $coupon->getAttributes();
        foreach ([['is_active' => false], ['used' => 1], ['used' => -1], ['quantity' => 0],
            ['expired_date' => now()->subDay()->toDateString()], ['type' => 'unknown'], ['amount' => 101], ['amount' => 0]] as $change) {
            $coupon->forceFill(array_replace($original, $change))->save();
            try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Invalid coupon must fail.'); }
            catch (\App\Exceptions\SaleValidationException $error) { self::assertNotEmpty($error->getMessage()); }
            self::assertSame($count, Sale::count());
            self::assertSame(0, DB::table('zatca_sale_coupon_redemptions')->count());
            self::assertEquals(10, $product->fresh()->qty);
        }
        $coupon->forceFill($original)->save();
        foreach ([['coupon_discount' => '1'], ['coupon_code' => 'WRONG-CODE'], ['coupon_id' => 999999],
            ['coupon_id' => null], ['coupon_discount' => '-1']] as $change) {
            try { app(\App\Services\Domain\SaleDomainService::class)->createSale(array_replace($data, $change)); self::fail('Forged coupon must fail.'); }
            catch (\App\Exceptions\SaleValidationException $error) { self::assertNotEmpty($error->getMessage()); }
            self::assertSame($count, Sale::count());
            self::assertEquals(0, $coupon->fresh()->used);
            self::assertEquals(10, $product->fresh()->qty);
        }
    }

    public function test_coupon_preview_binds_selection_and_rechecks_capacity_at_save(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        $coupon = $this->checkoutCoupon();
        $other = $this->checkoutCoupon();
        $data = $this->withFiscalPreview(array_replace($data, ['coupon_id' => $coupon->id, 'coupon_discount' => '10.35', 'grand_total' => '93.15']));
        try { app(\App\Services\Domain\SaleDomainService::class)->createSale(array_replace($data, ['coupon_id' => $other->id])); self::fail('Same-price coupon swap requires a new preview.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('preview', $error->getMessage()); }
        $coupon->update(['used' => 1]);
        try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Preview is not a coupon reservation.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('usage limit', $error->getMessage()); }
        self::assertSame(0, DB::table('zatca_sale_coupon_redemptions')->count());
        self::assertEquals(10, $product->fresh()->qty);
        self::assertEquals(0, $other->fresh()->used);
    }

    public function test_coupon_code_resolution_is_unambiguous_and_closed_gate_cannot_be_bypassed(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        $coupon = $this->checkoutCoupon();
        $data = array_replace($data, ['order_discount' => '0', 'order_discount_value' => '0',
            'coupon_code' => $coupon->code, 'coupon_discount' => '11.50', 'grand_total' => '103.50']);
        $data = $this->withFiscalPreview($data);
        $duplicate = $this->checkoutCoupon(['code' => $coupon->code]);
        try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Ambiguous coupon code must fail.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('ambiguous', $error->getMessage()); }
        $duplicate->update(['code' => 'DIFFERENT-TEST-CODE']);
        config(['zatcaintegrationksa.adjusted_sales_enabled' => false]);
        try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Coupon-only sales must respect the gate.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('awaiting release', $error->getMessage()); }
        self::assertEquals(10, $product->fresh()->qty);
        self::assertEquals(0, $coupon->fresh()->used);
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true]);
        $data['_zatca_sale_coupon'] = ['id' => $duplicate->id, 'discount' => '0.01'];
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        self::assertEquals($coupon->id, $sale->coupon_id);
        self::assertEquals(1, $coupon->fresh()->used);
        self::assertEquals(0, $duplicate->fresh()->used);
    }

    public function test_fixed_coupon_converts_base_amount_and_minimum_with_the_same_rate(): void
    {
        [$data] = $this->adjustedHttpCheckoutFixture(0);
        $base = Currency::create(['name' => 'TEST BASE ONLY', 'code' => 'USD', 'symbol' => 'USD', 'exchange_rate' => 1, 'is_active' => true]);
        \App\Models\GeneralSetting::latest('id')->first()->update(['currency' => $base->id]);
        $coupon = $this->checkoutCoupon(['type' => 'fixed', 'amount' => 5.75, 'minimum_amount' => 51.75]);
        $service = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaSaleCoupon::class);
        $data = array_replace($data, ['coupon_id' => $coupon->id, 'coupon_discount' => '11.50', 'exchange_rate' => '2.00000000']);
        self::assertSame('11.50', $service->prepare($data, '103.50')['discount']);
        try { $service->prepare($data, '103.49'); self::fail('Converted coupon minimum must apply.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('minimum', $error->getMessage()); }
        $coupon->update(['minimum_amount' => 0, 'amount' => 100]);
        $data['coupon_discount'] = '200.00';
        try { $service->prepare($data, '103.50'); self::fail('Coupon cannot exceed the remaining gross amount.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('cannot exceed', $error->getMessage()); }
        self::assertEquals(0, $coupon->fresh()->used);
    }

    public function test_coupon_redemption_rolls_back_with_late_payment_accounting_and_can_retry(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture(true);
        $coupon = $this->checkoutCoupon();
        $data = $this->withFiscalPreview(array_replace($data, ['order_discount' => '0', 'order_discount_value' => '0',
            'coupon_id' => $coupon->id, 'coupon_discount' => '11.50']));
        $counts = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()];
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSale')->once()->andReturn(\App\Services\AccountingResult::failed('Injected late coupon sale failure'));
        try { (new \App\Services\Domain\SaleDomainService(accountingService: $accounting))->createSale($data); self::fail('Late failure must roll back coupon redemption.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('accounting', $error->getMessage()); }
        self::assertSame($counts, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count()]);
        self::assertEquals(0, $coupon->fresh()->used);
        self::assertEquals(10, $product->fresh()->qty);
        self::assertSame(0, DB::table('zatca_sale_coupon_redemptions')->count());
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        $receipt = DB::table('zatca_sale_coupon_redemptions')->where('sale_id', $sale->id)->sole();
        $payload = json_decode($receipt->payload, true, 16, JSON_THROW_ON_ERROR);
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaSaleCoupon::class)->redeem($sale, $payload);
        self::assertEquals(1, $coupon->fresh()->used);
        self::assertSame(1, DB::table('zatca_sale_coupon_redemptions')->count());
        $payload['code'] = 'MODIFIED';
        try { app(\Modules\ZatcaIntegrationKsa\Services\ZatcaSaleCoupon::class)->redeem($sale, $payload); self::fail('Redemption cannot be replaced.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('cannot be replaced', $error->getMessage()); }
    }

    private function chargeMappings(): \App\Models\Tax
    {
        config(['zatcaintegrationksa.adjusted_charges_enabled' => true]);
        $tax = \App\Models\Tax::create(['name' => 'SYNTHETIC CHARGE VAT', 'rate' => 15, 'is_active' => true]);
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaChargeTaxSettings::class)->save([
            'shipping_cost' => $tax->id, 'service_charge' => $tax->id], (int) auth()->id());
        return $tax;
    }

    public function test_charge_only_http_preview_save_payment_and_replay_share_exact_totals(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(1);
        $this->chargeMappings();
        $this->warehouse->forceFill(['pos_type' => 'restaurant'])->save();
        $serviceId = DB::table('services')->insertGetId(['name' => 'SYNTHETIC TAKEAWAY', 'is_active' => true]);
        // Dine-in service ID 1 requires a real table; use a separate take-away fixture.
        if ($serviceId === 1) { $serviceId = DB::table('services')->insertGetId(['name' => 'SYNTHETIC TAKEAWAY 2', 'is_active' => true]); }
        $data = array_replace($data, ['order_discount' => '0', 'order_discount_value' => '0',
            'service_id' => $serviceId, 'shipping_cost' => '11.50', 'service_charge' => '5.75', 'grand_total' => '132.25', 'paid_amount' => ['132.25']]);
        $count = Sale::count();
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        self::assertSame('17.25', $preview->json('totals.charges'));
        self::assertSame('17.25', $preview->json('totals.vat'));
        self::assertSame('132.25', $preview->json('totals.payable'));
        self::assertSame($count, Sale::count());
        self::assertEquals(10, $product->fresh()->qty);
        $data['zatca_sale_preview'] = $preview->json('token');
        $savedResponse = $this->postJson('/sales', $data);
        self::assertSame(200, $savedResponse->status(), $savedResponse->getContent());
        $sale = Sale::findOrFail($savedResponse->json());
        self::assertEquals(132.25, $sale->grand_total);
        self::assertEquals(132.25, $sale->paid_amount);
        self::assertEquals(17.25, $sale->total_tax);
        self::assertEquals(5.75, $sale->service_charge);
        self::assertEquals(132.25, \App\Models\Payment::where('sale_id', $sale->id)->sole()->amount);
        $plan = (new ZatcaPricingPlanStore)->load($sale);
        self::assertSame(2, $plan['version']);
        self::assertSame('15.00', $plan['totals']['charge_total']);
        self::assertSame('115.0000', app(TaxAccountingComponentService::class)->sale($sale)['revenue']);
        self::assertEquals($sale->id, $this->postJson('/sales', $data)->assertOk()->json());
        self::assertEquals(9, $product->fresh()->qty);
        self::assertSame(1, $this->journals($sale));
    }

    public function test_charge_order_and_coupon_snapshot_xml_print_and_frozen_rate_agree(): void
    {
        [$data] = $this->adjustedCheckoutFixture();
        $tax = $this->chargeMappings();
        $coupon = $this->checkoutCoupon();
        $data = $this->withFiscalPreview(array_replace($data, ['shipping_cost' => '11.50',
            'coupon_id' => $coupon->id, 'coupon_discount' => '11.50', 'grand_total' => '103.50']));
        $sale = app(\App\Services\Domain\SaleDomainService::class)->createSale($data);
        self::assertEquals(103.50, $sale->grand_total);
        self::assertEquals(13.50, $sale->total_tax);
        self::assertEquals(1, $coupon->fresh()->used);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        $tax->update(['rate' => 5]);
        self::assertSame($snapshot, (new ZatcaSaleSnapshotFactory)->make($sale));
        $egs = ZatcaEgsUnit::where('warehouse_id', $sale->warehouse_id)->sole();
        $document = new ZatcaDocument(['document_type' => 'invoice', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => $sale->reference_no,
            'icv' => 2, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))->invoke(new CorecaveZatcaEngine, $document, $egs);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
        self::assertSame('103.50', $amounts['tax_inclusive_amount']);
        self::assertSame('10.00', $amounts['charge_total']);
        self::assertSame('20.00', $amounts['allowance_total']);
        $document->id = 999;
        $document->qr_code = base64_encode('PRINT TEST ONLY');
        foreach (['a4', '80mm', '58mm'] as $paper) {
            $html = view('zatcaintegrationksa::fiscal_document', ['document' => $document, 'snapshot' => $snapshot,
                'paper' => $paper, 'amounts' => $amounts, 'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation')])->render();
            self::assertStringContainsString('Shipping charge (excl. VAT, 15.00%)', $html);
            self::assertStringContainsString('+10.00 SAR', $html);
            self::assertStringContainsString('Charges including VAT: 11.50 SAR', $html);
            self::assertStringContainsString('103.50 SAR', $html);
        }
        try { (new ZatcaDiscountedReturnPlan)->calculate($snapshot,
            [['source_line_id' => Product_Sale::where('sale_id', $sale->id)->sole()->id, 'quantity' => '1']]); self::fail('Charge refund must never be guessed.'); }
        catch (\InvalidArgumentException $error) { self::assertStringContainsString('explicit charge refund allocation', $error->getMessage()); }
        $bad = $snapshot;
        $bad['totals']['shipping_cost'] = 0;
        try { (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($bad, 'invoice'); self::fail('Altered charge header must fail.'); }
        catch (\InvalidArgumentException $error) { self::assertStringContainsString('shipping_cost', $error->getMessage()); }
    }

    public function test_charge_gate_missing_inactive_mapping_and_stale_preview_fail_before_sale_effects(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture();
        $data['shipping_cost'] = '11.50';
        $count = Sale::count();
        foreach ([false, true] as $enabled) {
            config(['zatcaintegrationksa.adjusted_charges_enabled' => $enabled]);
            try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Unconfigured charge must fail.'); }
            catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString($enabled ? 'mapping' : 'awaiting release', $error->getMessage()); }
        }
        $tax = $this->chargeMappings();
        $data = $this->withFiscalPreview($data);
        foreach ([['rate' => 5], ['rate' => 0], ['is_active' => false]] as $change) {
            $tax->update(array_replace(['rate' => 15, 'is_active' => true], $change));
            try { app(\App\Services\Domain\SaleDomainService::class)->createSale($data); self::fail('Changed charge tax requires fresh review.'); }
            catch (\App\Exceptions\SaleValidationException $error) { self::assertNotEmpty($error->getMessage()); }
            self::assertSame($count, Sale::count());
            self::assertEquals(10, $product->fresh()->qty);
        }
    }

    public function test_charge_sale_late_journal_failure_rolls_back_stock_payment_and_pricing(): void
    {
        [$data, $product] = $this->adjustedCheckoutFixture(true);
        $this->chargeMappings();
        $data = $this->withFiscalPreview(array_replace($data, ['shipping_cost' => '11.50', 'service_charge' => '5.75',
            'paid_amount' => ['120.75'], 'grand_total' => '120.75']));
        $counts = [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()];
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSale')->once()->andReturn(\App\Services\AccountingResult::failed('Injected late charge sale failure'));
        try { (new \App\Services\Domain\SaleDomainService(accountingService: $accounting))->createSale($data); self::fail('Charge payment must roll back.'); }
        catch (\App\Exceptions\SaleValidationException $error) { self::assertStringContainsString('accounting', $error->getMessage()); }
        self::assertSame($counts, [Sale::count(), \App\Models\Payment::count(), JournalEntry::count(), DB::table('zatca_sale_pricing_plans')->count()]);
        self::assertEquals(10, $product->fresh()->qty);
    }

    public function test_charge_settings_require_permission_confirmation_and_active_standard_tax(): void
    {
        [$data] = $this->adjustedHttpCheckoutFixture(0);
        $tax = \App\Models\Tax::create(['name' => '<script>TEST ONLY</script>', 'rate' => 15, 'is_active' => true]);
        $input = ['shipping_cost' => $tax->id, 'service_charge' => null, 'tax_mapping_confirmed' => 1];
        $url = route('zatca.ksa.settings.charge-taxes');
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('zatca.settings', 'web');
        // The module uses the existing Spatie user permission convention.
        $user = auth()->user();
        // Canonical seeds grant this through Admin too; isolate direct permission
        // revocation so the negative assertion does not retain inherited access.
        foreach ($user->roles as $role) { $role->revokePermissionTo($permission); }
        $user->givePermissionTo($permission);
        $this->putJson($url, array_replace($input, ['tax_mapping_confirmed' => 0]))->assertUnprocessable();
        self::assertSame(0, DB::table('zatca_charge_tax_settings')->count());
        $this->putJson($url, $input)->assertRedirect();
        self::assertEquals($tax->id, DB::table('zatca_charge_tax_settings')->where('source', 'shipping_cost')->value('tax_id'));
        self::assertFalse(config('zatcaintegrationksa.adjusted_charges_enabled'));
        $created = '2026-01-01 00:00:00';
        DB::table('zatca_charge_tax_settings')->where('source', 'shipping_cost')->update(['created_at' => $created]);
        $this->putJson($url, $input)->assertRedirect();
        self::assertSame($created, DB::table('zatca_charge_tax_settings')->where('source', 'shipping_cost')->value('created_at'));
        $tax->update(['rate' => 0]);
        $this->putJson($url, $input)->assertUnprocessable();
        $tax->update(['rate' => 15.123]);
        $this->putJson($url, $input)->assertUnprocessable();
        $tax->update(['rate' => 15]);
        $html = view('zatcaintegrationksa::charge_settings', ['chargeSettingsInstalled' => true,
            'chargeTaxSelections' => ['shipping_cost' => $tax->id], 'chargeTaxOptions' => collect([$tax])])->render();
        self::assertStringContainsString('Save charge tax mapping', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>TEST ONLY', $html);
        $user->revokePermissionTo($permission);
        $this->putJson($url, $input)->assertForbidden();
        auth()->logout();
        $this->putJson($url, $input)->assertUnauthorized();
    }

    public function test_category_settings_require_permission_confirmation_and_matching_tax(): void
    {
        $this->adjustedHttpCheckoutFixture(0);
        $tax = \App\Models\Tax::create(['name' => 'Synthetic export only', 'rate' => 0, 'is_active' => true]);
        $input = ['tax_id' => $tax->id, 'category' => 'Z', 'reason_code' => 'VATEX-SA-32',
            'reason_text' => 'Synthetic export fixture', 'tax_category_confirmed' => 1];
        $url = route('zatca.ksa.settings.tax-categories');
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('zatca.settings', 'web');
        $user = auth()->user();
        foreach ($user->roles as $role) { $role->revokePermissionTo($permission); }
        $user->givePermissionTo($permission);
        $this->putJson($url, array_replace($input, ['tax_category_confirmed' => 0]))->assertUnprocessable();
        $this->putJson($url, array_replace($input, ['reason_code' => 'VATEX-SA-29']))->assertUnprocessable();
        $this->putJson($url, array_replace($input, ['reason_text' => null]))->assertUnprocessable();
        self::assertSame(0, DB::table('zatca_tax_category_mappings')->count());
        $counts = [Sale::count(), ZatcaDocument::count(), JournalEntry::count()];
        $this->putJson($url, $input + ['production_enabled' => 1, 'rate' => 15])->assertRedirect();
        $mapping = DB::table('zatca_tax_category_mappings')->where('tax_id', $tax->id)->sole();
        self::assertSame('Z', $mapping->category);
        self::assertEquals($user->id, $mapping->updated_by);
        self::assertEquals(0, $tax->fresh()->rate);
        self::assertSame($counts, [Sale::count(), ZatcaDocument::count(), JournalEntry::count()]);
        self::assertFalse(config('zatcaintegrationksa.production_enabled'));
        self::assertFalse(config('zatcaintegrationksa.adjusted_charges_enabled'));
        $created = '2026-01-01 00:00:00';
        DB::table('zatca_tax_category_mappings')->where('tax_id', $tax->id)->update(['created_at' => $created]);
        $this->putJson($url, array_replace($input, ['reason_text' => 'Updated verified description']))->assertRedirect();
        self::assertSame($created, DB::table('zatca_tax_category_mappings')->where('tax_id', $tax->id)->value('created_at'));
        $tax->update(['rate' => 15]);
        $this->putJson($url, $input)->assertUnprocessable();
        $tax->update(['rate' => 0, 'is_active' => false]);
        $this->putJson($url, $input)->assertUnprocessable();
        $user->revokePermissionTo($permission);
        $this->putJson($url, $input)->assertForbidden();
        auth()->logout();
        $this->putJson($url, $input)->assertUnauthorized();
    }

    public function test_category_resolution_revalidates_current_tax_and_does_not_infer_from_rate(): void
    {
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $tax = \App\Models\Tax::create(['name' => 'SYNTHETIC EXEMPT', 'rate' => 0, 'is_active' => true]);
        try { $settings->resolve($tax->id); self::fail('Zero rate is not a category.'); }
        catch (\Illuminate\Validation\ValidationException $error) { self::assertArrayHasKey('tax_category', $error->errors()); }
        $settings->save($tax->id, ['category' => 'E', 'reason_code' => 'VATEX-SA-29', 'reason_text' => 'Synthetic only'], auth()->id());
        $frozen = $settings->resolve($tax->id);
        self::assertSame('E', $frozen['category']);
        $settings->save($tax->id, ['category' => 'O', 'reason_code' => 'VATEX-SA-OOS', 'reason_text' => 'Other synthetic case'], auth()->id());
        self::assertSame('E', $frozen['category']);
        self::assertSame('O', $settings->resolve($tax->id)['category']);
        $tax->update(['rate' => 15]);
        try { $settings->resolve($tax->id); self::fail('Stale zero-rate mapping cannot classify positive VAT.'); }
        catch (\Illuminate\Validation\ValidationException $error) { self::assertArrayHasKey('tax_category', $error->errors()); }
        $settings->save($tax->id, ['category' => 'S'], auth()->id());
        self::assertSame('15.00', $settings->resolve($tax->id)['rate']);
        self::assertNull(DB::table('zatca_tax_category_mappings')->where('tax_id', $tax->id)->value('reason_code'));
        $tax->update(['is_active' => false]);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $settings->resolve($tax->id);
    }

    public function test_category_settings_render_escaped_values_and_missing_migration_notice(): void
    {
        $tax = \App\Models\Tax::create(['name' => '<script>TEST ONLY</script>', 'rate' => 0, 'is_active' => true]);
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $settings->save($tax->id, ['category' => 'O', 'reason_code' => 'VATEX-SA-OOS', 'reason_text' => '</textarea><script>reason</script>'], auth()->id());
        $data = ['taxCategoriesInstalled' => true, 'taxCategorySelections' => $settings->selections(), 'taxCategoryOptions' => collect([$tax])];
        $html = view('zatcaintegrationksa::tax_category_settings', $data)->render();
        self::assertStringContainsString('Save VAT category mapping', $html);
        self::assertStringContainsString('remains blocked', $html);
        self::assertStringContainsString('&lt;script&gt;TEST ONLY', $html);
        self::assertStringContainsString('&lt;/textarea&gt;&lt;script&gt;reason', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('name="_token"', $html);
        $html = view('zatcaintegrationksa::tax_category_settings', array_replace($data, ['taxCategoriesInstalled' => false]))->render();
        self::assertStringContainsString('Install the module tax-category migration', $html);
        self::assertStringNotContainsString('<form', $html);
    }

    public function test_zero_tax_mapping_alone_does_not_bypass_fiscal_checkout_guards(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(0);
        $tax = \App\Models\Tax::create(['name' => 'SYNTHETIC OUTSIDE', 'rate' => 0, 'is_active' => true]);
        (new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings)->save($tax->id,
            ['category' => 'O', 'reason_code' => 'VATEX-SA-OOS', 'reason_text' => 'Not a live supply'], auth()->id());
        $product->update(['tax_id' => $tax->id]);
        $before = [Sale::count(), ZatcaDocument::count(), JournalEntry::count()];
        $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertUnprocessable();
        $this->postJson('/sales', $data)->assertUnprocessable();
        self::assertSame($before, [Sale::count(), ZatcaDocument::count(), JournalEntry::count()]);
        self::assertEquals(10, $product->fresh()->qty);
    }

    public function test_charge_preview_uses_the_same_retail_workflow_normalization_as_save(): void
    {
        [$data, $product] = $this->adjustedHttpCheckoutFixture(1);
        $this->chargeMappings();
        $data = array_replace($data, ['order_discount' => '0', 'order_discount_value' => '0',
            'shipping_cost' => '11.50', 'service_charge' => '5.75', 'service_id' => 999999,
            'grand_total' => '126.50', 'paid_amount' => ['126.50']]);
        $preview = $this->postJson(route('zatca.ksa.sales.preview'), $data)->assertOk();
        // Retail strips restaurant-only data in both paths, including stale fields.
        self::assertSame('11.50', $preview->json('totals.charges'));
        self::assertSame('126.50', $preview->json('totals.payable'));
        $data['zatca_sale_preview'] = $preview->json('token');
        $sale = Sale::findOrFail($this->postJson('/sales', $data)->assertOk()->json());
        // The latest SalePro schema stores an omitted service charge as 0.0000.
        self::assertEquals(0, $sale->service_charge);
        self::assertNull($sale->service_id);
        self::assertEquals(126.50, $sale->grand_total);
        self::assertEquals(9, $product->fresh()->qty);
    }

    public function test_charge_replay_rejects_changed_service_charge_even_with_forged_unchanged_total(): void
    {
        [$data] = $this->adjustedCheckoutFixture();
        $this->chargeMappings();
        $data = $this->withFiscalPreview(array_replace($data, ['service_charge' => '11.50', 'grand_total' => '115.00']));
        $service = app(\App\Services\Domain\SaleDomainService::class);
        $sale = $service->createSale($data);
        self::assertSame($sale->id, $service->createSale($data)->id);
        try { $service->createSale(array_replace($data, ['service_charge' => '23.00'])); self::fail('Changed service charge cannot replay.'); }
        catch (\App\Exceptions\IdempotencyConflictException $error) { self::assertNotEmpty($error->getMessage()); }
        $ordinary = $data;
        unset($ordinary['service_charge']);
        self::assertSame($service->computeCanonicalRequestFingerprint($ordinary),
            $service->computeCanonicalRequestFingerprint(array_replace($ordinary, ['service_charge' => '0.00'])));
    }

    private function previewData(Sale $sale, array $input): array
    {
        return app(\Modules\ZatcaIntegrationKsa\Services\ZatcaReturnPreflight::class)->prepare($sale, $input, true);
    }

    /** Real web routes/middleware, but a spy replaces only external fiscal dispatch. */
    private function httpReturnFixture(int $submissions = 1, string $stockKind = 'standard', array $charges = []): array
    {
        [$sale, $input, $line] = $this->workflowFixture($stockKind, $charges);
        if ($charges !== []) {
            config(['zatcaintegrationksa.adjusted_charge_returns_enabled' => true]);
            $input['zatca_charge_refunds'] = array_fill_keys(array_keys($charges), '0.00');
        }
        // The isolated core/ZATCA schema deliberately has no India GST tables.
        // No Indian-tax original exists in this fixture; test that addon separately.
        if (class_exists(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class)) {
            $this->mock(\Modules\IndiaGST\Services\Calculation\IndiaGstSaleReturnTransactionService::class,
                fn ($mock) => $mock->shouldReceive('recordSaleReturnSnapshot')->andReturnNull());
        }
        DB::table('general_settings')->insert(['site_title' => 'ZATCA HTTP TEST', 'currency' => $this->currency->id,
            'currency_position' => 'prefix', 'staff_access' => 'all', 'date_format' => 'd-m-Y', 'theme' => 'default.css',
            'is_zatca' => true, 'zatca_mode' => 'phase2', 'without_stock' => 'no', 'decimal' => 2, 'modules' => '']);
        cache()->put('general_setting', \App\Models\GeneralSetting::latest('id')->first());
        $this->app->forgetInstance(\Modules\ZatcaIntegrationKsa\Services\ZatcaModeService::class);
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        $level = DB::transactionLevel();
        $bridge = \Mockery::mock(app(ZatcaIntegrationService::class))->makePartial();
        $bridge->shouldReceive('processReturn')->times($submissions)->andReturnUsing(function (Returns $return) use ($level) {
            // The controller's transaction finished; the outer test transaction remains.
            self::assertSame($level, DB::transactionLevel());
            self::assertNotNull((new ZatcaReturnPlanStore)->load($return));
            self::assertTrue(JournalEntry::where('source_type', Returns::class)->where('source_id', $return->id)->exists());
        });
        $this->instance(ZatcaIntegrationService::class, $bridge);
        $preview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), array_replace($input, [
            'product_sale_id' => [$line->id], 'qty' => ['0.5'],
        ]))->assertOk()->json();
        $payload = array_replace($input, ['selected_items' => [$line->id],
            'product_code' => [\App\Models\Product::findOrFail($line->product_id)->code],
            'tax' => [$preview['lines'][0]['vat_amount']], 'tax_rate' => [$preview['lines'][0]['vat_rate']],
            'net_unit_price' => [$preview['lines'][0]['unit_price']], 'subtotal' => [$preview['lines'][0]['line_total']],
            'discount' => ['0.00'], 'total_sale_discount' => '0', 'order_tax_rate' => '0', 'change_sale_status' => 1,
            'grand_total' => $preview['totals']['grand_total'], 'total_tax' => $preview['totals']['vat_total']]);
        return [$sale, $payload, $line];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stockKinds')]
    public function test_http_adjusted_return_preserves_exact_variant_batch_and_serial_stock(string $kind): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture(1, $kind);
        $stock = \App\Models\Product_Warehouse::where('product_id', $line->product_id)->sole();
        $pv = \App\Models\ProductVariant::where('product_id', $line->product_id)->first();
        $batch = \App\Models\ProductBatch::find($line->product_batch_id);
        // Another stock tuple must never receive this return (even with same variant).
        $other = \App\Models\Product_Warehouse::create(['product_id' => $line->product_id, 'warehouse_id' => $sale->warehouse_id,
            'variant_id' => $line->variant_id, 'product_batch_id' => 999999, 'qty' => 20]);
        $payload['product_code'] = [$pv?->item_code ?? $payload['product_code'][0]];
        $payload['product_batch_id'] = [$line->product_batch_id];
        $payload['product_variant_id'] = [$pv?->id];
        $isImei = str_contains($kind, 'imei');
        if ($isImei) {
            $preview = $this->postJson(route('zatca.ksa.returns.preview', $sale->id), ['product_sale_id' => [$line->id], 'qty' => ['1']])->assertOk()->json();
            $payload['qty'] = ['1'];
            foreach (['net_unit_price' => 'unit_price', 'tax' => 'vat_amount', 'tax_rate' => 'vat_rate', 'subtotal' => 'line_total'] as $field => $key) {
                $payload[$field] = [$preview['lines'][0][$key]];
            }
            $payload['imei_number'] = ['SOLD-001'];
        }
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')->assertSessionHas('message');
        $delta = $isImei ? 1 : 0.5;
        self::assertEquals(10 + $delta, $stock->fresh()->qty);
        self::assertEquals(20, $other->fresh()->qty);
        self::assertEquals(10 + $delta, \App\Models\Product::findOrFail($line->product_id)->qty);
        if ($pv) { self::assertEquals(10 + $delta, $pv->fresh()->qty); }
        if ($batch) { self::assertEquals(10 + $delta, $batch->fresh()->qty); }
        $return = Returns::where('sale_id', $sale->id)->sole();
        $returned = ProductReturn::where('return_id', $return->id)->sole();
        self::assertEquals($line->variant_id, $returned->variant_id);
        self::assertEquals($line->product_batch_id, $returned->product_batch_id);
        self::assertEquals($line->sale_unit_id, $returned->sale_unit_id);
        self::assertNotNull((new ZatcaReturnPlanStore)->load($return));
        if ($isImei) {
            self::assertSame('STOCK-001,SOLD-001', $stock->fresh()->imei_number);
            $this->postJson('/return-sale', $payload)->assertRedirect('/return-sale');
            $payload['zatca_request_key'] = (string) \Illuminate\Support\Str::uuid();
            $this->postJson('/return-sale', $payload)->assertUnprocessable();
            self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        }
    }

    public static function stockKinds(): array
    {
        return [['variant'], ['batch'], ['variant-batch'], ['imei'], ['variant-batch-imei']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('stockKinds')]
    public function test_domain_adjusted_return_uses_the_same_locked_stock_and_serial_identity(string $kind): void
    {
        [$sale, $input, $line] = $this->workflowFixture($kind);
        $isImei = str_contains($kind, 'imei');
        $input['qty'] = [$isImei ? '1' : '0.5'];
        if ($isImei) { $input['imei_number'] = ['  SOLD-001  ']; }
        $data = $this->previewData($sale, $input);
        $return = app(\App\Services\Domain\ReturnDomainService::class)->createReturn($data);
        $delta = $isImei ? 1 : 0.5;
        $stock = \App\Models\Product_Warehouse::where('product_id', $line->product_id)->sole();
        self::assertEquals(10 + $delta, $stock->qty);
        self::assertEquals(10 + $delta, \App\Models\Product::findOrFail($line->product_id)->qty);
        if ($line->variant_id) { self::assertEquals(10 + $delta, \App\Models\ProductVariant::where('product_id', $line->product_id)->value('qty')); }
        if ($line->product_batch_id) { self::assertEquals(10 + $delta, \App\Models\ProductBatch::findOrFail($line->product_batch_id)->qty); }
        self::assertNotNull((new ZatcaReturnPlanStore)->load($return));
        if ($isImei) {
            self::assertSame('SOLD-001', ProductReturn::where('return_id', $return->id)->value('imei_number'));
            self::assertSame('STOCK-001,SOLD-001', $stock->imei_number);
        }
    }

    public function test_http_fiscal_stock_rejects_foreign_unit_code_batch_and_ambiguous_stock(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture(0, 'variant-batch');
        $payload['product_code'] = [\App\Models\ProductVariant::where('product_id', $line->product_id)->value('item_code')];
        foreach ([['sale_unit' => ['n/a']], ['product_code' => ['FOREIGN']], ['product_batch_id' => [999999]], ['product_variant_id' => [999999]]] as $override) {
            $this->postJson('/return-sale', array_replace($payload, $override))->assertUnprocessable();
        }
        $stock = \App\Models\Product_Warehouse::where('product_id', $line->product_id)->sole();
        $duplicate = $stock->replicate();
        $duplicate->save();
        $this->postJson('/return-sale', $payload)->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertEquals(10, $stock->fresh()->qty);
        self::assertEquals(10, $duplicate->fresh()->qty);
    }

    public function test_serial_return_ui_and_server_reject_missing_foreign_or_duplicate_serials(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture(0, 'imei');
        $this->get('/return-sale/create?'.http_build_query(['reference_no' => $sale->reference_no]))
            ->assertOk()->assertSee('Returned IMEI / serial numbers')->assertSee('id="return-imei-'.$line->id.'"', false);
        $payload = array_replace($payload, ['qty' => ['1'], 'tax' => ['13.50'], 'subtotal' => ['103.50']]);
        foreach (['', 'FOREIGN', 'SOLD-001,SOLD-001'] as $serials) {
            $this->postJson('/return-sale', array_replace($payload, ['imei_number' => [$serials]]))->assertUnprocessable();
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame('STOCK-001', \App\Models\Product_Warehouse::where('product_id', $line->product_id)->value('imei_number'));
    }

    public function test_combined_serial_variant_batch_changes_rollback_on_late_journal_failure(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture(0, 'variant-batch-imei');
        $pv = \App\Models\ProductVariant::where('product_id', $line->product_id)->sole();
        $payload = array_replace($payload, ['qty' => ['1'], 'tax' => ['13.50'], 'subtotal' => ['103.50'],
            'product_code' => [$pv->item_code], 'imei_number' => ['SOLD-001']]);
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSaleReturn')->once()->andReturn(\App\Services\AccountingResult::failed('Injected serial rollback'));
        $this->instance(AccountingService::class, $accounting);
        $this->from('/return-sale/create')->post('/return-sale', $payload)
            ->assertRedirect('/return-sale/create')->assertSessionHas('not_permitted');
        $stock = \App\Models\Product_Warehouse::where('product_id', $line->product_id)->sole();
        self::assertSame('STOCK-001', $stock->imei_number);
        self::assertEquals(10, $stock->qty);
        self::assertEquals(10, $pv->fresh()->qty);
        self::assertEquals(10, \App\Models\ProductBatch::findOrFail($line->product_batch_id)->qty);
        self::assertEquals(10, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertEquals(0, $line->fresh()->return_qty);
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
    }

    public function test_fiscal_return_rejects_invalid_conversion_then_restores_converted_stock(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture();
        $unit = \App\Models\Unit::findOrFail($line->sale_unit_id);
        $unit->update(['operator' => '/', 'operation_value' => 0]);
        $this->postJson('/return-sale', $payload)->assertUnprocessable()->assertJsonValidationErrors('sale_unit');
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        $unit->update(['operator' => '*', 'operation_value' => 2]);
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')->assertSessionHas('message');
        self::assertEquals(11, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertEquals(11, \App\Models\Product_Warehouse::where('product_id', $line->product_id)->value('qty'));
        self::assertEquals(0.5, ProductReturn::where('product_sale_id', $line->id)->sole()->qty);
    }

    public function test_domain_serial_variant_batch_stock_rolls_back_with_failed_journal(): void
    {
        [$sale, $input, $line] = $this->workflowFixture('variant-batch-imei');
        $input['qty'] = ['1'];
        $input['imei_number'] = ['SOLD-001'];
        $data = $this->previewData($sale, $input);
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSaleReturn')->once()->andReturn(\App\Services\AccountingResult::failed('Injected domain serial rollback'));
        try {
            (new \App\Services\Domain\ReturnDomainService(null, $accounting))->createReturn($data);
            self::fail('Serial return must roll back.');
        } catch (\App\Exceptions\AccountingException $exception) {
            self::assertSame('Injected domain serial rollback', $exception->getMessage());
        }
        $stock = \App\Models\Product_Warehouse::where('product_id', $line->product_id)->sole();
        self::assertSame('STOCK-001', $stock->imei_number);
        self::assertEquals(10, $stock->qty);
        self::assertEquals(10, \App\Models\ProductVariant::where('product_id', $line->product_id)->value('qty'));
        self::assertEquals(10, \App\Models\ProductBatch::findOrFail($line->product_batch_id)->qty);
        self::assertEquals(10, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertEquals(0, $line->fresh()->return_qty);
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
    }

    public function test_http_preview_and_store_persist_matching_credit_and_dispatch_only_after_controller_commit(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture();
        $response = $this->post('/return-sale', $payload);
        $response->assertRedirect('/return-sale')->assertSessionHasNoErrors()->assertSessionHas('message');
        $return = Returns::where('sale_id', $sale->id)->sole();
        self::assertEquals(51.75, $return->grand_total);
        self::assertEquals(6.75, $return->total_tax);
        self::assertSame('posted', $return->accounting_status);
        self::assertEquals(0.5, $line->fresh()->return_qty);
        self::assertEquals(1, $sale->fresh()->sale_status);
        self::assertEquals(10.5, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertSame(1, DB::table('zatca_return_pricing_plans')->where('return_id', $return->id)->count());
    }

    public function test_http_same_request_returns_original_result_without_second_refund_stock_or_dispatch(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture();
        $account = $this->collectSyntheticPayment($sale);
        $payload = array_replace($payload, ['refund' => 'on', 'refund_amount' => '51.75', 'paying_method' => 'Cash', 'account_id' => $account->id]);
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')->assertSessionHas('message');
        $return = Returns::where('sale_id', $sale->id)->sole();
        $journalCount = JournalEntry::count();
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')
            ->assertSessionHas('message', 'This return was already saved. No additional stock change or refund was made.');
        self::assertSame($journalCount, JournalEntry::count());
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(1, \App\Models\Payment::where('return_id', $return->id)->count());
        self::assertEquals(0.5, $line->fresh()->return_qty);
        self::assertEquals(10.5, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertSame(1, DB::table('zatca_return_requests')->where('return_id', $return->id)->count());
        self::assertTrue(app(ZatcaIntegrationService::class)->isSourceLocked('return', $return->id));
        $this->postJson('/return-sale', array_replace($payload, ['refund_amount' => '40.00']))
            ->assertUnprocessable()->assertJsonValidationErrors('zatca_request_key');
    }

    public function test_request_key_is_required_for_fiscal_returns_and_failed_save_releases_it(): void
    {
        [$sale, $payload] = $this->httpReturnFixture();
        $missing = $payload;
        unset($missing['zatca_request_key']);
        $this->postJson('/return-sale', $missing)->assertUnprocessable()->assertJsonValidationErrors('zatca_request_key');
        $this->postJson('/return-sale', array_replace($payload, ['tax' => ['99.00']]))->assertUnprocessable();
        self::assertSame(0, DB::table('zatca_return_requests')->where('sale_id', $sale->id)->count());
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')->assertSessionHas('message');
        self::assertSame(1, DB::table('zatca_return_requests')->where('sale_id', $sale->id)->count());
    }

    public function test_request_key_cannot_be_reused_by_another_user_or_for_another_sale(): void
    {
        [$sale, $payload] = $this->httpReturnFixture();
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale');
        $store = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaReturnRequestStore::class);
        try {
            $store->begin($sale, $payload, auth()->id() + 999);
            self::fail('Another user cannot replay this refund.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('zatca_request_key', $exception->errors());
        }
        $other = $sale->replicate();
        $other->reference_no = uniqid('OTHER-SALE-');
        $other->save();
        try {
            $store->begin($other, array_replace($payload, ['sale_id' => $other->id]), auth()->id());
            self::fail('Another sale cannot reuse the key.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('zatca_request_key', $exception->errors());
        }
        self::assertSame(1, DB::table('zatca_return_requests')->count());
    }

    public function test_domain_same_request_is_idempotent_even_after_quantity_is_fully_returned(): void
    {
        [$sale, $input, $line] = $this->workflowFixture();
        $input['qty'] = ['1'];
        $data = $this->previewData($sale, $input);
        $domain = app(\App\Services\Domain\ReturnDomainService::class);
        $first = $domain->createReturn($data);
        $second = $domain->createReturn($data);
        self::assertSame($first->id, $second->id);
        self::assertEquals(1, $line->fresh()->return_qty);
        self::assertEquals(11, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(1, JournalEntry::where('source_type', Returns::class)->where('source_id', $first->id)->count());
    }

    public function test_committed_incomplete_request_is_not_silently_reexecuted(): void
    {
        [$sale, $payload] = $this->httpReturnFixture(0);
        $store = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaReturnRequestStore::class);
        $store->begin($sale, $payload, auth()->id());
        $this->postJson('/return-sale', $payload)->assertUnprocessable()->assertJsonValidationErrors('zatca_request_key');
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
    }

    public static function recoveryPricingTypes(): array { return ['Discount' => [false], 'Discount and charge' => [true]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('recoveryPricingTypes')]
    public function test_return_recovery_creates_missing_document_once_without_repeating_financial_effects(bool $charged): void
    {
        [$sale, $input, $line] = $this->workflowFixture(charges: $charged ? ['shipping_cost' => [
            'gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15']] : []);
        if ($charged) {
            config(['zatcaintegrationksa.adjusted_charge_returns_enabled' => true]);
            $input['zatca_charge_refunds'] = ['shipping_cost' => '5.75'];
        }
        $data = $this->previewData($sale, $input);
        $return = app(\App\Services\Domain\ReturnDomainService::class)->createReturn($data);
        DB::table('zatca_return_requests')->where('return_id', $return->id)->update(['created_at' => now()->subMinutes(10)]);
        $beforeJournals = JournalEntry::count();
        $documents = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaDocumentService::class);
        $fake = \Mockery::mock($documents)->makePartial();
        // Exercise actual snapshot/document persistence, never sign with synthetic credentials.
        $creationError = null;
        $fake->shouldReceive('createAndSubmitReturn')->once()->andReturnUsing(function ($source) use ($documents, &$creationError) {
            try { return $documents->createForReturn($source); }
            catch (\Throwable $exception) { $creationError = $exception->getMessage(); return null; }
        });
        $this->instance(\Modules\ZatcaIntegrationKsa\Services\ZatcaDocumentService::class, $fake);
        $recovery = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaReturnDispatchRecovery::class);
        $result = $recovery->run(10);
        self::assertNull($creationError, $creationError ?? '');
        self::assertSame(['attempted' => 1, 'documents_created' => 1, 'needs_attention' => 0], $result);
        self::assertSame(['attempted' => 0, 'documents_created' => 0, 'needs_attention' => 0], $recovery->run(10));
        self::assertSame(1, ZatcaDocument::where('source_type', 'return')->where('source_id', $return->id)->count());
        $recovered = ZatcaDocument::where('source_type', 'return')->where('source_id', $return->id)->sole();
        self::assertSame($charged ? 3 : 1, $recovered->snapshot['schema_version']);
        self::assertSame($charged ? '57.50' : '51.75', $recovered->snapshot['totals']['grand_total']);
        self::assertSame($beforeJournals, JournalEntry::count());
        self::assertEquals(0.5, $line->fresh()->return_qty);
        self::assertEquals(10.5, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
    }

    public function test_retry_command_shares_its_limit_with_committed_return_recovery(): void
    {
        [$sale, $original] = $this->originalForStoredReturns();
        $original->update(['status' => 'pending', 'updated_at' => now()->subMinutes(10)]);
        $recovery = \Mockery::mock(\Modules\ZatcaIntegrationKsa\Services\ZatcaReturnDispatchRecovery::class);
        $recovery->shouldReceive('run')->once()->with(1)->andReturn(['attempted' => 1, 'documents_created' => 0, 'needs_attention' => 1]);
        $this->instance(\Modules\ZatcaIntegrationKsa\Services\ZatcaReturnDispatchRecovery::class, $recovery);
        $documents = \Mockery::mock(app(\Modules\ZatcaIntegrationKsa\Services\ZatcaDocumentService::class))->makePartial();
        $documents->shouldNotReceive('retryDocument');
        $this->instance(\Modules\ZatcaIntegrationKsa\Services\ZatcaDocumentService::class, $documents);
        $this->artisan('zatca:retry-pending', ['--limit' => 1])
            ->expectsOutput('Processed 0 ZATCA document(s); 0 accepted.')
            ->assertSuccessful();
        self::assertSame('pending', $original->fresh()->status);
    }

    public function test_return_recovery_obeys_delay_attempt_cap_mode_and_reports_undelivered_returns(): void
    {
        [$sale, $input] = $this->workflowFixture();
        $return = app(\App\Services\Domain\ReturnDomainService::class)->createReturn($this->previewData($sale, $input));
        $recovery = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaReturnDispatchRecovery::class);
        $fake = \Mockery::mock(app(\Modules\ZatcaIntegrationKsa\Services\ZatcaDocumentService::class))->makePartial();
        $fake->shouldReceive('createAndSubmitReturn')->twice()->andReturnNull();
        $this->instance(\Modules\ZatcaIntegrationKsa\Services\ZatcaDocumentService::class, $fake);
        config(['zatcaintegrationksa.retry.max_attempts' => 2]);
        self::assertSame(0, $recovery->run(10)['attempted']);
        DB::table('zatca_return_requests')->where('return_id', $return->id)->update(['created_at' => now()->subMinutes(10)]);
        self::assertSame(['attempted' => 1, 'documents_created' => 0, 'needs_attention' => 1], $recovery->run(10));
        self::assertSame(0, $recovery->run(10)['attempted']);
        DB::table('zatca_return_requests')->where('return_id', $return->id)->update(['recovery_attempted_at' => now()->subMinutes(10)]);
        self::assertSame(1, $recovery->run(10)['attempted']);
        DB::table('zatca_return_requests')->where('return_id', $return->id)->update(['recovery_attempted_at' => now()->subMinutes(10)]);
        self::assertSame(['attempted' => 0, 'documents_created' => 0, 'needs_attention' => 1], $recovery->run(10));
        $checks = app(\Modules\ZatcaIntegrationKsa\Services\ZatcaHostingReadiness::class)->checks();
        self::assertSame('warning', collect($checks)->firstWhere('label', 'Committed return delivery')['status']);
        $this->instance(\Modules\ZatcaIntegrationKsa\Services\ZatcaModeService::class,
            new class extends \Modules\ZatcaIntegrationKsa\Services\ZatcaModeService { public function isPhase2(): bool { return false; } });
        self::assertSame(0, $recovery->run(10)['attempted']);
    }

    public function test_http_request_rejects_mismatched_selection_zero_quantity_and_tampered_preview(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture(0);
        foreach ([['selected_items' => [$line->id + 999]], ['qty' => ['0']], ['tax' => ['15.00']],
            ['total_sale_discount' => '11.50'], ['refund' => 'on', 'refund_amount' => '51.76', 'paying_method' => 'Cash']] as $override) {
            $this->postJson('/return-sale', array_replace($payload, $override))->assertUnprocessable();
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertEquals(0, $line->fresh()->return_qty);
        self::assertEquals(10, \App\Models\Product::findOrFail($line->product_id)->qty);
    }

    public function test_http_store_rolls_back_refund_stock_and_plan_after_accounting_failure(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture(0);
        $account = $this->collectSyntheticPayment($sale);
        $beforeJournals = JournalEntry::count();
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSaleReturn')->once()->andReturn(\App\Services\AccountingResult::failed('Injected HTTP journal failure'));
        $this->instance(AccountingService::class, $accounting);
        $payload = array_replace($payload, ['refund' => 'on', 'refund_amount' => '51.75', 'paying_method' => 'Cash', 'account_id' => $account->id]);
        $this->from('/return-sale/create')->post('/return-sale', $payload)
            ->assertRedirect('/return-sale/create')->assertSessionHas('not_permitted');
        self::assertSame($beforeJournals, JournalEntry::count());
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        self::assertEquals(0, $line->fresh()->return_qty);
        self::assertEquals(10, \App\Models\Product::findOrFail($line->product_id)->qty);
    }

    public function test_http_store_requires_return_permission_even_when_preview_was_previously_obtained(): void
    {
        [$sale, $payload] = $this->httpReturnFixture(0);
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->revokePermissionTo('returns-add');
        $this->postJson('/return-sale', $payload)->assertForbidden();
        $this->postJson(route('zatca.ksa.returns.preview', $sale->id), [
            'product_sale_id' => $payload['product_sale_id'], 'qty' => $payload['qty'],
        ])->assertForbidden();
        auth()->logout();
        $this->postJson('/return-sale', $payload)->assertUnauthorized();
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
    }

    public function test_http_add_return_page_renders_fiscal_preview_and_unknown_reference_is_safe(): void
    {
        [$sale] = $this->httpReturnFixture(0);
        $this->get('/return-sale/create?'.http_build_query(['reference_no' => $sale->reference_no]))
            ->assertOk()->assertSee('zatca-return-preview-status', false)->assertSee('sale-return-form', false)
            ->assertSee('canSubmit', false);
        $this->from('/return-sale')->get('/return-sale/create?reference_no=UNKNOWN-SYNTHETIC')
            ->assertRedirect('/return-sale')->assertSessionHas('not_permitted');
    }

    public function test_http_successful_refund_and_gate_failure_preserve_original_receipt(): void
    {
        [$sale, $payload] = $this->httpReturnFixture();
        $account = $this->collectSyntheticPayment($sale);
        $payload = array_replace($payload, ['refund' => 'on', 'refund_amount' => '51.75', 'paying_method' => 'Cash', 'account_id' => $account->id]);
        config(['zatcaintegrationksa.adjusted_returns_enabled' => false]);
        $this->postJson('/return-sale', $payload)->assertUnprocessable()->assertJsonValidationErrors('zatca_return');
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        config(['zatcaintegrationksa.adjusted_returns_enabled' => true]);
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')->assertSessionHas('message');
        $return = Returns::where('sale_id', $sale->id)->sole();
        $refund = \App\Models\Payment::where('return_id', $return->id)->sole();
        self::assertEquals(51.75, $refund->amount);
        self::assertTrue(JournalEntry::where('source_type', \App\Models\Payment::class)->where('source_id', $refund->id)->exists());
        self::assertSame(2, \App\Models\Payment::where('sale_id', $sale->id)->count());
    }

    public function test_http_missing_module_blocks_phase2_returns_but_allows_ordinary_return_after_mode_disabled(): void
    {
        [$sale, $payload, $line] = $this->httpReturnFixture(0);
        $fiscalPayload = $payload;
        $this->instance(ZatcaIntegrationService::class, new class extends ZatcaIntegrationService {
            public function moduleIsAvailable(): bool { return false; }
        });
        $this->postJson('/return-sale', $payload)->assertUnprocessable()->assertJsonValidationErrors('zatca_mode');
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());

        // A separate ordinary invoice has no fiscal document or pricing plan.
        $ordinary = $sale->replicate();
        $ordinary->fill(['reference_no' => uniqid('ORDINARY-'), 'order_discount' => 0, 'total_tax' => 15, 'grand_total' => 115])->save();
        $ordinaryLine = $line->replicate();
        $ordinaryLine->sale_id = $ordinary->id;
        $ordinaryLine->save();
        self::assertTrue(app(AccountingService::class)->recordSale($ordinary)->isPosted());
        $payload = array_replace($payload, ['sale_id' => $ordinary->id, 'selected_items' => [$ordinaryLine->id],
            'product_sale_id' => [$ordinaryLine->id], 'net_unit_price' => ['100'], 'tax' => ['7.50'], 'subtotal' => ['57.50'], 'change_sale_status' => 0]);
        $this->postJson('/return-sale', $payload)->assertUnprocessable()->assertJsonValidationErrors('zatca_mode');
        self::assertSame(0, Returns::where('sale_id', $ordinary->id)->count());
        DB::table('general_settings')->orderByDesc('id')->limit(1)->update(['zatca_mode' => 'disabled', 'is_zatca' => false]);
        $this->postJson('/return-sale', $fiscalPayload)
            ->assertUnprocessable()->assertJsonValidationErrors('sale_id');
        $this->post('/return-sale', $payload)->assertRedirect('/return-sale')->assertSessionHas('message');
        self::assertEquals(57.50, Returns::where('sale_id', $ordinary->id)->sole()->grand_total);
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $ordinary->id)->count());
    }

    public function test_http_warehouse_scoped_user_cannot_preview_or_return_another_warehouses_sale(): void
    {
        [$sale, $payload] = $this->httpReturnFixture(0);
        $other = Warehouse::create(['name' => 'OTHER TEST WAREHOUSE', 'phone' => '2', 'address' => 'Fixture', 'is_active' => true]);
        $roleId = max(6, (int) DB::table('roles')->max('id') + 1);
        DB::table('roles')->insert(['id' => $roleId, 'name' => 'Scoped Return Test', 'guard_name' => 'web', 'is_active' => true]);
        $role = \Spatie\Permission\Models\Role::findOrFail($roleId);
        $role->givePermissionTo('returns-add');
        $user = auth()->user();
        $user->forceFill(['role_id' => $roleId, 'warehouse_id' => $other->id])->save();
        $user->syncRoles([$role]);
        $this->actingAs($user->fresh());
        $this->postJson(route('zatca.ksa.returns.preview', $sale->id), [
            'product_sale_id' => $payload['product_sale_id'], 'qty' => $payload['qty'],
        ])->assertNotFound();
        $response = $this->postJson('/return-sale', $payload);
        self::assertContains($response->status(), [403, 404, 422]);
        self::assertSame(0, DB::table('returns')->where('sale_id', $sale->id)->count());
    }

    public function test_adjusted_preview_is_read_only_and_domain_save_restores_stock_with_exact_journal(): void
    {
        [$sale, $input, $line] = $this->workflowFixture();
        $data = $this->previewData($sale, $input);
        self::assertSame('51.75', $data['grand_total']);
        self::assertSame('6.75', $data['total_tax']);
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        // An untrusted browser cannot mark a partial return as fully returned.
        $data['change_sale_status'] = 1;
        $return = app(\App\Services\Domain\ReturnDomainService::class)->createReturn($data);
        self::assertEquals(1, $sale->fresh()->sale_status);
        self::assertEquals(0.5, $line->fresh()->return_qty);
        self::assertEquals(10.5, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertEquals(10.5, \App\Models\Product_Warehouse::where('product_id', $line->product_id)->value('qty'));
        self::assertNotNull((new ZatcaReturnPlanStore)->load($return));
        $journal = JournalEntry::where('source_type', Returns::class)->where('source_id', $return->id)->firstOrFail();
        self::assertEquals(51.75, $journal->lines()->sum('debit'));
        self::assertEquals(51.75, $journal->lines()->sum('credit'));
        $next = $this->previewData($sale->fresh(), $input);
        $next['zatca_request_key'] = (string) \Illuminate\Support\Str::uuid();
        self::assertSame(1, $next['change_sale_status']);
        app(\App\Services\Domain\ReturnDomainService::class)->createReturn($next);
        self::assertEquals(4, $sale->fresh()->sale_status);
        self::assertEquals(11, \App\Models\Product::findOrFail($line->product_id)->qty);
    }

    public function test_adjusted_save_rejects_changed_amounts_excess_refund_and_release_gate(): void
    {
        [$sale, $input] = $this->workflowFixture();
        $data = $this->previewData($sale, $input);
        $cases = [array_replace($data, ['tax' => ['15.00']]),
            array_replace($data, ['refund' => 1, 'refund_amount' => '51.76']),
            array_replace($data, ['order_tax_rate' => '15'])];
        foreach ($cases as $invalid) {
            try {
                app(\App\Services\Domain\ReturnDomainService::class)->createReturn($invalid);
                self::fail('Unsafe adjusted return should not be saved.');
            } catch (\Illuminate\Validation\ValidationException $exception) {
                self::assertArrayHasKey('zatca_return', $exception->errors());
            }
        }
        config(['zatcaintegrationksa.adjusted_returns_enabled' => false]);
        try {
            app(\App\Services\Domain\ReturnDomainService::class)->createReturn($data);
            self::fail('Release gate must block saving.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertStringContainsString('release verification', $exception->getMessage());
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('payments')->where('sale_id', $sale->id)->count());
    }

    public function test_adjusted_domain_rolls_back_stock_lines_plan_and_status_if_journal_fails_or_is_skipped(): void
    {
        [$sale, $input, $line] = $this->workflowFixture();
        $input['qty'] = ['1'];
        $data = $this->previewData($sale, $input);
        foreach ([\App\Services\AccountingResult::failed('Injected journal failure'), \App\Services\AccountingResult::skippedPreActivation()] as $result) {
            $accounting = \Mockery::mock(AccountingService::class);
            $accounting->shouldReceive('recordSaleReturn')->once()->andReturn($result);
            $domain = new \App\Services\Domain\ReturnDomainService(null, $accounting);
            try {
                $domain->createReturn($data);
                self::fail('A missing fiscal journal must abort the transaction.');
            } catch (\App\Exceptions\AccountingException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
            self::assertEquals(0, $line->fresh()->return_qty);
            self::assertEquals(1, $sale->fresh()->sale_status);
            self::assertEquals(10, \App\Models\Product::findOrFail($line->product_id)->qty);
            self::assertEquals(10, \App\Models\Product_Warehouse::where('product_id', $line->product_id)->value('qty'));
            self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
            self::assertSame(0, ProductReturn::where('product_sale_id', $line->id)->count());
            self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        }
    }

    public function test_preview_controller_enforces_permission_and_does_not_expose_internal_plan(): void
    {
        [$sale, $input] = $this->workflowFixture();
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        $role = \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id);
        $role->givePermissionTo($permission);
        $controller = app(\Modules\ZatcaIntegrationKsa\Http\Controllers\ZatcaController::class);
        $request = \Illuminate\Http\Request::create('/test-preview', 'POST', $input);
        $response = $controller->returnPreview($sale, $request)->getData(true);
        self::assertSame('51.75', $response['totals']['grand_total']);
        self::assertSame(['lines', 'totals', 'total_qty', 'change_sale_status',
            'rounding_adjustments', 'rounding_consent_token', 'rounding_consent_expires_at'], array_keys($response));
        self::assertSame([], $response['rounding_adjustments']);
        self::assertNull($response['rounding_consent_token']);
        self::assertNull($response['rounding_consent_expires_at']);
        self::assertArrayNotHasKey('_zatca_return_plan', $response);
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        $role->revokePermissionTo($permission);
        try {
            $controller->returnPreview($sale, $request);
            self::fail('Permission is required.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
    }

    public function test_optional_bridge_strips_client_supplied_internal_plan_without_module(): void
    {
        $bridge = new class extends ZatcaIntegrationService {
            public function moduleIsAvailable(): bool { return false; }
            public function isSourceLocked(string $sourceType, int $sourceId): bool { return false; }
        };
        $sale = new Sale;
        $sale->id = 1;
        self::assertSame(['qty' => ['1']], $bridge->prepareReturnData($sale, ['qty' => ['1'], '_zatca_return_plan' => ['forged' => true]]));
        self::assertNull($bridge->returnPreviewUrl($sale));
    }

    public function test_preview_controller_respects_warehouse_access_before_returning_amounts(): void
    {
        [$sale, $input] = $this->workflowFixture();
        $permission = \Spatie\Permission\Models\Permission::findOrCreate('returns-add', 'web');
        \Spatie\Permission\Models\Role::findOrFail(auth()->user()->role_id)->givePermissionTo($permission);
        $access = \Mockery::mock(app(\App\Services\WarehouseAccessService::class))->makePartial();
        $access->shouldReceive('authorizeWarehouse')->once()->with((int) $sale->warehouse_id)
            ->andThrow(new \Symfony\Component\HttpKernel\Exception\HttpException(403));
        $this->instance(\App\Services\WarehouseAccessService::class, $access);
        try {
            app(\Modules\ZatcaIntegrationKsa\Http\Controllers\ZatcaController::class)
                ->returnPreview($sale, \Illuminate\Http\Request::create('/test-preview', 'POST', $input));
            self::fail('Warehouse authorization must be enforced.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
    }

    public function test_return_blade_compiles_and_preview_url_is_json_encoded(): void
    {
        $compiled = \Illuminate\Support\Facades\Blade::compileString(file_get_contents(resource_path('views/backend/return/create.blade.php')));
        self::assertNotEmpty(token_get_all($compiled, TOKEN_PARSE));
        $script = view('backend.return.partials.zatca_preview', ['zatcaReturnPreviewUrl' => '/test-preview'])->render();
        self::assertStringNotContainsString('@json', $script);
        self::assertStringContainsString('test-preview', $script);
        self::assertStringContainsString('canSubmit', $script);
    }

    private function collectSyntheticPayment(Sale $sale, string $amount = '103.50'): \App\Models\Account
    {
        $account = \App\Models\Account::create(['name' => 'TEST CASH ONLY', 'account_no' => uniqid('TEST-'), 'initial_balance' => 0, 'total_balance' => 0,
            'is_default' => true, 'is_active' => true]);
        $ledger = AccountingAccount::create(['code' => '1010-TEST', 'name' => 'Test cash', 'account_type' => 'asset', 'is_cash_account' => true, 'is_active' => true]);
        AccountMapping::create(['mapped_type' => \App\Models\Account::class, 'mapped_id' => $account->id, 'accounting_account_id' => $ledger->id]);
        $payment = \App\Models\Payment::create(['sale_id' => $sale->id, 'user_id' => auth()->id(), 'account_id' => $account->id,
            'payment_reference' => uniqid('TEST-RECEIPT-'), 'amount' => $amount, 'change' => 0, 'paying_method' => 'Cash',
            'currency_id' => $sale->currency_id, 'exchange_rate' => 1]);
        $result = app(AccountingService::class)->recordPayment($payment);
        self::assertTrue($result->isPosted(), $result->error ?? 'Synthetic receipt journal failed');
        return $account;
    }

    public function test_adjusted_domain_refund_posts_and_cannot_exceed_actual_collections(): void
    {
        [$sale, $input] = $this->workflowFixture();
        $data = $this->previewData($sale, $input);
        $data['refund'] = 1;
        $data['refund_amount'] = '51.75';
        $data['paying_method'] = 'Cash';
        try {
            app(\App\Services\Domain\ReturnDomainService::class)->createReturn($data);
            self::fail('No cash was collected; refund must fail.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('refund_amount', $exception->errors());
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        $account = $this->collectSyntheticPayment($sale);
        $data['account_id'] = $account->id;
        $return = app(\App\Services\Domain\ReturnDomainService::class)->createReturn($data);
        $refund = \App\Models\Payment::where('return_id', $return->id)->firstOrFail();
        self::assertEquals(51.75, $refund->amount);
        $journal = JournalEntry::where('source_type', \App\Models\Payment::class)->where('source_id', $refund->id)->firstOrFail();
        self::assertEquals(51.75, $journal->lines()->sum('debit'));
        self::assertEquals(51.75, $journal->lines()->sum('credit'));
    }

    public function test_refund_payment_and_its_journal_rollback_if_later_return_journal_fails(): void
    {
        [$sale, $input, $line] = $this->workflowFixture();
        $account = $this->collectSyntheticPayment($sale);
        $data = $this->previewData($sale, $input);
        $data = array_replace($data, ['refund' => 1, 'refund_amount' => '51.75', 'paying_method' => 'Cash', 'account_id' => $account->id]);
        $beforeJournals = JournalEntry::count();
        $accounting = \Mockery::mock(app(AccountingService::class))->makePartial();
        $accounting->shouldReceive('recordSaleReturn')->once()->andReturn(\App\Services\AccountingResult::failed('Late journal failure'));
        try {
            (new \App\Services\Domain\ReturnDomainService(null, $accounting))->createReturn($data);
            self::fail('Late failure must roll back the earlier refund too.');
        } catch (\App\Exceptions\AccountingException $exception) {
            self::assertSame('Late journal failure', $exception->getMessage());
        }
        self::assertSame($beforeJournals, JournalEntry::count());
        self::assertSame(1, \App\Models\Payment::where('sale_id', $sale->id)->count());
        self::assertSame(0, \App\Models\Payment::where('sale_id', $sale->id)->whereNotNull('return_id')->count());
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        self::assertEquals(10, \App\Models\Product::findOrFail($line->product_id)->qty);
        self::assertEquals(0, $line->fresh()->return_qty);
    }

    public function test_stored_return_plans_replay_idempotently_and_build_linked_credit_snapshot(): void
    {
        [$sale, $original] = $this->originalForStoredReturns();
        $store = new ZatcaReturnPlanStore;
        $firstPlan = $store->prepare($sale, $this->halfRequest($sale));
        $first = $this->returnRows($sale, $firstPlan);
        $store->save($first, $firstPlan);
        self::assertTrue(app(ZatcaIntegrationService::class)->isSourceLocked('return', $first->id));
        $secondPlan = $store->prepare($sale, $this->halfRequest($sale));
        self::assertSame('51.75', $secondPlan['totals']['grand_total']);
        self::assertSame('0.500000', array_values($secondPlan['history'])[0]['qty']);
        $second = $this->returnRows($sale, $secondPlan);
        $store->save($second, $secondPlan);
        $store->save($first, $firstPlan); // Replay also works after a later return.
        self::assertSame(2, DB::table('zatca_return_pricing_plans')->where('sale_id', $sale->id)->count());
        self::assertSame($firstPlan, $store->load($first)['plan']);
        $first->grand_total = 999; // Stale caller cannot change the fiscal copy.
        $snapshot = (new ZatcaSaleSnapshotFactory)->makeReturn($first);
        self::assertSame('51.75', $snapshot['totals']['grand_total']);
        self::assertSame($original->invoice_number, $snapshot['original_invoice_number']);
        self::assertSame('simulation', $snapshot['original_environment']);
        self::assertSame((int) ProductReturn::where('return_id', $first->id)->value('id'), $snapshot['lines'][0]['source_line_id']);
        self::assertSame((string) $this->halfRequest($sale)[0]['source_line_id'], $snapshot['lines'][0]['original_source_line_id']);
        self::assertSame($original->id, $snapshot['return_pricing']['original_document_id']);
        $credit = new ZatcaDocument(['document_type' => 'credit_note', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => $first->reference_no,
            'icv' => 2, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $credit, $original->egsUnit);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertSame('6.75', (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note')['vat_total']);
        self::assertSame(0, DB::table('payments')->where('sale_id', $sale->id)->count());
        Http::assertNothingSent();
    }

    public function test_return_plan_rows_and_original_quantity_counter_rollback_together(): void
    {
        [$sale] = $this->originalForStoredReturns();
        DB::beginTransaction();
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale));
        $return = $this->returnRows($sale, $plan);
        $store->save($return, $plan);
        DB::rollBack();
        self::assertFalse(DB::table('returns')->where('id', $return->id)->exists());
        self::assertFalse(DB::table('product_returns')->where('return_id', $return->id)->exists());
        self::assertFalse(DB::table('zatca_return_pricing_plans')->where('return_id', $return->id)->exists());
        self::assertEquals(0, Product_Sale::where('sale_id', $sale->id)->value('return_qty'));
    }

    public function test_stale_return_preview_cannot_omit_a_saved_pending_credit(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $store = new ZatcaReturnPlanStore;
        $stale = $store->prepare($sale, $this->halfRequest($sale));
        $first = $this->returnRows($sale, $stale);
        $store->save($first, $stale); // No accepted credit document yet: still reserves amounts.
        try {
            DB::transaction(function () use ($sale, $store, $stale): void {
                $second = $this->returnRows($sale, $stale);
                $store->save($second, $stale);
            });
            self::fail('Stale preview saved.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('stale or omits', $exception->getMessage());
        }
        self::assertSame(1, Returns::where('sale_id', $sale->id)->count());
        self::assertEquals(0.5, Product_Sale::where('sale_id', $sale->id)->value('return_qty'));
    }

    public function test_missing_history_plan_is_not_treated_as_no_prior_return(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale));
        $this->returnRows($sale, $plan);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing its discounted pricing plan');
        $store->prepare($sale, $this->halfRequest($sale));
    }

    public function test_changed_return_line_prevents_snapshot_and_new_credit_preparation(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale));
        $return = $this->returnRows($sale, $plan);
        $store->save($return, $plan);
        DB::table('product_returns')->where('return_id', $return->id)->update(['tax' => 7]);
        foreach ([fn () => $store->prepare($sale, $this->halfRequest($sale)), fn () => (new ZatcaSaleSnapshotFactory)->makeReturn($return)] as $call) {
            try { $call(); self::fail('Changed history was ignored.'); }
            catch (\RuntimeException $exception) { self::assertStringContainsString('line tax differs', $exception->getMessage()); }
        }
    }

    public function test_rejected_original_cannot_start_a_discounted_return(): void
    {
        [$sale, $original] = $this->originalForStoredReturns();
        $original->update(['status' => 'rejected']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('accepted original');
        (new ZatcaReturnPlanStore)->prepare($sale, $this->halfRequest($sale));
    }

    public function test_two_persisted_discounted_returns_post_exact_balanced_tax_reversal_journals(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $accounting = app(AccountingService::class);
        self::assertTrue($accounting->recordSale($sale)->success);
        $store = new ZatcaReturnPlanStore;
        $journalIds = [];
        for ($index = 0; $index < 2; $index++) {
            $plan = $store->prepare($sale, $this->halfRequest($sale));
            $return = $this->returnRows($sale, $plan);
            $store->save($return, $plan);
            $result = $accounting->recordSaleReturn($return);
            self::assertTrue($result->success, $result->error ?? 'Credit journal was not posted.');
            $journal = $result->journalEntry;
            $journalIds[] = $journal->id;
            self::assertSame(TaxAccountingComponentService::POLICY_V2, $journal->accounting_policy_version);
            foreach ([['1100', 'credit', '51.7500'], ['4200', 'debit', '45.0000'],
                [OutputTaxProvisioningService::CODE, 'debit', '6.7500']] as [$code, $side, $expected]) {
                $accountId = AccountingAccount::where('code', $code)->value('id');
                self::assertSame($expected, bcadd((string) $journal->lines()->where('accounting_account_id', $accountId)->sum($side), '0', 4));
            }
            self::assertSame(bcadd((string) $journal->lines()->sum('debit'), '0', 4), bcadd((string) $journal->lines()->sum('credit'), '0', 4));
            self::assertSame($journal->id, $accounting->recordSaleReturn($return->fresh())->journalEntry->id);
        }
        $taxAccount = AccountingAccount::where('code', OutputTaxProvisioningService::CODE)->value('id');
        $totalTax = JournalEntry::whereIn('id', $journalIds)->get()->reduce(fn ($sum, $journal) => bcadd($sum,
            (string) $journal->lines()->where('accounting_account_id', $taxAccount)->sum('debit'), 4), '0.0000');
        self::assertSame('13.5000', $totalTax);
        self::assertSame(0, DB::table('payments')->where('sale_id', $sale->id)->count());
    }

    public function test_missing_return_plan_blocks_accounting_and_snapshot_instead_of_guessing(): void
    {
        [$sale] = $this->originalForStoredReturns();
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->success);
        $plan = (new ZatcaReturnPlanStore)->prepare($sale, $this->halfRequest($sale));
        $return = $this->returnRows($sale, $plan);
        $result = app(AccountingService::class)->recordSaleReturn($return);
        self::assertFalse($result->success);
        self::assertStringContainsString('Restore the fiscal return pricing plan', $result->error);
        self::assertSame(0, JournalEntry::where('source_type', Returns::class)->where('source_id', $return->id)->count());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('requires a stored return pricing plan');
        (new ZatcaSaleSnapshotFactory)->makeReturn($return);
    }

    public function test_missing_module_blocks_planned_return_accounting(): void
    {
        [$sale] = $this->originalForStoredReturns();
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->success);
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale));
        $return = $this->returnRows($sale, $plan);
        $store->save($return, $plan);
        $this->app->instance(ZatcaIntegrationService::class, new class extends ZatcaIntegrationService {
            public function moduleIsAvailable(): bool { return false; }
        });
        $result = app(AccountingService::class)->recordSaleReturn($return);
        self::assertFalse($result->success);
        self::assertStringContainsString('Restore the ZATCA module', $result->error);
        self::assertTrue(app(ZatcaIntegrationService::class)->isSourceLocked('return', $return->id));
    }

    public function test_legacy_original_journal_cannot_hide_discounted_return_vat(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $result = app(AccountingService::class)->recordSale($sale);
        self::assertTrue($result->success);
        $result->journalEntry->update(['accounting_policy_version' => TaxAccountingComponentService::POLICY_LEGACY]);
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale));
        $return = $this->returnRows($sale, $plan);
        $store->save($return, $plan);
        $result = app(AccountingService::class)->recordSaleReturn($return);
        self::assertFalse($result->success);
        self::assertStringContainsString('legacy gross-revenue reversal is not permitted', $result->error);
        self::assertSame(0, JournalEntry::where('source_type', Returns::class)->where('source_id', $return->id)->count());
    }

    public function test_persisted_return_header_identity_and_source_counter_must_match(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale));
        $return = $this->returnRows($sale, $plan);
        $store->save($return, $plan);
        foreach (['grand_total' => 52, 'warehouse_id' => 99999, 'exchange_rate' => 2, 'total_discount' => 1] as $field => $value) {
            DB::beginTransaction();
            try {
                DB::table('returns')->where('id', $return->id)->update([$field => $value]);
                $store->load($return);
                self::fail('Changed persisted return header passed.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('differ', $exception->getMessage());
            } finally { DB::rollBack(); }
        }
        DB::table('product_sales')->where('sale_id', $sale->id)->update(['return_qty' => 0]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('returned-quantity counters differ');
        $store->prepare($sale, $this->halfRequest($sale));
    }

    public function test_stored_return_plan_or_orphaned_history_cannot_be_ignored(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $store = new ZatcaReturnPlanStore;
        $plan = $store->prepare($sale, $this->halfRequest($sale));
        $return = $this->returnRows($sale, $plan);
        $store->save($return, $plan);
        $stored = $store->load($return);
        $stored['line_links'][0]['product_return_id'] = 999999;
        DB::table('zatca_return_pricing_plans')->where('return_id', $return->id)->update(['payload' => json_encode($stored)]);
        try { $store->load($return); self::fail('Changed plan passed.'); }
        catch (\RuntimeException $exception) { self::assertStringContainsString('immutable', $exception->getMessage()); }
        // Transaction-scoped synthetic row only. Keep its plan to simulate a lost return.
        DB::table('returns')->where('id', $return->id)->delete();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('lost its original return history');
        $store->prepare($sale, $this->halfRequest($sale));
    }

    public function test_return_store_keeps_source_connection_when_default_is_unavailable(): void
    {
        [$sale] = $this->originalForStoredReturns();
        $originalConnection = DB::getDefaultConnection();
        $sale->setConnection($originalConnection);
        DB::setDefaultConnection('zatca_forbidden_default');
        try {
            self::assertSame('51.75', (new ZatcaReturnPlanStore)->prepare($sale, $this->halfRequestOnConnection($sale))['totals']['grand_total']);
        } finally {
            DB::setDefaultConnection($originalConnection);
        }
    }

    private function halfRequestOnConnection(Sale $sale): array
    {
        return [['source_line_id' => $sale->getConnection()->table('product_sales')->where('sale_id', $sale->id)->value('id'), 'quantity' => '0.5']];
    }

    public function test_discount_plan_posts_real_balanced_journal_and_replay_is_idempotent(): void
    {
        [$sale, $plan] = $this->plannedSale();
        self::assertSame($plan, (new ZatcaPricingPlanStore)->load($sale));
        self::assertTrue(app(ZatcaIntegrationService::class)->isSourceLocked('sale', $sale->id));
        $result = app(AccountingService::class)->recordSale($sale);
        self::assertTrue($result->success, $result->error ?? 'Journal was not posted.');
        $journal = $result->journalEntry;
        self::assertNotNull($journal);
        self::assertSame(TaxAccountingComponentService::POLICY_V2, $journal->accounting_policy_version);
        foreach ([['1100', 'debit', '103.5000'], ['4100', 'credit', '90.0000'], [OutputTaxProvisioningService::CODE, 'credit', '13.5000']] as [$code, $side, $amount]) {
            $account = AccountingAccount::where('code', $code)->value('id');
            self::assertSame($amount, bcadd((string) $journal->lines()->where('accounting_account_id', $account)->sum($side), '0', 4));
        }
        self::assertSame(bcadd((string) $journal->lines()->sum('debit'), '0', 4), bcadd((string) $journal->lines()->sum('credit'), '0', 4));
        self::assertSame($journal->id, app(AccountingService::class)->recordSale($sale->fresh())->journalEntry->id);
        self::assertSame(1, $this->journals($sale));
        self::assertSame('posted', $sale->fresh()->accounting_status);
        self::assertSame(0, DB::table('payments')->where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('zatca_ksa_documents')->where('source_type', 'sale')->where('source_id', $sale->id)->count());
    }

    public function test_sale_and_pricing_plan_rollback_together(): void
    {
        DB::beginTransaction();
        [$sale] = $this->plannedSale();
        self::assertSame(1, DB::table('zatca_sale_pricing_plans')->where('sale_id', $sale->id)->count());
        DB::rollBack();
        self::assertFalse(DB::table('sales')->where('id', $sale->id)->exists());
        self::assertFalse(DB::table('zatca_sale_pricing_plans')->where('sale_id', $sale->id)->exists());
    }

    public function test_persisted_plan_drives_snapshot_engine_xml_and_the_same_journal_amounts(): void
    {
        [$sale, $plan] = $this->plannedSale();
        // Stale caller attributes must not override the persisted fiscal inputs.
        $sale->grand_total = 999;
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame(2, $snapshot['schema_version']);
        self::assertSame($plan, $snapshot['pricing_plan']);
        self::assertSame(103.5, $snapshot['totals']['grand_total']);

        $egs = new ZatcaEgsUnit(['invoice_types' => '1100', 'seller_name' => 'Synthetic XML Test Seller',
            'vat_number' => '300000000000003', 'crn' => '1234567890', 'street' => 'Test Street',
            'building_number' => '1234', 'additional_number' => '5678', 'district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214', 'country_code' => 'SA']);
        $document = new ZatcaDocument(['document_type' => 'invoice', 'invoice_subtype' => 'simplified',
            'uuid' => '11111111-1111-4111-8111-111111111111', 'invoice_number' => $sale->reference_no,
            'icv' => 1, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $document, $egs);
        self::assertInstanceOf(ZatcaAdjustedInvoice::class, $invoice);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        (new SaleProXmlValidator)->validate($xml);
        $dom = new \DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET);
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('cac', 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2');
        $xpath->registerNamespace('cbc', 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2');
        foreach (['LineExtensionAmount' => '100.00', 'AllowanceTotalAmount' => '10.00',
            'TaxExclusiveAmount' => '90.00', 'TaxInclusiveAmount' => '103.50', 'PayableAmount' => '103.50'] as $field => $expected) {
            self::assertSame($expected, $xpath->evaluate('string(/*/cac:LegalMonetaryTotal/cbc:'.$field.')'));
        }
        self::assertSame('13.50', $xpath->evaluate('string(/*/cac:TaxTotal[1]/cbc:TaxAmount)'));
        self::assertSame('10.00', $xpath->evaluate('string(/*/cac:AllowanceCharge/cbc:Amount)'));
        self::assertSame('100.00', $xpath->evaluate('string(/*/cac:InvoiceLine/cbc:LineExtensionAmount)'));

        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
        self::assertSame('90.00', $amounts['tax_exclusive_amount']);
        $document->id = 999; // Unsaved route-key fixture only; no fiscal row is inserted.
        $document->qr_code = base64_encode('PRINT TEST ONLY');
        foreach (['a4', '80mm', '58mm'] as $paper) {
            $html = view('zatcaintegrationksa::fiscal_document', [
                'document' => $document, 'snapshot' => $snapshot, 'paper' => $paper, 'amounts' => $amounts,
                'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation'),
            ])->render();
            self::assertStringContainsString('90.00 SAR', $html);
            self::assertStringContainsString('13.50 SAR', $html);
            self::assertStringContainsString('103.50 SAR', $html);
            self::assertStringContainsString('Order discount (excl. VAT, 15.00%)', $html);
            self::assertStringContainsString('Discount including VAT: 11.50 SAR', $html);
            self::assertStringContainsString('TEST ONLY', $html);
            self::assertStringNotContainsString('101.50 SAR', $html); // The old gross-minus-adjusted-VAT formula.
            self::assertStringContainsString($paper === 'a4' ? 'size:A4' : ($paper === '80mm' ? 'width:72mm' : 'width:50mm'), $html);
        }

        // The same persisted plan must also survive the standard B2B adapter.
        $this->customer->update(['tax_no' => '310000000000003', 'company_name' => 'Synthetic B2B Buyer',
            'zatca_registration_scheme' => 'CRN', 'zatca_registration_number' => '1234567891',
            'address' => 'Buyer Test Street', 'zatca_building_number' => '4321', 'zatca_district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214', 'country' => 'SA']);
        $document->snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame('standard', $document->snapshot['invoice_subtype']);
        $document->invoice_subtype = 'standard';
        $standard = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $document, $egs);
        $standardXml = (new SaleProUblGenerator)->generateForClearance($standard);
        (new SaleProXmlValidator)->validate($standardXml);
        self::assertSame($invoice->getTotalWithVat(), $standard->getTotalWithVat());
        self::assertSame($invoice->getTotalVat(), $standard->getTotalVat());
        self::assertStringContainsString('Synthetic B2B Buyer', $standardXml);
        self::assertSame('90.00', (new ZatcaFiscalPrintAmounts)->fromSnapshot($document->snapshot, $standardXml, 'invoice')['tax_exclusive_amount']);
        $result = app(AccountingService::class)->recordSale($sale->fresh());
        self::assertTrue($result->success, $result->error ?? 'Journal was not posted.');
        self::assertSame(number_format($invoice->getTotalWithVat(), 4, '.', ''), bcadd((string) $result->journalEntry->lines()->sum('debit'), '0', 4));
        self::assertSame(13.5, $invoice->getTotalVat());
        self::assertSame(0, DB::table('zatca_ksa_documents')->count());
        Http::assertNothingSent();
    }

    public function test_categorized_charge_plan_is_gated_frozen_and_matches_xml_and_print(): void
    {
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $standardTax = \App\Models\Tax::create(['name' => 'SYNTHETIC CHARGE STANDARD', 'rate' => 15, 'is_active' => true]);
        $exemptTax = \App\Models\Tax::create(['name' => 'SYNTHETIC CHARGE EXEMPT', 'rate' => 0, 'is_active' => true]);
        $settings->save($standardTax->id, ['category' => 'S'], auth()->id());
        $settings->save($exemptTax->id, ['category' => 'E', 'reason_code' => 'VATEX-SA-29',
            'reason_text' => 'Synthetic charge test only'], auth()->id());
        app(\Modules\ZatcaIntegrationKsa\Services\ZatcaChargeTaxSettings::class)
            ->save(['shipping_cost' => $standardTax->id], auth()->id());
        $products = [];
        foreach ([$standardTax, $exemptTax] as $tax) {
            $products[] = \App\Models\Product::create(['name' => 'SYNTHETIC CHARGED ITEM', 'code' => uniqid('CAT-CHG-'),
                'type' => 'standard', 'barcode_symbology' => 'C128', 'category_id' => 1, 'unit_id' => 1,
                'purchase_unit_id' => 1, 'sale_unit_id' => 1, 'cost' => 0, 'price' => 100,
                'qty' => 10, 'is_active' => true, 'tax_id' => $tax->id]);
        }
        $sale = Sale::create(['reference_no' => uniqid('CAT-CHG-DB-'), 'user_id' => auth()->id(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id, 'biller_id' => 1,
            'currency_id' => $this->currency->id, 'exchange_rate' => 1, 'item' => 2, 'total_qty' => 2,
            'total_discount' => 0, 'total_tax' => 13.50, 'total_price' => 215,
            'order_tax' => 0, 'order_tax_rate' => 0, 'order_discount' => 21.50, 'coupon_discount' => 20.50,
            'shipping_cost' => 11.50, 'grand_total' => 184.50, 'paid_amount' => 0,
            'sale_status' => 1, 'payment_status' => 1]);
        $rows = [];
        foreach ($products as $index => $product) {
            $rows[] = Product_Sale::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'qty' => 1,
                'sale_unit_id' => 0, 'net_unit_price' => 100, 'discount' => 0,
                'tax_rate' => $index === 0 ? 15 : 0, 'tax' => $index === 0 ? 15 : 0,
                'total' => $index === 0 ? 115 : 100]);
        }
        $plan = (new \Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedChargePricingPlan)->calculate([
            ['source_line_id' => (string) $rows[0]->id, 'quantity' => '1', 'taxable_amount' => '100',
                'vat_amount' => '15', 'line_total' => '115', 'tax' => $settings->resolve($standardTax->id)],
            ['source_line_id' => (string) $rows[1]->id, 'quantity' => '1', 'taxable_amount' => '100',
                'vat_amount' => '0', 'line_total' => '100', 'tax' => $settings->resolve($exemptTax->id)],
        ], ['order_discount' => '21.50', 'coupon_discount' => '20.50'], [
            'shipping_cost' => ['gross_amount' => '11.50', 'vat_category' => 'S', 'vat_rate' => '15.00'],
        ]);
        $store = new ZatcaPricingPlanStore;
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true,
            'zatcaintegrationksa.categorized_sales_enabled' => true,
            'zatcaintegrationksa.adjusted_charges_enabled' => true]);
        try { $store->save($sale, $plan); self::fail('Closed categorized charge gate allowed storage.'); }
        catch (\RuntimeException) { self::assertNull($store->load($sale)); }
        config(['zatcaintegrationksa.categorized_charges_enabled' => true]);
        $differentTax = \App\Models\Tax::create(['name' => 'SYNTHETIC WRONG CHARGE VAT', 'rate' => 5, 'is_active' => true]);
        DB::table('zatca_charge_tax_settings')->where('source', 'shipping_cost')->update(['tax_id' => $differentTax->id]);
        try { $store->save($sale, $plan); self::fail('Changed charge VAT mapping was accepted.'); }
        catch (\RuntimeException) { self::assertNull($store->load($sale)); }
        DB::table('zatca_charge_tax_settings')->where('source', 'shipping_cost')->update(['tax_id' => $standardTax->id]);
        $store->save($sale, $plan);
        self::assertSame($plan, $store->load($sale));
        DB::table('zatca_tax_category_mappings')->where('tax_id', $exemptTax->id)->update(['reason_text' => 'Later mapping change']);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame(6, $snapshot['schema_version']);
        self::assertSame('Synthetic charge test only', $snapshot['lines'][1]['tax']['reason_text']);
        $forged = $snapshot;
        $forged['totals']['shipping_cost'] = '11.51';
        try {
            (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($forged, 'invoice');
            self::fail('Changed snapshot shipping was accepted.');
        } catch (\InvalidArgumentException) { self::assertTrue(true); }
        $forged = $snapshot;
        $forged['schema_version'] = 4;
        try {
            (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($forged, 'invoice');
            self::fail('Version 4 charge pricing was accepted as a version 3 snapshot.');
        } catch (\InvalidArgumentException) { self::assertTrue(true); }
        $egs = ZatcaEgsUnit::create(['warehouse_id' => $sale->warehouse_id, 'environment' => 'simulation',
            'egs_uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_name' => 'DB TEST ONLY',
            'organization_unit_name' => 'Synthetic branch', 'common_name' => 'Test', 'vat_number' => '300000000000003',
            'seller_name' => 'DB TEST ONLY', 'crn' => '1234567890', 'business_category' => 'Test',
            'street' => 'Test Street', 'building_number' => '1234', 'additional_number' => '5678',
            'district' => 'Test District', 'city' => 'Riyadh', 'postal_code' => '12214', 'invoice_types' => '1100']);
        $document = new ZatcaDocument(['document_type' => 'invoice', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => $sale->reference_no,
            'icv' => 1, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $document, $egs);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
        self::assertSame('184.50', $amounts['tax_inclusive_amount']);
        self::assertSame('13.50', $amounts['vat_total']);
        $document->id = 997;
        $document->qr_code = base64_encode('PRINT TEST ONLY');
        foreach (['a4', '80mm', '58mm'] as $paper) {
            $html = view('zatcaintegrationksa::fiscal_document', ['document' => $document,
                'snapshot' => $snapshot, 'paper' => $paper, 'amounts' => $amounts,
                'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation')])->render();
            self::assertStringContainsString('VATEX-SA-29', $html);
            self::assertStringContainsString('184.50 SAR', $html);
        }
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $egs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => 'simplified', 'environment' => 'simulation',
            'icv' => 1, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot, 'status' => 'reported']);
        try {
            (new ZatcaReturnPlanStore)->prepare($sale, [['source_line_id' => (string) $rows[0]->id, 'quantity' => '1']]);
            self::fail('An unimplemented categorized charge credit was accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Categorized charge credits need', $error->getMessage());
        }
        config(['zatcaintegrationksa.categorized_charge_returns_enabled' => true]);
        try {
            (new ZatcaReturnPlanStore)->prepare($sale, [
                ['source_line_id' => (string) $rows[0]->id, 'quantity' => '0.5'],
                ['source_line_id' => (string) $rows[1]->id, 'quantity' => '0.5'],
            ], ['shipping_cost' => '5.18']);
            self::fail('Unrepresentable discounted half return was accepted.');
        } catch (\InvalidArgumentException $error) {
            self::assertStringContainsString('No credit was saved', $error->getMessage());
        }
        self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        $request = array_map(static fn ($row): array => ['source_line_id' => (string) $row->id,
            'quantity' => '1'], $rows);
        $credit = (new ZatcaReturnPlanStore)->prepare($sale, $request, ['shipping_cost' => '10.35']);
        self::assertSame('184.50', $credit['totals']['grand_total']);
        $returned = $this->returnRows($sale, $credit);
        (new ZatcaReturnPlanStore)->save($returned, $credit);
        $creditSnapshot = (new ZatcaSaleSnapshotFactory)->makeReturn($returned);
        self::assertSame(7, $creditSnapshot['schema_version']);
        foreach (['totals' => '185.50', 'adjustment' => '11.00', 'source' => '999999'] as $forgery => $value) {
            $forgedCredit = $creditSnapshot;
            if ($forgery === 'totals') { $forgedCredit['totals']['grand_total'] = $value; }
            if ($forgery === 'adjustment') { $forgedCredit['document_adjustments'][0]['amount'] = $value; }
            if ($forgery === 'source') { $forgedCredit['return_pricing']['line_links'][0]['product_sale_id'] = $value; }
            try {
                (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($forgedCredit, 'credit_note');
                self::fail('Forged categorized charge credit '.$forgery.' was accepted.');
            } catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
        $creditDocument = new ZatcaDocument(['document_type' => 'credit_note', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => $returned->reference_no,
            'icv' => 2, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $creditSnapshot]);
        $creditInvoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $creditDocument, $egs);
        $creditXml = (new SaleProUblGenerator)->generate($creditInvoice);
        self::assertTrue((new SaleProXmlValidator)->validate($creditXml));
        $creditAmounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($creditSnapshot, $creditXml, 'credit_note');
        self::assertSame('184.50', $creditAmounts['tax_inclusive_amount']);
        self::assertSame('13.50', $creditAmounts['vat_total']);
        $creditDocument->id = 998;
        $creditDocument->qr_code = base64_encode('PRINT TEST ONLY');
        foreach (['a4', '80mm', '58mm'] as $paper) {
            $html = view('zatcaintegrationksa::fiscal_document', ['document' => $creditDocument,
                'snapshot' => $creditSnapshot, 'paper' => $paper, 'amounts' => $creditAmounts,
                'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($creditXml, 'simulation')])->render();
            self::assertStringContainsString('184.50 SAR', $html);
            self::assertStringContainsString('Shipping charge', $html);
        }
        self::assertTrue(app(AccountingService::class)->recordSale($sale)->isPosted());
        $creditJournal = app(AccountingService::class)->recordSaleReturn($returned);
        self::assertTrue($creditJournal->isPosted(), $creditJournal->error ?? 'Categorized charge credit journal failed.');
        self::assertSame('184.5000', bcadd((string) $creditJournal->journalEntry->lines()->sum('credit'), '0', 4));
        config(['zatcaintegrationksa.categorized_charge_returns_enabled' => false]);
        self::assertSame(4, (new ZatcaReturnPlanStore)->load($returned)['version']);
        self::assertSame(7, (new ZatcaReturnPlanStore)->snapshot($returned)['schema_version']);
        Http::assertNothingSent();
    }

    public function test_categorized_sale_plan_freezes_locked_mappings_through_snapshot_xml_and_print(): void
    {
        $settings = new \Modules\ZatcaIntegrationKsa\Services\ZatcaTaxCategorySettings;
        $standardTax = \App\Models\Tax::create(['name' => 'SYNTHETIC STANDARD', 'rate' => 15, 'is_active' => true]);
        $exemptTax = \App\Models\Tax::create(['name' => 'SYNTHETIC EXEMPT', 'rate' => 0, 'is_active' => true]);
        $settings->save($standardTax->id, ['category' => 'S'], auth()->id());
        $settings->save($exemptTax->id, ['category' => 'E', 'reason_code' => 'VATEX-SA-29',
            'reason_text' => 'Synthetic financial service, never for a client'], auth()->id());
        $products = [];
        foreach ([$standardTax, $exemptTax] as $tax) {
            $products[] = \App\Models\Product::create(['name' => 'SYNTHETIC CATEGORY ITEM', 'code' => uniqid('CAT-'),
                'type' => 'standard', 'barcode_symbology' => 'C128', 'category_id' => 1, 'unit_id' => 1,
                'purchase_unit_id' => 1, 'sale_unit_id' => 1, 'cost' => 0, 'price' => 100,
                'qty' => 10, 'is_active' => true, 'tax_id' => $tax->id]);
        }
        $sale = Sale::create(['reference_no' => uniqid('CAT-DB-ONLY-'), 'user_id' => auth()->id(),
            'customer_id' => $this->customer->id, 'warehouse_id' => $this->warehouse->id, 'biller_id' => 1,
            'currency_id' => $this->currency->id, 'exchange_rate' => 1, 'item' => 2, 'total_qty' => 2,
            'total_discount' => 0, 'total_tax' => 13.50, 'total_price' => 215,
            'order_tax' => 0, 'order_tax_rate' => 0, 'order_discount' => 21.50, 'coupon_discount' => 0,
            'shipping_cost' => 0, 'grand_total' => 193.50, 'paid_amount' => 0, 'sale_status' => 1, 'payment_status' => 1]);
        $rows = [];
        foreach ($products as $index => $product) {
            $rows[] = Product_Sale::create(['sale_id' => $sale->id, 'product_id' => $product->id, 'qty' => 1,
                'sale_unit_id' => 0, 'net_unit_price' => 100, 'discount' => 0,
                'tax_rate' => $index === 0 ? 15 : 0, 'tax' => $index === 0 ? 15 : 0,
                'total' => $index === 0 ? 115 : 100]);
        }
        $plan = (new \Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedPricingPlan)->calculate([
            ['source_line_id' => (string) $rows[0]->id, 'quantity' => '1', 'taxable_amount' => '100',
                'vat_amount' => '15', 'line_total' => '115', 'tax' => $settings->resolve($standardTax->id)],
            ['source_line_id' => (string) $rows[1]->id, 'quantity' => '1', 'taxable_amount' => '100',
                'vat_amount' => '0', 'line_total' => '100', 'tax' => $settings->resolve($exemptTax->id)],
        ], ['order_discount' => '21.50']);
        $store = new ZatcaPricingPlanStore;
        try { $store->save($sale, $plan); self::fail('Closed categorized gates allowed a new pricing plan.'); }
        catch (\RuntimeException) { self::assertNull($store->load($sale)); }
        config(['zatcaintegrationksa.adjusted_sales_enabled' => true,
            'zatcaintegrationksa.categorized_sales_enabled' => true]);
        $store->save($sale, $plan);
        self::assertSame($plan, $store->load($sale));
        DB::table('zatca_tax_category_mappings')->where('tax_id', $exemptTax->id)
            ->update(['reason_text' => 'Subsequent configuration change']);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame(4, $snapshot['schema_version']);
        self::assertSame('Synthetic financial service, never for a client', $snapshot['lines'][1]['tax']['reason_text']);
        $forged = $snapshot;
        $forged['lines'][1]['tax']['reason_text'] = 'Changed after sale';
        try {
            (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($forged, 'invoice');
            self::fail('A changed snapshot reason was accepted.');
        } catch (\InvalidArgumentException) { self::assertTrue(true); }
        $forged = $snapshot;
        $forged['schema_version'] = 2;
        try {
            (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($forged, 'invoice');
            self::fail('The v3 plan was accepted as a legacy v2 snapshot.');
        } catch (\InvalidArgumentException) { self::assertTrue(true); }

        $egs = new ZatcaEgsUnit(['invoice_types' => '1100', 'seller_name' => 'Synthetic XML Test Seller',
            'vat_number' => '300000000000003', 'crn' => '1234567890', 'street' => 'Test Street',
            'building_number' => '1234', 'additional_number' => '5678', 'district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214', 'country_code' => 'SA']);
        $document = new ZatcaDocument(['document_type' => 'invoice', 'invoice_subtype' => 'simplified',
            'uuid' => '11111111-1111-4111-8111-111111111111', 'invoice_number' => $sale->reference_no,
            'icv' => 1, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
        $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $document, $egs);
        self::assertInstanceOf(\Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedInvoice::class, $invoice);
        $xml = (new SaleProUblGenerator)->generate($invoice);
        self::assertTrue((new SaleProXmlValidator)->validate($xml));
        $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'invoice');
        self::assertSame('193.50', $amounts['tax_inclusive_amount']);
        self::assertSame('13.50', $amounts['vat_total']);
        $document->id = 999;
        $document->qr_code = base64_encode('PRINT TEST ONLY');
        foreach (['a4', '80mm', '58mm'] as $paper) {
            $html = view('zatcaintegrationksa::fiscal_document', ['document' => $document,
                'snapshot' => $snapshot, 'paper' => $paper, 'amounts' => $amounts,
                'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation')])->render();
            self::assertStringContainsString('VATEX-SA-29', $html);
            self::assertStringContainsString('193.50 SAR', $html);
        }
        $storedEgs = ZatcaEgsUnit::create(['warehouse_id' => $sale->warehouse_id, 'environment' => 'simulation',
            'egs_uuid' => (string) \Illuminate\Support\Str::uuid(), 'organization_name' => 'DB TEST ONLY',
            'organization_unit_name' => 'Synthetic branch', 'common_name' => 'Test', 'vat_number' => '300000000000003',
            'seller_name' => 'DB TEST ONLY', 'crn' => '1234567890', 'business_category' => 'Test',
            'street' => 'Test Street', 'building_number' => '1234', 'district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214']);
        ZatcaDocument::create(['uuid' => (string) \Illuminate\Support\Str::uuid(),
            'egs_unit_id' => $storedEgs->id, 'warehouse_id' => $sale->warehouse_id,
            'source_type' => 'sale', 'source_id' => $sale->id, 'invoice_number' => $sale->reference_no,
            'document_type' => 'invoice', 'invoice_subtype' => 'simplified', 'environment' => 'simulation',
            'icv' => 1, 'previous_hash' => 'TEST-ONLY', 'snapshot' => $snapshot, 'status' => 'reported']);
        try {
            (new ZatcaReturnPlanStore)->prepare($sale, [['source_line_id' => (string) $rows[1]->id, 'quantity' => '1']]);
            self::fail('A categorized return reached the legacy persisted-credit path.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('Categorized fiscal returns are awaiting', $error->getMessage());
            self::assertSame(0, Returns::where('sale_id', $sale->id)->count());
        }
        config(['zatcaintegrationksa.categorized_returns_enabled' => true]);
        $credits = new ZatcaReturnPlanStore;
        $first = $credits->prepare($sale, [['source_line_id' => (string) $rows[1]->id, 'quantity' => '0.4']]);
        self::assertSame(3, $first['version']);
        self::assertSame('36.00', $first['totals']['grand_total']);
        $savedCredit = $this->returnRows($sale, $first);
        $credits->save($savedCredit, $first);
        self::assertSame($first, $credits->load($savedCredit)['plan']);
        $creditSnapshot = $credits->snapshot($savedCredit);
        self::assertSame(5, $creditSnapshot['schema_version']);
        self::assertSame('E', $creditSnapshot['lines'][0]['tax']['category']);
        $forgedCredit = $creditSnapshot;
        $forgedCredit['lines'][0]['tax']['reason_text'] = 'Changed after credit';
        try {
            (new \Modules\ZatcaIntegrationKsa\Services\ZatcaSnapshotPricing)->validate($forgedCredit, 'credit_note');
            self::fail('A changed categorized credit reason was accepted.');
        } catch (\InvalidArgumentException) { self::assertTrue(true); }
        $creditDocument = new ZatcaDocument(['document_type' => 'credit_note', 'invoice_subtype' => 'simplified',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'invoice_number' => 'SYNTHETIC-CREDIT-ONLY',
            'icv' => 2, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $creditSnapshot]);
        $creditInvoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
            ->invoke(new CorecaveZatcaEngine, $creditDocument, $egs);
        self::assertInstanceOf(\Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedInvoice::class, $creditInvoice);
        $creditXml = (new SaleProUblGenerator)->generate($creditInvoice);
        self::assertTrue((new SaleProXmlValidator)->validate($creditXml));
        $creditAmounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($creditSnapshot, $creditXml, 'credit_note');
        self::assertSame('36.00', $creditAmounts['tax_inclusive_amount']);
        $creditDocument->id = 998;
        $creditDocument->qr_code = base64_encode('PRINT TEST ONLY');
        foreach (['a4', '80mm', '58mm'] as $paper) {
            $html = view('zatcaintegrationksa::fiscal_document', ['document' => $creditDocument,
                'snapshot' => $creditSnapshot, 'paper' => $paper, 'amounts' => $creditAmounts,
                'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($creditXml, 'simulation')])->render();
            self::assertStringContainsString('VATEX-SA-29', $html);
            self::assertStringContainsString('36.00 SAR', $html);
        }
        config(['zatcaintegrationksa.fractional_categorized_returns_enabled' => true]);
        $second = $credits->prepare($sale, [['source_line_id' => (string) $rows[1]->id, 'quantity' => '0.6']]);
        self::assertSame(3, $second['version'], 'Existing v3 history must not switch to v5 halfway through a sale.');
        self::assertSame('54.00', $second['totals']['grand_total']);
        $lastCredit = $this->returnRows($sale, $second);
        $credits->save($lastCredit, $second);
        $remaining = $credits->load($lastCredit)['plan']['remaining_lines'];
        self::assertCount(1, $remaining);
        self::assertSame((string) $rows[0]->id, $remaining[0]['source_line_id']);
        self::assertSame('103.50', $remaining[0]['line_total']);
        try {
            $store->save($sale, (new \Modules\ZatcaIntegrationKsa\Services\ZatcaCategorizedPricingPlan)->calculate([
                ['source_line_id' => (string) $rows[0]->id, 'quantity' => '1', 'taxable_amount' => '100',
                    'vat_amount' => '15', 'line_total' => '115', 'tax' => $settings->resolve($standardTax->id)],
                ['source_line_id' => (string) $rows[1]->id, 'quantity' => '1', 'taxable_amount' => '100',
                    'vat_amount' => '0', 'line_total' => '100', 'tax' => $settings->resolve($exemptTax->id)],
            ], ['order_discount' => '21.50']));
            self::fail('An updated mapping replaced the original pricing plan.');
        } catch (\RuntimeException) { self::assertSame($plan, $store->load($sale)); }
        Http::assertNothingSent();
    }

    public function test_snapshot_refuses_mismatched_active_tenant_before_permission_queries(): void
    {
        [$sale] = $this->plannedSale();
        $original = DB::getDefaultConnection();
        $sale->setConnection($original);
        // An unconfigured default cannot accidentally reach a landlord/live DB.
        DB::setDefaultConnection('zatca_forbidden_default');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('active tenant connection to match the source sale connection');
            (new ZatcaSaleSnapshotFactory)->make($sale);
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    public function test_discounted_credit_plan_from_persisted_original_matches_engine_xml_and_print(): void
    {
        [$sale] = $this->plannedSale();
        $original = (new ZatcaSaleSnapshotFactory)->make($sale);
        $calculator = new ZatcaDiscountedReturnPlan;
        $egs = new ZatcaEgsUnit(['invoice_types' => '1100', 'seller_name' => 'Synthetic Credit Test Seller',
            'vat_number' => '300000000000003', 'crn' => '1234567890', 'street' => 'Test Street',
            'building_number' => '1234', 'additional_number' => '5678', 'district' => 'Test District',
            'city' => 'Riyadh', 'postal_code' => '12214', 'country_code' => 'SA']);
        $history = [];
        $creditedGross = $creditedVat = '0.00';
        $sourceId = $original['lines'][0]['source_line_id'];
        for ($index = 1; $index <= 2; $index++) {
            $plan = $calculator->calculate($original, [['source_line_id' => $sourceId, 'quantity' => '0.5']], $history);
            $plan = $calculator->restore($original, json_decode(json_encode($plan, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
            // Explicit offline adapter fixture. Production makeReturn is NOT
            // enabled by this test: its persistence/preview rollout is pending.
            $snapshot = ['schema_version' => 1, 'currency' => 'SAR', 'issue_at' => '2026-09-23 12:00:00',
                'supply_at' => '2026-09-23', 'payment_method' => 'Cash', 'invoice_subtype' => 'simplified',
                'buyer' => null, 'original_invoice_number' => $sale->reference_no,
                'reason' => 'Synthetic discounted partial return', 'lines' => $plan['lines'], 'totals' => $plan['totals']];
            $document = new ZatcaDocument(['document_type' => 'credit_note', 'invoice_subtype' => 'simplified',
                'uuid' => '11111111-1111-4111-8111-11111111111'.$index, 'invoice_number' => 'CREDIT-TEST-'.$index,
                'icv' => $index, 'previous_hash' => base64_encode(hash('sha256', '0', true)), 'snapshot' => $snapshot]);
            $invoice = (new \ReflectionMethod(CorecaveZatcaEngine::class, 'buildInvoice'))
                ->invoke(new CorecaveZatcaEngine, $document, $egs);
            $xml = (new SaleProUblGenerator)->generate($invoice);
            $amounts = (new ZatcaFiscalPrintAmounts)->fromSnapshot($snapshot, $xml, 'credit_note');
            self::assertSame('45.00', $amounts['tax_exclusive_amount']);
            self::assertSame('6.75', $amounts['vat_total']);
            self::assertSame('51.75', $amounts['tax_inclusive_amount']);
            self::assertSame(51.75, $invoice->getTotalWithVat());
            self::assertStringContainsString('<cbc:ID>'.$sale->reference_no.'</cbc:ID>', $xml);
            self::assertSame([], $amounts['adjustments'], 'The original discount must not be deducted twice.');
            $document->id = 999;
            $document->qr_code = base64_encode('SYNTHETIC CREDIT ONLY');
            foreach (['a4', '80mm', '58mm'] as $paper) {
                $html = view('zatcaintegrationksa::fiscal_document', ['document' => $document,
                    'snapshot' => $snapshot, 'amounts' => $amounts, 'paper' => $paper,
                    'seller' => (new \App\Services\ZatcaInvoicePresentation)->fromXml($xml, 'simulation')])->render();
                self::assertStringContainsString('Credit Note', $html);
                self::assertStringContainsString('51.75 SAR', $html);
                self::assertStringContainsString('6.75 SAR', $html);
            }
            $creditedGross = bcadd($creditedGross, $plan['totals']['grand_total'], 2);
            $creditedVat = bcadd($creditedVat, $plan['totals']['vat_total'], 2);
            foreach ($plan['cumulative'] as $entry) {
                $id = $entry['source_line_id'];
                unset($entry['source_line_id']);
                $history[$id] = $entry;
            }
        }
        self::assertSame('103.50', $creditedGross);
        self::assertSame('13.50', $creditedVat);
        self::assertSame(0, DB::table('returns')->where('sale_id', $sale->id)->count());
        self::assertSame(0, DB::table('payments')->where('sale_id', $sale->id)->count());
        Http::assertNothingSent();
    }

    public function test_ordinary_persisted_sale_keeps_the_unadjusted_snapshot(): void
    {
        [$sale] = $this->plannedSale();
        DB::table('zatca_sale_pricing_plans')->where('sale_id', $sale->id)->delete();
        DB::table('sales')->where('id', $sale->id)->update(['order_discount' => 0, 'total_tax' => 15, 'grand_total' => 115]);
        $snapshot = (new ZatcaSaleSnapshotFactory)->make($sale);
        self::assertSame(1, $snapshot['schema_version']);
        self::assertArrayNotHasKey('pricing_plan', $snapshot);
        self::assertSame(115.0, $snapshot['totals']['grand_total']);
        self::assertSame(15.0, $snapshot['totals']['vat_total']);
    }

    public function test_changed_persisted_source_is_rejected_before_snapshot(): void
    {
        [$sale] = $this->plannedSale();
        DB::table('product_sales')->where('sale_id', $sale->id)->update(['tax' => 14]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('persisted original sale lines');
        (new ZatcaSaleSnapshotFactory)->make($sale);
    }

    public function test_unplanned_adjusted_sale_cannot_bypass_snapshot_guard(): void
    {
        [$sale] = $this->plannedSale();
        // Delete only the transaction-scoped fixture to model an old unplanned sale.
        DB::table('zatca_sale_pricing_plans')->where('sale_id', $sale->id)->delete();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported fiscal adjustment');
        (new ZatcaSaleSnapshotFactory)->make($sale);
    }

    public function test_legacy_policy_cannot_post_planned_sale_as_gross_revenue(): void
    {
        [$sale] = $this->plannedSale();
        AccountingConfig::findOrFail(1)->update(['sales_tax_policy_version' => null, 'sales_tax_policy_effective_at' => null]);
        $result = app(AccountingService::class)->recordSale($sale);
        self::assertFalse($result->success);
        self::assertStringContainsString('Legacy gross-revenue posting is not permitted', $result->error);
        self::assertSame(0, $this->journals($sale));
    }

    public function test_changed_sale_amount_fails_without_creating_a_journal(): void
    {
        [$sale] = $this->plannedSale();
        DB::table('sales')->where('id', $sale->id)->update(['grand_total' => 104]);
        $result = app(AccountingService::class)->recordSale($sale->fresh());
        self::assertFalse($result->success);
        self::assertStringContainsString('does not match its pricing plan', $result->error);
        self::assertSame(0, $this->journals($sale));
        self::assertSame('failed', $sale->fresh()->accounting_status);
    }

    public function test_missing_module_cannot_post_saved_plan_with_legacy_fallback(): void
    {
        [$sale] = $this->plannedSale();
        $this->app->instance(ZatcaIntegrationService::class, new class extends ZatcaIntegrationService {
            public function moduleIsAvailable(): bool { return false; }
        });
        $result = app(AccountingService::class)->recordSale($sale);
        self::assertFalse($result->success);
        self::assertStringContainsString('Restore the ZATCA module', $result->error);
        self::assertSame(0, $this->journals($sale));
    }
}

<?php

namespace Modules\ZatcaIntegrationKsa\Tests\Unit;

use App\Models\Sale;
use App\Services\ZatcaIntegrationService;
use App\Services\TaxAccountingComponentService;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\MySqlConnection;
use Mockery;
use Modules\ZatcaIntegrationKsa\Services\ZatcaGrossDiscountPlan;
use Modules\ZatcaIntegrationKsa\Services\ZatcaPricingPlanStore;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class ZatcaPricingPlanStoreTest extends TestCase
{
    private $previousResolver;
    private array $connections;
    private $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousContainer = Container::getInstance();
        Container::setInstance(new Container);
        $this->connections = ['tenant_a' => new PricingPlanFixtureConnection, 'tenant_b' => new PricingPlanFixtureConnection];
        $resolver = Mockery::mock(ConnectionResolverInterface::class);
        $resolver->shouldReceive('connection')->andReturnUsing(function ($name) {
            if (! isset($this->connections[$name])) { throw new RuntimeException('Default/landlord connection must not be used.'); }
            return $this->connections[$name];
        });
        Model::setConnectionResolver($resolver);
    }

    protected function tearDown(): void
    {
        if ($this->previousResolver) { Model::setConnectionResolver($this->previousResolver); }
        else { Model::unsetConnectionResolver(); }
        Mockery::close();
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    private function sale(string $tenant = 'tenant_a'): Sale
    {
        $sale = new Sale;
        $sale->id = 50;
        return $sale->setConnection($tenant);
    }

    private function plan(string $discount = '11.50'): array
    {
        return (new ZatcaGrossDiscountPlan)->calculate([['source_line_id' => '7', 'quantity' => '1',
            'taxable_amount' => '100', 'vat_amount' => '15', 'vat_rate' => '15', 'line_total' => '115']], ['order_discount' => $discount]);
    }

    public function test_persists_once_and_loads_frozen_values_from_the_source_connection(): void
    {
        $store = new ZatcaPricingPlanStore;
        $plan = $this->plan();
        $store->save($this->sale(), $plan);
        $store->save($this->sale(), $plan);
        self::assertSame(1, $this->connections['tenant_a']->inserts);
        self::assertSame($plan, $store->load($this->sale()));
        self::assertNull($store->load($this->sale('tenant_b')));
        self::assertSame(0, $this->connections['tenant_b']->inserts);
        self::assertStringContainsString('for update', $this->connections['tenant_a']->queries[0]);
        self::assertStringContainsString('product_sales', $this->connections['tenant_a']->queries[2]);
        self::assertStringContainsString('for update', $this->connections['tenant_a']->queries[2]);
    }

    public function test_cannot_write_outside_the_sale_transaction(): void
    {
        $this->connections['tenant_a']->depth = 0;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('inside the sale transaction');
        try { (new ZatcaPricingPlanStore)->save($this->sale(), $this->plan()); }
        finally { self::assertSame([], $this->connections['tenant_a']->queries); }
    }

    public function test_headers_and_original_line_links_must_match_before_persistence(): void
    {
        foreach (['grand_total', 'total_tax', 'total_price', 'order_discount', 'coupon_discount', 'line_id', 'currency', 'status'] as $field) {
            $connection = $this->connections['tenant_a'] = new PricingPlanFixtureConnection;
            if ($field === 'line_id') { $connection->line['id'] = 8; }
            elseif ($field === 'currency') { $connection->currency = 'USD'; }
            elseif ($field === 'status') { $connection->sale['sale_status'] = 3; }
            else { $connection->sale[$field] = '999.00'; }
            try {
                (new ZatcaPricingPlanStore)->save($this->sale(), $this->plan());
                self::fail('Mismatched sale pricing persisted.');
            } catch (RuntimeException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
            self::assertSame(0, $connection->inserts);
        }
    }

    public function test_existing_plan_cannot_be_replaced_even_if_sale_header_was_changed(): void
    {
        $store = new ZatcaPricingPlanStore;
        $store->save($this->sale(), $this->plan());
        $this->connections['tenant_a']->sale['grand_total'] = '92.00';
        $this->connections['tenant_a']->sale['total_tax'] = '12.00';
        $this->connections['tenant_a']->sale['order_discount'] = '23.00';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('immutable');
        try { $store->save($this->sale(), $this->plan('23.00')); }
        finally { self::assertSame(1, $this->connections['tenant_a']->inserts); }
    }

    public function test_load_revalidates_stored_payload_without_repricing_current_sale(): void
    {
        $store = new ZatcaPricingPlanStore;
        $store->save($this->sale(), $this->plan());
        $this->connections['tenant_a']->sale['grand_total'] = '999';
        self::assertSame('103.50', $store->load($this->sale())['totals']['tax_inclusive_amount']);
        $bad = $this->plan();
        $bad['totals']['tax_inclusive_amount'] = '999.00';
        $this->connections['tenant_a']->stored['payload'] = json_encode($bad, JSON_THROW_ON_ERROR);
        $this->expectException(\InvalidArgumentException::class);
        $store->load($this->sale());
    }

    private function bridge(bool $available): ZatcaIntegrationService
    {
        return new class($available) extends ZatcaIntegrationService {
            public function __construct(private bool $available) {}
            public function moduleIsAvailable(): bool { return $this->available; }
        };
    }

    public function test_accounting_uses_frozen_discounted_vat_and_net_revenue_on_the_source_tenant(): void
    {
        (new ZatcaPricingPlanStore)->save($this->sale(), $this->plan());
        Container::getInstance()->instance(ZatcaIntegrationService::class, $this->bridge(true));
        // The passed model is intentionally not hydrated with totals: posting
        // must verify persisted data instead of trusting caller-supplied totals.
        $components = (new TaxAccountingComponentService)->sale($this->sale());
        self::assertSame(['gross' => '103.5000', 'tax' => '13.5000', 'revenue' => '90.0000',
            'line_tax' => '15.0000', 'order_tax' => '0.0000', 'document_allowance_tax_reduction' => '1.5000', 'document_charge_tax' => '0.0000'], $components);
        self::assertSame($components['gross'], bcadd($components['tax'], $components['revenue'], 4));
        self::assertNull($this->bridge(true)->saleAccountingComponents($this->sale('tenant_b')));
        self::assertSame(0, $this->connections['tenant_b']->inserts);
        // A fully returned sale still has the original sale accounting evidence.
        $this->connections['tenant_a']->sale['sale_status'] = 4;
        self::assertSame($components, (new TaxAccountingComponentService)->sale($this->sale()));
    }

    public function test_missing_module_or_disabled_module_cannot_bypass_a_saved_plan(): void
    {
        (new ZatcaPricingPlanStore)->save($this->sale(), $this->plan());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Restore the ZATCA module');
        $this->bridge(false)->saleAccountingComponents($this->sale());
    }

    public function test_no_table_or_no_plan_preserves_optional_module_behavior(): void
    {
        self::assertNull($this->bridge(false)->saleAccountingComponents($this->sale()));
        $this->connections['tenant_a']->queries = [];
        $this->connections['tenant_a']->hasPlanTable = false;
        self::assertNull($this->bridge(false)->saleAccountingComponents($this->sale()));
        self::assertSame([], $this->connections['tenant_a']->queries);
    }

    public function test_changed_persisted_sale_is_not_posted_from_a_stale_plan(): void
    {
        (new ZatcaPricingPlanStore)->save($this->sale(), $this->plan());
        $this->connections['tenant_a']->sale['grand_total'] = '104.00';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('grand_total does not match');
        $this->bridge(true)->saleAccountingComponents($this->sale());
    }

    public function test_corrupt_plan_is_not_silently_replaced_by_legacy_accounting(): void
    {
        (new ZatcaPricingPlanStore)->save($this->sale(), $this->plan());
        $bad = $this->plan();
        $bad['totals']['vat_total'] = '15.00';
        $this->connections['tenant_a']->stored['payload'] = json_encode($bad, JSON_THROW_ON_ERROR);
        $this->expectException(\InvalidArgumentException::class);
        $this->bridge(true)->saleAccountingComponents($this->sale());
    }

    public function test_legacy_accounting_and_source_mutation_have_explicit_plan_guards(): void
    {
        $root = dirname(__DIR__, 4);
        $accounting = file_get_contents($root.'/app/Services/AccountingService.php');
        self::assertStringContainsString('Legacy gross-revenue posting is not permitted.', $accounting);
        $bridge = file_get_contents($root.'/app/Services/ZatcaIntegrationService.php');
        $method = substr($bridge, strpos($bridge, 'public function isSourceLocked('));
        $method = substr($method, 0, strpos($method, 'public function qrForSale('));
        self::assertStringContainsString("Schema::hasTable('zatca_sale_pricing_plans')", $method);
        self::assertStringContainsString("->where('sale_id', \$sourceId)->exists()", $method);
    }
}

/** Query-builder fixture only: real PDO, schema changes and transactions forbidden. */
class PricingPlanFixtureConnection extends MySqlConnection
{
    public bool $hasPlanTable = true;
    public int $depth = 1;
    public int $inserts = 0;
    public string $currency = 'SAR';
    public array $queries = [];
    public ?array $stored = null;
    public array $sale = ['id' => 50, 'currency_id' => 3, 'sale_status' => 1,
        'grand_total' => '103.50', 'total_tax' => '13.50', 'total_price' => '115.00',
        'order_discount' => '11.50', 'coupon_discount' => '0.00'];
    public array $line = ['id' => 7, 'sale_id' => 50, 'qty' => '1', 'tax_rate' => '15', 'tax' => '15', 'total' => '115'];

    public function __construct()
    {
        parent::__construct(static fn () => throw new RuntimeException('No real PDO is allowed.'), 'isolated_pricing_fixture');
    }

    public function transactionLevel() { return $this->depth; }

    public function getSchemaBuilder()
    {
        return new class($this) extends \Illuminate\Database\Schema\MySqlBuilder {
            public function hasTable($table)
            {
                if ($table !== 'zatca_sale_pricing_plans') { throw new RuntimeException('Unexpected schema inspection.'); }
                return $this->connection->hasPlanTable;
            }
        };
    }

    public function select($query, $bindings = [], $useReadPdo = true)
    {
        $this->queries[] = $query;
        if (str_contains($query, 'from `currencies`') && $bindings === [3]) { return [(object) ['code' => $this->currency]]; }
        if ($bindings !== [50]) { throw new RuntimeException('Unexpected source sale binding.'); }
        if (str_starts_with($query, 'select exists(') && str_contains($query, '`zatca_sale_pricing_plans`')) {
            return [(object) ['exists' => $this->stored !== null]];
        }
        if (str_contains($query, 'from `sales`')) { return [(object) $this->sale]; }
        if (str_contains($query, 'from `product_sales`')) { return [(object) $this->line]; }
        if (str_contains($query, 'from `zatca_sale_pricing_plans`')) { return $this->stored ? [(object) $this->stored] : []; }
        throw new RuntimeException('Unexpected fixture query.');
    }

    public function insert($query, $bindings = [], $sequence = null)
    {
        if (! preg_match('/^insert into `zatca_sale_pricing_plans` \(([^)]+)\)/', $query, $matches) || $this->stored) {
            throw new RuntimeException('Unexpected insert or duplicate pricing plan.');
        }
        $columns = array_map(static fn ($name) => trim($name, ' `'), explode(',', $matches[1]));
        $this->stored = array_combine($columns, $bindings);
        $this->inserts++;
        return true;
    }
}

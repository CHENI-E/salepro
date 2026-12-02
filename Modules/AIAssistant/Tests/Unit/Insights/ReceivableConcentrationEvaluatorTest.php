<?php

namespace Modules\AIAssistant\Tests\Unit\Insights;

use App\Models\Customer;
use App\Models\CustomerGroup;
use App\Models\Sale;
use App\Models\User;
use App\Models\Warehouse;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\AIAssistant\DTO\InsightSeverity;
use Modules\AIAssistant\Security\AssistantAccessContext;
use Modules\AIAssistant\Services\Insights\Evaluators\Finance\ReceivableConcentrationEvaluator;
use Tests\TestCase;

class ReceivableConcentrationEvaluatorTest extends TestCase
{
    use DatabaseTransactions;

    protected ReceivableConcentrationEvaluator $evaluator;
    protected CustomerGroup $customerGroup;
    protected Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement("SET SESSION sql_mode=''");
        $this->evaluator = app(ReceivableConcentrationEvaluator::class);

        $this->warehouse = Warehouse::withoutGlobalScope('authorized_warehouse')->firstOrCreate(
            ['id' => 1],
            ['name' => 'Main Warehouse', 'address' => 'Addr 1', 'is_active' => true]
        );

        $this->customerGroup = CustomerGroup::firstOrCreate(
            ['name' => 'General'],
            ['percentage' => '0', 'is_active' => true]
        );
    }

    private function createContext(): AssistantAccessContext
    {
        $admin = new User(['id' => 1, 'role_id' => 1, 'is_active' => true]);
        return AssistantAccessContext::fromUser($admin);
    }

    private function createCustomerWithDue(string $name, float $dueAmount): Customer
    {
        $customer = Customer::create([
            'name' => $name,
            'customer_group_id' => $this->customerGroup->id,
            'company_name' => 'Co ' . $name,
            'email' => strtolower($name) . '_' . uniqid() . '@example.test',
            'phone_number' => '12345678',
            'address' => 'Test Address',
            'city' => 'City',
            'opening_balance' => 0,
            'is_active' => true,
        ]);

        Sale::create([
            'reference_no' => 'S-CONC-' . uniqid(),
            'user_id' => 1,
            'customer_id' => $customer->id,
            'warehouse_id' => $this->warehouse->id,
            'biller_id' => 1,
            'item' => 1,
            'total_qty' => 1,
            'total_price' => $dueAmount,
            'grand_total' => $dueAmount,
            'paid_amount' => 0,
            'payment_status' => 1, // pending
            'sale_status' => 1,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        return $customer;
    }

    public function test_detects_high_concentration_and_flags_warning(): void
    {
        // 3 customers with dues:
        // C1: 7,000,000, C2: 2,000,000, C3: 1,000,000 -> Total >= 10,000,000
        // Top 2 concentration will be >= 60%
        $this->createCustomerWithDue('TopDebtorA', 7000000);
        $this->createCustomerWithDue('TopDebtorB', 2000000);
        $this->createCustomerWithDue('SmallDebtorC', 1000000);

        $context = $this->createContext();
        $result = $this->evaluator->evaluate($context);

        $this->assertNotNull($result);
        $this->assertTrue($result->hasCondition);
        $this->assertEquals(InsightSeverity::WARNING, $result->severity);
        $this->assertGreaterThanOrEqual(10000000.0, $result->metrics['total_outstanding']);
        $this->assertGreaterThanOrEqual(3, $result->metrics['customer_count']);
        $this->assertGreaterThanOrEqual(60.0, $result->metrics['top_debtors_concentration_percent']);
    }

    public function test_single_debtor_flags_attention(): void
    {
        $this->createCustomerWithDue('SingleDebtor', 500);

        $context = $this->createContext();
        $result = $this->evaluator->evaluate($context);

        $this->assertNotNull($result);
        $this->assertTrue($result->hasCondition);
        $this->assertContains($result->severity, [InsightSeverity::ATTENTION, InsightSeverity::WARNING]);
        $this->assertGreaterThanOrEqual(500.0, $result->metrics['total_outstanding']);
    }
}

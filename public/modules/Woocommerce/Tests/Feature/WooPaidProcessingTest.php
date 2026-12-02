<?php
namespace Modules\Woocommerce\Tests\Feature;

use App\Models\{Sale,Payment,Customer};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Woocommerce\Models\{WooP0Order,WooCommerceWebhookReceipt};
use Modules\Woocommerce\Services\P0\{WooOrderProcessor,WooStockPublisher};
use Tests\TestCase;

class WooPaidProcessingTest extends TestCase
{
    use DatabaseTransactions;
    use \Modules\Woocommerce\Tests\Support\WooP0Fixture { setUp as protected setUpWoo; }
    use \Modules\Woocommerce\Tests\Support\WooPaidFixture;

    protected function setUp(): void { $this->setUpWoo();$this->enableExternalCollections(); }
    private function process(array $source): WooP0Order
    {
        $this->client->queue('GET','orders/8001',$source);
        if (!WooP0Order::where('setting_id',$this->setting->id)->whereNotNull('sale_id')->exists()) $this->client->queue('GET','products/7001',$this->remoteProduct);
        return app(WooOrderProcessor::class)->process($this->setting->id,8001);
    }
    private function paymentCount(): int { return DB::table('external_collection_receipts')->where('source','connection:'.$this->setting->id)->count(); }

    public function test_paid_create_preserves_external_identity_clearing_and_unverified_settlement(): void
    {
        DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->update(['cod_credit_limit'=>0]);
        $row=$this->process($this->paidSource());$this->assertSame('committed',$row->state,$row->code);
        $sale=Sale::findOrFail($row->sale_id);$payment=$sale->payments()->sole();
        $this->assertEquals(40,$sale->paid_amount);$this->assertEquals(0,Customer::findOrFail($row->customer_id)->credit_limit);
        $this->assertSame('External collection',$payment->paying_method);$this->assertNull($payment->cash_register_id);
        $this->assertSame('reported_collected',$row->payment_state);$this->assertSame('unverified',$row->settlement_state);
        $this->assertSame('p0-payment-8001',$row->payment_result['payment_reference']);
        $lines=DB::table('journal_lines')->whereIn('journal_entry_id',$row->payment_result['journal_ids']);
        $this->assertEquals(40,(clone $lines)->where('accounting_account_id',$this->externalPolicy['accounting_account_id'])->sum('debit'));
        $this->assertEquals(40,(clone $lines)->sum('credit'));
        $again=$this->process($this->paidSource());$this->assertSame('replayed',$again->code);$this->assertSame($row->sale_id,$again->sale_id);
        $this->assertSame(1,$this->paymentCount());$this->assertEquals(8,$this->product->fresh()->qty);
        $this->assertSame([0],array_values(array_unique($this->client->requestTransactionDepths)));
    }

    public function test_late_paid_update_appends_to_cod_sale_once_without_stock_change(): void
    {
        $cod=$this->process($this->order);$this->assertSame('committed',$cod->state,$cod->code);
        $generation=DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->value('generation');
        // Exercise an existing B1 row with no new fingerprint/state backfill.
        $cod->update(['business_hash'=>null,'payment_state'=>'unknown']);
        $paid=$this->paidSource();$paid['date_modified_gmt']='2026-10-08T13:00:00';
        $next=$this->process($paid);$this->assertSame('payment_recognized',$next->code);$this->assertSame($cod->sale_id,$next->sale_id);
        $this->assertSame(1,$this->paymentCount());$this->assertEquals(40,Sale::findOrFail($cod->sale_id)->paid_amount);
        $this->assertSame($generation,DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->value('generation'));
        $this->assertSame('replayed',$this->process($paid)->code);$this->assertEquals(8,$this->product->fresh()->qty);
        $this->assertSame('remote_snapshot_older',$this->process($this->order)->code);$this->assertSame(1,$this->paymentCount());
    }

    public function test_pending_online_then_paid_current_fetch_creates_only_one_sale(): void
    {
        $pending=array_replace($this->order,['payment_method'=>'stripe','status'=>'pending']);
        $row=$this->process($pending);$this->assertSame('blocked',$row->state);$this->assertNull($row->sale_id);$this->assertSame('awaiting_payment',$row->payment_state);
        $paid=$this->process($this->paidSource());$this->assertSame('committed',$paid->state,$paid->code);$this->assertSame(1,$this->paymentCount());
    }

    public static function changed(): array
    {
        return [['transaction_id','different'],['currency','ZZZ'],['total','41.00'],['payment_method','sandbox_reported'],['date_paid_gmt',null]];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('changed')]
    public function test_changed_financial_evidence_never_posts_again(string $field,mixed $value): void
    {
        $first=$this->process($this->paidSource());$this->assertSame('committed',$first->state,$first->code);
        $source=$this->paidSource();$source[$field]=$value;$last=$this->process($source);
        $this->assertContains($last->state,['conflict','blocked']);$this->assertSame('reported_collected_review',$last->payment_state);
        $this->assertSame(1,$this->paymentCount());$this->assertSame(1,Payment::where('sale_id',$first->sale_id)->count());$this->assertEquals(8,$this->product->fresh()->qty);
        $this->assertSame($value,$last->latest_snapshot[$field]);
    }

    public static function held(): array
    {
        return [['status','cancelled'],['status','refunded'],['status','failed'],['status','pending'],['status','on-hold'],['refunds',[['id'=>90,'total'=>'5.00']]],['transaction_id',''],['payment_method','unknown_gateway']];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('held')]
    public function test_unsupported_current_state_is_durable_without_financial_or_stock_effect(string $field,mixed $value): void
    {
        $source=$this->paidSource();$source[$field]=$value;$row=$this->process($source);
        $this->assertSame('blocked',$row->state,$row->code);$this->assertNull($row->sale_id);$this->assertSame(0,$this->paymentCount());$this->assertEquals(10,$this->product->fresh()->qty);
        $this->assertSame($value,$row->latest_snapshot[$field]);
    }

    public function test_missing_mapping_revocation_and_financial_permission_are_safe(): void
    {
        config(['external_collections.sources'=>[]]);$this->assertSame('external_collection_configuration_required',$this->process($this->paidSource())->code);
        config(['external_collections.sources'=>['connection:'.$this->setting->id=>$this->externalPolicy]]);
        DB::table('account_mappings')->where('mapped_type',\App\Models\Account::class)->where('mapped_id',$this->externalPolicy['account_id'])->delete();
        $this->assertSame('approved_clearing_mapping_required',$this->process($this->paidSource())->code);
        $this->setting->update(['sync_enabled'=>false]);$requests=count($this->client->requests);
        $this->assertSame('connection_disabled',app(WooOrderProcessor::class)->process($this->setting->id,8001)->code);
        $this->assertCount($requests,$this->client->requests);$this->assertSame(0,$this->paymentCount());$this->assertEquals(10,$this->product->fresh()->qty);
    }

    public function test_accounting_failure_rolls_back_then_retry_creates_once(): void
    {
        $real=app(\App\Services\AccountingService::class);$customers=Customer::count();
        $this->mock(\App\Services\AccountingService::class,fn($m)=>$m->shouldReceive('recordPayment')->once()->andThrow(new \RuntimeException('Synthetic failure')));
        $row=$this->process($this->paidSource());$this->assertSame('retryable',$row->state);$this->assertSame(0,$this->paymentCount());$this->assertSame($customers,Customer::count());$this->assertEquals(10,$this->product->fresh()->qty);
        app()->instance(\App\Services\AccountingService::class,$real);$row->update(['next_attempt_at'=>now()->subMinute()]);
        $next=$this->process($this->paidSource());$this->assertSame('committed',$next->state,$next->code);$this->assertSame(1,$this->paymentCount());
    }

    public function test_canonical_manual_reversal_is_reviewed_without_resurrection(): void
    {
        $row=$this->process($this->paidSource());app(\App\Services\Domain\SaleDomainService::class)->deleteSalePayment($row->payment_result['payment_id'],auth()->user());
        $again=$this->process($this->paidSource());$this->assertSame('recognized_payment_requires_review',$again->code);
        $this->assertSame(0,Payment::where('sale_id',$row->sale_id)->count());$this->assertEquals(0,Sale::find($row->sale_id)->paid_amount);$this->assertEquals(8,$this->product->fresh()->qty);
    }

    public function test_expired_worker_and_lost_response_recover_by_fetching_current_state(): void
    {
        $row=WooP0Order::create(['setting_id'=>$this->setting->id,'remote_id'=>8001,'state'=>'processing','claim'=>'terminated-worker','lease_until'=>now()->subMinute()]);
        $first=$this->process($this->paidSource());$this->assertSame('committed',$first->state,$first->code);
        $receipt=WooCommerceWebhookReceipt::create(['public_id'=>(string)\Illuminate\Support\Str::uuid(),'woocommerce_setting_id'=>$this->setting->id,'delivery_id'=>'paid-delayed','topic'=>'order.updated','resource'=>'order','event'=>'updated','external_entity_id'=>'8001','payload'=>'{"status":"pending"}','payload_sha256'=>hash('sha256','old'),'payload_bytes'=>20,'received_at'=>now(),'signature_key_version'=>1,'status'=>'queued','recovery_claim'=>'restart']);
        $this->client->queue('GET','orders/8001',$this->paidSource());(new \Modules\Woocommerce\Jobs\ProcessWooCommerceWebhookReceipt($receipt->id,'restart'))->handle();
        $this->assertSame('processed',$receipt->fresh()->status);$this->assertSame(1,$this->paymentCount());$this->assertEquals(8,$this->product->fresh()->qty);
        $this->assertSame($first->sale_id,$row->fresh()->sale_id);
    }

    public function test_paid_stock_publication_timeout_recovers_without_new_payment(): void
    {
        $row=$this->process($this->paidSource());$this->assertSame('committed',$row->state,$row->code);
        $this->client->queue('GET','orders',[],[])->queue('GET','products/7001',$this->remoteProduct,array_replace($this->remoteProduct,['stock_quantity'=>8]),array_replace($this->remoteProduct,['stock_quantity'=>8]));
        $this->client->queue('PUT','products/7001',new \RuntimeException('Accepted but response lost'));
        $this->assertSame('retryable',app(WooStockPublisher::class)->publish($this->mapId)->state);
        DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->update(['next_attempt_at'=>now()->subMinute()]);
        $this->assertSame('verified',app(WooStockPublisher::class)->publish($this->mapId)->state);$this->assertSame(1,$this->paymentCount());
        $this->assertCount(1,array_filter($this->client->requests,fn($r)=>$r['method']==='PUT'));
    }

    public function test_financial_permission_approval_and_tenant_guards(): void
    {
        $role=\Spatie\Permission\Models\Role::create(['name'=>uniqid('Woo finance staff'),'guard_name'=>'web','is_active'=>true]);
        $role->givePermissionTo(['sales-add','price_edit_in_sale','customers-add']);
        $actor=auth()->user();$actor->syncRoles([$role]);$actor->update(['role_id'=>$role->id,'warehouse_id'=>$this->setting->warehouse_id,'account_id'=>$this->externalPolicy['account_id']]);
        $this->assertSame('financial_authorization_denied',$this->process($this->paidSource())->code);
        $role->givePermissionTo('sale-payment-add');app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        DB::table('general_settings')->update(['is_payment_approval_required'=>true]);
        $this->assertSame('field_collection_actor_unsupported',$this->process($this->paidSource())->code);
        config(['database.connections.saleprosaas_landlord'=>['driver'=>'mysql']]);$requests=count($this->client->requests);
        $this->assertSame('tenant_contract_unsupported',app(WooOrderProcessor::class)->process($this->setting->id,8001)->code);
        $this->assertCount($requests,$this->client->requests);$this->assertSame(0,$this->paymentCount());$this->assertEquals(10,$this->product->fresh()->qty);
    }

    public function test_warehouse_policy_mismatch_never_posts(): void
    {
        $other=\App\Models\Warehouse::create(['name'=>'Other warehouse','address'=>'Synthetic','is_active'=>true]);
        $policy=$this->externalPolicy;$policy['warehouse_id']=$other->id;
        config(['external_collections.sources'=>['connection:'.$this->setting->id=>$policy]]);
        $row=$this->process($this->paidSource());$this->assertSame('sale_scope_or_currency_mismatch',$row->code);$this->assertSame(0,$this->paymentCount());$this->assertEquals(10,$this->product->fresh()->qty);
    }

    public function test_same_external_payment_cannot_pay_another_order(): void
    {
        $first=$this->process($this->paidSource());$this->assertSame('committed',$first->state,$first->code);
        $other=$this->paidSource();$other['id']=8002;
        $this->client->queue('GET','orders/8002',$other)->queue('GET','products/7001',$this->remoteProduct);
        $row=app(WooOrderProcessor::class)->process($this->setting->id,8002);
        $this->assertSame('command_conflict',$row->code);$this->assertNull($row->sale_id);$this->assertSame(1,$this->paymentCount());$this->assertEquals(8,$this->product->fresh()->qty);
    }

    public static function reversals(): array { return [['cancelled',[]],['refunded',[['id'=>91,'total'=>'40']]],['processing',[['id'=>92,'total'=>'5']]]]; }
    #[\PHPUnit\Framework\Attributes\DataProvider('reversals')]
    public function test_cancellation_or_refund_after_collection_is_reviewed_without_reversal(string $status,array $refunds): void
    {
        $row=$this->process($this->paidSource());$this->assertSame('committed',$row->state,$row->code);
        $source=$this->paidSource();$source['status']=$status;$source['refunds']=$refunds;
        $review=$this->process($source);$this->assertSame('conflict',$review->state);$this->assertSame('reported_collected_review',$review->payment_state);
        $this->assertEquals(40,Sale::findOrFail($row->sale_id)->paid_amount);$this->assertSame(1,Payment::where('sale_id',$row->sale_id)->count());$this->assertEquals(8,$this->product->fresh()->qty);
        $this->client->queue('GET','orders',[]);
        $this->assertSame('unresolved_order_demand',app(WooStockPublisher::class)->publish($this->mapId)->code);
        $this->assertEmpty(array_filter($this->client->requests,fn($r)=>$r['method']==='PUT'));
    }

    public function test_paid_tax_posting_matches_canonical_sale_and_collection_amount(): void
    {
        $tax=\App\Models\Tax::create(['name'=>'Paid mapped tax','rate'=>10,'is_active'=>true,'woocommerce_tax_id'=>55]);
        $this->product->update(['tax_id'=>$tax->id,'tax_method'=>1]);
        \App\Models\AccountingConfig::whereKey(1)->update(['sales_tax_policy_version'=>'tax_split_v2','sales_tax_policy_effective_at'=>now()->subDay()]);
        $source=$this->paidSource();$source['total']='44';$source['total_tax']='4';$source['line_items'][0]['total_tax']='4';$source['line_items'][0]['taxes']=[['id'=>55,'total'=>'4']];
        $row=$this->process($source);$this->assertSame('committed',$row->state,$row->code);$sale=Sale::findOrFail($row->sale_id);
        $this->assertEquals(44,$sale->paid_amount);$this->assertEquals(4,$sale->total_tax);$this->assertEquals(44,$row->payment_result['amount']);
    }

    public function test_existing_local_collection_is_not_labelled_unpaid_or_collected_again(): void
    {
        $row=$this->process($this->order);$this->assertSame('committed',$row->state,$row->code);
        $cash=\App\Models\Account::create(['account_no'=>uniqid('manual'),'name'=>'Manual test cash','is_active'=>true,'is_payment'=>true,'initial_balance'=>0,'total_balance'=>0]);
        $ledger=\App\Models\AccountMapping::where('mapped_type','cash')->where('mapped_id',0)->value('accounting_account_id');
        \App\Models\AccountMapping::create(['mapped_type'=>\App\Models\Account::class,'mapped_id'=>$cash->id,'accounting_account_id'=>$ledger]);
        app(\App\Services\Domain\SaleDomainService::class)->addSalePayment(['sale_id'=>$row->sale_id,'amount'=>'10','paid_by_id'=>'cash','account_id'=>$cash->id],auth()->user());
        $this->assertSame('local_collection_requires_review',$this->process($this->order)->code);
        $this->assertSame('local_collection_requires_review',$this->process($this->paidSource())->code);
        $this->assertEquals(10,Sale::findOrFail($row->sale_id)->paid_amount);$this->assertSame(1,Payment::where('sale_id',$row->sale_id)->count());
        $this->assertSame(0,$this->paymentCount());$this->assertEquals(8,$this->product->fresh()->qty);
    }
}

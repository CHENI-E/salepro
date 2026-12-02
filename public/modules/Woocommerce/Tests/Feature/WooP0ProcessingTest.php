<?php
namespace Modules\Woocommerce\Tests\Feature;

use App\Models\{Product,Product_Warehouse,Unit,Warehouse,Customer,CustomerGroup,Biller,Sale};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{DB,Queue};
use Modules\Woocommerce\Contracts\WooCommerceClientFactory;
use Modules\Woocommerce\Models\{WoocommerceSetting,WooP0Order,WooCommerceWebhookReceipt};
use Modules\Woocommerce\Services\P0\{WooOrderProcessor,WooStockPublisher,WooReconciliation};
use Modules\Woocommerce\Tests\Fakes\{FakeWooCommerceClient,FakeWooCommerceClientFactory};
use Tests\TestCase;

class WooP0ProcessingTest extends TestCase
{
    use DatabaseTransactions;
    use \Modules\Woocommerce\Tests\Support\WooP0Fixture;
    protected function queueOrder(?array $order=null): void
    {
        $this->client->queue('GET','orders/8001',$order??$this->order)->queue('GET','products/7001',$this->remoteProduct);
    }
    protected function process(): WooP0Order { return app(WooOrderProcessor::class)->process($this->setting->id,8001); }
    protected function assertNoMutation(): void
    {
        $this->assertEquals(10,$this->product->fresh()->qty);
        $this->assertSame(0,WooP0Order::where('setting_id',$this->setting->id)->whereNotNull('sale_id')->count());
        $this->assertSame(0,DB::table('woo_p0_customer_maps')->where('setting_id',$this->setting->id)->count());
    }
    public function test_first_cod_order_and_replay_create_one_unpaid_sale_and_dirty_generation(): void
    {
        $this->queueOrder();$first=$this->process();$this->assertSame('committed',$first->state,$first->code);
        $this->assertEquals(8,$this->product->fresh()->qty);$sale=Sale::findOrFail($first->sale_id);
        $this->assertEquals(0,$sale->paid_amount);$this->assertSame(0,$sale->payments()->count());$this->assertEquals(40,$sale->grand_total);
        $this->assertSame(1,DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->count());
        $this->queueOrder();$second=$this->process();$this->assertSame($first->sale_id,$second->sale_id);$this->assertSame('replayed',$second->code);
        $this->assertEquals(8,$this->product->fresh()->qty);
    }
    public static function states(): array
    {
        return [['pending','cod',null,'awaiting_eligibility'],['failed','cod',null,'noneligible_order_status'],['cancelled','cod',null,'noneligible_order_status'],['refunded','cod',null,'noneligible_order_status'],
            ['processing','stripe','2026-10-08T12:00:00','external_payment_reference_required'],['completed','paypal','2026-10-08T12:00:00','external_payment_reference_required'],['completed','cod','2026-10-08T12:00:00','cod_collection_requires_review'],['on-hold','bacs',null,'awaiting_external_payment']];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('states')]
    public function test_payment_and_status_gate(string $status,string $method,?string $paid,string $code): void
    {
        $source=array_replace($this->order,['status'=>$status,'payment_method'=>$method,'date_paid_gmt'=>$paid]);$this->queueOrder($source);
        $this->assertSame($code,$this->process()->code);$this->assertNoMutation();
    }
    public function test_changed_intent_and_cancel_after_import_are_conflicts(): void
    {
        $this->queueOrder();$first=$this->process();$source=$this->order;$source['line_items'][0]['quantity']=3;$source['total']='60';$source['line_items'][0]['total']='60';
        $this->queueOrder($source);$this->assertSame('conflict',$this->process()->state);$this->assertEquals(8,$this->product->fresh()->qty);
        $this->queueOrder(array_replace($this->order,['status'=>'cancelled']));$last=$this->process();$this->assertSame('lifecycle_change_requires_review',$last->code);$this->assertSame($first->sale_id,$last->sale_id);
    }
    public function test_status_only_and_old_notification_fetch_current_order_without_second_sale(): void
    {
        $this->queueOrder();$a=$this->process();$this->queueOrder(array_replace($this->order,['status'=>'completed','date_modified_gmt'=>'2026-10-08T13:00:00']));
        $b=$this->process();$this->assertSame('committed',$b->state);$this->assertSame($a->sale_id,$b->sale_id);
    }
    public function test_unmapped_variation_and_serialized_identity_fail_safely(): void
    {
        $source=$this->order;$source['line_items'][0]['variation_id']=77;$this->queueOrder($source);
        $this->assertSame('product_mapping_required',$this->process()->code);$this->assertNoMutation();
        $this->product->update(['is_imei'=>true]);$this->queueOrder();$this->assertSame('unsupported_local_identity',$this->process()->code);$this->assertNoMutation();
    }
    public function test_insufficient_stock_rolls_back_customer_creation_and_shared_command(): void
    {
        Product_Warehouse::where('product_id',$this->product->id)->update(['qty'=>1]);$customers=Customer::count();$commands=DB::table('sale_command_receipts')->count();
        $this->queueOrder();$result=$this->process();$this->assertSame('canonical_sale_rejected',$result->code);
        $this->assertSame($customers,Customer::count());$this->assertSame($commands,DB::table('sale_command_receipts')->count());
        $this->assertSame(0,DB::table('woo_p0_customer_maps')->where('setting_id',$this->setting->id)->count());
    }
    public function test_customer_email_phone_disagreement_blocks(): void
    {
        foreach ([['email'=>$this->order['billing']['email'],'phone_number'=>'+15551111111'],['email'=>'other@example.test','phone_number'=>$this->order['billing']['phone']]] as $contact) Customer::create($contact+['name'=>'Existing','customer_group_id'=>$this->setting->customer_group_id,'is_active'=>true,'type'=>'regular']);
        $this->queueOrder();$this->assertSame('customer_identity_mismatch',$this->process()->code);$this->assertNoMutation();
    }
    public function test_disabled_and_revoked_connection_does_not_fetch_or_post(): void
    {
        $this->setting->update(['sync_enabled'=>false]);$this->assertSame('connection_disabled',$this->process()->code);$this->assertEmpty($this->client->requests);
        $this->setting->update(['sync_enabled'=>true,'webhook_revoked_at'=>now()]);$this->assertSame('connection_disabled',$this->process()->code);$this->assertNoMutation();
    }
    public function test_fx_tax_and_total_mismatch_fail_without_mutation(): void
    {
        $this->queueOrder(array_replace($this->order,['currency'=>'ZZZ']));$this->assertSame('fx_unsupported',$this->process()->code);$this->assertNoMutation();
        $source=$this->order;$source['total']='41';$this->queueOrder($source);$this->assertSame('source_total_mismatch',$this->process()->code);$this->assertNoMutation();
    }
    public function test_accounting_failure_rolls_back_complete_import(): void
    {
        $before=Customer::count();$this->mock(\App\Services\AccountingService::class,fn($m)=>$m->shouldReceive('recordSale')->once()->andThrow(new \RuntimeException('Synthetic accounting failure')));
        $this->queueOrder();$this->assertSame('retryable',$this->process()->state);$this->assertSame($before,Customer::count());$this->assertNoMutation();
    }
    public function test_manual_scan_and_webhook_use_same_order_identity(): void
    {
        $this->client->queue('GET','orders',[$this->order]);$this->queueOrder();
        $scan=app(WooReconciliation::class)->scan($this->setting->id);$this->assertSame('complete',$scan->state);
        $receipt=WooCommerceWebhookReceipt::create(['public_id'=>(string)\Illuminate\Support\Str::uuid(),'woocommerce_setting_id'=>$this->setting->id,'delivery_id'=>'p0-test','topic'=>'order.updated','resource'=>'order','event'=>'updated','external_entity_id'=>'8001','payload'=>'{}','payload_sha256'=>hash('sha256','{}'),'payload_bytes'=>2,'received_at'=>now(),'signature_key_version'=>1,'status'=>'queued','recovery_claim'=>'test-claim']);
        $this->queueOrder();(new \Modules\Woocommerce\Jobs\ProcessWooCommerceWebhookReceipt($receipt->id,'test-claim'))->handle();
        $this->assertSame('processed',$receipt->fresh()->status);$this->assertEquals(8,$this->product->fresh()->qty);$this->assertSame(1,WooP0Order::where('setting_id',$this->setting->id)->count());
    }
    public function test_expired_order_lease_can_resume_but_live_lease_is_fenced(): void
    {
        $row=WooP0Order::create(['setting_id'=>$this->setting->id,'remote_id'=>8001,'state'=>'processing','claim'=>'old','lease_until'=>now()->addMinute()]);
        $this->assertSame('old',$this->process()->claim);$this->assertEmpty($this->client->requests);
        $row->update(['lease_until'=>now()->subMinute()]);$this->queueOrder();$this->assertSame('committed',$this->process()->state);
    }
    public function test_stock_timeout_after_local_commit_retries_absolute_quantity_without_reimport(): void
    {
        $this->queueOrder();$first=$this->process();$this->client->queue('GET','orders',[],[]);
        // Discard no unused fake response: first import consumed its product preflight.
        $this->client->queue('GET','products/7001',$this->remoteProduct,array_replace($this->remoteProduct,['stock_quantity'=>8]),array_replace($this->remoteProduct,['stock_quantity'=>8]));
        $this->client->queue('PUT','products/7001',new \RuntimeException('Remote accepted but response timed out'));
        $a=app(WooStockPublisher::class)->publish($this->mapId);$this->assertSame('retryable',$a->state);$this->assertSame('remote_outcome_unknown',$a->code);
        DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->update(['next_attempt_at'=>now()->subMinute()]);
        $b=app(WooStockPublisher::class)->publish($this->mapId);$this->assertSame('verified',$b->state,(string)$b->code);
        $this->assertSame($first->sale_id,WooP0Order::where('setting_id',$this->setting->id)->first()->sale_id);$this->assertEquals(8,$this->product->fresh()->qty);
        $this->assertCount(1,array_filter($this->client->requests,fn($r)=>$r['method']==='PUT'));
    }
    public function test_stock_divergence_is_visible_and_never_overwrites_local_quantity(): void
    {
        $this->queueOrder();$this->process();$this->client->queue('GET','orders',[])->queue('GET','products/7001',array_replace($this->remoteProduct,['stock_quantity'=>3]));
        $result=app(WooStockPublisher::class)->publish($this->mapId);$this->assertSame('stock_divergence_requires_review',$result->code);$this->assertEquals(8,$this->product->fresh()->qty);
        $this->assertEmpty(array_filter($this->client->requests,fn($r)=>$r['method']==='PUT'));
    }
    public function test_bulk_stock_dirty_marker_rolls_back_with_stock_transaction(): void
    {
        DB::beginTransaction();Product_Warehouse::where('product_id',$this->product->id)->decrement('qty',1);
        $this->assertTrue(DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->exists());DB::rollBack();
        $this->assertFalse(DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->exists());
    }
    public function test_operator_activity_distinguishes_receipts_business_and_stock(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\Common::class,\App\Http\Middleware\Active::class]);
        $this->get(route('woocommerce.p0',absolute:false))->assertOk()->assertSee('Receipt acceptance is not business completion')->assertSee('Business orders')->assertSee('Stock mappings and publication');
    }

    public function test_numeric_formatting_does_not_change_normalized_order_intent(): void
    {
        $this->queueOrder();$first=$this->process();$source=$this->order;$source['total']='40.0000';$source['line_items'][0]['total']='40';
        $this->queueOrder($source);$next=$this->process();$this->assertSame('replayed',$next->code);$this->assertSame($first->sale_id,$next->sale_id);
    }
    public function test_credit_limit_and_tax_mapping_fail_atomically(): void
    {
        DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->update(['cod_credit_limit'=>10]);
        $this->queueOrder();$this->assertSame('canonical_sale_rejected',$this->process()->code);$this->assertNoMutation();
        DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->update(['cod_credit_limit'=>500]);
        $source=$this->order;$source['total']='44';$source['total_tax']='4';$source['line_items'][0]['total_tax']='4';$source['line_items'][0]['taxes']=[['id'=>55,'total'=>'4']];
        $this->queueOrder($source);$this->assertSame('tax_mapping_required',$this->process()->code);$this->assertNoMutation();
    }
    public function test_refund_deposit_and_external_reference_are_visible_contract_blocks(): void
    {
        foreach ([['refunds'=>[['id'=>20,'total'=>'5']]],['meta_data'=>[['key'=>'_deposit_amount','value'=>5]]],['transaction_id'=>'gateway-reference']] as $change) {
            $this->queueOrder(array_replace($this->order,$change));$result=$this->process();$this->assertSame('blocked',$result->state);$this->assertNoMutation();
        }
    }
    public function test_stock_publisher_rejects_uncommitted_business_transaction(): void
    {
        DB::beginTransaction();
        try { $this->expectException(\LogicException::class);app(WooStockPublisher::class)->publish($this->mapId); }
        finally { DB::rollBack(); }
    }
    public function test_permissions_are_rechecked_before_sale_and_no_remote_write_is_attempted(): void
    {
        auth()->user()->update(['is_active'=>false]);$this->queueOrder();$this->assertSame('actor_permissions_invalid',$this->process()->code);$this->assertNoMutation();
        $this->assertEmpty(array_filter($this->client->requests,fn($r)=>$r['method']!=='GET'));
    }
    public function test_supported_independent_variation_posts_through_canonical_command(): void
    {
        $variant=\App\Models\Variant::create(['name'=>'P0 synthetic variant']);
        $child=\App\Models\ProductVariant::create(['product_id'=>$this->product->id,'variant_id'=>$variant->id,'position'=>1,'item_code'=>$this->product->code.'-V','additional_cost'=>0,'additional_price'=>0,'qty'=>10]);
        $this->product->update(['is_variant'=>true]);
        Product_Warehouse::where('product_id',$this->product->id)->update(['variant_id'=>$variant->id]);
        DB::table('woo_p0_product_maps')->where('id',$this->mapId)->update(['product_variant_id'=>$child->id,'variant_id'=>$variant->id,'remote_variation_id'=>7011,'remote_sku'=>$child->item_code]);
        $source=$this->order;$source['line_items'][0]['variation_id']=7011;$source['line_items'][0]['sku']=$child->item_code;
        $remote=array_replace($this->remoteProduct,['id'=>7011,'sku'=>$child->item_code,'type'=>'variation']);
        $this->client->queue('GET','orders/8001',$source)->queue('GET','products/7001/variations/7011',$remote);
        $result=$this->process();$this->assertSame('committed',$result->state,(string)$result->code);$this->assertEquals(8,$child->fresh()->qty);$this->assertEquals(8,$this->product->fresh()->qty);
    }
    public static function taxes(): array { return [[1,'40','4','44'],[2,'36.36','3.64','40']]; }
    #[\PHPUnit\Framework\Attributes\DataProvider('taxes')]
    public function test_inclusive_and_exclusive_tax_match_canonical_totals(int $method,string $net,string $tax,string $total): void
    {
        $rate=\App\Models\Tax::create(['name'=>'Woo P0 mapped tax','rate'=>10,'is_active'=>true,'woocommerce_tax_id'=>55]);
        $this->product->update(['tax_id'=>$rate->id,'tax_method'=>$method]);
        DB::table('accounting_configs')->updateOrInsert(['id'=>1],['sales_tax_policy_version'=>'tax_split_v2','sales_tax_policy_effective_at'=>now()->subDay()]);
        $source=$this->order;$source['total']=$total;$source['total_tax']=$tax;$source['line_items'][0]['total']=$net;$source['line_items'][0]['subtotal']=$net;$source['line_items'][0]['total_tax']=$tax;$source['line_items'][0]['taxes']=[['id'=>55,'total'=>$tax]];
        $this->queueOrder($source);$result=$this->process();$this->assertSame('committed',$result->state,(string)$result->code);
        $sale=Sale::findOrFail($result->sale_id);$this->assertEquals($total,$sale->grand_total);$this->assertEquals($tax,$sale->total_tax);$this->assertEquals(0,$sale->paid_amount);
    }
    public function test_stale_operator_configuration_cannot_overwrite_newer_version(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\Common::class,\App\Http\Middleware\Active::class]);
        $this->post(route('woocommerce.p0.configure',absolute:false),['actor_id'=>auth()->id(),'expected_version'=>0,'cutover_at'=>'2026-01-01T00:00','cod_credit_limit'=>500,'reason'=>'Synthetic stale request'])->assertStatus(409);
        $this->assertEquals(1,DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->value('version'));
    }
    public function test_reviewed_baseline_requires_paused_stock_and_preserves_local_quantity(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\Common::class,\App\Http\Middleware\Active::class]);
        $data=['mapping_id'=>$this->mapId,'expected_version'=>1,'quiet_window_reviewed'=>'1','reason'=>'Synthetic reviewed inventory'];
        $this->post(route('woocommerce.p0.baseline',absolute:false),$data)->assertStatus(422);
        DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->update(['stock_enabled'=>false]);
        $this->client->queue('GET','products/7001',array_replace($this->remoteProduct,['stock_quantity'=>3]));
        $this->post(route('woocommerce.p0.baseline',absolute:false),$data)->assertRedirect();
        $this->assertEquals(3,DB::table('woo_p0_product_maps')->where('id',$this->mapId)->value('observed_remote_qty'));$this->assertEquals(10,$this->product->fresh()->qty);
        $this->assertEmpty(array_filter($this->client->requests,fn($r)=>$r['method']!=='GET'));
    }
    public function test_deleted_receipt_retains_business_identity_and_fences_inflight_claim(): void
    {
        $row=WooP0Order::create(['setting_id'=>$this->setting->id,'remote_id'=>8001,'state'=>'processing','claim'=>'old','lease_until'=>now()->addMinute()]);
        $receipt=WooCommerceWebhookReceipt::create(['public_id'=>(string)\Illuminate\Support\Str::uuid(),'woocommerce_setting_id'=>$this->setting->id,'delivery_id'=>'p0-deleted','topic'=>'order.deleted','resource'=>'order','event'=>'deleted','external_entity_id'=>'8001','payload'=>'{}','payload_sha256'=>hash('sha256','{}'),'payload_bytes'=>2,'received_at'=>now(),'signature_key_version'=>1,'status'=>'queued','recovery_claim'=>'delete-claim']);
        (new \Modules\Woocommerce\Jobs\ProcessWooCommerceWebhookReceipt($receipt->id,'delete-claim'))->handle();
        $this->assertSame('conflict',$row->fresh()->state);$this->assertNull($row->fresh()->claim);$this->assertSame('failed_terminal',$receipt->fresh()->status);$this->assertNoMutation();
    }
}

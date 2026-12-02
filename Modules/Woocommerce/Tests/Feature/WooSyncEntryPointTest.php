<?php

namespace Modules\Woocommerce\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Woocommerce\Http\Controllers\WoocommerceController;
use Modules\Woocommerce\Models\WooP0Order;
use Modules\Woocommerce\Tests\Support\WooP0Fixture;
use Tests\TestCase;

class WooSyncEntryPointTest extends TestCase
{
    use DatabaseTransactions, WooP0Fixture;

    public function test_disabled_or_revoked_manual_sync_cannot_fetch_or_create_sales(): void
    {
        foreach ([['sync_enabled'=>false], ['sync_enabled'=>true, 'webhook_revoked_at'=>now()]] as $state) {
            $this->setting->update($state);
            $result = app(WoocommerceController::class)->syncOrders();
            $this->assertEquals(0, $result['success']);
            $this->assertEmpty($this->client->requests);
            $this->assertSame(0, WooP0Order::where('setting_id', $this->setting->id)->count());
            $this->assertEquals(10, $this->product->fresh()->qty);
        }
    }

    public function test_manual_sync_replays_canonical_cod_and_preserves_warehouse_identity(): void
    {
        $saleId = null;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->client->queue('GET', 'orders', [$this->order])
                ->queue('GET', 'orders/8001', $this->order)->queue('GET', 'products/7001', $this->remoteProduct);
            $result = app(WoocommerceController::class)->syncOrders();
            $this->assertEquals(1, $result['success']);
            $order = WooP0Order::where('setting_id', $this->setting->id)->sole();
            $sale = \App\Models\Sale::findOrFail($order->sale_id);
            $saleId ??= $sale->id;
            $this->assertSame($saleId, $sale->id);
            $this->assertEquals($this->setting->warehouse_id, $sale->warehouse_id);
            $this->assertEquals(0, $sale->paid_amount);
            $this->assertSame(0, $sale->payments()->count());
            $this->assertEquals(8, $this->product->fresh()->qty);
        }
    }

    public function test_full_remote_page_stops_at_one_page_and_reports_incomplete(): void
    {
        // A live lease makes each observed identity non-mutating while exercising the page budget.
        WooP0Order::create(['setting_id'=>$this->setting->id, 'remote_id'=>8001,
            'state'=>'processing', 'claim'=>'other-worker', 'lease_until'=>now()->addMinutes(5)]);
        $this->client->queue('GET', 'orders', array_fill(0, 100, ['id'=>8001]));
        $result = app(WoocommerceController::class)->syncOrders();
        $this->assertEquals(0, $result['success']);
        $scan = DB::table('woo_p0_scans')->find($result['scan_id']);
        $this->assertSame('incomplete', $scan->state);
        $this->assertSame('page_budget_reached', $scan->code);
        $this->assertEquals(2, $scan->next_page);
        $this->assertCount(1, $this->client->requests);
        $this->assertEquals(10, $this->product->fresh()->qty);
    }

    public function test_missing_mapping_returns_business_review_without_mutation(): void
    {
        DB::table('woo_p0_product_maps')->where('id', $this->mapId)->update(['enabled'=>false]);
        $this->client->queue('GET', 'orders', [$this->order])->queue('GET', 'orders/8001', $this->order);
        $result = app(WoocommerceController::class)->syncOrders();
        $this->assertEquals(0, $result['success']);
        $this->assertSame('complete', DB::table('woo_p0_scans')->find($result['scan_id'])->state);
        $this->assertNull(WooP0Order::where('setting_id', $this->setting->id)->sole()->sale_id);
        $this->assertEquals(10, $this->product->fresh()->qty);
    }
}

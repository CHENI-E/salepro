<?php
namespace Modules\Woocommerce\Tests\Feature;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

// The historical importer posted gateway orders as cash. Its success contract is intentionally
// retired; canonical effects and payment gates are covered by WooP0ProcessingTest.
class WooCommerceOrderImportE2ETest extends TestCase
{
    use DatabaseTransactions,\Modules\Woocommerce\Tests\Support\WooP0Fixture;
    public function test_legacy_route_cannot_import_without_an_explicit_p0_profile(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\Common::class,\App\Http\Middleware\Active::class]);
        DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->delete();
        $before=DB::table('sales')->count();
        $this->post(route('woocommerce.syncOrders',absolute:false))->assertOk()->assertJson(['success'=>0]);
        $this->assertSame($before,DB::table('sales')->count());$this->assertEmpty($this->client->requests);
    }
    public function test_legacy_route_reports_business_block_instead_of_false_success(): void
    {
        $this->withoutMiddleware([\App\Http\Middleware\Common::class,\App\Http\Middleware\Active::class]);
        $source=array_replace($this->order,['payment_method'=>'stripe','date_paid_gmt'=>'2026-10-08T12:00:00']);
        $this->client->queue('GET','orders',[$source])->queue('GET','orders/8001',$source);
        $before=DB::table('sales')->count();
        $this->post(route('woocommerce.syncOrders',absolute:false))->assertOk()->assertJson(['success'=>0]);
        $this->assertSame($before,DB::table('sales')->count());
        $this->assertSame('external_payment_reference_required',DB::table('woo_p0_orders')->where('setting_id',$this->setting->id)->value('code'));
    }
}

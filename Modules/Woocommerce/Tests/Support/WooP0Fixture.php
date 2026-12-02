<?php
namespace Modules\Woocommerce\Tests\Support;
use App\Models\{Product,Product_Warehouse,Unit,Warehouse,Customer,CustomerGroup,Biller,Sale};
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\{DB,Queue};
use Modules\Woocommerce\Contracts\WooCommerceClientFactory;
use Modules\Woocommerce\Models\{WoocommerceSetting,WooP0Order,WooCommerceWebhookReceipt};
use Modules\Woocommerce\Services\P0\{WooOrderProcessor,WooStockPublisher,WooReconciliation};
use Modules\Woocommerce\Tests\Fakes\{FakeWooCommerceClient,FakeWooCommerceClientFactory};
use Tests\TestCase;

trait WooP0Fixture
{
    protected WoocommerceSetting $setting;
    protected FakeWooCommerceClient $client;
    protected Product $product;
    protected array $order;
    protected array $remoteProduct;
    protected int $mapId;

    protected function setUp(): void
    {
        parent::setUp();Queue::fake();
        WoocommerceSetting::query()->update(['sync_enabled'=>false]);
        $actor=$this->createIsolatedAdminUser();$this->actingAs($actor);
        $warehouse=Warehouse::create(['name'=>'Woo P0 fixture','address'=>'Synthetic','is_active'=>true]);
        $unit=Unit::create(['unit_code'=>uniqid('woo'),'unit_name'=>uniqid('Woo base'),'operator'=>'*','operation_value'=>1,'is_active'=>true]);
        $this->product=Product::create(['name'=>'Woo P0 stock','code'=>uniqid('WP0'),'type'=>'standard','barcode_symbology'=>'C128','category_id'=>1,'unit_id'=>$unit->id,'purchase_unit_id'=>$unit->id,'sale_unit_id'=>$unit->id,'cost'=>10,'price'=>20,'qty'=>10,'track_inventory'=>1,'is_active'=>true]);
        Product_Warehouse::create(['product_id'=>$this->product->id,'warehouse_id'=>$warehouse->id,'qty'=>10]);
        $group=CustomerGroup::firstOrFail();$biller=Biller::firstOrFail();
        $this->setting=WoocommerceSetting::create(['sync_enabled'=>true,'woocomerce_app_url'=>'https://93.184.216.34','woocomerce_consumer_key'=>'synthetic','woocomerce_consumer_secret'=>'synthetic','warehouse_id'=>$warehouse->id,'biller_id'=>$biller->id,'customer_group_id'=>$group->id]);
        DB::table('woo_p0_profiles')->insert(['setting_id'=>$this->setting->id,'actor_id'=>$actor->id,'enabled'=>true,'stock_enabled'=>true,'allow_customer_creation'=>true,'cod_credit_limit'=>500,'cutover_at'=>'2026-01-01 00:00:00','version'=>1,'created_at'=>now(),'updated_at'=>now()]);
        $this->mapId=DB::table('woo_p0_product_maps')->insertGetId(['setting_id'=>$this->setting->id,'remote_product_id'=>7001,'remote_variation_id'=>0,'product_id'=>$this->product->id,'product_variant_id'=>0,'variant_id'=>0,'warehouse_id'=>$warehouse->id,'unit_id'=>$unit->id,'remote_sku'=>$this->product->code,'enabled'=>true,'observed_remote_qty'=>10,'baseline_reviewed_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        $base=app(\App\Services\Accounting\CurrencyNormalizationService::class)->getBaseCurrencyId();$currency=\App\Models\Currency::findOrFail($base);
        $this->order=['id'=>8001,'customer_id'=>501,'status'=>'processing','date_created_gmt'=>'2026-10-08T12:00:00','date_modified_gmt'=>'2026-10-08T12:00:00','currency'=>$currency->code,'payment_method'=>'cod','date_paid_gmt'=>null,'transaction_id'=>'','total'=>'40.00','total_tax'=>'0.00','shipping_total'=>'0.00','shipping_tax'=>'0.00','refunds'=>[],'fee_lines'=>[],
            'billing'=>['first_name'=>'Synthetic','last_name'=>'Woo buyer','email'=>uniqid('buyer').'@example.test','phone'=>'+1555'.random_int(1000000,9999999),'country'=>'US','address_1'=>'Test','city'=>'Test'],
            'line_items'=>[['id'=>901,'product_id'=>7001,'variation_id'=>0,'sku'=>$this->product->code,'quantity'=>2,'subtotal'=>'40.00','total'=>'40.00','subtotal_tax'=>'0','total_tax'=>'0','taxes'=>[]]]];
        $this->remoteProduct=['id'=>7001,'type'=>'simple','sku'=>$this->product->code,'manage_stock'=>true,'stock_quantity'=>10,'backorders'=>'no','status'=>'publish'];
        $this->client=new FakeWooCommerceClient;
        app()->instance(WooCommerceClientFactory::class,new FakeWooCommerceClientFactory($this->client));
        DB::table('general_settings')->update(['without_stock'=>'no']);
    }
}

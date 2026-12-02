<?php
namespace Modules\Woocommerce\Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Woocommerce\Contracts\{WooCommerceClient,WooCommerceClientFactory};
use Modules\Woocommerce\Models\WoocommerceSetting;
use Modules\Woocommerce\Services\P0\{WooOrderProcessor,WooStockPublisher,WooP0Policy};
use Tests\TestCase;

class WooP0SandboxTest extends TestCase
{
    use \Modules\Woocommerce\Tests\Support\WooP0CommittedFixture { tearDown as protected cleanupCommittedFixture; }
    private ?array $originalCurrency = null;
    protected function tearDown(): void
    {
        if ($this->originalCurrency) DB::table('currencies')->where('id',$this->originalCurrency['id'])->update(['code'=>$this->originalCurrency['code']]);
        $this->cleanupCommittedFixture();
    }

    public function test_real_disposable_woo_cod_read_replay_and_absolute_stock_write(): void
    {
        $file=getenv('SALEPRO_WOO_SANDBOX_FIXTURE');
        if (!$file || !is_file($file)) $this->markTestSkipped('Explicit disposable provider profile required.');
        $fixture=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('http://127.0.0.1:8095',$fixture['url']);
        $this->assertSame('testing',app()->environment());
        $this->assertSame('269eba8c-c314-11f1-8908-84a93e1ea361',DB::selectOne('SELECT @@server_uuid uuid')->uuid);
        $sdk=new \Automattic\WooCommerce\Client($fixture['url'],$fixture['consumer_key'],$fixture['consumer_secret'],['wp_api'=>true,'version'=>'wc/v3','timeout'=>60]);
        $sdk->http->setCustomCurlOptions([CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'']);
        $client=new \Modules\Woocommerce\Services\Legacy\AutomatticWooCommerceClient($sdk);
        $client=new \Modules\Woocommerce\Tests\Support\ScopedSandboxWooClient($client,(int)$fixture['order_id']);
        app()->instance(WooCommerceClientFactory::class,new class($client) implements WooCommerceClientFactory {
            public function __construct(private WooCommerceClient $client) {}
            public function make(WoocommerceSetting $setting): WooCommerceClient { return $this->client; }
        });
        $source=WooP0Policy::array($client->get('orders/'.$fixture['order_id']));
        $remote=WooP0Policy::array($client->get('products/'.$fixture['product_id']));
        $this->assertSame('processing',$source['status']);$this->assertSame('cod',$source['payment_method']);$this->assertNull($source['date_paid_gmt']);
        $this->assertSame(8,$remote['stock_quantity']);
        $this->product->update(['code'=>$fixture['sku']]);
        $base=app(\App\Services\Accounting\CurrencyNormalizationService::class)->getBaseCurrencyId();
        $this->originalCurrency=['id'=>$base,'code'=>DB::table('currencies')->where('id',$base)->value('code')];
        DB::table('currencies')->where('id',$base)->update(['code'=>$source['currency']]);
        DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->update(['cutover_at'=>str_replace('T',' ',$fixture['cutover'])]);
        DB::table('woo_p0_product_maps')->where('id',$this->mapId)->update(['remote_product_id'=>$fixture['product_id'],'remote_sku'=>$fixture['sku'],'observed_remote_qty'=>8]);
        $processor=app(WooOrderProcessor::class);$first=$processor->process($this->setting->id,$fixture['order_id']);
        $this->assertSame('committed',$first->state,(string)$first->code);$this->assertEquals(8,$this->product->fresh()->qty);
        $this->assertSame(0,DB::transactionLevel());
        $cfg=config('database.connections.mysql');
        $observer=new \PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'].';dbname='.$cfg['database'],$cfg['username'],$cfg['password']);
        $this->assertSame(1,(int)$observer->query('SELECT COUNT(*) FROM sales WHERE id='.(int)$first->sale_id)->fetchColumn());
        $this->assertEquals(8,$observer->query('SELECT qty FROM product_warehouse WHERE product_id='.(int)$this->product->id)->fetchColumn());
        $again=$processor->process($this->setting->id,$fixture['order_id']);$this->assertSame($first->sale_id,$again->sale_id);$this->assertSame('replayed',$again->code);
        // A separate synthetic warehouse adjustment makes the outbound REST PUT observable.
        DB::table('product_warehouse')->where('product_id',$this->product->id)->update(['qty'=>7]);
        $result=app(WooStockPublisher::class)->publish($this->mapId);
        $this->assertSame('verified',$result->state,(string)$result->code);
        $actual=WooP0Policy::array($client->get('products/'.$fixture['product_id']));$this->assertSame(7,$actual['stock_quantity']);
        $this->assertSame($first->sale_id,$processor->process($this->setting->id,$fixture['order_id'])->sale_id);
        // Restore only the disposable fixture's provider quantity for reproducible reruns.
        $client->put('products/'.$fixture['product_id'],['stock_quantity'=>8]);
        fwrite(STDOUT,json_encode(['local_commit'=>'verified on second database connection before publication','provider'=>'real localhost Woo REST OAuth','order_id'=>$fixture['order_id'],'product_id'=>$fixture['product_id'],'import'=>'one unpaid COD sale','replay'=>'same sale','native_stock_reduction'=>8,'published_and_read_back'=>7,'restored_fixture_stock'=>8]).PHP_EOL);
    }
}

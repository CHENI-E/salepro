<?php
namespace Modules\Woocommerce\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Woocommerce\Contracts\{WooCommerceClient,WooCommerceClientFactory};
use Modules\Woocommerce\Models\WoocommerceSetting;
use Modules\Woocommerce\Services\P0\{WooOrderProcessor,WooStockPublisher,WooP0Policy};
use Tests\TestCase;

class WooPaidSandboxTest extends TestCase
{
    use \Modules\Woocommerce\Tests\Support\WooP0CommittedFixture { tearDown as protected cleanupCommittedFixture; }
    use \Modules\Woocommerce\Tests\Support\WooPaidFixture;
    private ?array $originalCurrency=null;

    protected function tearDown(): void
    {
        if ($this->originalCurrency) DB::table('currencies')->where('id',$this->originalCurrency['id'])->update(['code'=>$this->originalCurrency['code']]);
        $this->cleanupCommittedFixture();
    }

    public function test_real_woo_reported_paid_order_committed_payment_and_stock_reconciliation(): void
    {
        $file=getenv('SALEPRO_WOO_PAID_SANDBOX_FIXTURE');
        if (!$file || !is_file($file)) $this->markTestSkipped('Explicit disposable paid-provider fixture required.');
        $fixture=json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
        $this->assertSame('http://127.0.0.1:8095',$fixture['url']);$this->assertSame('testing',app()->environment());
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
        $this->assertSame('processing',$source['status']);$this->assertSame('sandbox_reported',$source['payment_method']);
        $this->assertNotEmpty($source['date_paid_gmt']);$this->assertNotEmpty($source['transaction_id']);$this->assertSame(8,$remote['stock_quantity']);
        $this->product->update(['code'=>$fixture['sku']]);$base=app(\App\Services\Accounting\CurrencyNormalizationService::class)->getBaseCurrencyId();
        $this->originalCurrency=['id'=>$base,'code'=>DB::table('currencies')->where('id',$base)->value('code')];
        DB::table('currencies')->where('id',$base)->update(['code'=>$source['currency']]);
        DB::table('woo_p0_profiles')->where('setting_id',$this->setting->id)->update(['cutover_at'=>str_replace('T',' ',$fixture['cutover']),'cod_credit_limit'=>0]);
        DB::table('woo_p0_product_maps')->where('id',$this->mapId)->update(['remote_product_id'=>$fixture['product_id'],'remote_sku'=>$fixture['sku'],'observed_remote_qty'=>8]);
        $this->enableExternalCollections();
        $processor=app(WooOrderProcessor::class);$first=$processor->process($this->setting->id,$fixture['order_id']);
        $this->assertSame('committed',$first->state,(string)$first->code);$this->assertSame('reported_collected',$first->payment_state);$this->assertSame('unverified',$first->settlement_state);
        $this->assertSame(0,DB::transactionLevel());$cfg=config('database.connections.mysql');
        $observer=new \PDO('mysql:host='.$cfg['host'].';port='.$cfg['port'].';dbname='.$cfg['database'],$cfg['username'],$cfg['password']);
        $this->assertEquals(40,$observer->query('SELECT paid_amount FROM sales WHERE id='.(int)$first->sale_id)->fetchColumn());
        $this->assertEquals(1,$observer->query('SELECT COUNT(*) FROM payments WHERE sale_id='.(int)$first->sale_id)->fetchColumn());
        $this->assertEquals(8,$observer->query('SELECT qty FROM product_warehouse WHERE product_id='.(int)$this->product->id)->fetchColumn());
        $lines=DB::table('journal_lines')->whereIn('journal_entry_id',$first->payment_result['journal_ids']);
        $this->assertEquals(40,(clone $lines)->where('accounting_account_id',$this->externalPolicy['accounting_account_id'])->sum('debit'));$this->assertEquals(40,(clone $lines)->sum('credit'));
        $saleJournals=DB::table('journal_entries')->where('source_type',\App\Models\Sale::class)->where('source_id',$first->sale_id)->pluck('id')->all();
        $this->assertNotEmpty($saleJournals);
        $receivable=(clone $lines)->where('credit','>',0)->sole()->accounting_account_id;
        $combined=DB::table('journal_lines')->whereIn('journal_entry_id',array_merge($saleJournals,$first->payment_result['journal_ids']));
        $this->assertEquals(40,(clone $combined)->where('accounting_account_id',$receivable)->sum('debit'));
        $this->assertEquals(40,(clone $combined)->where('accounting_account_id',$receivable)->sum('credit'));
        $this->assertEquals((clone $combined)->sum('debit'),(clone $combined)->sum('credit'));
        $again=$processor->process($this->setting->id,$fixture['order_id']);$this->assertSame('replayed',$again->code);$this->assertSame($first->sale_id,$again->sale_id);
        try {
            DB::table('product_warehouse')->where('product_id',$this->product->id)->update(['qty'=>7]);
            $published=app(WooStockPublisher::class)->publish($this->mapId);$this->assertSame('verified',$published->state,(string)$published->code);
            $this->assertSame(7,WooP0Policy::array($client->get('products/'.$fixture['product_id']))['stock_quantity']);
            $this->assertSame(1,DB::table('payments')->where('sale_id',$first->sale_id)->count());
            fwrite(STDOUT,json_encode(['provider'=>'real localhost Woo REST OAuth','order_id'=>$fixture['order_id'],'product_id'=>$fixture['product_id'],
                'payment_reference'=>$source['transaction_id'],'currency'=>$source['currency'],'amount'=>$source['total'],
                'sale_id'=>$first->sale_id,'payment_id'=>$first->payment_result['payment_id'],'journal_ids'=>$first->payment_result['journal_ids'],
                'clearing_debit'=>'40','receivable_credit'=>'40','sale_journal_ids'=>$saleJournals,'net_receivable'=>'0','local_commit'=>'independent PDO verified','replay'=>'same sale and payment',
                'native_remote_qty'=>8,'local_after_sale'=>8,'published_and_read_back'=>7,'settlement'=>'unverified; no gateway or bank sandbox used']).PHP_EOL);
        } finally { $client->put('products/'.$fixture['product_id'],['stock_quantity'=>8]); }
    }
}

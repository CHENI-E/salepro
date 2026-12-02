<?php
namespace Modules\Woocommerce\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Woocommerce\Models\{WooP0Order,WooCommerceWebhookReceipt};
use Tests\TestCase;

class WooP0ConcurrencyTest extends TestCase
{
    use \Modules\Woocommerce\Tests\Support\WooP0CommittedFixture;
    use \Modules\Woocommerce\Tests\Support\WooPaidFixture;

    public static function collectionModes(): array { return [[false],[true]]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('collectionModes')]
    public function test_manual_and_webhook_processes_compete_for_one_order_without_duplicate_effects(bool $paid): void
    {
        if ($paid) { $this->enableExternalCollections();$this->order=$this->paidSource(); }
        $this->assertSame(0,DB::transactionLevel());$workers=[];$files=[];
        $receipt=WooCommerceWebhookReceipt::create(['public_id'=>(string)\Illuminate\Support\Str::uuid(),'woocommerce_setting_id'=>$this->setting->id,'delivery_id'=>uniqid('race'),'topic'=>'order.updated','resource'=>'order','event'=>'updated','external_entity_id'=>'8001','payload'=>'{}','payload_sha256'=>hash('sha256','{}'),'payload_bytes'=>2,'received_at'=>now(),'signature_key_version'=>1,'status'=>'queued','recovery_claim'=>'race-claim']);
        try {
            $gate=tempnam(sys_get_temp_dir(),'woo_gate');unlink($gate);$files[]=$gate;
            putenv('APP_ENV=testing');putenv('DB_DATABASE='.$this->expectedTestDatabase());
            foreach (['manual','webhook'] as $n=>$mode) {
                $payload=tempnam(sys_get_temp_dir(),'woo_race');$files[]=$payload;
                $input=['_woo_p0'=>$mode,'_setting'=>$this->setting->id,'_receipt'=>$receipt->id,'_claim'=>'race-claim','_source'=>$this->order,'_product'=>$this->remoteProduct];
                if ($paid) $input['_external_policy']=$this->externalPolicy;
                file_put_contents($payload,json_encode($input));
                $ready=$gate.'.'.$n.'.ready';$files[]=$ready;
                $p=proc_open([PHP_BINARY,base_path('tests/Support/concurrent_sale_worker.php'),$payload,(string)auth()->id(),$gate,$ready],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,base_path());
                $this->assertIsResource($p);$workers[]=[$p,$pipes];
            }
            $deadline=microtime(true)+120;
            while ((!is_file($gate.'.0.ready')||!is_file($gate.'.1.ready'))&&microtime(true)<$deadline) usleep(20000);
            $this->assertFileExists($gate.'.0.ready');$this->assertFileExists($gate.'.1.ready');touch($gate);
            $results=[];
            foreach ($workers as [$p,$pipes]) {
                $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);foreach ($pipes as $pipe) fclose($pipe);
                $exit=proc_close($p);$lines=explode("\n",trim($out));$r=json_decode(end($lines),true);
                $this->assertSame(0,$exit,$out.$err);$this->assertSame('success',$r['status']??null,$out.$err);$results[]=$r;
            }
            $workers=[];
            $row=WooP0Order::where('setting_id',$this->setting->id)->firstOrFail();$this->assertSame('committed',$row->state,(string)$row->code);
            $this->assertSame(1,WooP0Order::where('setting_id',$this->setting->id)->count());$this->assertEquals(8,$this->product->fresh()->qty);
            $identity=app(\App\Services\Commands\SaleCommandService::class)->identity('woocommerce','connection:'.$this->setting->id,'order:8001');
            if ($paid) {
                $this->assertSame(1,DB::table('external_collection_receipts')->where('source','connection:'.$this->setting->id)->count());
                $this->assertSame('reported_collected',$row->payment_state);
                $lines=DB::table('journal_lines')->whereIn('journal_entry_id',$row->payment_result['journal_ids']);
                $this->assertEquals(40,(clone $lines)->sum('debit'));$this->assertEquals(40,(clone $lines)->sum('credit'));
            } else $this->assertSame(1,DB::table('sale_command_receipts')->where('identity',$identity)->count());
            $this->assertSame(1,DB::table('product_sales')->where('sale_id',$row->sale_id)->count());$this->assertSame($paid?1:0,DB::table('payments')->where('sale_id',$row->sale_id)->count());
            $this->client->queue('GET','orders/8001',$this->order);
            $receipt->refresh()->update(['status'=>'queued','recovery_claim'=>'race-recovery']);
            (new \Modules\Woocommerce\Jobs\ProcessWooCommerceWebhookReceipt($receipt->id,'race-recovery'))->handle();
            $this->assertSame('processed',$receipt->fresh()->status,json_encode(['order_state'=>$row->fresh()->state,'order_code'=>$row->fresh()->code,'receipt_code'=>$receipt->fresh()->failure_code,'requests'=>$this->client->requests]));$this->assertEquals(8,$this->product->fresh()->qty);
            fwrite(STDOUT,json_encode(['woo_race_workers'=>$results,'receipt_after_recovery'=>$receipt->fresh()->status]).PHP_EOL);
        } finally {
            foreach ($workers as [$p,$pipes]) if(is_resource($p)){proc_terminate($p);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($p);}
            foreach($files as $file)if(is_file($file))unlink($file);
        }
    }


}

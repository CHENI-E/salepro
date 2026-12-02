<?php

namespace Modules\Woocommerce\Tests\Feature;

use Illuminate\Support\Facades\{Cache, DB};
use Modules\Woocommerce\Models\{WooCommerceWebhookReceipt, WooP0Order};
use Modules\Woocommerce\Services\Webhooks\WebhookReceiptRecovery;
use Modules\Woocommerce\Tests\Support\WooP0Fixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WooDurableQueueRecoveryTest extends TestCase
{
    use WooP0Fixture;

    public static function boundaries(): array
    {
        return ['interruption before remote response'=>['before_fetch', false],
            'supervisor deadline before remote response'=>['before_fetch', true],
            'commit before queue acknowledgement'=>['after_commit', false]];
    }

    #[DataProvider('boundaries')]
    public function test_database_worker_restart_preserves_committed_identity(string $boundary, bool $deadline): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame(getenv('SALEPRO_EXPECTED_TEST_DB'), DB::connection()->getDatabaseName());
        $queue = 'woo-recovery-'.bin2hex(random_bytes(6));
        // Restore the native queue manager replaced by the shared fixture's Queue::fake().
        \Illuminate\Support\Facades\Queue::swap(app('queue')->queue);
        config(['queue.default'=>'database', 'queue.connections.database.queue'=>$queue, 'cache.default'=>'file']);
        $receipt = WooCommerceWebhookReceipt::create(['public_id'=>(string) \Illuminate\Support\Str::uuid(),
            'woocommerce_setting_id'=>$this->setting->id, 'delivery_id'=>$queue, 'topic'=>'order.updated',
            'resource'=>'order', 'event'=>'updated', 'external_entity_id'=>'8001', 'payload'=>'{}',
            'payload_sha256'=>hash('sha256', '{}'), 'payload_bytes'=>2, 'received_at'=>now(),
            'signature_key_version'=>1, 'status'=>'received']);
        $recovery = app(WebhookReceiptRecovery::class);
        $this->assertTrue($recovery->redispatch($receipt));
        $this->assertSame(1, DB::table('jobs')->where('queue', $queue)->count());
        $marker = tempnam(sys_get_temp_dir(), 'woo-queue-');
        $job = ['queue'=>$queue, 'boundary'=>$boundary, 'order'=>$this->order, 'product'=>$this->remoteProduct, 'marker'=>$marker];
        $process = proc_open([PHP_BINARY, base_path('tests/Support/woo_queue_worker.php'), base64_encode(json_encode($job))],
            [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']], $pipes, base_path());
        $this->assertIsResource($process);
        try {
            $output = ''; $until = microtime(true) + 30;
            do {
                $output = file_get_contents($marker);
                if (str_contains($output, 'INTERRUPTION_BOUNDARY')) break;
                usleep(20000);
            } while (microtime(true) < $until && proc_get_status($process)['running']);
            $this->assertStringContainsString('INTERRUPTION_BOUNDARY', $output);
            $this->assertNotNull(DB::table('jobs')->where('queue', $queue)->sole()->reserved_at);
            if ($deadline) usleep(100000); // Supervisor deadline expires while the worker is blocked.
            proc_terminate($process);
        } finally {
            proc_terminate($process);
            foreach ($pipes as $pipe) fclose($pipe);
            proc_close($process);
            unlink($marker);
        }
        $committedId = WooP0Order::where('setting_id', $this->setting->id)->sole()->sale_id;
        $this->assertSame($boundary === 'after_commit' ? 'processed' : 'processing', $receipt->fresh()->status);
        // Advance persisted expiry timestamps instead of waiting fifteen minutes in a test.
        DB::table('jobs')->where('queue', $queue)->update(['reserved_at'=>time()-1000]);
        $lock = 'laravel-queue-overlap:'.\Modules\Woocommerce\Jobs\ProcessWooCommerceWebhookReceipt::class.
            ':woocommerce-webhook:'.$this->setting->id.':order.updated:8001';
        Cache::store('file')->lock($lock)->forceRelease();
        if ($boundary !== 'after_commit') {
            $receipt->update(['processing_heartbeat_at'=>now()->subHour()]);
            WooP0Order::where('setting_id', $this->setting->id)->update(['lease_until'=>now()->subHour()]);
            $this->assertGreaterThanOrEqual(1, $recovery->markStaleProcessingRetryable());
            $this->assertTrue($recovery->redispatch($receipt->fresh()));
        }
        $job['boundary'] = 'none';
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $child = new \Symfony\Component\Process\Process([PHP_BINARY, base_path('tests/Support/woo_queue_worker.php'), base64_encode(json_encode($job))], base_path());
            $child->setTimeout(30)->run();
            $this->assertSame(0, $child->getExitCode(), $child->getOutput().$child->getErrorOutput());
        }
        $this->assertSame('processed', $receipt->fresh()->status);
        $order = WooP0Order::where('setting_id', $this->setting->id)->sole();
        if ($committedId) $this->assertSame($committedId, $order->sale_id);
        $sale = \App\Models\Sale::findOrFail($order->sale_id);
        $this->assertEquals(40, $sale->grand_total);
        $this->assertEquals(0, $sale->paid_amount);
        $this->assertSame(0, $sale->payments()->count());
        $this->assertEquals(8, $this->product->fresh()->qty);
        $this->assertSame(0, DB::table('jobs')->where('queue', $queue)->count());
        $this->assertFalse($recovery->redispatch($receipt->fresh()));
    }
}

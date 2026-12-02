<?php
namespace Modules\Woocommerce\Tests\Feature;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Modules\Woocommerce\Services\P0\WooReconciliation;
use Tests\TestCase;

class WooCommerceOrderPaginationE2ETest extends TestCase
{
    use DatabaseTransactions,\Modules\Woocommerce\Tests\Support\WooP0Fixture;
    public function test_partial_failure_retains_durable_cursor_and_resume_completes(): void
    {
        $page=[];
        for($i=1;$i<=100;$i++){
            $source=array_replace($this->order,['id'=>9000+$i,'status'=>'pending']);$page[]=$source;
            $this->client->queue('GET','orders/'.(9000+$i),$source);
        }
        $this->client->queue('GET','orders',$page,new \RuntimeException('Synthetic timeout'),[]);
        $service=app(WooReconciliation::class);$scan=$service->scan($this->setting->id);
        $this->assertSame('incomplete',$scan->state);$this->assertEquals(2,$scan->next_page);$this->assertEquals(100,$scan->observed_count);
        $this->assertSame(100,DB::table('woo_p0_orders')->where('setting_id',$this->setting->id)->count());
        $done=$service->scan($this->setting->id,$scan->id);$this->assertSame('complete',$done->state);$this->assertEquals(100,$done->observed_count);
        $pages=array_values(array_filter($this->client->requests,fn($r)=>$r['resource']==='orders'));
        $this->assertSame([1,2,2],array_column(array_column($pages,'parameters'),'page'));
        $this->assertSame('2025-12-31T23:59:59',$pages[0]['parameters']['after']);
        $this->assertTrue($pages[0]['parameters']['dates_are_gmt']);
        $this->assertSame(0,DB::table('woo_p0_orders')->where('setting_id',$this->setting->id)->whereNotNull('sale_id')->count());
    }
    public function test_page_budget_is_visible_and_not_false_completion(): void
    {
        $this->client->queue('GET','orders',array_fill(0,100,array_replace($this->order,['status'=>'pending'])));
        for($i=0;$i<5;$i++)$this->client->queue('GET','orders/8001',array_replace($this->order,['status'=>'pending']));
        $scan=app(WooReconciliation::class)->scan($this->setting->id,null,1);
        $this->assertSame('incomplete',$scan->state);$this->assertSame('page_budget_reached',$scan->code);
    }
}

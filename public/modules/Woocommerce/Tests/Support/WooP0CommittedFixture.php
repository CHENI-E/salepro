<?php
namespace Modules\Woocommerce\Tests\Support;
use Illuminate\Support\Facades\DB;
use Modules\Woocommerce\Models\WooP0Order;
trait WooP0CommittedFixture
{
    use WooP0Fixture;
    protected function tearDown(): void
    {
        if(isset($this->setting)) {
            $orders=WooP0Order::where('setting_id',$this->setting->id)->get();
            foreach($orders as $order)if($order->sale_id){
                $payments=DB::table('payments')->where('sale_id',$order->sale_id)->pluck('id');
                $sources=fn($q)=>$q->where(fn($s)=>$s->where('source_type',\App\Models\Sale::class)->where('source_id',$order->sale_id))
                    ->orWhere(fn($p)=>$p->where('source_type',\App\Models\Payment::class)->whereIn('source_id',$payments));
                $journals=DB::table('journal_entries')->where($sources)->pluck('id');
                DB::table('journal_lines')->whereIn('journal_entry_id',$journals)->delete();DB::table('journal_entries')->whereIn('id',$journals)->delete();
                DB::table('accounting_sync_queue')->where($sources)->delete();
                DB::table('external_collection_receipts')->where('sale_id',$order->sale_id)->delete();DB::table('payments')->whereIn('id',$payments)->delete();
                DB::table('sale_command_receipts')->where('sale_id',$order->sale_id)->delete();DB::table('product_sales')->where('sale_id',$order->sale_id)->delete();DB::table('sales')->where('id',$order->sale_id)->delete();
                DB::table('customers')->where('id',$order->customer_id)->delete();
            }
            DB::table('product_warehouse')->where('product_id',$this->product->id)->delete();
            DB::table('woo_p0_stock')->where('mapping_id',$this->mapId)->delete();
            foreach(['woo_p0_orders','woo_p0_scans','woo_p0_customer_maps','woo_p0_product_maps','woo_p0_profiles'] as $table)DB::table($table)->where('setting_id',$this->setting->id)->delete();
            DB::table('woocommerce_webhook_receipts')->where('woocommerce_setting_id',$this->setting->id)->delete();
            $actor=DB::table('users')->find(auth()->id());$warehouse=$this->setting->warehouse_id;$unit=$this->product->unit_id;
            DB::table('woocommerce_settings')->where('id',$this->setting->id)->delete();$this->product->forceDelete();
            DB::table('warehouses')->where('id',$warehouse)->delete();DB::table('units')->where('id',$unit)->delete();
        }
        elseif(isset($this->product) && $this->product->exists) {
            // A failed fixture setup (e.g. incompatible schema) must not leave inventory history.
            $warehouses=DB::table('product_warehouse')->where('product_id',$this->product->id)->pluck('warehouse_id');
            DB::table('product_warehouse')->where('product_id',$this->product->id)->delete();
            $unit=$this->product->unit_id;$this->product->forceDelete();
            DB::table('warehouses')->whereIn('id',$warehouses)->where('name','Woo P0 fixture')->delete();
            DB::table('units')->where('id',$unit)->delete();
        }
        if (method_exists($this,'cleanupExternalConfiguration')) $this->cleanupExternalConfiguration();
        parent::tearDown();
    }
}

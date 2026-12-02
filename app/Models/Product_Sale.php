<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Product_Sale extends Model
{

    protected $casts = ['kitchen_context' => 'array', 'restaurant_consumption' => 'array', 'receipt_pricing_snapshot' => 'array'];

    protected static function booted(): void
    {
        static::creating(function (self $line): void {
            $sale = Sale::whereKey($line->sale_id)->lockForUpdate()->first();
            if (!$sale || $sale->pos_workflow !== 'restaurant'
                || !in_array((int) $sale->sale_status, [5, 6], true)
                || !\Illuminate\Support\Facades\Schema::hasColumn('product_sales', 'kitchen_context')) {
                return;
            }
            $line->kitchen_context = self::issuedKitchenContext($sale);
        });
        static::updating(function (self $line): void {
            if ($line->isDirty('kitchen_context')) {
                throw new \LogicException('Issued kitchen context is immutable.');
            }
            if ($line->isDirty('restaurant_consumption')) {
                throw new \LogicException('Original restaurant consumption is immutable.');
            }
        });
    }

    public static function issuedKitchenContext(Sale $sale): array
    {
        return [
            'table_id' => $sale->table_id,
            'table' => \Illuminate\Support\Facades\DB::table('tables')->where('id', $sale->table_id)->value('name'),
            'service_id' => $sale->service_id,
            'service' => \Illuminate\Support\Facades\DB::table('services')->where('id', $sale->service_id)->value('name'),
            'waiter_id' => $sale->waiter_id,
            'warehouse_id' => $sale->warehouse_id,
            'issued_at' => now()->toIso8601String(),
        ];
    }
	protected $table = 'product_sales';
    protected $fillable =[
        "sale_id", "product_id", "product_batch_id", "variant_id", "product_variant_id", 'imei_number', "qty", "return_qty", "sale_unit_id", "net_unit_price", "discount", "tax_rate", "tax", "total", "is_packing", "is_delivered","topping_id", "kitchen_status", "receipt_pricing_snapshot"
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function modifiers()
    {
        return $this->hasMany(\Modules\Restaurant\Entities\ProductSaleModifier::class, 'product_sale_id');
    }
}

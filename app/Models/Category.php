<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable =[

        "name", "name_2", 'image', 'icon', "parent_id", "is_active", "is_sync_disable", "woocommerce_category_id","slug","featured","page_title","short_description"
    ];

    public function getDisplayNameAttribute(): string
    {
        return $this->name_2 === null || trim((string) $this->name_2) === ''
            ? (string) $this->name
            : $this->name . ' - ' . $this->name_2;
    }

    public function product()
    {
    	return $this->hasMany('App\Models\Product');
    }

    public function parent()
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }
}

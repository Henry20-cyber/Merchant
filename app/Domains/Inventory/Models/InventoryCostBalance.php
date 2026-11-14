<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Organization\Models\Branch;
use App\Domains\Organization\Models\Business;
use App\Domains\Product\Models\Product;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class InventoryCostBalance extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id', 'branch_id', 'product_id', 'known_quantity',
        'unknown_quantity', 'inventory_value', 'average_unit_cost',
    ];

    protected function casts(): array
    {
        return [
            'known_quantity' => 'decimal:4',
            'unknown_quantity' => 'decimal:4',
            'inventory_value' => 'decimal:4',
            'average_unit_cost' => 'decimal:6',
        ];
    }

    public function business() { return $this->belongsTo(Business::class); }
    public function branch() { return $this->belongsTo(Branch::class); }
    public function product() { return $this->belongsTo(Product::class); }
}

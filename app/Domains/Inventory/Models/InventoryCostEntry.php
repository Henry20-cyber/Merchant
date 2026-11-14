<?php

namespace App\Domains\Inventory\Models;

use App\Domains\Organization\Models\Branch;
use App\Domains\Organization\Models\Business;
use App\Domains\Product\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class InventoryCostEntry extends Model
{
    use HasUuids;

    protected $fillable = [
        'business_id', 'branch_id', 'product_id', 'stock_movement_id', 'type',
        'quantity_delta', 'known_quantity_delta', 'unknown_quantity_delta',
        'unit_cost', 'value_delta', 'note', 'reference_type', 'reference_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'decimal:4',
            'known_quantity_delta' => 'decimal:4',
            'unknown_quantity_delta' => 'decimal:4',
            'unit_cost' => 'decimal:6',
            'value_delta' => 'decimal:4',
        ];
    }

    public function business() { return $this->belongsTo(Business::class); }
    public function branch() { return $this->belongsTo(Branch::class); }
    public function product() { return $this->belongsTo(Product::class); }
    public function stockMovement() { return $this->belongsTo(StockMovement::class); }
    public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}

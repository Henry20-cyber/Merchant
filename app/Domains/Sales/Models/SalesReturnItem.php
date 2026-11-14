<?php

namespace App\Domains\Sales\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReturnItem extends Model
{
    use HasUuids;

    protected $fillable = ['sales_return_id', 'sale_item_id', 'quantity', 'base_quantity', 'condition', 'refund_amount', 'revenue_reversed', 'cogs_reversed'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:4', 'base_quantity' => 'decimal:4', 'refund_amount' => 'decimal:2', 'revenue_reversed' => 'decimal:2', 'cogs_reversed' => 'decimal:4'];
    }

    public function salesReturn(): BelongsTo { return $this->belongsTo(SalesReturn::class); }
    public function saleItem(): BelongsTo { return $this->belongsTo(SaleItem::class); }
}

<?php

namespace App\Domains\Sales\Models;

use App\Domains\Organization\Models\Business;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesRefund extends Model
{
    use HasUuids;

    protected $fillable = ['business_id', 'sale_id', 'sales_return_id', 'processed_by', 'amount', 'method', 'reference'];

    protected function casts(): array { return ['amount' => 'decimal:2']; }

    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class); }
    public function salesReturn(): BelongsTo { return $this->belongsTo(SalesReturn::class); }
}

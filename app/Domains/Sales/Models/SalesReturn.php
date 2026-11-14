<?php

namespace App\Domains\Sales\Models;

use App\Domains\Organization\Models\Business;
use App\Domains\Organization\Models\Branch;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SalesReturn extends Model
{
    use HasUuids;

    protected $fillable = ['business_id', 'branch_id', 'sale_id', 'processed_by', 'return_value', 'revenue_reversed', 'cogs_reversed', 'note'];

    protected function casts(): array
    {
        return ['return_value' => 'decimal:2', 'revenue_reversed' => 'decimal:2', 'cogs_reversed' => 'decimal:4'];
    }

    public function business(): BelongsTo { return $this->belongsTo(Business::class); }
    public function branch(): BelongsTo { return $this->belongsTo(Branch::class); }
    public function sale(): BelongsTo { return $this->belongsTo(Sale::class); }
    public function items(): HasMany { return $this->hasMany(SalesReturnItem::class); }
    public function refunds(): HasMany { return $this->hasMany(SalesRefund::class); }
}

<?php

namespace App\Models\ProductSales;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A box, pallet or envelope a sales order goes out in, with what is packed in it. */
#[Fillable(['sales_quote_id', 'number', 'kind', 'weight_kg', 'note'])]
class SalesPackage extends Model
{
    public const KINDS = ['box', 'pallet', 'envelope', 'other'];

    protected function casts(): array
    {
        return ['weight_kg' => 'decimal:2'];
    }

    public function quote(): BelongsTo
    {
        return $this->belongsTo(SalesQuote::class, 'sales_quote_id');
    }

    public function contents(): HasMany
    {
        return $this->hasMany(SalesPackageLine::class);
    }
}

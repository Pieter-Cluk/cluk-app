<?php

namespace App\Models\ProductSales;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sales_package_id', 'sales_quote_line_id', 'qty'])]
class SalesPackageLine extends Model
{
    public $timestamps = false;

    public function package(): BelongsTo
    {
        return $this->belongsTo(SalesPackage::class, 'sales_package_id');
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(SalesQuoteLine::class, 'sales_quote_line_id');
    }
}

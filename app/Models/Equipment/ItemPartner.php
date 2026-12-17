<?php

namespace App\Models\Equipment;

use App\Models\Company;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A partner we can sub-hire this item from: their reference and day price to us. */
#[Fillable(['item_id', 'company_id', 'their_ref', 'their_day_cents', 'note', 'preferred'])]
class ItemPartner extends Model
{
    protected $table = 'equipment_item_partners';

    protected function casts(): array
    {
        return ['their_day_cents' => 'integer', 'preferred' => 'boolean'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** Our day price above theirs, in % of ours (null when a price is missing). */
    public function marginPct(): ?int
    {
        $ours = (int) $this->item?->day_price_cents;
        if (! $ours || $this->their_day_cents === null) {
            return null;
        }

        return (int) round(($ours - $this->their_day_cents) / $ours * 100);
    }
}

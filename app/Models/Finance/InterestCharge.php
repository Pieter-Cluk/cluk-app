<?php

namespace App\Models\Finance;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A follow-up interest invoice for an invoice that stays open: interest on the open amount from a day until a day. */
#[Fillable(['reminder_id', 'from_on', 'until_on', 'days', 'open_cents', 'interest_cents', 'pre_invoice_id'])]
class InterestCharge extends Model
{
    protected function casts(): array
    {
        return ['from_on' => 'date', 'until_on' => 'date', 'days' => 'integer', 'open_cents' => 'integer', 'interest_cents' => 'integer'];
    }

    public function reminder(): BelongsTo
    {
        return $this->belongsTo(Reminder::class);
    }

    public function preInvoice(): BelongsTo
    {
        return $this->belongsTo(PreInvoice::class);
    }
}

<?php

namespace App\Models\Media;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Member;
use App\Models\Web\CustomerAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person (or a company's general address) on the list of a newsletter or promotion: sent once, never twice. */
#[Fillable(['message_id', 'email', 'contact_id', 'member_id', 'company_id', 'customer_account_id', 'locale', 'status', 'error', 'attempts', 'sent_at', 'country', 'planned_on'])]
class MessageSend extends Model
{
    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'planned_on' => 'date', 'attempts' => 'integer'];
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function customerAccount(): BelongsTo
    {
        return $this->belongsTo(CustomerAccount::class);
    }

    /** The first name for {name}, when we know one. */
    public function firstName(): ?string
    {
        return $this->contact?->first_name ?? $this->member?->first_name ?? $this->customerAccount?->first_name;
    }
}

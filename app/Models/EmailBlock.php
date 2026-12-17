<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use App\Models\Media\Message;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An email address that bounced (reason bounce) or that the mail server refused when sending (reason invalid): no mails
 * go to it while it is active (not cleared). The cause says what the account owner should check.
 */
#[Fillable(['email', 'reason', 'cause', 'detail', 'subject', 'bounced_at', 'notify_user_id', 'message_id', 'notified_at', 'cleared_at', 'cleared_by_id'])]
class EmailBlock extends Model
{
    protected function casts(): array
    {
        return ['bounced_at' => 'datetime', 'cleared_at' => 'datetime', 'notified_at' => 'datetime'];
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('cleared_at');
    }

    public function clearedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cleared_by_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }

    /** What went wrong, in one word: see MailProblems::CAUSES. */
    public function causeKey(): string
    {
        return $this->cause ?: \App\Services\Mail\MailProblems::cause($this->detail, (string) $this->reason);
    }
}

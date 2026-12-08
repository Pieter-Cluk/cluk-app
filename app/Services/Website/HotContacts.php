<?php

namespace App\Services\Website;

use App\Models\Sales\IncomingMessage;
use App\Models\User;
use App\Models\Website\Chat;

/**
 * Customers who are in touch right now: a Clukie chat waiting for a person, a visitor talking to Clukie
 * on the website at this moment, and new requests in Incoming. Shown on every page so nobody misses them.
 */
class HotContacts
{
    /** A Clukie chat with a message in the last few minutes: the visitor is on the website now. */
    public const LIVE_MINUTES = 10;

    public static function for(User $u): ?array
    {
        if (! $u->canUseModule('sales', 2)) {
            return null;
        }
        $waiting = TeamChats::waitingCount();
        $live = Chat::where('status', 'bot')->where('last_message_at', '>=', now()->subMinutes(self::LIVE_MINUTES))->get(['id']);
        $incoming = IncomingMessage::where('status', 'new')->count();
        $firstWaiting = $waiting === 1 ? Chat::whereIn('status', ['waiting', 'staff'])->get()->first(fn (Chat $c) => TeamChats::needsAnswer($c)) : null;

        return [
            'waiting' => $waiting,
            'live' => $live->count(),
            'incoming' => $incoming,
            'total' => $waiting + $live->count() + $incoming,
            'urls' => [
                'waiting' => $firstWaiting ? route('chats.show', $firstWaiting) : route('chats.index'),
                'live' => $live->count() === 1 ? route('chats.show', $live->first()->id) : route('chats.index', ['tab' => 'bot']),
                'incoming' => route('incoming.index'),
            ],
        ];
    }
}

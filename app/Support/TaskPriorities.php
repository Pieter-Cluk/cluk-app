<?php

namespace App\Support;

use App\Models\TaskPriority;

/**
 * The order and colour of the tasks on the dashboard. Number 1 comes first.
 * Level: high (red), mid (yellow), info (blue). Set in Settings › Task priorities; these are the defaults.
 */
class TaskPriorities
{
    public const LEVELS = ['high', 'mid', 'info'];

    /** Default order and level: customers first, then what has to be invoiced, then the work, then for information. */
    public const DEFAULTS = [
        'chats' => 'high', 'clukie_live' => 'high', 'incoming' => 'high', 'quote_changes' => 'high', 'venue_requests' => 'high', 'afrit6_confirm' => 'high',
        'to_invoice' => 'high', 'pf_check' => 'high', 'pf_back' => 'high', 'a6_invoice' => 'high', 'late_pay' => 'high',
        'sales_tasks' => 'mid', 'sales_accepted' => 'mid', 'sales_goods' => 'mid', 'sales_prepare' => 'mid', 'sales_deliver' => 'mid',
        'purchase_replies' => 'mid', 'purchase_late' => 'mid', 'purchase_transport' => 'mid', 'orders' => 'mid', 'unknown_goods' => 'mid',
        'charges' => 'mid', 'venue_tasks' => 'mid', 'door_codes' => 'mid', 'afrit6_tasks' => 'mid', 'web_accounts' => 'mid', 'due_back' => 'mid',
        'picks' => 'info', 'tech_checks' => 'info', 'deals_soon' => 'info', 'a6_month_end' => 'info', 'request' => 'info', 'quote' => 'info', 'followup' => 'info', 'won' => 'info',
    ];

    private static ?array $cache = null;

    /** @return array<string, array{rank:int, level:string}> every task kind, in order */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $saved = TaskPriority::all()->keyBy('key');
        $out = [];
        $i = 0;
        foreach (self::DEFAULTS as $key => $level) {
            $i++;
            $row = $saved->get($key);
            $out[$key] = ['rank' => (int) ($row->rank ?? $i), 'level' => in_array($row?->level, self::LEVELS, true) ? $row->level : $level];
        }
        uasort($out, fn ($a, $b) => $a['rank'] <=> $b['rank']);

        return self::$cache = $out;
    }

    /** For a task the list does not know yet: last, at mid level. */
    public static function of(string $key): array
    {
        return self::all()[$key] ?? ['rank' => 999, 'level' => 'mid'];
    }

    public static function forget(): void
    {
        self::$cache = null;
    }
}

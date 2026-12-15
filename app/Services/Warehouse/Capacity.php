<?php

namespace App\Services\Warehouse;

use App\Http\Controllers\Warehouse\LocationController;
use App\Models\Warehouse\Position;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Warehouse capacity: how many active storage places (rack, shelf, pallet) are in use on a day.
 * Dry hire, sales stock and customer goods count as they are now; Afrit 6 places and customer storage
 * contracts by their dates, so the coming days show what is planned. Each day is saved once, so the past stays real.
 */
class Capacity
{
    private static ?array $now = null;

    public static function forget(): void
    {
        self::$now = null;
    }

    /** @return array{used:int, total:int, per_kind:array<string,int>} */
    public static function on(Carbon $day): array
    {
        // What stands in the places now: looked up once per request (the wall screen asks for 28 days).
        [$list, $now] = self::$now ??= (function () {
            $list = Position::where('active', true)->get(['id', 'code']);

            return [$list, LocationController::fillOf($list)];
        })();
        $ids = $list->pluck('code', 'id');
        $d = $day->toDateString();
        $kinds = [];
        foreach ($now as $code => $what) {
            foreach (array_intersect($what, ['rental', 'sales']) as $k) {
                $kinds[$code][$k] = true;
            }
            if (in_array('customer', $what, true) && $day->isToday()) {
                $kinds[$code]['customer'] = true; // goods in customer storage: as they are now
            }
        }
        // Afrit 6 member places: from the day set until the day freed, while the storage runs.
        foreach (DB::table('afrit6_storage_places as sp')->join('afrit6_requests as r', 'r.id', '=', 'sp.request_id')
            ->whereIn('sp.position_id', $ids->keys())->whereIn('r.status', ['confirmed', 'done'])
            ->where(fn ($q) => $q->whereNull('sp.from_on')->orWhere('sp.from_on', '<=', $d))->where(fn ($q) => $q->whereNull('sp.until_on')->orWhere('sp.until_on', '>=', $d))
            ->where('r.date', '<=', $d)->where(fn ($q) => $q->whereNull('r.ends_on')->orWhere('r.ends_on', '>=', $d))
            ->pluck('sp.position_id') as $pid) {
            $kinds[$ids[$pid]]['afrit6'] = true;
        }
        // Customer storage contracts: their places by the contract dates.
        foreach (\App\Models\Storage\StoragePlace::whereIn('position_id', $ids->keys())->whereHas('contract', fn ($q) => $q->where('status', 'active'))
            ->where(fn ($q) => $q->whereNull('from')->orWhereDate('from', '<=', $d))->where(fn ($q) => $q->whereNull('until')->orWhereDate('until', '>=', $d))
            ->pluck('position_id') as $pid) {
            $kinds[$ids[$pid]]['customer'] = true;
        }
        $per = ['rental' => 0, 'sales' => 0, 'afrit6' => 0, 'customer' => 0];
        foreach ($kinds as $set) {
            foreach (array_keys($set) as $k) {
                $per[$k]++;
            }
        }

        return ['used' => count($kinds), 'total' => $list->count(), 'per_kind' => $per];
    }

    /** Save today's figure (once a day; again later the same day just updates it). */
    public static function record(?Carbon $day = null): void
    {
        $day ??= today();
        self::forget();
        $c = self::on($day);
        DB::table('warehouse_capacity_days')->updateOrInsert(['date' => $day->toDateString()],
            ['used' => $c['used'], 'total' => $c['total'], 'per_kind' => json_encode($c['per_kind']), 'updated_at' => now(), 'created_at' => now()]);
    }

    /**
     * % of places in use per day for the wall screen: saved days as they were, today and later as planned now,
     * earlier days without a saved figure as they are now.
     *
     * @return list<int>
     */
    public static function percentages(Carbon $start, int $days): array
    {
        $saved = DB::table('warehouse_capacity_days')->whereBetween('date', [$start->toDateString(), $start->copy()->addDays($days - 1)->toDateString()])
            ->get()->keyBy(fn ($r) => substr((string) $r->date, 0, 10));
        self::forget();
        $out = [];
        for ($i = 0; $i < $days; $i++) {
            $d = $start->copy()->addDays($i);
            if ($d->lt(today()) && ($row = $saved->get($d->toDateString()))) {
                $out[] = $row->total ? (int) round($row->used / $row->total * 100) : 0;
                continue;
            }
            $c = self::on($d->lt(today()) ? today() : $d);
            $out[] = $c['total'] ? (int) round($c['used'] / $c['total'] * 100) : 0;
        }

        return $out;
    }
}

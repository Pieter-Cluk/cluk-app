<?php

namespace App\Services\Afrit6;

use App\Models\Afrit6\ServiceRequest;
use App\Models\Afrit6\StoragePlace;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\Warehouse\Position;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Which shelf or pallet place belongs to which member: a place is linked to a running storage request.
 * Only places marked "Afrit 6" in Warehouse › Places can be used, and one place belongs to one member at a time.
 * A place is billed per day: from the day it is set until the day it is freed (that row stays for the bill).
 * When the storage ends, the place is free again.
 */
class StoragePlaces
{
    /** The running storage request that holds this place, if any. */
    public static function holder(Position $p, ?int $except = null): ?ServiceRequest
    {
        return ServiceRequest::runningStorage()->with('member.company')
            ->whereHas('places', fn ($q) => $q->where('warehouse_positions.id', $p->id))
            ->when($except, fn ($q) => $q->where('id', '!=', $except))->first();
    }

    /** @return array<string, ServiceRequest> place code => running storage request */
    public static function held(): array
    {
        $out = [];
        foreach (ServiceRequest::runningStorage()->with(['member.company', 'places'])->get() as $r) {
            foreach ($r->places as $p) {
                $out[$p->code] = $r;
            }
        }

        return $out;
    }

    /** Free Afrit 6 places for this request: the same kind (shelf or pallet) first. */
    public static function choices(ServiceRequest $r): Collection
    {
        $held = self::held();
        $list = Position::where('use', 'afrit6')->where('active', true)->orderBy('code')->get();
        $busy = self::busyWithOther($list);

        return $list->reject(fn (Position $p) => isset($held[$p->code]) || isset($busy[$p->code]))
            ->sortBy(fn (Position $p) => ($p->kind === $r->kind ? '0' : '1').$p->code)->values();
    }

    /** Places with dry-hire, sales or customer goods in them are not free for a member. */
    private static function busyWithOther(Collection $positions): array
    {
        return collect(\App\Http\Controllers\Warehouse\LocationController::fillOf($positions))
            ->map(fn ($kinds) => array_values(array_diff($kinds, ['afrit6'])))->filter()->all();
    }

    /** Why this place can't go to this request, or null when it can. */
    public static function problem(ServiceRequest $r, Position $p): ?string
    {
        if (! $r->isStorage()) {
            return __('workspace.places.not_storage');
        }
        if ($p->use !== 'afrit6' || ! $p->active) {
            return __('workspace.places.not_afrit6', ['place' => $p->code]);
        }
        if ($what = self::busyWithOther(collect([$p]))[$p->code] ?? null) {
            return __('workspace.places.has_other', ['place' => $p->code, 'what' => collect($what)->map(fn ($k) => __('warehouse.settings.fills.'.$k))->implode(' + ')]);
        }
        if ($other = self::holder($p, $r->id)) {
            return __('workspace.places.taken', ['place' => $p->code, 'name' => $other->member?->companyName() ?? '—']);
        }

        return null;
    }

    public static function add(ServiceRequest $r, Position $p, User $by, ?Carbon $from = null): void
    {
        if ($why = self::problem($r, $p)) {
            throw ValidationException::withMessages(['place' => $why]);
        }
        if ($r->places()->where('warehouse_positions.id', $p->id)->exists()) {
            return;
        }
        $from = ($from ?? today())->copy()->startOfDay();
        StoragePlace::create(['request_id' => $r->id, 'position_id' => $p->id, 'assigned_by_id' => $by->id, 'from_on' => $from]);
        AuditLog::record('afrit6.place_set', $r->member, ['place' => $p->code, 'request' => $r->id, 'kind' => $r->kind, 'from' => $from->format('d/m/Y')], $by);
    }

    /** Free a place: $last is the last day it was used (billed up to and including that day). */
    public static function remove(ServiceRequest $r, Position $p, User $by, ?Carbon $last = null): void
    {
        $use = self::openUse($r, $p);
        if (! $use) {
            return;
        }
        $last = ($last ?? today())->copy()->startOfDay();
        if ($use->from_on && $last->lt($use->from_on)) {
            $use->delete(); // freed before it was ever used: nothing to bill
        } else {
            $use->update(['until_on' => $last]);
        }
        AuditLog::record('afrit6.place_freed', $r->member, ['place' => $p->code, 'request' => $r->id, 'last_day' => $last->format('d/m/Y')], $by);
    }

    /** Correct the first day a place is used (it changes what is billed). */
    public static function setFrom(ServiceRequest $r, Position $p, Carbon $from, User $by): void
    {
        $use = self::openUse($r, $p);
        if (! $use) {
            return;
        }
        $old = $use->from_on?->format('d/m/Y');
        $use->update(['from_on' => $from->copy()->startOfDay()]);
        AuditLog::record('afrit6.place_from', $r->member, ['place' => $p->code, 'request' => $r->id, 'from' => $old.' → '.$from->format('d/m/Y')], $by);
    }

    public static function openUse(ServiceRequest $r, Position $p): ?StoragePlace
    {
        return StoragePlace::where('request_id', $r->id)->where('position_id', $p->id)->whereNull('until_on')->first();
    }
}

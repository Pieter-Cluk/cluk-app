<?php

namespace App\Services\ProductSales;

use App\Models\AuditLog;
use App\Models\ProductSales\SalesPackage;
use App\Models\ProductSales\SalesQuote;
use App\Models\ProductSales\SalesQuoteLine;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Picking a sales order in the warehouse: products to take from the rack (by location),
 * ticked or scanned, packed in boxes or pallets. Ends in "prepared", ready for pick-up
 * or delivery, with a delivery note and a label per package.
 */
class SalesPicking
{
    /** The product lines to pick (no labour, no notes): catalogue items, and typed products that were bought. */
    public static function lines(SalesQuote $q): Collection
    {
        $q->loadMissing('lines.item');

        return $q->goods()->map(fn ($g) => $g->line)->sortBy(fn ($l) => [$l->item?->location ?? 'ZZZ', $l->position])->values();
    }

    public static function need(SalesQuoteLine $l): int
    {
        return (int) ceil((float) $l->qty);
    }

    public static function allPicked(SalesQuote $q): bool
    {
        $lines = self::lines($q);

        return $lines->isNotEmpty() && $lines->every(fn ($l) => $l->picked_qty >= self::need($l));
    }

    /** Orders to pick: confirmed, everything in or from stock, not prepared yet; plus the ones prepared, not handed over. */
    public static function queue(): array
    {
        $conf = SalesQuote::with(['company', 'lines.item', 'owner'])->where('status', 'confirmed')->orderBy('confirmed_at')->get();

        return [
            'pick' => $conf->filter(fn ($q) => ! $q->prepared_at && $q->allIn())->values(),
            'waiting' => $conf->filter(fn ($q) => ! $q->prepared_at && ! $q->allIn())->values(),
            'ready' => $conf->filter(fn ($q) => $q->prepared_at)->values(),
        ];
    }

    public static function setPicked(SalesQuote $q, array $picked, User $by): void
    {
        self::open($q);
        foreach (self::lines($q) as $l) {
            if (array_key_exists($l->id, $picked)) {
                $l->update(['picked_qty' => max(0, min(self::need($l), (int) $picked[$l->id]))]);
            }
        }
    }

    /** A scan (EAN, item number or manufacturer code): one more of that product picked. */
    public static function scan(SalesQuote $q, string $code, User $by): SalesQuoteLine
    {
        self::open($q);
        $code = mb_strtoupper(trim($code));
        $match = self::lines($q)->filter(fn ($l) => $l->item && in_array($code, array_filter([mb_strtoupper((string) $l->item->ean), mb_strtoupper((string) $l->item->number), mb_strtoupper((string) $l->item->manufacturer_code)]), true));
        if ($match->isEmpty()) {
            throw ValidationException::withMessages(['scan' => __('psales.picking.errors.not_on_order', ['code' => $code])]);
        }
        $line = $match->first(fn ($l) => $l->picked_qty < self::need($l));
        if (! $line) {
            throw ValidationException::withMessages(['scan' => __('psales.picking.errors.complete', ['name' => $match->first()->name])]);
        }
        $line->increment('picked_qty');

        return $line;
    }

    public static function addPackage(SalesQuote $q, string $kind, ?float $weight, ?string $note): SalesPackage
    {
        self::open($q);

        return $q->packages()->create(['number' => (int) $q->packages()->max('number') + 1, 'kind' => $kind, 'weight_kg' => $weight, 'note' => $note]);
    }

    /** What goes in each package: [package id => [line id => qty]]; never more than picked in all packages. */
    public static function pack(SalesQuote $q, array $contents, array $meta): void
    {
        self::open($q);
        $lines = self::lines($q)->keyBy('id');
        DB::transaction(function () use ($q, $contents, $meta, $lines) {
            $total = [];
            foreach ($q->packages as $p) {
                $p->update(['weight_kg' => isset($meta[$p->id]['weight']) && $meta[$p->id]['weight'] !== '' ? round((float) str_replace(',', '.', $meta[$p->id]['weight']), 2) : null,
                    'kind' => in_array($meta[$p->id]['kind'] ?? '', SalesPackage::KINDS, true) ? $meta[$p->id]['kind'] : $p->kind]);
                $p->contents()->delete();
                foreach (($contents[$p->id] ?? []) as $lineId => $qty) {
                    $qty = (int) $qty;
                    if ($qty <= 0 || ! isset($lines[$lineId])) {
                        continue;
                    }
                    $total[$lineId] = ($total[$lineId] ?? 0) + $qty;
                    if ($total[$lineId] > max($lines[$lineId]->picked_qty, self::need($lines[$lineId]))) {
                        throw ValidationException::withMessages(['pack' => __('psales.picking.errors.too_many', ['name' => $lines[$lineId]->name])]);
                    }
                    $p->contents()->create(['sales_quote_line_id' => $lineId, 'qty' => $qty]);
                }
            }
        });
    }

    public static function removePackage(SalesQuote $q, SalesPackage $p): void
    {
        self::open($q);
        $p->delete();
        foreach ($q->packages()->get()->values() as $i => $pk) {
            $pk->update(['number' => $i + 1]);
        }
    }

    /**
     * Everything picked: the order is prepared. Anything not packed yet goes in the last
     * package (or a first box when there is none), so the delivery note is always complete.
     */
    public static function finish(SalesQuote $q, string $handover, ?string $address, User $by): void
    {
        self::open($q);
        if (! self::allPicked($q)) {
            throw ValidationException::withMessages(['finish' => __('psales.picking.errors.not_picked')]);
        }
        DB::transaction(function () use ($q, $handover, $address, $by) {
            $packed = \App\Models\ProductSales\SalesPackageLine::whereIn('sales_package_id', $q->packages()->pluck('id'))->get()->groupBy('sales_quote_line_id')->map->sum('qty');
            $rest = self::lines($q)->mapWithKeys(fn ($l) => [$l->id => self::need($l) - (int) ($packed[$l->id] ?? 0)])->filter(fn ($n) => $n > 0);
            if ($rest->isNotEmpty()) {
                $p = $q->packages()->orderByDesc('number')->first() ?? $q->packages()->create(['number' => 1, 'kind' => 'box']);
                foreach ($rest as $lineId => $n) {
                    $c = $p->contents()->firstOrNew(['sales_quote_line_id' => $lineId]);
                    $c->qty = (int) $c->qty + $n;
                    $c->save();
                }
            }
            $q->update(['delivery_address' => $handover === 'delivery' ? (trim((string) $address) ?: null) : null]);
            SalesFlow::prepare($q->fresh('lines'), $handover, $by);
            AuditLog::record('psales.picked', $q, ['packages' => $q->packages()->count()], $by);
        });
    }

    /** The address it goes to: the one chosen at picking, else the customer's main address. */
    public static function address(SalesQuote $q): string
    {
        if ($q->delivery_address) {
            return $q->delivery_address;
        }
        $c = $q->company;
        if (! $c) {
            return '';
        }
        return trim(implode("\n", array_filter([$c->street, trim($c->postcode.' '.$c->city), $c->country && $c->country !== 'BE' ? $c->country : null])));
    }

    /** Addresses to choose from at picking: the main one and the customer's other addresses. */
    public static function addressChoices(SalesQuote $q): array
    {
        $c = $q->company;
        if (! $c) {
            return [];
        }
        $out = [__('psales.picking.main_address') => trim(implode("\n", array_filter([$c->street, trim($c->postcode.' '.$c->city)])))];
        foreach ($c->addresses as $a) {
            $out[$a->label] = trim(implode("\n", array_filter([$a->street, trim($a->postcode.' '.$a->city), $a->country !== 'BE' ? $a->country : null])));
        }

        return array_filter($out);
    }

    private static function open(SalesQuote $q): void
    {
        if ($q->status !== 'confirmed' || $q->prepared_at) {
            throw ValidationException::withMessages(['pick' => __('psales.picking.errors.closed')]);
        }
    }
}

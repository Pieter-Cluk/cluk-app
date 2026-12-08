<?php

namespace App\Services\Rental;

use App\Models\Equipment\Asset;
use App\Models\Equipment\Item;
use App\Models\Rental\Order;
use App\Models\Rental\OrderAsset;
use App\Models\Sales\Quote;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How many of an item are free in a period: what we own (not in repair or
 * retired) minus what is held in an overlapping period by
 *  - open orders: every piece not covered by sub-hire, and
 *  - quotes without an order yet: sent ones during their option time.
 * Packages count their contents. Pieces rented from partners never use
 * our own stock.
 */
class Availability
{
    /** @var array<int, int> reserved qty per item id */
    private array $reserved = [];

    /** @var array<int, true> serial assets booked on other orders in this period */
    private array $bookedAssets = [];

    public function __construct(private Carbon $from, private Carbon $until, private ?string $exceptQuoteNumber = null, private ?int $exceptOrderId = null)
    {
        // A reopened order keeps holding its stock; its new quote version must not count twice.
        $reopened = Quote::whereIn('id', Order::where('status', 'reopened')->pluck('quote_id'))->pluck('number');
        $quotes = Quote::holding()->whereDoesntHave('order')->whereNotIn('number', $reopened)
            ->where('out_from', '<', $until)->where('out_until', '>', $from)
            ->when($exceptQuoteNumber, fn ($q) => $q->where('number', '!=', $exceptQuoteNumber))
            ->with('lines.item.contents')->get();
        foreach ($quotes as $quote) {
            foreach ($quote->lines as $line) {
                if ($line->kind === 'item' && $line->item) {
                    $this->add($line->item, (int) ceil((float) $line->qty));
                }
            }
        }

        // A job that came back early no longer holds anything: what is back is free again, even before the end
        // date. While a job is out, only what is still out with it is held.
        $orders = Order::whereIn('status', [...Order::OPEN, 'reopened'])->whereNull('returned_at')->overlapping($from, $until)
            ->when($exceptOrderId, fn ($q) => $q->whereKeyNot($exceptOrderId))
            ->with(['lines.item.contents', 'lines.subhireLines.request', 'lines.assets.asset'])->get();
        foreach ($orders as $order) {
            $stillOut = fn (OrderAsset $oa) => ! $order->loaded_at || ($oa->asset && $oa->asset->status === Asset::OUT && $oa->asset->out_order_id === $order->id);
            foreach ($order->lines as $line) {
                if (! $line->needsStock()) {
                    continue;
                }
                if (! $order->loaded_at) {
                    $this->add($line->item, $line->ownNeeded());
                } elseif ($line->bySerial()) {
                    $this->add($line->item, $line->assets->filter($stillOut)->count());
                } else {
                    $this->add($line->item, max(0, (int) $line->picked_qty - (int) $line->returned_qty));
                }
                foreach ($line->assets->filter($stillOut) as $oa) {
                    $this->bookedAssets[$oa->asset_id] = true;
                }
            }
        }

        $this->heldAhead($from, $until, $exceptOrderId);
    }

    /**
     * Picked ahead: what stands on Outbound for a later job is held for it from the moment it is picked,
     * not only in the job's own period. Jobs that overlap this period are counted above already.
     */
    private function heldAhead(Carbon $from, Carbon $until, ?int $exceptOrderId): void
    {
        if ($until->isPast()) {
            return;
        }
        $later = Order::whereIn('status', Order::OPEN)->whereNull('loaded_at')->where('out_from', '>=', $until)
            ->when($exceptOrderId, fn ($q) => $q->whereKeyNot($exceptOrderId))->pluck('id');
        if ($later->isEmpty()) {
            return;
        }
        $onOrder = OrderAsset::whereIn('order_id', $later)->get(['order_id', 'asset_id'])->map(fn ($oa) => $oa->order_id.':'.$oa->asset_id)->flip();
        $held = Asset::where('location', 'DISPATCH')->where('status', '!=', Asset::OUT)->whereIn('out_order_id', $later)->get(['id', 'item_id', 'out_order_id'])
            ->filter(fn (Asset $a) => $onOrder->has($a->out_order_id.':'.$a->id));
        foreach ($held as $a) {
            $this->bookedAssets[$a->id] = true;
            $this->reserved[$a->item_id] = ($this->reserved[$a->item_id] ?? 0) + 1;
        }
        foreach (\App\Models\Rental\OrderLine::whereIn('order_id', $later)->where('picked_qty', '>', 0)->with('item')->get() as $line) {
            if ($line->item && ! $line->item->serial) {
                $this->reserved[$line->item_id] = ($this->reserved[$line->item_id] ?? 0) + (int) $line->picked_qty;
            }
        }
    }

    private function add(Item $item, int $qty): void
    {
        if ($item->kind === 'package') {
            foreach ($item->contents as $c) {
                $this->add($c, $qty * (int) $c->pivot->qty);
            }

            return;
        }
        $this->reserved[$item->id] = ($this->reserved[$item->id] ?? 0) + $qty;
    }

    public function owned(Item $item): int
    {
        if ($item->kind === 'service') {
            return PHP_INT_MAX;
        }

        // What is in use in our own venue (the Cluk Factory) is not free for a job.
        $venues = Asset::venueCodes();

        return $item->serial
            ? $item->assets()->whereNotIn('status', [Asset::RETIRED, Asset::REPAIR, Asset::LABEL])->where(fn ($q) => $q->whereNull('location')->orWhereNotIn('location', $venues))->count()
            : max(0, (int) $item->stock_qty - self::countedAtVenue($item->id));
    }

    public function reserved(Item $item): int
    {
        return $this->reserved[$item->id] ?? 0;
    }

    /** Free qty in the period (null = not limited, e.g. services). */
    public function free(Item $item): ?int
    {
        if ($item->kind === 'service') {
            return null;
        }
        if ($item->kind === 'package') {
            $min = null;
            foreach ($item->contents as $c) {
                $f = $this->free($c);
                if ($f === null) {
                    continue;
                }
                $n = intdiv(max(0, $f), max(1, (int) $c->pivot->qty));
                $min = $min === null ? $n : min($min, $n);
            }

            return $min ?? 0;
        }

        return $this->owned($item) - $this->reserved($item);
    }

    /**
     * Serial pieces of an item not booked on another order in this period,
     * best first: in the warehouse now, then by code.
     *
     * @return Collection<int, Asset>
     */
    public function freeAssets(Item $item): Collection
    {
        return $item->assets()->whereNotIn('status', [Asset::RETIRED, Asset::REPAIR, Asset::LABEL])->orderByRaw("status = 'available' desc")->orderBy('code')->get()
            ->reject(fn (Asset $a) => isset($this->bookedAssets[$a->id]) || $a->isAtVenue())->values();
    }

    /** Counted pieces in dollies and boxes standing in our own venue. */
    public static function countedAtVenue(int $itemId): int
    {
        return (int) \App\Models\Equipment\CaseItem::where('item_id', $itemId)
            ->whereIn('case_id', Asset::query()->whereIn('location', Asset::venueCodes())->select('id'))->sum('qty')
            + (int) \App\Models\Equipment\ItemPlace::where('item_id', $itemId)->whereIn('position_code', Asset::venueCodes())->sum('qty');
    }
}

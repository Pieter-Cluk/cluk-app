<?php

namespace App\Services\Sales;

use App\Models\Factory\Booking;
use App\Models\Finance\PreInvoice;
use App\Models\Sales\Deal;
use Illuminate\Support\Collection;

/**
 * A won deal is not finished yet: the job still has to go out and come back, and everything has to be invoiced.
 * Still active = there is work left on it.
 */
class WonDeals
{
    /**
     * What is left per won deal (only deals with work left are in the result).
     *
     * @param  Collection<int, Deal>  $deals
     * @return array<int, list<string>> deal id => todo keys (out, to_invoice, to_deliver)
     */
    public static function todo(Collection $deals): array
    {
        $deals = $deals->where('stage', 'won');
        if ($deals->isEmpty()) {
            return [];
        }
        $deals->loadMissing(['quotes.order', 'salesQuotes']);
        $made = fn (string $type) => PreInvoice::where('source_type', $type)
            ->where(fn ($q) => $q->where('status', '!=', 'cancelled')->orWhereNotNull('no_invoice_reason'))->pluck('source_id')->flip();
        $rental = $made('rental');
        $factory = $made('factory');
        $sales = $made('sales');
        $bookings = Booking::whereIn('quote_id', $deals->flatMap->quotes->where('status', 'accepted')->pluck('id'))->where('status', '!=', 'cancelled')->get()->keyBy('quote_id');

        $out = [];
        foreach ($deals as $deal) {
            $todo = [];
            foreach ($deal->quotes->where('status', 'accepted') as $q) {
                if (($o = $q->order) && $o->status !== 'cancelled') {
                    if (! $o->returned_at) {
                        $todo[] = 'out';
                    }
                    if (! $rental->has($o->id)) {
                        $todo[] = 'to_invoice';
                    }
                }
                if (($b = $bookings->get($q->id)) && ! $factory->has($b->id)) {
                    $todo[] = 'to_invoice';
                }
            }
            foreach ($deal->salesQuotes->whereIn('status', ['accepted', 'confirmed', 'delivered']) as $sq) {
                if ($sq->status !== 'delivered') {
                    $todo[] = 'to_deliver';
                }
                if (! $sales->has($sq->id)) {
                    $todo[] = 'to_invoice';
                }
            }
            if ($todo) {
                $out[$deal->id] = array_values(array_unique($todo));
            }
        }

        return $out;
    }
}

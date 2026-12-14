<?php

use App\Models\Equipment\Asset;
use App\Models\Warehouse\Check;
use App\Models\Warehouse\Move;
use App\Services\Warehouse\Checks;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Pieces checked OK after their last return, but still marked "to check" because they were already parked
     * (in a dolly, on a rack, on Outbound) when the check was done: ready to rent.
     */
    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }
        foreach (Asset::where('status', Asset::CHECK)->get() as $asset) {
            if (in_array(Checks::zoneType($asset->location), Checks::ROUTE_ZONES, true)) {
                continue;
            }
            $back = Move::where('asset_id', $asset->id)->where('kind', 'return')->latest('id')->value('created_at');
            $check = Check::where('asset_id', $asset->id)->whereNotNull('finished_at')->latest('id')->first();
            if ($check && $check->result === 'ok' && (! $back || $check->finished_at->gt($back))) {
                $asset->update(['status' => Asset::AVAILABLE]);
            }
        }
    }

    public function down(): void {}
};

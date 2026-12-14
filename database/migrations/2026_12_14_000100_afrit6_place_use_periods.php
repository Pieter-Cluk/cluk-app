<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A member's shelf or pallet place is billed per day it is used: from the day it is set, until the day it is freed.
     * Freeing keeps the row (with its last day) so the bill of that month still counts the days; the same place can be set again later.
     */
    public function up(): void
    {
        Schema::table('afrit6_storage_places', function (Blueprint $t) {
            $t->date('from_on')->nullable()->after('assigned_by_id');
            $t->date('until_on')->nullable()->after('from_on');
            $t->index('request_id', 'a6sp_request_idx');
            $t->index('position_id', 'a6sp_position_idx');
        });
        Schema::table('afrit6_storage_places', fn (Blueprint $t) => $t->dropUnique(['request_id', 'position_id']));

        // Places set at the start of the storage (scanned or set within 3 days) count from the storage's first day; later ones from the day they were set.
        foreach (DB::table('afrit6_storage_places')->join('afrit6_requests', 'afrit6_requests.id', '=', 'afrit6_storage_places.request_id')
            ->get(['afrit6_storage_places.id', 'afrit6_storage_places.created_at', 'afrit6_requests.date']) as $row) {
            $set = substr((string) $row->created_at, 0, 10) ?: substr((string) $row->date, 0, 10);
            $start = substr((string) $row->date, 0, 10);
            $from = $start && strtotime($set) <= strtotime($start.' +3 days') ? min($set, $start) : $set;
            DB::table('afrit6_storage_places')->where('id', $row->id)->update(['from_on' => $from]);
        }
    }

    public function down(): void
    {
        Schema::table('afrit6_storage_places', function (Blueprint $t) {
            $t->dropColumn(['from_on', 'until_on']);
        });
    }
};

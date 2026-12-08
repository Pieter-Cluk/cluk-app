<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Where a job picked ahead stands on Outbound (a lane, a spot, a pallet place). */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->string('outbound_spot', 60)->nullable()->after('loaded_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('outbound_spot'));
    }
};

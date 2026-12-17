<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The descriptions written so far came from the small model and were too thin: all written again with the stronger model. The original text stays. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('equipment_items')->whereNotNull('descriptions_written_at')->update(['descriptions_written_at' => null]);
    }

    public function down(): void {}
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The first descriptions were written with a looser instruction (guesses about use): write them again; the original text stays. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('equipment_items')->whereNotNull('descriptions_written_at')->update(['descriptions_written_at' => null]);
    }

    public function down(): void {}
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dry-hire descriptions rewritten in en, nl, fr and es (Pieter, 17/12/2026): the old text is kept
 * (descriptions_old) and the moment of the rewrite is noted, so each item is done once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('equipment_items', function (Blueprint $t) {
            $t->json('descriptions_old')->nullable()->after('descriptions');
            $t->dateTime('descriptions_written_at')->nullable()->after('descriptions_old');
        });
    }

    public function down(): void
    {
        Schema::table('equipment_items', fn (Blueprint $t) => $t->dropColumn(['descriptions_old', 'descriptions_written_at']));
    }
};

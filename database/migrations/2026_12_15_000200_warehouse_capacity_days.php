<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One line per day: how many storage places were in use, out of how many. The wall screen shows the evolution. */
    public function up(): void
    {
        Schema::create('warehouse_capacity_days', function (Blueprint $t) {
            $t->id();
            $t->date('date')->unique();
            $t->unsignedInteger('used');
            $t->unsignedInteger('total');
            $t->json('per_kind')->nullable(); // rental, sales, afrit6, customer
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_capacity_days');
    }
};

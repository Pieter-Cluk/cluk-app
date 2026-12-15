<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The order and the colour of the dashboard tasks, set in Settings › Task priorities. */
    public function up(): void
    {
        Schema::create('task_priorities', function (Blueprint $t) {
            $t->id();
            $t->string('key', 40)->unique();
            $t->unsignedSmallInteger('rank');
            $t->string('level', 8); // high, mid, info
            $t->foreignId('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('task_priorities');
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Picking sales orders (Pieter, 08/12/2026): where a product is in the rack, how many of each line
 * are picked, and the packages (boxes, pallets) with what is in them, for the delivery note and labels.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_items', fn (Blueprint $t) => $t->string('location', 40)->nullable()->after('stock_qty'));
        Schema::table('sales_quote_lines', fn (Blueprint $t) => $t->unsignedInteger('picked_qty')->default(0)->after('from_stock'));
        Schema::table('sales_quotes', fn (Blueprint $t) => $t->text('delivery_address')->nullable()->after('handover'));
        Schema::create('sales_packages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sales_quote_id')->constrained('sales_quotes')->cascadeOnDelete();
            $t->unsignedSmallInteger('number');
            $t->string('kind', 12)->default('box');
            $t->decimal('weight_kg', 8, 2)->nullable();
            $t->string('note', 120)->nullable();
            $t->timestamps();
        });
        Schema::create('sales_package_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sales_package_id')->constrained('sales_packages')->cascadeOnDelete();
            $t->foreignId('sales_quote_line_id')->constrained('sales_quote_lines')->cascadeOnDelete();
            $t->unsignedInteger('qty');
            $t->unique(['sales_package_id', 'sales_quote_line_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_package_lines');
        Schema::dropIfExists('sales_packages');
        Schema::table('sales_quotes', fn (Blueprint $t) => $t->dropColumn('delivery_address'));
        Schema::table('sales_quote_lines', fn (Blueprint $t) => $t->dropColumn('picked_qty'));
        Schema::table('sales_items', fn (Blueprint $t) => $t->dropColumn('location'));
    }
};

<?php

use App\Models\Equipment\Item;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sub-hire partners per dry-hire item: who can rent it to us, at what day price, under which reference.
     * The sub-hire forms on quotes and orders put these partners first.
     * Also: the Absen SA hanging bar (seen on a Rent-All quote) joins the catalogue.
     */
    public function up(): void
    {
        Schema::create('equipment_item_partners', function (Blueprint $t) {
            $t->id();
            $t->foreignId('item_id')->constrained('equipment_items')->cascadeOnDelete();
            $t->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
            $t->string('their_ref', 80)->nullable();
            $t->unsignedInteger('their_day_cents')->nullable(); // their day price to us (before their factor)
            $t->string('note', 255)->nullable();
            $t->boolean('preferred')->default(false);
            $t->timestamps();
            $t->unique(['item_id', 'company_id']);
        });

        if (app()->runningUnitTests() || Item::where('number', 'VIDLEDABSSAHANG')->exists()) {
            return;
        }
        $like = Item::where('number', 'VIDLEDABSSA2626')->first();
        if (! $like) {
            return;
        }
        $new = $like->replicate(['stock_qty', 'position_code', 'photo_path', 'catalog_price_cents', 'weight_kg', 'width_m', 'length_m', 'height_m', 'hs_code', 'search_words']);
        $new->forceFill([
            'number' => 'VIDLEDABSSAHANG', 'brand' => 'Absen', 'type' => 'SA-Series Hangingbar Double 100cm', 'name' => 'Absen SA-Series Hangingbar Double 100cm',
            'day_price_cents' => 2000, 'stock_qty' => 0, 'serial' => false, 'descriptions' => null, 'on_website' => false,
        ])->save();
        \App\Models\AuditLog::record('equipment.created', $new, ['number' => $new->number, 'note' => 'From Rent-All quote 9026714']);
    }

    public function down(): void
    {
        Schema::dropIfExists('equipment_item_partners');
    }
};

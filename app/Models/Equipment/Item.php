<?php

namespace App\Models\Equipment;

use App\Models\Product\AttributeOption;
use App\Models\Product\Classified;
use App\Models\Product\Subcategory;
use App\Models\Product\Tag;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A rental product. Serial items have assets (one per piece, own QR label);
 * counted items (cables, safeties) only have a stock quantity.
 * A package is sold as one line but made of items; a case holds items.
 */
#[Fillable([
    'number', 'kind', 'category', 'subcategory', 'brand', 'type', 'name', 'unit', 'serial', 'stock_qty', 'position_code',
    'day_price_cents', 'price_unit', 'catalog_price_cents', 'weight_kg', 'width_m', 'length_m', 'height_m', 'origin', 'hs_code',
    'descriptions', 'photo_path', 'in_search', 'on_website', 'active', 'category_id', 'subcategory_id', 'search_words', 'check_procedure_id',
])]
class Item extends Model
{
    use Classified;

    protected $table = 'equipment_items';

    public const CATALOGUE = 'dryhire';

    public const KINDS = ['item', 'package', 'case', 'service'];

    public const PRICE_UNITS = ['month', 'half_day', 'day', 'hour', 'piece', 'coli', 'pallet', 'event_day', 'event'];

    /**
     * Services are not in the equipment categories: they are grouped by the part of
     * CLUK that sells them. The English name is kept in the old text column "category".
     */
    public const SERVICE_GROUPS = ['afrit6' => 'Afrit 6', 'warehouse' => 'Warehouse', 'factory' => 'Cluk Factory'];

    /** Key of the service group this item is in (null when none). */
    public function serviceGroup(): ?string
    {
        return array_search($this->category, self::SERVICE_GROUPS, true) ?: null;
    }

    /** The old text category, translated when it is a service group. */
    public function categoryLabel(): ?string
    {
        return ($g = $this->serviceGroup()) ? __('equipment.service_groups.'.$g) : $this->category;
    }

    protected function casts(): array
    {
        return [
            'serial' => 'boolean', 'in_search' => 'boolean', 'on_website' => 'boolean', 'active' => 'boolean', 'descriptions' => 'array', 'descriptions_old' => 'array', 'descriptions_written_at' => 'datetime',
            'stock_qty' => 'integer', 'day_price_cents' => 'integer', 'catalog_price_cents' => 'integer',
            'weight_kg' => 'float', 'width_m' => 'float', 'length_m' => 'float', 'height_m' => 'float',
        ];
    }

    /** Chosen attribute values (length, band, colour…). */
    public function options(): BelongsToMany
    {
        return $this->belongsToMany(AttributeOption::class, 'equipment_item_options', 'item_id', 'option_id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'equipment_item_tag', 'item_id', 'tag_id')->orderBy('sort');
    }

    /**
     * Put the item in a subcategory (and its category). The English names are
     * also written to the old text columns, which the warehouse still reads.
     * The item number never changes.
     */
    public function placeIn(?Subcategory $sub): void
    {
        $sub?->loadMissing('category');
        $this->forceFill([
            'category_id' => $sub?->category_id, 'subcategory_id' => $sub?->id,
            'category' => $sub?->category->label('en'), 'subcategory' => $sub?->label('en'),
        ]);
    }

    public function photos(): HasMany
    {
        return $this->hasMany(ItemPhoto::class)->orderBy('position')->orderBy('id');
    }

    /** The first photo is the main one (shown in lists and on quotes). */
    public function syncMainPhoto(): void
    {
        $this->forceFill(['photo_path' => $this->photos()->value('path')])->save();
    }

    /** Counted items: how many lie on which rack place. */
    public function places(): HasMany
    {
        return $this->hasMany(ItemPlace::class)->orderByDesc('qty')->orderBy('position_code');
    }

    /** Counted pieces in no place and in no dolly, box or case (still to be found and placed). */
    public function unplacedQty(): int
    {
        return max(0, (int) $this->stock_qty - (int) $this->places()->sum('qty') - (int) CaseItem::where('item_id', $this->id)->sum('qty'));
    }

    /** "GA2C1 (10) · GA1B1 (5)": where the counted pieces lie. */
    public function placesLabel(): ?string
    {
        $p = $this->relationLoaded('places') ? $this->places : $this->places()->get();

        return $p->isNotEmpty() ? $p->map(fn ($x) => $x->position_code.' ('.$x->qty.')')->implode(' · ') : $this->position_code;
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class)->orderBy('code');
    }

    /** Accessories that go with every piece (kit) or what a package/case contains. */
    public function children(): BelongsToMany
    {
        return $this->belongsToMany(Item::class, 'equipment_components', 'parent_id', 'child_id')->withPivot(['qty', 'role'])->orderBy('number');
    }

    /** Check Builder: how a piece of this item is checked after a job. */
    public function checkProcedure(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(\App\Models\Warehouse\CheckProcedure::class, 'check_procedure_id');
    }

    public function kit(): BelongsToMany
    {
        return $this->children()->wherePivot('role', 'kit');
    }

    public function contents(): BelongsToMany
    {
        return $this->children()->wherePivot('role', 'content');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }

    public function volume(): ?float
    {
        return $this->width_m && $this->length_m && $this->height_m ? round($this->width_m * $this->length_m * $this->height_m, 4) : null;
    }

    /** Description in the wanted language, falling back to English, then to any. */
    public function description(?string $locale = null): ?string
    {
        $d = array_filter($this->descriptions ?? []);

        return $d[$locale ?? app()->getLocale()] ?? $d['en'] ?? (reset($d) ?: null);
    }

    /** Pieces we own: assets that are not retired, or the counted stock. */
    public function totalQty(): int
    {
        if (in_array($this->kind, ['package', 'service'], true)) {
            return 0;
        }

        return $this->serial ? $this->assets->whereNotIn('status', [Asset::RETIRED, Asset::LABEL])->count() : $this->stock_qty;
    }

    /** Pieces in the warehouse and rentable now (planning per date comes with order allocation). */
    public function availableQty(): int
    {
        if ($this->kind === 'service') {
            return 0;
        }
        if ($this->kind === 'package') {
            $min = null;
            foreach ($this->contents as $c) {
                $n = intdiv($c->availableQty(), max(1, (int) $c->pivot->qty));
                $min = $min === null ? $n : min($min, $n);
            }

            return (int) $min;
        }

        return $this->serial ? $this->assets->where('status', Asset::AVAILABLE)->count() : $this->stock_qty;
    }

    /** Short prefix for asset codes: "LT" from "LT-SPIIDER", else the first letters. */
    public function codePrefix(): string
    {
        $p = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', explode('-', $this->number)[0]));

        return substr($p !== '' ? $p : 'EQ', 0, 4);
    }

    /** Weight of a package or case = own weight + contents. */
    public function totalWeight(): ?float
    {
        $w = (float) ($this->weight_kg ?? 0);
        foreach ($this->contents as $c) {
            $w += (float) ($c->weight_kg ?? 0) * (int) $c->pivot->qty;
        }

        return $w > 0 ? round($w, 2) : null;
    }

    /** Partners we can sub-hire this item from (preferred first). */
    public function partners(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ItemPartner::class)->orderByDesc('preferred')->orderBy('id');
    }
}

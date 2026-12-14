<?php

namespace App\Models\Afrit6;

use App\Models\Warehouse\Position;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One shelf or pallet place used by a member's storage, from a day until a day (null = still in use). Billed per day. */
#[Fillable(['request_id', 'position_id', 'assigned_by_id', 'from_on', 'until_on'])]
class StoragePlace extends Model
{
    protected $table = 'afrit6_storage_places';

    protected function casts(): array
    {
        return ['from_on' => 'date', 'until_on' => 'date'];
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function request(): BelongsTo
    {
        return $this->belongsTo(ServiceRequest::class, 'request_id');
    }
}

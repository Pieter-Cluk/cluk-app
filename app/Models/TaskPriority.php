<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** Where a kind of dashboard task stands: its number (1 = first) and its level (high, mid, info). */
#[Fillable(['key', 'rank', 'level', 'updated_by_id'])]
class TaskPriority extends Model {}

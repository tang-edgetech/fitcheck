<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One page view or tester run on the public site (see CollectController). */
class Visit extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'is_bot' => 'boolean'];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SystemLog extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['context' => 'array', 'created_at' => 'datetime', 'remark_at' => 'datetime'];
    }

    /** Who wrote the remark */
    public function remarkUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'remark_by');
    }
}

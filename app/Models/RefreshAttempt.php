<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RefreshAttempt extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}

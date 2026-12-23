<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    use Searchable;

    /** Writes that matter go through ProfileRefresher's conditional UPDATEs. */
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'likes' => 'integer',
            'revision' => 'integer',
            'consecutive_failures' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'refresh_pending_since' => 'datetime',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** Scout (database driver): search by username and display name. */
    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'display_name' => $this->display_name,
        ];
    }
}

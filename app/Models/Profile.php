<?php

namespace App\Models;

use Database\Factories\ProfileFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Searchable;

class Profile extends Model
{
    /** @use HasFactory<ProfileFactory> */
    use HasFactory;

    use Searchable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'likes_count' => 'integer',
            'posts_count' => 'integer',
            'photos_count' => 'integer',
            'videos_count' => 'integer',
            'subscribers_count' => 'integer',
            'upstream_revision' => 'integer',
            'consecutive_failures' => 'integer',
            'last_attempt_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'next_refresh_at' => 'datetime',
            'refresh_pending_since' => 'datetime',
        ];
    }

    /** @return array<string, string|null> */
    public function toSearchableArray(): array
    {
        return [
            'username' => $this->username,
            'name' => $this->name,
        ];
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<RefreshAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(RefreshAttempt::class);
    }
}

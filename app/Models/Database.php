<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

class Database extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'cron',
        'retention_days',
        'data',
        'storage',
    ];

    protected $casts = [
        'data' => 'array',
        'storage' => 'encrypted:array',
        'retention_days' => 'integer',
    ];

    /** Destinations that need an upload; "local" only means the local copy stays. */
    public function cloudDestinations(): Collection
    {
        return collect($this->storage)->where('driver', '!=', 'local');
    }

    public function keepsLocalCopy(): bool
    {
        return collect($this->storage)->contains('driver', 'local');
    }

    public function backup_histories(): HasMany
    {
        return $this->hasMany(BackupHistory::class, 'database_id');
    }
}

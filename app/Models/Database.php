<?php

namespace App\Models;

use App\Services\CloudStorage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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

    /**
     * Take over another database's destinations. Ids tie existing backups to a
     * destination, so one that is already here (same place) keeps its id.
     */
    public function replaceStorage(array $destinations): void
    {
        $ids = collect($this->storage)->mapWithKeys(fn (array $old) => [CloudStorage::label($old) => $old['id']]);

        $this->update(['storage' => array_map(
            fn (array $new) => ['id' => $ids->pull(CloudStorage::label($new)) ?? (string) Str::uuid()] + $new,
            array_values($destinations)
        )]);
    }

    public function backup_histories(): HasMany
    {
        return $this->hasMany(BackupHistory::class, 'database_id');
    }
}

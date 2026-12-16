<?php

namespace App\Models;

use App\Services\CloudStorage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\File;

class BackupHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        'path',
        'filename',
        'filesize',
        'cloud_path',
        'is_pruned',
        'database_id',
    ];

    protected $casts = [
        'is_pruned' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Every delete (row, bulk, retention) removes the file too. If the cloud
        // refuses, keep the record so the file is not orphaned.
        static::deleting(function (self $history) {
            if (! $history->cloud_path) {
                File::delete($history->localFile());

                return true;
            }

            try {
                $history->cloud()->delete($history->cloud_path);
            } catch (\Throwable $e) {
                report($e);

                return false;
            }
        });
    }

    public function database(): BelongsTo
    {
        return $this->belongsTo(Database::class);
    }

    public function localFile(): string
    {
        return $this->path.'/'.$this->filename;
    }

    // ponytail: uses the database's current credentials; files on a previous
    // provider need a per-history config if switching providers becomes common.
    public function cloud(): CloudStorage
    {
        return new CloudStorage($this->database?->storage ?? []);
    }
}

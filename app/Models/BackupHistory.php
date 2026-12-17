<?php

namespace App\Models;

use App\Services\CloudStorage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;

class BackupHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        'path',
        'filename',
        'filesize',
        'cloud_paths',
        'is_pruned',
        'database_id',
    ];

    protected $casts = [
        'is_pruned' => 'boolean',
        'cloud_paths' => 'array',
    ];

    protected static function booted(): void
    {
        // Every delete (row, bulk, retention) removes the files too. If a cloud
        // refuses, keep the record so the file is not orphaned.
        static::deleting(function (self $history) {
            $failed = false;

            foreach ($history->cloudCopies() as [$cloud, $path]) {
                try {
                    $cloud->delete($path);
                } catch (\Throwable $e) {
                    report($e);
                    $failed = true;
                }
            }

            if ($failed) {
                return false;
            }

            File::delete($history->localFile());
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

    /**
     * Copies on destinations that are still configured. Removing a destination
     * means the app no longer manages the files there.
     *
     * @return Collection<int, array{CloudStorage, string}>
     */
    public function cloudCopies(): Collection
    {
        $paths = $this->cloud_paths ?? [];

        return collect($this->database?->storage)
            ->filter(fn (array $config) => isset($paths[$config['id']]))
            ->map(fn (array $config) => [new CloudStorage($config), $paths[$config['id']]])
            ->values();
    }

    /** @return string[] */
    public function locations(): array
    {
        return [
            ...(File::exists($this->localFile()) ? ['Lokal'] : []),
            ...$this->cloudCopies()->map(fn (array $copy) => CloudStorage::label($copy[0]->config)),
        ];
    }
}

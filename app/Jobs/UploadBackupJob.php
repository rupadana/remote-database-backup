<?php

namespace App\Jobs;

use App\Models\BackupHistory;
use App\Services\CloudStorage;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class UploadBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;

    public $backoff = 60;

    // Keep below retry_after in config/queue.php
    public $timeout = 7260;

    public function __construct(protected int $historyId, protected string $destinationId)
    {
    }

    public function handle(): void
    {
        $history = BackupHistory::find($this->historyId);
        $config = collect($history?->database?->storage)->firstWhere('id', $this->destinationId);

        if (! $config || isset($history->cloud_paths[$this->destinationId])) {
            return;
        }

        $path = (new CloudStorage($config))->upload($history->localFile());

        // Uploads to other destinations finish in parallel workers; the lock keeps
        // them from overwriting each other's entry.
        $history = DB::transaction(function () use ($path) {
            $history = BackupHistory::lockForUpdate()->find($this->historyId);
            $history?->update(['cloud_paths' => [...$history->cloud_paths ?? [], $this->destinationId => $path]]);

            return $history;
        });

        // The local copy goes only once every destination has the file, unless it was asked to stay
        $copies = $history?->cloudCopies()->count();

        if ($copies && $copies === $history->database->cloudDestinations()->count() && ! $history->database->keepsLocalCopy()) {
            File::delete($history->localFile());
        }
    }
}

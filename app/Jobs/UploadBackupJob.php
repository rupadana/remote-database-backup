<?php

namespace App\Jobs;

use App\Models\BackupHistory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\File;

class UploadBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public $tries = 3;

    public $backoff = 60;

    // Keep below retry_after in config/queue.php
    public $timeout = 7260;

    public function __construct(protected int $historyId)
    {
    }

    public function handle(): void
    {
        $history = BackupHistory::find($this->historyId);

        if (! $history || $history->cloud_path) {
            return;
        }

        // Local copy goes last: any failure before this leaves it in place
        $history->update(['cloud_path' => $history->cloud()->upload($history->localFile())]);
        File::delete($history->localFile());
    }
}

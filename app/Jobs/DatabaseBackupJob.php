<?php

namespace App\Jobs;

use App\Filament\Resources\DatabaseResource\Services\Backup\BackupRunner;
use App\Models\Database;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class DatabaseBackupJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Dump + gzip may take 3600s each; keep below retry_after in config/queue.php
    public $timeout = 7260;

    /**
     * Create a new job instance.
     */
    public function __construct(protected int $databaseId)
    {
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $record = Database::find($this->databaseId);

        // Agent databases are dumped on the owner's server and pushed to the API
        if (! $record || empty($record->data) || $record->isAgent()) {
            return;
        }

        $data = $record->data[0];
        $runner = BackupRunner::of($data['type'], $data['data'])
            ->withArchivePassword($record->backup_password)
            ->run();

        if ($runner) {
            $record->recordBackup($runner['path'], $runner['filename']);
        }
    }
}

<?php

namespace App\Models;

use App\Jobs\DatabaseBackupJob;
use App\Jobs\UploadBackupJob;
use App\Services\CloudStorage;
use Cron\CronExpression;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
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
        'backup_password',
    ];

    protected $hidden = [
        'agent_token',
    ];

    protected $casts = [
        // Filled = backup files are password-protected AES-256 zips
        'backup_password' => 'encrypted',
        // Holds host, username and password of the source database
        'data' => 'encrypted:array',
        'storage' => 'encrypted:array',
        'retention_days' => 'integer',
        'agent_last_seen_at' => 'datetime',
        'agent_requested_at' => 'datetime',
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

    /**
     * Record a finished backup file and send it to every cloud destination.
     * One job per destination, so a failed upload is retried alone, without dumping again.
     */
    public function recordBackup(string $path, string $filename): BackupHistory
    {
        $history = $this->backup_histories()->create([
            'path' => $path,
            'filename' => $filename,
            'filesize' => filesize($path.'/'.$filename),
        ]);

        foreach ($this->cloudDestinations() as $destination) {
            UploadBackupJob::dispatch($history->id, $destination['id']);
        }

        return $history;
    }

    /**
     * "Backup Now": dump here, or ask the agent to dump on its next poll.
     *
     * @return string Notification title for the user
     */
    public function requestBackup(): string
    {
        if ($this->isAgent()) {
            $this->forceFill(['agent_requested_at' => now()])->save();

            return 'Backup diminta. Agent menjalankannya saat cek berikutnya (maks. ~1 menit).';
        }

        DatabaseBackupJob::dispatch($this->id);

        return 'Backup scheduled';
    }

    /* ------------------------------------------------------------------
     | Agent (push) databases: the owner runs rdb-agent next to the
     | database and uploads dumps here, so no credentials are stored.
     * ------------------------------------------------------------------ */

    public function isAgent(): bool
    {
        return ($this->data[0]['type'] ?? null) === 'agent';
    }

    /** @return array{engine?: string, structure_only_tables?: string[]} */
    public function agentOptions(): array
    {
        return $this->isAgent() ? ($this->data[0]['data'] ?? []) : [];
    }

    /** Issue a new token (the old one stops working). Returns the plain token, shown only once. */
    public function issueAgentToken(): string
    {
        $token = 'rdb_'.Str::random(48);

        $this->forceFill(['agent_token' => hash('sha256', $token)])->save();

        return $token;
    }

    public function revokeAgentToken(): void
    {
        $this->forceFill(['agent_token' => null])->save();
    }

    public static function findByAgentToken(?string $token): ?self
    {
        if (blank($token)) {
            return null;
        }

        return static::where('agent_token', hash('sha256', $token))->first();
    }

    /** Last time the schedule wanted a backup, or null when there is no schedule. */
    public function previousScheduledRun(?Carbon $now = null): ?Carbon
    {
        if (blank($this->cron) || ! CronExpression::isValidExpression($this->cron)) {
            return null;
        }

        $now ??= now();

        return Carbon::instance(
            (new CronExpression($this->cron))->getPreviousRunDate($now, 0, true, config('app.timezone'))
        );
    }

    /**
     * Whether the agent should back up now: someone pressed "Backup Now", or the
     * schedule passed a run time with no backup after it. The second rule also
     * catches up after the agent's server was down.
     */
    public function agentBackupDue(?Carbon $now = null): bool
    {
        if ($this->agent_requested_at !== null) {
            return true;
        }

        $previous = $this->previousScheduledRun($now);

        if ($previous === null) {
            return false;
        }

        $last = $this->backup_histories()->latest('created_at')->value('created_at');

        return $last === null || Carbon::parse($last)->lt($previous);
    }
}

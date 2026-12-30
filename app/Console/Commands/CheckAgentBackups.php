<?php

namespace App\Console\Commands;

use App\Exceptions\AgentBackupMissing;
use App\Models\Database;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Agent databases back up on someone else's server, so a dead agent is silent.
 * Report every scheduled run that got no backup within the grace period.
 */
class CheckAgentBackups extends Command
{
    protected $signature = 'db:agent-check {--grace=120 : Minutes an agent may be late}';

    protected $description = 'Report agent databases whose scheduled backup did not arrive';

    public function handle(): int
    {
        $deadline = now()->subMinutes((int) $this->option('grace'));

        Database::whereNotNull('cron')->get()
            ->filter(fn (Database $database) => $database->isAgent())
            ->each(function (Database $database) use ($deadline) {
                $expected = $database->previousScheduledRun($deadline);

                if ($expected === null) {
                    return;
                }

                $last = $database->backup_histories()->latest('created_at')->value('created_at');

                if ($last !== null && Carbon::parse($last)->gte($expected)) {
                    return;
                }

                // One report per missed run
                if (! Cache::add("agent-missing:{$database->id}:{$expected->timestamp}", true, now()->addDays(2))) {
                    return;
                }

                report(new AgentBackupMissing($database, $expected));
                $this->warn("{$database->name}: tidak ada backup sejak jadwal {$expected}");
            });

        return self::SUCCESS;
    }
}

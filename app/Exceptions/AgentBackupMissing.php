<?php

namespace App\Exceptions;

use App\Models\Database;
use Illuminate\Support\Carbon;

class AgentBackupMissing extends \RuntimeException
{
    public function __construct(public readonly Database $database, public readonly Carbon $expected)
    {
        $seen = $database->agent_last_seen_at?->toDateTimeString() ?? 'belum pernah';

        parent::__construct(
            "Backup agent untuk \"{$database->name}\" (id {$database->id}) tidak masuk sejak jadwal {$expected->toDateTimeString()}. Agent terakhir aktif: {$seen}."
        );
    }
}

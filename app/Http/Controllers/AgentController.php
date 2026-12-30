<?php

namespace App\Http\Controllers;

use App\Models\Database;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * API for rdb-agent. The agent polls /config about once a minute and, when
 * backup_due is true, dumps the database and PUTs the file to /backups.
 */
class AgentController extends Controller
{
    /** File types the agent may upload: plain gzip, or gzip encrypted with age. */
    public const EXTENSIONS = ['sql.gz', 'sql.gz.age'];

    public function config(Request $request): JsonResponse
    {
        /** @var Database $database */
        $database = $request->attributes->get('database');

        $database->forceFill(['agent_last_seen_at' => now()])->saveQuietly();

        $options = $database->agentOptions();

        return response()->json([
            'name' => $database->name,
            'engine' => $options['engine'] ?? 'mysql',
            'structure_only_tables' => array_values(array_filter($options['structure_only_tables'] ?? [])),
            'cron' => $database->cron,
            'backup_due' => $database->agentBackupDue(),
            'poll_interval' => 60,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * Raw body upload (PUT), streamed to disk so large dumps do not hit
     * upload_max_filesize/post_max_size or memory limits.
     */
    public function storeBackup(Request $request): JsonResponse
    {
        /** @var Database $database */
        $database = $request->attributes->get('database');
        $startedAt = now();

        $extension = $request->header('X-Backup-Extension', 'sql.gz');
        $checksum = strtolower((string) $request->header('X-Checksum-Sha256'));

        if (! in_array($extension, self::EXTENSIONS, true)) {
            return response()->json(['message' => 'X-Backup-Extension harus salah satu dari: '.implode(', ', self::EXTENSIONS)], 422);
        }

        if (! preg_match('/^[a-f0-9]{64}$/', $checksum)) {
            return response()->json(['message' => 'Header X-Checksum-Sha256 wajib diisi (hex sha256 dari file).'], 422);
        }

        // A multi-GB dump over a slow link outlasts max_execution_time (30s in docker)
        set_time_limit(0);

        $path = storage_path('databases');
        File::ensureDirectoryExists($path);

        $filename = Str::slug($database->name, '_').'-backup-'.Carbon::now()->format('Y-m-d_H-i-s').'-'.Str::lower(Str::random(6)).'.'.$extension;
        $file = $path.'/'.$filename;

        $in = $request->getContent(true);
        $out = fopen($file, 'wb');
        $hash = hash_init('sha256');

        try {
            while (! feof($in)) {
                $chunk = fread($in, 1024 * 1024);

                if ($chunk === false) {
                    break;
                }

                hash_update($hash, $chunk);
                fwrite($out, $chunk);
            }
        } finally {
            fclose($out);
        }

        $size = filesize($file);

        if ($size === 0 || ! hash_equals($checksum, hash_final($hash))) {
            File::delete($file);

            return response()->json(['message' => $size === 0 ? 'File kosong.' : 'Checksum tidak cocok, file rusak saat dikirim. Coba kirim ulang.'], 422);
        }

        $history = $database->recordBackup($path, $filename);

        // A "Backup Now" pressed while this upload was running still needs its own backup
        $database->newQuery()
            ->whereKey($database->getKey())
            ->where('agent_requested_at', '<=', $startedAt)
            ->update(['agent_requested_at' => null]);

        $database->forceFill(['agent_last_seen_at' => now()])->saveQuietly();

        return response()->json([
            'id' => $history->id,
            'filename' => $filename,
            'filesize' => $size,
        ], 201);
    }
}

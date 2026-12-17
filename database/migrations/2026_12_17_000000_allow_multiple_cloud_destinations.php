<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Destination id => remote path
        Schema::table('backup_histories', fn (Blueprint $table) => $table->text('cloud_paths')->nullable());

        // The single destination becomes a list of one
        foreach (DB::table('databases')->whereNotNull('storage')->get() as $database) {
            $config = json_decode(Crypt::decryptString($database->storage), true);

            if (empty($config['driver'])) {
                DB::table('databases')->where('id', $database->id)->update(['storage' => null]);

                continue;
            }

            $id = (string) Str::uuid();

            DB::table('databases')->where('id', $database->id)
                ->update(['storage' => Crypt::encryptString(json_encode([['id' => $id] + $config]))]);

            DB::table('backup_histories')->where('database_id', (string) $database->id)->whereNotNull('cloud_path')
                ->get()
                ->each(fn ($history) => DB::table('backup_histories')->where('id', $history->id)
                    ->update(['cloud_paths' => json_encode([$id => $history->cloud_path])]));
        }

        Schema::table('backup_histories', fn (Blueprint $table) => $table->dropColumn('cloud_path'));
    }

    // Keeps only the first destination: the old schema has no room for more
    public function down(): void
    {
        Schema::table('backup_histories', fn (Blueprint $table) => $table->text('cloud_path')->nullable());

        foreach (DB::table('databases')->whereNotNull('storage')->get() as $database) {
            $first = json_decode(Crypt::decryptString($database->storage), true)[0] ?? null;

            DB::table('databases')->where('id', $database->id)
                ->update(['storage' => $first ? Crypt::encryptString(json_encode($first)) : null]);

            DB::table('backup_histories')->where('database_id', (string) $database->id)->whereNotNull('cloud_paths')
                ->get()
                ->each(fn ($history) => DB::table('backup_histories')->where('id', $history->id)
                    ->update(['cloud_path' => json_decode($history->cloud_paths, true)[$first['id'] ?? ''] ?? null]));
        }

        Schema::table('backup_histories', fn (Blueprint $table) => $table->dropColumn('cloud_paths'));
    }
};

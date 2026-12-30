<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('databases', function (Blueprint $table) {
            // sha256 of the token; the plain token is shown once and never stored
            $table->string('agent_token', 64)->nullable()->unique();
            $table->timestamp('agent_last_seen_at')->nullable();
            $table->timestamp('agent_requested_at')->nullable();
        });

        // Encrypted JSON is ~1.4x larger than the plain JSON it replaces
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `databases` MODIFY `data` LONGTEXT NULL');
        }

        // Connection details (host, user, password) used to sit in plain JSON
        DB::table('databases')->whereNotNull('data')->orderBy('id')->each(function ($row) {
            if (json_decode($row->data) === null) {
                return; // already encrypted
            }

            DB::table('databases')->where('id', $row->id)->update(['data' => Crypt::encryptString($row->data)]);
        });
    }

    public function down(): void
    {
        DB::table('databases')->whereNotNull('data')->orderBy('id')->each(function ($row) {
            try {
                $plain = Crypt::decryptString($row->data);
            } catch (\Throwable) {
                return; // still plain JSON
            }

            DB::table('databases')->where('id', $row->id)->update(['data' => $plain]);
        });

        Schema::table('databases', function (Blueprint $table) {
            $table->dropUnique(['agent_token']);
            $table->dropColumn(['agent_token', 'agent_last_seen_at', 'agent_requested_at']);
        });
    }
};

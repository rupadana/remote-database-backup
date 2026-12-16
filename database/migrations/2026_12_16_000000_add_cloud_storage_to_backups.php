<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('databases', function (Blueprint $table) {
            $table->text('storage')->nullable();
        });

        Schema::table('backup_histories', function (Blueprint $table) {
            $table->text('cloud_path')->nullable();
            // A signed int fails above 2 GB, after the dump exists: every retry left another file
            $table->unsignedBigInteger('filesize')->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('databases', fn (Blueprint $table) => $table->dropColumn('storage'));
        Schema::table('backup_histories', fn (Blueprint $table) => $table->dropColumn('cloud_path'));
    }
};

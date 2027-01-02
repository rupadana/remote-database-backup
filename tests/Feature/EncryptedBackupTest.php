<?php

use App\Filament\Resources\DatabaseResource\Services\Backup\Runner\MySQLBackupRunner;
use App\Filament\Resources\DatabaseResource\Services\Backup\Runner\PostgreSQLBackupRunner;
use App\Models\Database;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

/** Fake the dump: write a small SQL file wherever the command redirects to. */
function fakeDumpWriting(string $sql): void
{
    Process::fake(function ($process) use ($sql) {
        if (preg_match("/ > '([^']+)'$/", $process->command, $m)) {
            file_put_contents($m[1], $sql);
        }

        return Process::result();
    });
}

function backupOptions(): array
{
    return [
        'host' => '10.0.0.1',
        'port' => '3306',
        'database' => 'enc_test_db',
        'username' => 'root',
        'password' => 'db-pass',
    ];
}

afterEach(function () {
    foreach (File::glob(storage_path('databases/enc_test_db-backup-*')) as $file) {
        File::delete($file);
    }
});

it('writes an AES-256 zip that only opens with the password', function (string $runner) {
    fakeDumpWriting("CREATE TABLE secret (id int);\nINSERT INTO secret VALUES (42);\n");

    $result = (new $runner(backupOptions()))->withArchivePassword('rahasia-123')->run();

    expect($result['filename'])->toEndWith('.sql.zip');
    $zipPath = $result['path'].'/'.$result['filename'];
    expect($zipPath)->toBeFile();

    // No plain dump (.sql) or .gz left next to it
    expect(File::exists(substr($zipPath, 0, -4)))->toBeFalse();
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'gzip'));

    $zip = new ZipArchive;
    expect($zip->open($zipPath))->toBeTrue();
    $entry = substr($result['filename'], 0, -4);
    expect($zip->statName($entry)['encryption_method'])->toBe(ZipArchive::EM_AES_256);

    // Wrong password: nothing readable
    $zip->setPassword('salah');
    expect($zip->getFromName($entry))->toBeFalse();

    $zip->setPassword('rahasia-123');
    expect($zip->getFromName($entry))->toContain('INSERT INTO secret VALUES (42)');
    $zip->close();

    // The password is never passed to a shell command
    Process::assertNotRan(fn ($process) => str_contains($process->command, 'rahasia-123'));
})->with(['mysql' => MySQLBackupRunner::class, 'postgresql' => PostgreSQLBackupRunner::class]);

it('keeps the plain .sql.gz when no password is set', function () {
    fakeDumpWriting('SELECT 1;');

    $result = (new MySQLBackupRunner(backupOptions()))->withArchivePassword('')->run();

    expect($result['filename'])->toEndWith('.sql.gz');
    Process::assertRan(fn ($process) => str_contains($process->command, 'gzip -f'));
});

it('stores the backup password encrypted at rest', function () {
    $database = Database::create(['name' => 'enc', 'backup_password' => 'rahasia-123']);

    $raw = DB::table('databases')->where('id', $database->id)->value('backup_password');

    expect($raw)->not->toContain('rahasia-123')
        ->and($database->fresh()->backup_password)->toBe('rahasia-123');

    $database->delete();
});

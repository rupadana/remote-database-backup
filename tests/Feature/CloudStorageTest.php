<?php

use App\Filament\Resources\DatabaseResource\Pages\CreateDatabase;
use App\Filament\Resources\DatabaseResource\Services\Backup\Runner\MySQLBackupRunner;
use App\Jobs\CheckpointRestoreJob;
use App\Jobs\DatabaseBackupJob;
use App\Jobs\UploadBackupJob;
use App\Models\BackupHistory;
use App\Models\Database;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;

const S3 = ['driver' => 's3', 'bucket' => 'bkt', 'folder' => '/prod/', 'region' => 'auto', 'key' => 'AK', 'secret' => 's3cr3t', 'endpoint' => 'https://r2.test'];

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    $this->artisan('migrate');

    $this->dir = sys_get_temp_dir().'/rdb-'.uniqid();
    File::makeDirectory($this->dir);
    File::put($this->dir.'/a.sql.gz', 'dump');
});

afterEach(fn () => File::deleteDirectory($this->dir));

function backup(string $dir, array $storage = S3, array $attributes = []): BackupHistory
{
    return Database::create(['name' => 'x', 'storage' => $storage])->backup_histories()
        ->create(['path' => $dir, 'filename' => 'a.sql.gz', 'filesize' => 4, ...$attributes]);
}

it('never lets the queue hand a running job to a second worker', function () {
    foreach ([new DatabaseBackupJob(1), new UploadBackupJob(1), new CheckpointRestoreJob(1)] as $job) {
        expect(config('queue.connections.database.retry_after'))->toBeGreaterThan($job->timeout);
    }
});

it('leaves no raw .sql behind, on success or failure', function () {
    $runner = new class([]) extends MySQLBackupRunner
    {
        public function go(string $command, string $file): void
        {
            $this->dumpCompressed($command, $file, []);
        }
    };
    $sql = $this->dir.'/b.sql';

    $runner->go('echo hi', $sql);
    expect(File::exists($sql))->toBeFalse()->and(gzdecode(File::get($sql.'.gz')))->toBe("hi\n");

    expect(fn () => $runner->go('echo partial; false', $this->dir.'/c.sql'))->toThrow(Exception::class);
    expect(File::glob($this->dir.'/c.sql*'))->toBe([]);
});

it('moves the backup to s3 without exposing the secret', function () {
    Process::fake();
    $history = backup($this->dir);

    (new UploadBackupJob($history->id))->handle();

    expect($history->refresh()->cloud_path)->toBe('bkt/prod/a.sql.gz')
        ->and(File::exists($this->dir.'/a.sql.gz'))->toBeFalse();
    Process::assertRan(fn ($p) => ! in_array('s3cr3t', $p->command)
        && end($p->command) === 'cloud:bkt/prod/a.sql.gz'
        && $p->environment['RCLONE_CONFIG_CLOUD_SECRET_ACCESS_KEY'] === 's3cr3t');
    expect(DB::table('databases')->value('storage'))->not->toContain('s3cr3t');
});

it('keeps the local file when the upload fails', function () {
    Process::fake(['*' => Process::result(exitCode: 1)]);
    $history = backup($this->dir);

    expect(fn () => (new UploadBackupJob($history->id))->handle())->toThrow(Exception::class);
    expect($history->refresh()->cloud_path)->toBeNull()->and(File::exists($this->dir.'/a.sql.gz'))->toBeTrue();
});

it('tells google service accounts and oauth tokens apart', function (string $json, string $key) {
    Process::fake();
    backup($this->dir, ['driver' => 'drive', 'folder_id' => 'F', 'credentials' => $json])->cloud()->upload('/x/a.sql.gz');

    Process::assertRan(fn ($p) => $p->environment["RCLONE_CONFIG_CLOUD_$key"] === $json && end($p->command) === 'cloud:a.sql.gz');
})->with([
    ['{"type":"service_account"}', 'SERVICE_ACCOUNT_CREDENTIALS'],
    ['{"access_token":"t"}', 'TOKEN'],
]);

it('keeps the record when the cloud refuses the delete', function (int $exit, int $left) {
    Process::fake(['*' => Process::result(exitCode: $exit)]);
    backup($this->dir, S3, ['cloud_path' => 'bkt/a.sql.gz'])->delete();

    expect(BackupHistory::count())->toBe($left);
})->with([[0, 0], [4, 0], [1, 1]]);

it('downloads a cloud backup', function () {
    Process::fake(['*' => Process::result('dump')]);
    backup($this->dir, S3, ['cloud_path' => 'bkt/a.sql.gz']);

    $this->actingAs(new User(['name' => 'u']))->get('/download/a.sql.gz')->assertOk()->assertHeader('Content-Length', 4);
    Process::assertNothingRan(); // body is only produced when sent
});

it('saves cloud storage from the form', function () {
    Gate::before(fn () => true);
    $this->actingAs(User::factory()->create());

    Livewire\Livewire::test(CreateDatabase::class)
        ->fillForm(['name' => 'x', 'cron' => '0 0 * * *', 'storage.driver' => 's3'])
        ->fillForm(['storage' => S3])
        ->call('create')->assertHasNoFormErrors();
    expect(Database::first()->storage)->toMatchArray(S3);

    Livewire\Livewire::test(CreateDatabase::class)
        ->fillForm(['name' => 'y', 'cron' => '0 0 * * *'])
        ->call('create')->assertHasNoFormErrors();
    expect(Database::latest('id')->first()->storage['driver'] ?? null)->toBeNull();
});

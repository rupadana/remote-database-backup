<?php

use App\Filament\Resources\DatabaseResource\Pages\CreateDatabase;
use App\Filament\Resources\DatabaseResource\Services\Backup\Runner\MySQLBackupRunner;
use App\Jobs\CheckpointRestoreJob;
use App\Jobs\DatabaseBackupJob;
use App\Jobs\UploadBackupJob;
use App\Models\BackupHistory;
use App\Models\Database;
use App\Models\User;
use App\Services\CloudStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Process;

const DRIVE = ['id' => 'two', 'driver' => 'drive', 'folder_id' => 'F', 'credentials' => '{"access_token":"t"}'];
const S3 = ['id' => 'one', 'driver' => 's3', 'bucket' => 'bkt', 'folder' => '/prod/', 'region' => 'auto', 'key' => 'AK', 'secret' => 's3cr3t', 'endpoint' => 'https://r2.test'];

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
    $this->artisan('migrate');

    $this->dir = sys_get_temp_dir().'/rdb-'.uniqid();
    File::makeDirectory($this->dir);
    File::put($this->dir.'/a.sql.gz', 'dump');
});

afterEach(fn () => File::deleteDirectory($this->dir));

function backup(string $dir, array $storage = [S3], array $attributes = []): BackupHistory
{
    return Database::create(['name' => 'x', 'storage' => $storage])->backup_histories()
        ->create(['path' => $dir, 'filename' => 'a.sql.gz', 'filesize' => 4, ...$attributes]);
}

it('never lets the queue hand a running job to a second worker', function () {
    foreach ([new DatabaseBackupJob(1), new UploadBackupJob(1, 'one'), new CheckpointRestoreJob(1)] as $job) {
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

    (new UploadBackupJob($history->id, 'one'))->handle();

    expect($history->refresh()->cloud_paths)->toBe(['one' => 'bkt/prod/a.sql.gz'])
        ->and(File::exists($this->dir.'/a.sql.gz'))->toBeFalse();
    Process::assertRan(fn ($p) => ! in_array('s3cr3t', $p->command)
        && end($p->command) === 'cloud:bkt/prod/a.sql.gz'
        && $p->environment['RCLONE_CONFIG_CLOUD_SECRET_ACCESS_KEY'] === 's3cr3t');
    expect(DB::table('databases')->value('storage'))->not->toContain('s3cr3t');
});

it('keeps the local file when the upload fails', function () {
    Process::fake(['*' => Process::result(exitCode: 1)]);
    $history = backup($this->dir);

    expect(fn () => (new UploadBackupJob($history->id, 'one'))->handle())->toThrow(Exception::class);
    expect($history->refresh()->cloud_paths)->toBeNull()->and(File::exists($this->dir.'/a.sql.gz'))->toBeTrue();
});

it('tells google service accounts and oauth tokens apart', function (string $json, string $key) {
    Process::fake();
    (new CloudStorage(['credentials' => $json] + DRIVE))->upload('/x/a.sql.gz');

    Process::assertRan(fn ($p) => $p->environment["RCLONE_CONFIG_CLOUD_$key"] === $json && end($p->command) === 'cloud:a.sql.gz');
})->with([
    ['{"type":"service_account"}', 'SERVICE_ACCOUNT_CREDENTIALS'],
    ['{"access_token":"t"}', 'TOKEN'],
]);

it('keeps the record when the cloud refuses the delete', function (int $exit, int $left) {
    Process::fake(['*' => Process::result(exitCode: $exit)]);
    backup($this->dir, [S3], ['cloud_paths' => ['one' => 'bkt/a.sql.gz']])->delete();

    expect(BackupHistory::count())->toBe($left);
})->with([[0, 0], [4, 0], [1, 1]]);

it('downloads a cloud backup', function () {
    Process::fake(['*' => Process::result('dump')]);
    backup($this->dir, [S3], ['cloud_paths' => ['one' => 'bkt/a.sql.gz']]);

    $this->actingAs(new User(['name' => 'u']))->get('/download/a.sql.gz')->assertOk()->assertHeader('Content-Length', 4);
    Process::assertNothingRan(); // body is only produced when sent
});

it('saves cloud storage from the form', function () {
    Gate::before(fn () => true);
    $this->actingAs(User::factory()->create());

    Livewire\Livewire::test(CreateDatabase::class)
        ->set('data.storage', ['a' => S3, 'b' => DRIVE])
        ->fillForm(['name' => 'x', 'cron' => '0 0 * * *'])
        ->call('create')->assertHasNoFormErrors();
    expect(Database::first()->storage)->toHaveCount(2)
        ->{0}->toMatchArray(S3)->{1}->toMatchArray(DRIVE);

    Livewire\Livewire::test(CreateDatabase::class)
        ->fillForm(['name' => 'y', 'cron' => '0 0 * * *'])
        ->call('create')->assertHasNoFormErrors();
    expect(Database::latest('id')->first()->storage)->toBeEmpty();
});

it('drops the local copy only once every destination has it', function () {
    Process::fake();
    $history = backup($this->dir, [S3, DRIVE]);

    (new UploadBackupJob($history->id, 'one'))->handle();
    expect(File::exists($this->dir.'/a.sql.gz'))->toBeTrue()
        ->and($history->refresh()->locations())->toBe(['Lokal', 'S3: bkt/prod']);

    (new UploadBackupJob($history->id, 'two'))->handle();
    expect(File::exists($this->dir.'/a.sql.gz'))->toBeFalse()
        ->and($history->refresh()->locations())->toBe(['S3: bkt/prod', 'Google Drive: F']);

    $history->delete();
    Process::assertRanTimes(fn ($p) => in_array('deletefile', $p->command), 2);
});

it('can still delete a backup whose destination was removed', function () {
    Process::fake();
    $history = backup($this->dir, [], ['cloud_paths' => ['gone' => 'old/a.sql.gz']]);

    expect($history->delete())->toBeTrue();
    Process::assertNothingRan();
});

it('migrates a single destination to a list and back', function () {
    $migration = require database_path('migrations/2026_12_17_000000_allow_multiple_cloud_destinations.php');
    $history = backup($this->dir, [S3], ['cloud_paths' => ['one' => 'bkt/a.sql.gz']]);
    $local = Database::create(['name' => 'local', 'storage' => null]);

    $migration->down();
    expect(DB::table('backup_histories')->value('cloud_path'))->toBe('bkt/a.sql.gz');
    $local->update(['storage' => ['driver' => null]]); // what the old form saved for "local only"

    $migration->up();
    expect($history->fresh()->cloudCopies()->first()[1])->toBe('bkt/a.sql.gz')
        ->and(Database::first()->storage[0])->toMatchArray(['driver' => 's3', 'secret' => 's3cr3t'])
        ->and($local->fresh()->storage)->toBeNull();
});

it('lists every location on the history page', function () {
    Gate::before(fn () => true);
    $this->actingAs(User::factory()->create());
    $history = backup($this->dir, [S3, DRIVE], ['cloud_paths' => ['one' => 'bkt/a.sql.gz']]);

    Livewire\Livewire::test(App\Filament\Resources\DatabaseResource\Pages\BackupHistory::class, ['record' => $history->database_id])
        ->assertSee(['Lokal', 'S3: bkt/prod'])
        ->assertDontSee('Google Drive');
});

it('round-trips a destination through .env text', function (array $config) {
    expect(CloudStorage::parse(CloudStorage::toEnv($config)))->toEqualCanonicalizing(array_diff_key($config, ['id' => 1]));
})->with([
    'awkward secret' => [['secret' => 'a#b $c ${D} "q" \\n +/='] + S3],
    'single quote' => [['secret' => 'it\'s "$x" ${D} \\n #1'] + S3],
    'service account' => [['credentials' => '{"type":"service_account","private_key":"-----BEGIN\nabc/+=\n"}'] + DRIVE],
]);

it('reads pasted text in the formats people have', function (string $text, array $expected) {
    expect(CloudStorage::parse($text))->toBe($expected);
})->with([
    'whole .env' => ["APP_NAME=\"My App\"\n# s3\nAWS_ACCESS_KEY_ID=AK\nAWS_BUCKET=b\nAWS_ENDPOINT=\n", ['driver' => 's3', 'bucket' => 'b', 'key' => 'AK']],
    'json field names' => ['{"bucket":"b","key":"AK"}', ['driver' => 's3', 'bucket' => 'b', 'key' => 'AK']],
    'json env names' => ['{"AWS_BUCKET":"b"}', ['driver' => 's3', 'bucket' => 'b']],
    'nested credentials' => ['{"folder_id":"F","credentials":{"access_token":"t"}}', ['driver' => 'drive', 'folder_id' => 'F', 'credentials' => '{"access_token":"t"}']],
    'bare service account' => ['{"type":"service_account","client_id":"1"}', ['driver' => 'drive', 'credentials' => '{"type":"service_account","client_id":"1"}']],
]);

it('fills the form from pasted text and rejects nonsense', function () {
    Gate::before(fn () => true);
    $this->actingAs(User::factory()->create());

    $page = Livewire\Livewire::test(CreateDatabase::class)
        ->set('data.storage', ['a' => S3])
        ->fillForm(['name' => 'x', 'cron' => '0 0 * * *'])
        ->callFormComponentAction('storage', 'editAsText', ['text' => 'HELLO=1'], ['item' => 'a'])
        ->assertHasFormComponentActionErrors(['text']);

    $page->setFormComponentActionData(['text' => "AWS_BUCKET=new\nAWS_ACCESS_KEY_ID=K\nAWS_SECRET_ACCESS_KEY=S"])
        ->callMountedFormComponentAction()->assertHasNoFormComponentActionErrors()
        ->call('create')->assertHasNoFormErrors();

    expect(Database::first()->storage[0])->toMatchArray(
        ['id' => 'one', 'driver' => 's3', 'bucket' => 'new', 'region' => 'us-east-1', 'key' => 'K', 'secret' => 'S', 'endpoint' => null, 'folder' => null]
    );
});

it('keeps the local copy when local is one of the destinations', function () {
    Process::fake();
    $history = backup($this->dir, [['id' => 'l', 'driver' => 'local'], S3]);

    expect($history->database->cloudDestinations()->pluck('id')->all())->toBe(['one']);
    (new UploadBackupJob($history->id, 'one'))->handle();

    expect($history->refresh()->locations())->toBe(['Lokal', 'S3: bkt/prod']);
});

it('saves local as a destination from the form', function () {
    Gate::before(fn () => true);
    $this->actingAs(User::factory()->create());

    Livewire\Livewire::test(CreateDatabase::class)
        ->set('data.storage', ['a' => ['id' => 'l', 'driver' => 'local']])
        ->fillForm(['name' => 'x', 'cron' => '0 0 * * *'])
        ->call('create')->assertHasNoFormErrors();

    expect(Database::first()->keepsLocalCopy())->toBeTrue();
});

it('sets destinations on many databases at once', function () {
    Gate::before(fn () => true);
    $this->actingAs(User::factory()->create());
    $history = backup($this->dir, [['key' => 'OLD'] + S3, DRIVE], ['cloud_paths' => ['one' => 'bkt/a.sql.gz']]);
    $other = Database::create(['name' => 'y', 'storage' => null]);
    $untouched = Database::create(['name' => 'z', 'storage' => null]);

    $page = Livewire\Livewire::test(App\Filament\Resources\DatabaseResource\Pages\ListDatabases::class)
        ->mountTableBulkAction('setStorage', [$history->database, $other]);

    // Prefilled from the first one, and the text editor works inside the modal
    $item = array_key_first($page->get('mountedTableBulkActionData.storage'));
    $page->callFormComponentAction('storage', 'editAsText', ['text' => "AWS_BUCKET=bkt\nAWS_FOLDER=prod\nAWS_ACCESS_KEY_ID=NEW\nAWS_SECRET_ACCESS_KEY=S"], ['item' => $item], 'mountedTableBulkActionForm')
        ->assertHasNoFormComponentActionErrors()
        ->callMountedTableBulkAction()
        ->assertHasNoTableBulkActionErrors()
        ->assertNotified('Tujuan penyimpanan diperbarui');

    expect($history->database->fresh()->storage)->toHaveCount(2)->{0}->toMatchArray(['id' => 'one', 'key' => 'NEW'])
        ->and($history->fresh()->cloudCopies())->toHaveCount(1) // old backups stay reachable
        ->and($other->fresh()->storage)->toHaveCount(2)->{0}->toMatchArray(['key' => 'NEW'])
        ->and($other->fresh()->storage[0]['id'])->not->toBe('one')
        ->and($untouched->fresh()->storage)->toBeNull();
});

it('hides the bulk action from users who may not edit databases', function () {
    Gate::before(fn ($user, $ability) => $ability !== 'update_database');
    $this->actingAs(User::factory()->create());

    Livewire\Livewire::test(App\Filament\Resources\DatabaseResource\Pages\ListDatabases::class)
        ->assertTableBulkActionHidden('setStorage');
});

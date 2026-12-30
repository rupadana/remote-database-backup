<?php

use App\Jobs\DatabaseBackupJob;
use App\Jobs\UploadBackupJob;
use App\Models\Database;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

function agentDatabase(array $attributes = []): Database
{
    return Database::create(array_merge([
        'name' => 'Divisi Finance',
        'cron' => '0 0 * * *',
        'data' => [['type' => 'agent', 'data' => ['engine' => 'postgresql', 'structure_only_tables' => ['logs']]]],
        'storage' => [],
    ], $attributes));
}

function putBackup(string $token, string $body, array $headers = [])
{
    return test()->call('PUT', '/api/agent/backups', [], [], [], array_merge([
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        'HTTP_ACCEPT' => 'application/json',
        'CONTENT_TYPE' => 'application/octet-stream',
        'HTTP_X_CHECKSUM_SHA256' => hash('sha256', $body),
        'HTTP_X_BACKUP_EXTENSION' => 'sql.gz',
    ], $headers), $body);
}

afterEach(function () {
    foreach (File::glob(storage_path('databases/divisi_finance-backup-*')) as $file) {
        File::delete($file);
    }
});

it('rejects a missing or revoked token', function () {
    $database = agentDatabase();
    $token = $database->issueAgentToken();

    $this->getJson('/api/agent/config')->assertUnauthorized();
    $this->getJson('/api/agent/config', ['Authorization' => 'Bearer rdb_wrong'])->assertUnauthorized();

    $database->revokeAgentToken();
    $this->getJson('/api/agent/config', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
});

it('stores only a hash of the token', function () {
    $database = agentDatabase();
    $token = $database->issueAgentToken();

    expect($database->fresh()->agent_token)->toBe(hash('sha256', $token))->not->toContain($token);
});

it('gives the agent its settings and records when it was seen', function () {
    Carbon::setTestNow('2026-12-30 10:00:00');
    $database = agentDatabase();
    $token = $database->issueAgentToken();

    $this->getJson('/api/agent/config', ['Authorization' => 'Bearer '.$token])
        ->assertOk()
        ->assertJson([
            'name' => 'Divisi Finance',
            'engine' => 'postgresql',
            'structure_only_tables' => ['logs'],
            'cron' => '0 0 * * *',
            'backup_due' => true, // never backed up
        ]);

    expect($database->fresh()->agent_last_seen_at->toDateTimeString())->toBe('2026-12-30 10:00:00');
});

it('is due again only after the next scheduled run', function () {
    $database = agentDatabase();

    Carbon::setTestNow('2026-12-30 10:00:00');
    $database->backup_histories()->create(['path' => '/tmp', 'filename' => 'x.sql.gz', 'filesize' => 1]);

    Carbon::setTestNow('2026-12-30 23:59:00');
    expect($database->agentBackupDue())->toBeFalse();

    Carbon::setTestNow('2026-12-31 00:00:30');
    expect($database->agentBackupDue())->toBeTrue();
});

it('is due when Backup Now is pressed, and an upload clears the request', function () {
    Queue::fake();
    Carbon::setTestNow('2026-12-30 10:00:00');
    $database = agentDatabase(['cron' => '']);
    $token = $database->issueAgentToken();

    expect($database->agentBackupDue())->toBeFalse();

    $database->requestBackup();
    Queue::assertNotPushed(DatabaseBackupJob::class); // nothing to dump from here
    expect($database->fresh()->agentBackupDue())->toBeTrue();

    putBackup($token, 'dump')->assertCreated();
    expect($database->fresh()->agent_requested_at)->toBeNull();
});

it('stores an uploaded backup and sends it to every cloud destination', function () {
    Queue::fake();
    $database = agentDatabase(['storage' => [
        ['id' => 'dest-1', 'driver' => 's3', 'bucket' => 'b', 'region' => 'r', 'key' => 'k', 'secret' => 's'],
    ]]);
    $token = $database->issueAgentToken();
    $body = gzencode(str_repeat('INSERT INTO t VALUES (1);', 1000));

    $response = putBackup($token, $body)->assertCreated();

    $history = $database->backup_histories()->sole();
    expect($response->json('filename'))->toBe($history->filename)->toStartWith('divisi_finance-backup-')->toEndWith('.sql.gz')
        ->and($history->filesize)->toBe(strlen($body))
        ->and(file_get_contents($history->localFile()))->toBe($body);

    Queue::assertPushed(UploadBackupJob::class, 1);
});

it('accepts age-encrypted uploads', function () {
    Queue::fake();
    $token = agentDatabase()->issueAgentToken();

    putBackup($token, 'age-encryption.org/v1 ...', ['HTTP_X_BACKUP_EXTENSION' => 'sql.gz.age'])
        ->assertCreated()
        ->assertJsonPath('filename', fn (string $name) => str_ends_with($name, '.sql.gz.age'));
});

it('rejects a corrupted upload, an unknown extension and an empty file', function () {
    $database = agentDatabase();
    $token = $database->issueAgentToken();

    putBackup($token, 'dump', ['HTTP_X_CHECKSUM_SHA256' => str_repeat('0', 64)])->assertStatus(422);
    putBackup($token, 'dump', ['HTTP_X_BACKUP_EXTENSION' => 'php'])->assertStatus(422);
    putBackup($token, '')->assertStatus(422);

    expect($database->backup_histories()->count())->toBe(0)
        ->and(File::glob(storage_path('databases/divisi_finance-backup-*')))->toBe([]);
});

it('refuses agent calls for a database that is not an agent database', function () {
    $database = agentDatabase(['data' => [['type' => 'mysql', 'data' => ['host' => '10.0.0.1']]]]);
    $token = $database->issueAgentToken();

    $this->getJson('/api/agent/config', ['Authorization' => 'Bearer '.$token])->assertStatus(409);
});

it('never dumps agent databases from the server', function () {
    Queue::fake([UploadBackupJob::class]);
    $database = agentDatabase();

    (new DatabaseBackupJob($database->id))->handle();

    expect($database->backup_histories()->count())->toBe(0);
});

it('encrypts database connection details at rest', function () {
    $database = agentDatabase(['data' => [['type' => 'mysql', 'data' => ['host' => '10.0.0.1', 'password' => 's3cr3t']]]]);

    $raw = DB::table('databases')->where('id', $database->id)->value('data');

    expect($raw)->not->toContain('s3cr3t')->not->toContain('10.0.0.1')
        ->and($database->fresh()->data[0]['data']['password'])->toBe('s3cr3t');
});

it('reports a scheduled agent backup that never arrived, once', function () {
    Carbon::setTestNow('2026-12-30 03:00:00');
    $database = agentDatabase();
    $history = $database->backup_histories()->create(['path' => '/tmp', 'filename' => 'old.sql.gz', 'filesize' => 1]);
    $history->forceFill(['created_at' => '2026-12-29 00:05:00'])->save();

    $this->artisan('db:agent-check')->expectsOutputToContain('Divisi Finance')->assertSuccessful();
    $this->artisan('db:agent-check')->doesntExpectOutputToContain('Divisi Finance')->assertSuccessful();

    // Backed up after tonight's run: nothing to report
    Carbon::setTestNow('2026-12-31 03:00:00');
    $database->backup_histories()->create(['path' => '/tmp', 'filename' => 'new.sql.gz', 'filesize' => 1]);
    $this->artisan('db:agent-check')->doesntExpectOutputToContain('Divisi Finance')->assertSuccessful();
});

it('creates an agent database from the form and issues a token from the edit page', function () {
    Illuminate\Support\Facades\Gate::before(fn () => true);
    $this->actingAs(App\Models\User::factory()->create());

    Livewire\Livewire::test(App\Filament\Resources\DatabaseResource\Pages\CreateDatabase::class)
        ->fillForm([
            'name' => 'Divisi HR',
            'cron' => '0 0 * * *',
            'data' => [['type' => 'agent', 'data' => ['engine' => 'mysql', 'structure_only_tables' => ['sessions']]]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $database = Database::where('name', 'Divisi HR')->sole();
    expect($database->isAgent())->toBeTrue()
        ->and($database->agentOptions())->toMatchArray(['engine' => 'mysql', 'structure_only_tables' => ['sessions']]);

    Livewire\Livewire::test(App\Filament\Resources\DatabaseResource\Pages\EditDatabase::class, ['record' => $database->id])
        ->assertActionVisible('agentToken')
        ->assertActionHidden('revokeAgentToken')
        ->callAction('agentToken')
        ->assertNotified('Token agent dibuat');

    expect($database->fresh()->agent_token)->toHaveLength(64);

    Livewire\Livewire::test(App\Filament\Resources\DatabaseResource\Pages\EditDatabase::class, ['record' => $database->id])
        ->callAction('revokeAgentToken');

    expect($database->fresh()->agent_token)->toBeNull();
});

it('hides agent actions on a regular database', function () {
    Illuminate\Support\Facades\Gate::before(fn () => true);
    $this->actingAs(App\Models\User::factory()->create());
    $database = agentDatabase(['data' => [['type' => 'mysql', 'data' => ['host' => '10.0.0.1']]]]);

    Livewire\Livewire::test(App\Filament\Resources\DatabaseResource\Pages\EditDatabase::class, ['record' => $database->id])
        ->assertActionHidden('agentToken');
});

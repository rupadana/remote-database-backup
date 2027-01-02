<?php

use App\Filament\Resources\DatabaseResource\Pages\EditDatabase;
use App\Models\Database;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('saves, shows and clears the backup password from the edit form', function () {
    $this->actingAs(User::factory()->create());
    $this->withoutMiddleware();
    Gate::before(fn () => true);

    $database = Database::create(['name' => 'form-db', 'cron' => '0 0 * * *', 'storage' => []]);

    Livewire::test(EditDatabase::class, ['record' => $database->getRouteKey()])
        ->fillForm(['backup_password' => 'pendek'])
        ->call('save')
        ->assertHasFormErrors(['backup_password' => 'min']);

    Livewire::test(EditDatabase::class, ['record' => $database->getRouteKey()])
        ->fillForm(['backup_password' => 'rahasia-123'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($database->fresh()->backup_password)->toBe('rahasia-123');

    // Reopening the form keeps it, so a later save does not wipe it
    Livewire::test(EditDatabase::class, ['record' => $database->getRouteKey()])
        ->assertFormSet(['backup_password' => 'rahasia-123'])
        ->fillForm(['backup_password' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($database->fresh()->backup_password)->toBeNull();
});

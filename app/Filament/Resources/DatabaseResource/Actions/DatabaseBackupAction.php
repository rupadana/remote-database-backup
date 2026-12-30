<?php

namespace App\Filament\Resources\DatabaseResource\Actions;

use App\Models\Database;
use Filament\Tables\Actions\Action;

class DatabaseBackupAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->name('backup-database');

        $this->action(function (Database $record) {
            $this->successNotificationTitle($record->requestBackup());
            $this->sendSuccessNotification();
        });

        $this->label('Backup Now');

        $this->color('success');
    }
}

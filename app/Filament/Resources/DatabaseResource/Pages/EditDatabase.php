<?php

namespace App\Filament\Resources\DatabaseResource\Pages;

use App\Filament\Resources\DatabaseResource;
use App\Models\Database;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\HtmlString;

class EditDatabase extends EditRecord
{
    protected static string $resource = DatabaseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DatabaseResource\Actions\DatabaseBackupPageAction::make(),
            Actions\ActionGroup::make([
                Actions\Action::make('agentToken')
                    ->label(fn (Database $record) => $record->agent_token ? 'Buat ulang token agent' : 'Buat token agent')
                    ->icon('heroicon-o-key')
                    ->visible(fn (Database $record) => $record->isAgent())
                    ->requiresConfirmation()
                    ->modalDescription(fn (Database $record) => $record->agent_token
                        ? 'Token lama langsung tidak berlaku. Agent yang terpasang harus diisi token baru.'
                        : 'Token hanya ditampilkan sekali. Simpan dan berikan ke pemilik database.')
                    ->action(function (Database $record) {
                        $token = $record->issueAgentToken();

                        Notification::make()
                            ->title('Token agent dibuat')
                            ->body(new HtmlString(static::installInstructions($token)))
                            ->success()
                            ->persistent()
                            ->send();
                    }),
                Actions\Action::make('revokeAgentToken')
                    ->label('Cabut token agent')
                    ->icon('heroicon-o-no-symbol')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Agent tidak bisa lagi mengirim backup sampai token baru dibuat.')
                    ->visible(fn (Database $record) => $record->isAgent() && filled($record->agent_token))
                    ->action(function (Database $record) {
                        $record->revokeAgentToken();
                        Notification::make()->title('Token agent dicabut')->success()->send();
                    }),
            ])
                ->label('Agent')
                ->icon('heroicon-o-cpu-chip')
                ->button()
                ->color('gray')
                ->visible(fn (Database $record) => $record->isAgent()),
            Actions\DeleteAction::make(),
        ];
    }

    public static function installInstructions(string $token): string
    {
        $server = e(rtrim(config('app.url'), '/'));
        $token = e($token);
        $release = 'https://github.com/rupadana/remote-database-backup/releases/latest/download/rdb-agent-x86_64-linux';

        return <<<HTML
            <p>Token ini hanya tampil sekali. Jalankan di server database (sebagai root):</p>
            <pre style="white-space:pre-wrap;word-break:break-all;font-size:12px;margin-top:6px">curl -fsSL -o /usr/local/bin/rdb-agent {$release}
            chmod +x /usr/local/bin/rdb-agent
            rdb-agent init --server {$server} --token {$token}
            # isi kredensial database di /etc/rdb-agent/config.toml, lalu:
            rdb-agent check
            rdb-agent install-service</pre>
            <p style="margin-top:6px">Untuk ARM ganti akhiran file menjadi <code>aarch64-linux</code>.</p>
            HTML;
    }
}

<?php

namespace App\Filament\Resources\DatabaseResource\Services\Backup\Runner;

use App\Filament\Resources\DatabaseResource\Services\Backup\AbstractBackupRunner;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Illuminate\Support\HtmlString;

/**
 * The database owner keeps the credentials: rdb-agent runs on their server,
 * dumps the database and pushes the file to /api/agent/backups.
 */
class AgentBackupRunner extends AbstractBackupRunner
{
    public static string $name = 'agent';

    public static string $label = 'Agent (push, tanpa kredensial)';

    public function run(): array
    {
        throw new \LogicException('Database ini di-backup oleh rdb-agent di server pemiliknya, bukan dari server ini.');
    }

    public static function listTables(array $options): array
    {
        return []; // no connection from here
    }

    public static function getFilamentBlockComponent(): Block
    {
        return Block::make(static::getName())
            ->label(static::getLabel())
            ->schema([
                Placeholder::make('agent_info')
                    ->hiddenLabel()
                    ->content(new HtmlString(
                        'Kredensial database tetap di server pemilik. Mereka memasang <b>rdb-agent</b>, '.
                        'yang mengikuti jadwal di sini dan mengirim hasil dump ke aplikasi ini. '.
                        'Setelah disimpan, buat token lewat tombol <b>Token Agent</b>.'
                    )),
                Select::make('engine')
                    ->label('Jenis database')
                    ->options(['mysql' => 'MySQL / MariaDB', 'postgresql' => 'PostgreSQL'])
                    ->default('mysql')
                    ->required(),
                TagsInput::make('structure_only_tables')
                    ->label('Backup Struktur Saja (tanpa data)')
                    ->helperText('Nama tabel yang hanya di-backup strukturnya. Tekan Enter setelah tiap nama.')
                    ->placeholder('nama_tabel'),
            ]);
    }
}

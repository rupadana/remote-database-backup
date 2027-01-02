<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DatabaseResource\Actions\DatabaseBackupAction;
use App\Filament\Resources\DatabaseResource\Pages;
use App\Filament\Resources\DatabaseResource\Services\Backup\AbstractBackupRunner;
use App\Filament\Resources\DatabaseResource\Services\Backup\BackupRunner;
use App\Models\Database;
use App\Services\CloudStorage;
use Filament\Forms\Components\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Group;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DatabaseResource extends Resource
{
    protected static ?string $model = Database::class;

    protected static ?string $navigationIcon = 'heroicon-o-circle-stack';

    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('name')
                    ->required(),
                Select::make('cron')
                    ->options([
                        '* * * * *' => 'Every Minute',
                        '0 * * * *' => 'Every Hour',
                        '0 0 * * *' => 'Every 00:00',
                    ]),
                TextInput::make('retention_days')
                    ->label('Retensi Backup (hari)')
                    ->helperText('Backup akan dihapus otomatis setelah sekian hari. Kosongkan untuk menyimpan backup selamanya.')
                    ->numeric()
                    ->minValue(1)
                    ->nullable(),
                TextInput::make('backup_password')
                    ->label('Password File Backup')
                    ->helperText('Opsional. Jika diisi, file backup berupa .zip terenkripsi AES-256 yang hanya bisa dibuka dengan password ini (pakai 7-Zip, WinRAR, atau Keka). Kosongkan untuk .sql.gz tanpa password. Simpan password di tempat aman: tanpa password, file tidak bisa dibuka. Berlaku untuk backup berikutnya, tidak untuk tipe Agent (Agent memakai enkripsi age di config-nya).')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->minLength(8)
                    ->maxLength(255)
                    ->nullable(),
                Builder::make('data')
                    ->columnSpanFull()
                    ->blocks(
                        collect(BackupRunner::all())
                            ->map(
                                /**
                                 * @var AbstractBackupRunner $runner
                                 */
                                fn (string $runner) => $runner::getFilamentBlockComponent()
                            )
                            ->toArray()
                    )
                    ->maxItems(1),
                static::storageField(),
            ]);
    }

    public static function storageField(): Repeater
    {
        return Repeater::make('storage')
            ->label('Tujuan Penyimpanan')
            ->helperText('Backup dikirim ke semua tujuan. Kosongkan untuk menyimpan di lokal saja. Jika ada tujuan cloud, salinan lokal dihapus setelah semua upload berhasil, kecuali Lokal ikut ditambahkan. File di tujuan yang dihapus dari daftar ini tidak lagi dikelola aplikasi.')
            ->addActionLabel('Tambah tujuan')
            ->itemLabel(fn (array $state) => CloudStorage::label($state))
            ->defaultItems(0)
            ->extraItemActions([
                Action::make('editAsText')
                    ->label('Edit sebagai teks')
                    ->tooltip('Edit sebagai teks (.env / JSON)')
                    ->icon('heroicon-o-code-bracket')
                    ->modalDescription('Salin dari sini, atau tempel .env / JSON untuk mengisi form. Setelah itu simpan database seperti biasa.')
                    ->modalSubmitActionLabel('Isi form')
                    ->fillForm(fn (array $arguments, Repeater $component) => [
                        'text' => CloudStorage::toEnv($component->getState()[$arguments['item']]),
                    ])
                    ->form([
                        Textarea::make('text')
                            ->hiddenLabel()
                            ->rows(10)
                            ->extraInputAttributes(['class' => 'font-mono', 'spellcheck' => 'false'])
                            ->helperText('S3: AWS_*. Google Drive: GOOGLE_DRIVE_*, atau langsung JSON token / service account.')
                            ->required()
                            ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                                try {
                                    CloudStorage::parse($value);
                                } catch (\Throwable) {
                                    $fail('Teks tidak terbaca sebagai .env atau JSON, atau tidak berisi konfigurasi S3 / Google Drive.');
                                }
                            }),
                    ])
                    ->action(function (array $arguments, array $data, Repeater $component) {
                        $items = $component->getState();
                        $old = $items[$arguments['item']];
                        $new = CloudStorage::parse($data['text']);

                        // Bare Google credentials carry no folder: keep what the form already has
                        $keep = array_keys($new) === ['driver', 'credentials'] ? $old : ['id' => $old['id']];

                        $items[$arguments['item']] = [
                            ...array_fill_keys(array_keys($old), null),
                            'region' => 'us-east-1',
                            ...$keep,
                            ...$new,
                        ];
                        $component->state($items);
                    }),
            ])
            ->reorderable(false)
            ->collapsible()
            ->columns(2)
            ->columnSpanFull()
            ->schema([
                Hidden::make('id')->default(fn () => (string) Str::uuid()),
                Select::make('driver')
                    ->label('Tujuan')
                    ->options(['local' => 'Lokal (server ini)', 's3' => 'S3 / S3-compatible', 'drive' => 'Google Drive'])
                    ->required()
                    ->live()
                    ->columnSpanFull(),
                Group::make([
                    TextInput::make('bucket')->required(),
                    TextInput::make('region')->default('us-east-1')->required(),
                    TextInput::make('key')->label('Access Key ID')->required(),
                    TextInput::make('secret')->label('Secret Access Key')->password()->revealable()->required(),
                    TextInput::make('endpoint')->url()->helperText('Kosongkan untuk AWS. Isi untuk MinIO, R2, Wasabi, dll.'),
                    TextInput::make('folder')->helperText('Opsional, contoh: backup/produksi'),
                ])->columns(2)->columnSpanFull()->visible(fn (Get $get) => $get('driver') === 's3'),
                Group::make([
                    TextInput::make('folder_id')
                        ->label('Folder ID')
                        ->helperText('Bagian akhir URL folder: drive.google.com/drive/folders/<ID>')
                        ->required(),
                    Textarea::make('credentials')
                        ->label('Kredensial (JSON)')
                        ->helperText('Akun pribadi: token hasil perintah rclone authorize "drive". Shared Drive: JSON service account yang sudah diberi akses ke folder.')
                        ->json()
                        ->required()
                        ->columnSpanFull(),
                    TextInput::make('client_id')->label('OAuth Client ID')->helperText('Isi hanya jika token dibuat dengan client ID sendiri.'),
                    TextInput::make('client_secret')->label('OAuth Client Secret')->password()->revealable(),
                ])->columns(2)->columnSpanFull()->visible(fn (Get $get) => $get('driver') === 'drive'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('cron')
                    ->sortable()
                    ->searchable(),
                Tables\Columns\TextColumn::make('retention_days')
                    ->label('Retensi (hari)')
                    ->placeholder('Selamanya')
                    ->sortable(),
                Tables\Columns\TextColumn::make('agent_last_seen_at')
                    ->label('Agent terakhir aktif')
                    ->since()
                    ->placeholder('-')
                    ->tooltip(fn (Database $record) => $record->agent_last_seen_at?->toDateTimeString())
                    ->sortable(),

            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                DatabaseBackupAction::make(),
                Tables\Actions\ReplicateAction::make()
                    ->form(function (Form $form) {
                        return DatabaseResource::form($form);
                    })
                    ->beforeReplicaSaved(function (Database $replica, array $data) {
                        // Table checklists belong to the source database; the replica
                        // points somewhere else, so it starts with "seluruh tabel".
                        $data['data'] = array_map(function (array $block) {
                            $block['data'] = array_diff_key(
                                $block['data'] ?? [],
                                array_flip(['tables', 'structure_only_tables', 'tables_options'])
                            );

                            return $block;
                        }, $data['data'] ?? []);

                        $replica->fill($data);
                    }),

            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('setStorage')
                        ->label('Atur tujuan penyimpanan')
                        ->icon('heroicon-o-cloud-arrow-up')
                        ->authorize(fn () => auth()->user()->can('update_database'))
                        ->modalDescription('Menggantikan seluruh tujuan di semua database yang dipilih. Form diisi dari database terpilih pertama yang sudah punya tujuan.')
                        ->modalSubmitActionLabel('Terapkan ke semua')
                        ->fillForm(fn (Collection $records) => [
                            'storage' => $records->first(fn (Database $record) => filled($record->storage))?->storage ?? [],
                        ])
                        ->form([static::storageField()])
                        ->action(fn (Collection $records, array $data) => $records->each->replaceStorage($data['storage'] ?? []))
                        ->successNotificationTitle('Tujuan penyimpanan diperbarui')
                        ->after(fn (Tables\Actions\BulkAction $action) => $action->success())
                        ->deselectRecordsAfterCompletion(),
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDatabases::route('/'),
            'create' => Pages\CreateDatabase::route('/create'),
            'edit' => Pages\EditDatabase::route('/{record}/edit'),
            'backup-histories' => Pages\BackupHistory::route('/{record}/backup-histories'),
        ];
    }

    public static function getRecordSubNavigation(Page $page): array
    {
        return $page->generateNavigationItems([
            Pages\EditDatabase::class,
            Pages\BackupHistory::class,
        ]);
    }
}

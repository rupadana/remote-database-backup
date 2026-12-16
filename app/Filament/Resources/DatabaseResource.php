<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DatabaseResource\Actions\DatabaseBackupAction;
use App\Filament\Resources\DatabaseResource\Pages;
use App\Filament\Resources\DatabaseResource\Services\Backup\AbstractBackupRunner;
use App\Filament\Resources\DatabaseResource\Services\Backup\BackupRunner;
use App\Models\Database;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Group;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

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
                Section::make('Cloud Storage')
                    ->description('Setelah backup selesai, file dipindah ke sini dan salinan lokal dihapus. Jika upload gagal, file lokal tetap ada.')
                    ->columns(2)
                    ->schema([
                        Select::make('storage.driver')
                            ->label('Tujuan')
                            ->options(['s3' => 'S3 / S3-compatible', 'drive' => 'Google Drive'])
                            ->placeholder('Simpan lokal saja')
                            ->live()
                            ->columnSpanFull(),
                        Group::make([
                            TextInput::make('storage.bucket')->required(),
                            TextInput::make('storage.region')->default('us-east-1')->required(),
                            TextInput::make('storage.key')->label('Access Key ID')->required(),
                            TextInput::make('storage.secret')->label('Secret Access Key')->password()->revealable()->required(),
                            TextInput::make('storage.endpoint')->url()->helperText('Kosongkan untuk AWS. Isi untuk MinIO, R2, Wasabi, dll.'),
                            TextInput::make('storage.folder')->helperText('Opsional, contoh: backup/produksi'),
                        ])->columns(2)->columnSpanFull()->visible(fn (Get $get) => $get('storage.driver') === 's3'),
                        Group::make([
                            TextInput::make('storage.folder_id')
                                ->label('Folder ID')
                                ->helperText('Bagian akhir URL folder: drive.google.com/drive/folders/<ID>')
                                ->required(),
                            Textarea::make('storage.credentials')
                                ->label('Kredensial (JSON)')
                                ->helperText('Akun pribadi: token hasil perintah rclone authorize "drive". Shared Drive: JSON service account yang sudah diberi akses ke folder.')
                                ->json()
                                ->required()
                                ->columnSpanFull(),
                            TextInput::make('storage.client_id')->label('OAuth Client ID')->helperText('Isi hanya jika token dibuat dengan client ID sendiri.'),
                            TextInput::make('storage.client_secret')->label('OAuth Client Secret')->password()->revealable(),
                        ])->columns(2)->columnSpanFull()->visible(fn (Get $get) => $get('storage.driver') === 'drive'),
                    ]),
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

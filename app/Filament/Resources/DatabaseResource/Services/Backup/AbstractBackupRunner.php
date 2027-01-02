<?php

namespace App\Filament\Resources\DatabaseResource\Services\Backup;

use Filament\Forms\Components\Actions;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

abstract class AbstractBackupRunner
{
    public static string $name = 'runner';

    public static string $label = 'Runner';

    public function __construct(protected string|array $options)
    {
    }

    abstract public function run(): array;

    /**
     * List table names available on the target database using the given connection options.
     */
    abstract public static function listTables(array $options): array;

    public static function getLabel(): string
    {
        return static::$label;
    }

    public function getOptions(): string|array
    {
        return $this->options;
    }

    public static function getName(): string
    {
        return static::$name;
    }

    abstract public static function getFilamentBlockComponent(): Block;

    /**
     * Run a dump/compress command, failing loudly.
     *
     * exec() ignores the exit status, so a dump that died halfway used to be
     * recorded as a perfectly good backup. Passwords go through $env so they
     * never show up in `ps`.
     *
     * @param  array<string, string>  $env
     */
    protected function shell(string $command, array $env = []): void
    {
        Process::env($env)
            ->timeout(3600) // Laravel defaults to 60s; a real dump takes longer
            ->run($command)
            ->throw();
    }

    /**
     * Lock the backup file with a password: the result is an AES-256 zip
     * (opens in 7-Zip, WinRAR, Keka, ...) instead of a plain .sql.gz.
     */
    public function withArchivePassword(?string $password): static
    {
        $this->archivePassword = filled($password) ? $password : null;

        return $this;
    }

    protected ?string $archivePassword = null;

    /**
     * Dump to $sqlFile, compress it to $sqlFile.gz (or $sqlFile.zip with AES-256
     * when a password is set), and never leave the raw .sql behind.
     *
     * @param  array<string, string>  $env
     * @return string Filename of the finished backup
     */
    protected function dumpCompressed(string $dumpCommand, string $sqlFile, array $env): string
    {
        try {
            $this->shell($dumpCommand.' > '.escapeshellarg($sqlFile), $env);

            if ($this->archivePassword === null) {
                $this->shell('gzip -f '.escapeshellarg($sqlFile));

                return basename($sqlFile).'.gz';
            }

            return basename($this->zipEncrypted($sqlFile, $this->archivePassword));
        } finally {
            File::delete($sqlFile);
        }
    }

    /**
     * Pack $file into $file.zip, encrypted with AES-256. ZipArchive (libzip)
     * streams from disk on close(), so big dumps do not need memory, and the
     * password never appears in a process list the way `7z -p...` would.
     *
     * @return string Path of the zip
     */
    protected function zipEncrypted(string $file, string $password): string
    {
        $zipFile = $file.'.zip';
        $entry = basename($file);
        $zip = new \ZipArchive;

        try {
            if ($zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true
                || ! $zip->addFile($file, $entry)
                || ! $zip->setCompressionName($entry, \ZipArchive::CM_DEFLATE)
                || ! $zip->setEncryptionName($entry, \ZipArchive::EM_AES_256, $password)
                || ! $zip->close()) {
                throw new \RuntimeException('Gagal membuat zip terenkripsi: '.$zip->getStatusString());
            }
        } catch (\Throwable $e) {
            File::delete($zipFile);

            throw $e;
        }

        return $zipFile;
    }

    /**
     * Tables whose data is skipped (structure only). Everything else, including
     * tables created after this database was configured, is dumped in full.
     *
     * @return string[]
     */
    protected function structureOnlyTables(array $options): array
    {
        return array_values(array_filter($options['structure_only_tables'] ?? []));
    }

    /**
     * Shared form schema letting the user, after connecting, checklist which
     * tables should only have their structure (no data) backed up.
     */
    protected static function getTableSelectionSchema(): array
    {
        return [
            Hidden::make('tables_options')
                ->default([]),
            Actions::make([
                Actions\Action::make('loadTables')
                    ->label('Muat Daftar Tabel')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->action(function (Get $get, Set $set) {
                        $options = [
                            'host' => $get('host'),
                            'database' => $get('database'),
                            'username' => $get('username'),
                            'password' => $get('password'),
                            'port' => $get('port'),
                        ];

                        $tables = static::listTables($options);

                        $set('tables_options', $tables);

                        if (empty($tables)) {
                            Notification::make()
                                ->title('Gagal memuat daftar tabel')
                                ->body('Periksa kembali detail koneksi database.')
                                ->danger()
                                ->send();

                            return;
                        }

                        Notification::make()
                            ->title('Berhasil memuat '.count($tables).' tabel')
                            ->success()
                            ->send();
                    }),
            ]),
            CheckboxList::make('structure_only_tables')
                ->label('Backup Struktur Saja (tanpa data)')
                ->helperText('Semua tabel (termasuk tabel baru) di-backup struktur + data, kecuali tabel yang dicentang di sini: hanya strukturnya.')
                ->options(fn (Get $get) => $get('tables_options') ?? [])
                ->columns(2)
                ->bulkToggleable()
                ->searchable(),
        ];
    }
}

<?php

namespace App\Services;

use Dotenv\Dotenv;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/**
 * S3 and Google Drive through the rclone binary, which handles multipart and
 * chunked uploads, checksums and token refresh for both.
 */
class CloudStorage
{
    /** Field => name in .env text. The S3 names are Laravel's own. */
    private const ENV = [
        's3' => [
            'bucket' => 'AWS_BUCKET',
            'region' => 'AWS_DEFAULT_REGION',
            'key' => 'AWS_ACCESS_KEY_ID',
            'secret' => 'AWS_SECRET_ACCESS_KEY',
            'endpoint' => 'AWS_ENDPOINT',
            'folder' => 'AWS_FOLDER',
        ],
        'drive' => [
            'folder_id' => 'GOOGLE_DRIVE_FOLDER_ID',
            'credentials' => 'GOOGLE_DRIVE_CREDENTIALS',
            'client_id' => 'GOOGLE_DRIVE_CLIENT_ID',
            'client_secret' => 'GOOGLE_DRIVE_CLIENT_SECRET',
        ],
    ];

    public function __construct(public readonly array $config)
    {
    }

    public static function label(array $config): string
    {
        return match ($config['driver'] ?? null) {
            's3' => 'S3: '.implode('/', array_filter([$config['bucket'] ?? null, trim($config['folder'] ?? '', '/')])),
            'drive' => 'Google Drive: '.($config['folder_id'] ?? ''),
            'local' => 'Lokal',
            default => 'Tujuan baru',
        };
    }

    /**
     * Read pasted .env or JSON text. Unrelated keys are ignored, so a whole .env
     * works. Bare Google credentials JSON is accepted too.
     */
    public static function parse(string $text): array
    {
        $text = trim($text);

        if (str_starts_with($text, '{')) {
            $values = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

            if (($values['type'] ?? null) === 'service_account' || isset($values['access_token'])) {
                return ['driver' => 'drive', 'credentials' => $text];
            }
        } else {
            $values = Dotenv::parse($text);
        }

        foreach (['drive', 's3'] as $driver) {
            $config = collect(self::ENV[$driver])
                ->map(fn (string $env, string $field) => $values[$env] ?? $values[$field] ?? null)
                ->map(fn ($value) => is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES) : $value)
                ->filter(fn ($value) => filled($value));

            if ($config->isNotEmpty()) {
                return ['driver' => $driver, ...$config];
            }
        }

        throw new \InvalidArgumentException('No known cloud storage keys found');
    }

    public static function toEnv(array $config): string
    {
        return collect(self::ENV[$config['driver'] ?? null] ?? self::ENV['s3'])
            ->map(function (string $env, string $field) use ($config) {
                $value = (string) ($config[$field] ?? '');

                // .env values are single-line; Google's JSON is often pretty-printed
                if ($field === 'credentials' && is_array($json = json_decode($value, true))) {
                    $value = json_encode($json, JSON_UNESCAPED_SLASHES);
                }

                return $env.'='.(str_contains($value, "'") ? '"'.addcslashes($value, '\\"$').'"' : "'$value'");
            })
            ->implode("\n");
    }

    /** Upload and return the remote path. */
    public function upload(string $localFile): string
    {
        $path = implode('/', array_filter([
            trim($this->config['bucket'] ?? '', '/'),
            trim($this->config['folder'] ?? '', '/'),
            basename($localFile),
        ]));

        $this->process()->run($this->command('copyto', $localFile, 'cloud:'.$path))->throw();

        return $path;
    }

    public function delete(string $path): void
    {
        $result = $this->process()->run($this->command('deletefile', 'cloud:'.$path));

        // 4 = file not found: already gone
        if ($result->exitCode() !== 4) {
            $result->throw();
        }
    }

    /** Write the file to the output buffer without holding it in memory. */
    public function stream(string $path): void
    {
        $this->process()
            ->quietly()
            ->run($this->command('cat', 'cloud:'.$path), function (string $type, string $output) {
                if ($type === 'out') {
                    echo $output;
                    flush();
                }
            })
            ->throw();
    }

    private function command(string ...$args): array
    {
        return ['rclone', '--config', '/dev/null', ...$args];
    }

    /** Credentials go through env so they never show up in `ps`. */
    private function process(): PendingProcess
    {
        $c = $this->config;

        $options = match ($c['driver'] ?? null) {
            's3' => [
                'TYPE' => 's3',
                'PROVIDER' => empty($c['endpoint']) ? 'AWS' : 'Other',
                'ACCESS_KEY_ID' => $c['key'],
                'SECRET_ACCESS_KEY' => $c['secret'],
                'REGION' => $c['region'],
                'ENDPOINT' => $c['endpoint'] ?? null,
                'NO_CHECK_BUCKET' => 'true', // keys are often not allowed to create buckets
            ],
            'drive' => [
                'TYPE' => 'drive',
                'SCOPE' => 'drive',
                'ROOT_FOLDER_ID' => $c['folder_id'],
                (json_decode($c['credentials'], true)['type'] ?? null) === 'service_account'
                    ? 'SERVICE_ACCOUNT_CREDENTIALS'
                    : 'TOKEN' => $c['credentials'],
                'CLIENT_ID' => $c['client_id'] ?? null,
                'CLIENT_SECRET' => $c['client_secret'] ?? null,
            ],
            default => throw new \RuntimeException('Cloud storage is not configured for this database'),
        };

        return Process::timeout(7200)->env(
            collect($options)->filter()->mapWithKeys(fn ($value, $key) => ["RCLONE_CONFIG_CLOUD_$key" => $value])->all()
        );
    }
}

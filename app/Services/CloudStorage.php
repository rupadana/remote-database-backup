<?php

namespace App\Services;

use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

/**
 * S3 and Google Drive through the rclone binary, which handles multipart and
 * chunked uploads, checksums and token refresh for both.
 */
class CloudStorage
{
    public function __construct(protected array $config)
    {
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

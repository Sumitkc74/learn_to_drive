<?php

namespace Tests\Feature;

use Tests\TestCase;

class StorageDiskResolutionTest extends TestCase
{
    private function loadConfig(string $file, array $env): array
    {
        $previous = [];
        foreach ($env as $key => $value) {
            $previous[$key] = $_ENV[$key] ?? null;
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
                putenv("$key=$value");
            }
        }
        try {
            return require config_path($file);
        } finally {
            foreach ($previous as $key => $value) {
                if ($value === null) {
                    unset($_ENV[$key], $_SERVER[$key]);
                    putenv($key);
                } else {
                    $_ENV[$key] = $_SERVER[$key] = $value;
                    putenv("$key=$value");
                }
            }
        }
    }

    private function r2Env(): array
    {
        return [
            'APP_ENV' => 'production',
            'FILESYSTEM_DISK' => null,
            'MEDIA_DISK' => null,
            'AWS_BUCKET' => 'public-bucket',
            'AWS_LEARNING_CONTENT_BUCKET' => 'private-bucket',
            'AWS_ACCESS_KEY_ID' => 'key',
            'AWS_SECRET_ACCESS_KEY' => 'secret',
            'AWS_ENDPOINT' => 'https://example.r2.cloudflarestorage.com',
        ];
    }

    public function test_defaults_resolve_to_r2_when_configured(): void
    {
        $filesystems = $this->loadConfig('filesystems.php', $this->r2Env());
        $this->assertSame('s3', $filesystems['default']);
        $this->assertSame('s3', $filesystems['disks']['protected-media']['driver']);
        $this->assertSame('private-bucket', $filesystems['disks']['protected-media']['bucket']);
        $this->assertSame('private-bucket', $filesystems['disks']['learning-content']['bucket']);

        $media = $this->loadConfig('media-library.php', $this->r2Env());
        $this->assertSame('s3', $media['disk_name']);
    }

    public function test_production_without_r2_fails_loudly(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->loadConfig('filesystems.php', [
            'APP_ENV' => 'production',
            'AWS_BUCKET' => null,
            'AWS_LEARNING_CONTENT_BUCKET' => null,
            'AWS_ACCESS_KEY_ID' => null,
            'AWS_SECRET_ACCESS_KEY' => null,
            'AWS_ENDPOINT' => null,
        ]);
    }

    public function test_local_fallback_only_without_r2_outside_production(): void
    {
        $env = $this->r2Env();
        $env['APP_ENV'] = 'local';
        $env['AWS_BUCKET'] = null;
        $env['AWS_LEARNING_CONTENT_BUCKET'] = null;
        $filesystems = $this->loadConfig('filesystems.php', $env);
        $this->assertSame('local', $filesystems['default']);
        $this->assertSame('local', $filesystems['disks']['protected-media']['driver']);
        $media = $this->loadConfig('media-library.php', $env);
        $this->assertSame('public', $media['disk_name']);
    }
}

<?php
namespace Tests\Feature;

use Tests\TestCase;

/** Review 25 (5): deployed-commit stamp mechanism, never guessed. */
class Review25DeployedCommitStampTest extends TestCase
{
    private array $names = ['APP_DEPLOYED_COMMIT', 'SOURCE_COMMIT', 'RENDER_GIT_COMMIT',
        'GIT_COMMIT_SHA', 'COMMIT_SHA', 'BUILD_COMMIT_FILE'];

    protected function tearDown(): void
    {
        foreach ($this->names as $name) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        }
        parent::tearDown();
    }

    private function setEnv(string $name, ?string $value): void
    {
        if ($value === null) {
            putenv($name);
            unset($_ENV[$name], $_SERVER[$name]);
        } else {
            putenv($name.'='.$value);
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
        }
    }

    private function deployedCommitFromConfig(): ?string
    {
        foreach ($this->names as $name) {
            if (!array_key_exists($name, $_ENV)) $this->setEnv($name, null);
        }
        $config = require config_path('quality.php');
        return $config['deployed_commit'];
    }

    public function test_config_resolution_order_and_validation(): void
    {
        $stamp = tempnam(sys_get_temp_dir(), 'build-commit-');
        file_put_contents($stamp, "ABCDEF1234567\n");
        try {
            // Stamp file alone (Dockerfile build-arg path).
            $this->setEnv('BUILD_COMMIT_FILE', $stamp);
            $this->assertSame('abcdef1234567', $this->deployedCommitFromConfig());

            // Host runtime name beats the stamp.
            $this->setEnv('SOURCE_COMMIT', '1234567abcdef');
            $this->assertSame('1234567abcdef', $this->deployedCommitFromConfig());

            // Explicit value beats everything; invalid values are skipped.
            $this->setEnv('APP_DEPLOYED_COMMIT', 'master');
            $this->assertSame('1234567abcdef', $this->deployedCommitFromConfig(),
                'a branch name is never reported as a commit');
            $this->setEnv('APP_DEPLOYED_COMMIT', '9999999aaaaaa');
            $this->assertSame('9999999aaaaaa', $this->deployedCommitFromConfig());

            // Nothing valid anywhere: null, not a guess.
            foreach ($this->names as $name) $this->setEnv($name, null);
            file_put_contents($stamp, 'not-a-sha');
            $this->setEnv('BUILD_COMMIT_FILE', $stamp);
            $this->assertNull($this->deployedCommitFromConfig());
        } finally {
            @unlink($stamp);
        }
    }

    public function test_dockerfile_and_entrypoint_stamp_without_manual_env(): void
    {
        $dockerfile = file_get_contents(base_path('Dockerfile'));
        foreach (['ARG APP_DEPLOYED_COMMIT', 'ARG SOURCE_COMMIT', 'ARG GIT_COMMIT_SHA',
            'ARG COMMIT_SHA', '.build-commit'] as $needle) {
            $this->assertStringContainsString($needle, $dockerfile);
        }
        $this->assertStringNotContainsString('git rev-parse', $dockerfile,
            'no .git in the build context; the stamp must come from a build arg');
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));
        $this->assertStringContainsString('.build-commit', $entrypoint);
        $this->assertLessThan(strpos($entrypoint, 'php artisan config:cache'),
            strpos($entrypoint, 'export APP_DEPLOYED_COMMIT'),
            'stamp is exported before config is cached');
    }
}

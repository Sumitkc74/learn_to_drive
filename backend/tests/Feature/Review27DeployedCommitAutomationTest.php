<?php
namespace Tests\Feature;

use Tests\TestCase;

/**
 * Review Jan 1 2027 (Track B): release promotion stamps
 * backend/.deployed-commit; config/entrypoint read it as the last
 * fallback, never guessed. Promotion mechanics are simulated in
 * scripts/promote-release.test.py.
 */
class Review27DeployedCommitAutomationTest extends TestCase
{
    private array $names = ['APP_DEPLOYED_COMMIT', 'SOURCE_COMMIT', 'RENDER_GIT_COMMIT',
        'GIT_COMMIT_SHA', 'COMMIT_SHA', 'BUILD_COMMIT_FILE', 'DEPLOYED_COMMIT_FILE'];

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

    public function test_config_reads_release_stamp_as_last_fallback(): void
    {
        foreach ($this->names as $name) $this->setEnv($name, null);
        $build = tempnam(sys_get_temp_dir(), 'build-commit-');
        $deployed = tempnam(sys_get_temp_dir(), 'deployed-commit-');
        try {
            file_put_contents($build, 'not-a-sha');
            file_put_contents($deployed, "ABCDEF1234567\n");
            $this->setEnv('BUILD_COMMIT_FILE', $build);
            $this->setEnv('DEPLOYED_COMMIT_FILE', $deployed);
            $config = require config_path('quality.php');
            $this->assertSame('abcdef1234567', $config['deployed_commit'],
                'release stamp is used when no runtime/build-arg value exists');

            // A valid build-arg stamp still wins over the release stamp.
            file_put_contents($build, '1234567abcdef');
            $config = require config_path('quality.php');
            $this->assertSame('1234567abcdef', $config['deployed_commit']);

            // Invalid release stamp: null, never a guess.
            file_put_contents($build, '');
            file_put_contents($deployed, 'release');
            $config = require config_path('quality.php');
            $this->assertNull($config['deployed_commit']);
        } finally {
            @unlink($build);
            @unlink($deployed);
        }
    }

    public function test_release_workflow_and_entrypoint_are_wired(): void
    {
        $workflow = file_get_contents(base_path('../.github/workflows/release.yml'));
        $this->assertStringContainsString('scripts/promote-release.sh', $workflow);
        $this->assertStringContainsString('fetch-depth: 0', $workflow);
        $entrypoint = file_get_contents(base_path('docker/entrypoint.sh'));
        $this->assertStringContainsString('.deployed-commit', $entrypoint);
        $this->assertLessThan(strpos($entrypoint, 'php artisan config:cache'),
            strpos($entrypoint, '.deployed-commit'),
            'release stamp is exported before config is cached');
        // The stamp is gitignored on master so it cannot go stale there;
        // the promotion script force-adds it on release only.
        $this->assertStringContainsString('/.deployed-commit',
            file_get_contents(base_path('.gitignore')));
        $this->assertStringContainsString('git add -f',
            file_get_contents(base_path('../scripts/promote-release.sh')));
    }
}

<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * 26 Dec 2026 substitute-proof slice. PostgreSQL cannot run on the
 * dev VM (no Docker, no postgres binaries, static PHP has no
 * pdo_pgsql), so the proof is the CI backend-postgres job: this
 * test pins that the job really runs the full suite (including
 * BookingConcurrencyTest) against a health-checked PostgreSQL
 * service, fails loudly if the driver is not pgsql, and is not
 * allowed to fail silently. It does not prove a green CI run.
 * Also pins the screen-reader markup fixes and 44px touch targets
 * found by scripts/a11y-markup-audit.py and the device-emulation
 * e2e rerun. No screen reader or physical device was used.
 */
class PostgresProofA11yTest extends TestCase
{
    public function test_ci_postgres_job_runs_full_suite_on_real_postgres(): void
    {
        $workflow = file_get_contents(base_path('../.github/workflows/tests.yml'));
        $job = substr($workflow, strpos($workflow, 'backend-postgres:'));

        // Version match with production: Aiven runs PostgreSQL 18
        // and the app image ships the 18 client, so CI must run the
        // 18 service and install the 18 client on the runner
        // (pg_dump refuses a server newer than itself).
        $this->assertStringContainsString('image: postgres:18', $job);
        $this->assertStringContainsString('postgresql-client-18', $job);
        $this->assertStringContainsString("pg_dump --version | grep -q ' 18\\.'", $job);
        $this->assertStringContainsString('pg_isready', $job);
        $this->assertStringContainsString('pdo_pgsql', $job);
        $this->assertStringContainsString('DB_CONNECTION: pgsql', $job);
        // Fail loudly if phpunit.xml ever forces SQLite back.
        $this->assertStringContainsString('grep -qx pgsql db-driver.txt', $job);
        $this->assertStringContainsString('set -o pipefail', $job);
        // Full suite, no filter/exclude: BookingConcurrencyTest is
        // in tests/Feature, which phpunit.xml includes wholesale.
        $this->assertStringContainsString(
            'vendor/bin/phpunit --log-junit=junit-postgres.xml', $job);
        $this->assertStringNotContainsString('--filter', $job);
        $this->assertStringNotContainsString('continue-on-error', $job);

        $phpunit = file_get_contents(base_path('phpunit.xml'));
        $this->assertStringContainsString('<directory suffix="Test.php">./tests/Feature</directory>', $phpunit);
        // DB env must stay non-forced so the CI pgsql env wins; a
        // forced sqlite here would silently void the Postgres job.
        $this->assertStringNotContainsString(
            '<env name="DB_CONNECTION" value="sqlite" force="true"/>', $phpunit);
        $this->assertFileExists(base_path('tests/Feature/BookingConcurrencyTest.php'));

        // The backup restore proof rides on this job: the drill test
        // must keep restoring the pg_dump into a scratch database
        // with psql (not just checking the dump's structure), and
        // must fail rather than skip when it cannot.
        $drill = file_get_contents(base_path('tests/Feature/BackupRestoreDrillTest.php'));
        $this->assertStringContainsString('restorePostgresDumpIntoScratchDatabase', $drill);
        $this->assertStringContainsString("'psql', '-v', 'ON_ERROR_STOP=1'", $drill);
        $this->assertStringContainsString('CREATE DATABASE', $drill);
        $this->assertStringContainsString('DROP DATABASE IF EXISTS', $drill);
        // transaction_timeout exists only on PostgreSQL 17+: the
        // drill must pin it to 0 on 17+ and strip the dump header
        // line below 17, or a PG18 dump cannot restore on PG16.
        $this->assertStringContainsString('preparePostgresRestoreSql', $drill);
        $this->assertStringContainsString('-c transaction_timeout=0', $drill);
    }

    public function test_school_partner_controls_have_accessible_names(): void
    {
        $view = file_get_contents(resource_path('views/school/partner.blade.php'));
        // Placeholder-only input and unlabelled select announced as
        // unnamed controls; gallery video had no name at all.
        $this->assertStringContainsString(
            'aria-label="{{ __(\'Reason for declining (optional)\') }}"', $view);
        $this->assertStringContainsString(
            '<select name="share_progress" aria-label="{{ __(\'Learning progress privacy\') }}">', $view);
        $this->assertStringContainsString(
            'aria-label="{{ __(\'School gallery video\') }}"', $view);

        $carousel = file_get_contents(resource_path('views/learner/school-carousel.blade.php'));
        $this->assertStringContainsString(
            'aria-label="{{ __(\'School gallery video\') }}"', $carousel);
    }

    public function test_admin_empty_states_do_not_skip_heading_levels(): void
    {
        foreach ([
            'views/admin/audit-logs/index.blade.php',
            'views/admin/crud/notices/trash.blade.php',
            'views/admin/crud/questions/trash.blade.php',
        ] as $path) {
            $view = file_get_contents(resource_path($path));
            $this->assertStringNotContainsString('<h4>', $view, $path);
            $this->assertStringContainsString('<h3 class="h4">', $view, $path);
        }
    }

    public function test_practice_and_flashcard_links_meet_44px_touch_target(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));
        $coarse = substr($css, strpos($css, '@media (pointer:coarse)'));
        // Found by the 26 Dec emulation rerun with seeded sample
        // questions: report links were 20px, Shuffle badge 26px.
        $this->assertStringContainsString(
            '.report-link{display:inline-flex;align-items:center;min-height:44px}', $coarse);
        $this->assertStringContainsString(
            'a.badge{display:inline-flex;align-items:center;min-height:44px}', $coarse);
    }
}

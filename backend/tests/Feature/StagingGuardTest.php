<?php
namespace Tests\Feature;
use Tests\TestCase;
class StagingGuardTest extends TestCase {
    public function test_staging_forces_simulated_payments(): void {
        // Config files read APP_ENV directly, so re-require them with
        // staging + live flags set, as a copied production env would.
        // Save and restore every value: unsetting APP_ENV instead of
        // restoring 'testing' left later tests outside the testing
        // environment, so CSRF checks stopped being bypassed and
        // unrelated POST tests failed with 419s.
        $vars = [
            'APP_ENV' => 'staging',
            'PREMIUM_PAYMENTS_LIVE' => 'true',
            'SCHOOL_PAYMENTS_LIVE' => 'true',
            'MANUAL_PAYMENT_ESEWA_ID' => 'real-id',
        ];
        $saved = [];
        foreach ($vars as $k => $value) {
            $saved[$k] = [getenv($k), $_ENV[$k] ?? null, $_SERVER[$k] ?? null];
            putenv("{$k}={$value}");
            $_ENV[$k] = $value;
            $_SERVER[$k] = $value;
        }
        try {
            $payments = require config_path('payments.php');
            $schools = require config_path('schools.php');
            $this->assertFalse($payments['live']);
            $this->assertTrue($payments['manual']['demo']);
            $this->assertNotSame('real-id', $payments['manual']['esewa_id']);
            $this->assertFalse($schools['payments_live']);
        } finally {
            foreach ($saved as $k => [$env, $envVar, $serverVar]) {
                if ($env === false) {
                    putenv($k);
                } else {
                    putenv("{$k}={$env}");
                }
                if ($envVar === null) {
                    unset($_ENV[$k]);
                } else {
                    $_ENV[$k] = $envVar;
                }
                if ($serverVar === null) {
                    unset($_SERVER[$k]);
                } else {
                    $_SERVER[$k] = $serverVar;
                }
            }
        }
        // APP_ENV is back to what phpunit.xml set ('testing'), not unset.
        $this->assertSame($saved['APP_ENV'][0], getenv('APP_ENV'));
        $this->assertSame($saved['APP_ENV'][1], $_ENV['APP_ENV'] ?? null);
    }
    public function test_carbon_is_patched(): void {
        $lock = json_decode(file_get_contents(base_path('composer.lock')), true);
        foreach ($lock['packages'] as $pkg) {
            if ($pkg['name'] === 'nesbot/carbon') {
                $this->assertTrue(version_compare($pkg['version'], '3.15.2', '>='),
                    'Carbon must be >= 3.15.2 (CVE-2026-140253/141398)');
                return;
            }
        }
        $this->fail('nesbot/carbon not in composer.lock');
    }
}

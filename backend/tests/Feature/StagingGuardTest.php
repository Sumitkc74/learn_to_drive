<?php
namespace Tests\Feature;
use Tests\TestCase;
class StagingGuardTest extends TestCase {
    public function test_staging_forces_simulated_payments(): void {
        // Config files read APP_ENV directly, so re-require them with
        // staging + live flags set, as a copied production env would.
        putenv('APP_ENV=staging'); $_ENV['APP_ENV']='staging'; $_SERVER['APP_ENV']='staging';
        putenv('PREMIUM_PAYMENTS_LIVE=true'); $_ENV['PREMIUM_PAYMENTS_LIVE']='true';
        putenv('SCHOOL_PAYMENTS_LIVE=true'); $_ENV['SCHOOL_PAYMENTS_LIVE']='true';
        putenv('MANUAL_PAYMENT_ESEWA_ID=real-id'); $_ENV['MANUAL_PAYMENT_ESEWA_ID']='real-id';
        try {
            $payments = require config_path('payments.php');
            $schools = require config_path('schools.php');
            $this->assertFalse($payments['live']);
            $this->assertTrue($payments['manual']['demo']);
            $this->assertNotSame('real-id', $payments['manual']['esewa_id']);
            $this->assertFalse($schools['payments_live']);
        } finally {
            foreach (['APP_ENV','PREMIUM_PAYMENTS_LIVE','SCHOOL_PAYMENTS_LIVE','MANUAL_PAYMENT_ESEWA_ID'] as $k) {
                putenv($k); unset($_ENV[$k], $_SERVER[$k]);
            }
        }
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

<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\Monitoring;
use App\Services\PremiumOffer;
use App\Services\TestMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SliceAPremiumMetricsMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private function unconfigured(): void
    {
        config(['payments.enabled' => false, 'payments.live' => false, 'payments.amount_paisa' => 0,
            'payments.days' => 0, 'payments.lifetime' => false, 'payments.khalti_key' => null,
            'payments.esewa_code' => null, 'payments.esewa_secret' => null,
            'payments.manual.enabled' => true, 'payments.manual.demo' => true,
            'payments.manual.esewa_id' => '9806800001', 'payments.manual.khalti_id' => '9800000000',
            'payments.manual.bank_details' => 'Demo Bank — Account 0000000000']);
    }

    // Item 1: pricing/checkout/manual/demo only when actually configured.
    public function test_unconfigured_offer_shows_no_price_checkout_manual_or_demo_action(): void
    {
        $this->unconfigured();
        $offer = app(PremiumOffer::class);
        $this->assertFalse($offer->priceConfigured());
        $this->assertSame([], $offer->gateways());
        $this->assertSame([], $offer->manualMethods());
        $this->assertFalse($offer->manualDemo());
        $this->assertNull($offer->summary()['amount_paisa']);

        $this->get(route('learn.premium'))->assertOk()
            ->assertSee('Premium price is not set yet')
            ->assertSee('Premium — coming soon')
            ->assertDontSee('Create an account to request Premium')
            ->assertDontSee('Try the Premium payment demo')
            ->assertDontSee('Request a manual upgrade after signup')
            ->assertDontSee('9806800001');

        $user = User::factory()->create(['is_active' => true]);
        $this->actingAs($user)->get(route('learn.premium'))->assertOk()
            ->assertSee('Premium pricing is not available right now.')
            ->assertDontSee('Simulate a payment')
            ->assertDontSee('Pay manually')
            ->assertDontSee('Pay with')
            ->assertDontSee('Online checkout (Khalti / eSewa) is coming soon.')
            ->assertDontSee('9806800001');

        // The manual endpoint itself refuses, not just the page.
        $this->actingAs($user)->post(route('learn.payments.manual'),
            ['method' => 'esewa', 'sender_name' => 'A', 'sender' => '9800000001', 'reference' => 'X1'])
            ->assertStatus(503);
    }

    public function test_price_without_period_and_period_without_price_are_not_offers(): void
    {
        $this->unconfigured();
        config(['payments.amount_paisa' => 50000]); // no lifetime, no days
        $this->assertFalse(app(PremiumOffer::class)->priceConfigured());
        $this->get(route('learn.premium'))->assertDontSee('Rs 500.00');

        config(['payments.amount_paisa' => 0, 'payments.lifetime' => true]);
        $this->assertFalse(app(PremiumOffer::class)->priceConfigured());
        $this->get(route('learn.premium'))->assertDontSee('Lifetime access');
    }

    public function test_demo_manual_only_when_priced_and_real_manual_and_checkout_are_distinct(): void
    {
        $this->unconfigured();
        config(['payments.amount_paisa' => 50000, 'payments.lifetime' => true]);
        $offer = app(PremiumOffer::class);
        $this->assertTrue($offer->manualDemo());
        $this->assertFalse($offer->manualReal());
        $this->get(route('learn.premium'))->assertSee('Try the Premium payment demo after signup.');

        config(['payments.manual.demo' => false]);
        $this->assertTrue(app(PremiumOffer::class)->manualReal());
        $this->get(route('learn.premium'))
            ->assertSee('Contact the admin for Premium access after signup. Online eSewa/Khalti payment is coming soon; the admin handles payment for now.')
            ->assertDontSee('Try the Premium payment demo');

        // No receiving method configured: no manual action at all.
        config(['payments.manual.esewa_id' => null, 'payments.manual.khalti_id' => null,
            'payments.manual.bank_details' => null]);
        $this->assertFalse(app(PremiumOffer::class)->manualAvailable());
        $this->get(route('learn.premium'))->assertDontSee('Request a manual upgrade after signup');

        // Gateway ready: checkout messaging replaces manual/coming-soon.
        config(['payments.enabled' => true, 'payments.khalti_key' => 'test-key']);
        $this->assertSame(['khalti'], app(PremiumOffer::class)->gateways());
        $this->get(route('learn.premium'))
            ->assertSee('Online checkout is available after signup.')
            ->assertDontSee('Online checkout is coming soon');
    }

    public function test_catalog_api_premium_summary_is_null_when_unconfigured(): void
    {
        $this->unconfigured();
        $this->getJson('/api/learner/catalog')->assertOk()
            ->assertJsonPath('data.premium.pricing_configured', false)
            ->assertJsonPath('data.premium.amount_paisa', null)
            ->assertJsonPath('data.premium.checkout_gateways', [])
            ->assertJsonPath('data.premium.manual_available', false);

        config(['payments.amount_paisa' => 50000, 'payments.lifetime' => true]);
        $this->getJson('/api/learner/catalog')->assertOk()
            ->assertJsonPath('data.premium.pricing_configured', true)
            ->assertJsonPath('data.premium.amount_paisa', 50000)
            ->assertJsonPath('data.premium.manual_demo', true);
    }

    // Item 14: generated metrics file, labelled dated fallback.
    public function test_demo_page_publishes_metrics_from_generated_file(): void
    {
        $path = storage_path('app/test-metrics-generated.json');
        file_put_contents($path, json_encode(['generated_at' => '2026-12-24', 'source' => 'CI',
            'ci' => ['status' => 'success',
                'commit_sha' => '0123456789abcdef0123456789abcdef01234567',
                'run_url' => 'https://github.com/Sumitkc74/learn_to_drive/actions/runs/12345'],
            'tests' => ['total' => 1300, 'passed' => 1299, 'failed' => 0, 'skipped' => 1],
            'coverage' => ['line_percent' => 90.5, 'lines_covered' => 9000, 'lines_total' => 9945]]));
        config(['quality.test_metrics_path' => $path]);
        try {
            $metrics = app(TestMetrics::class)->current();
            $this->assertFalse($metrics['is_fallback']);
            $this->assertSame('success', $metrics['ci']['status']);
            $this->assertSame('0123456789abcdef0123456789abcdef01234567', $metrics['ci']['commit_sha']);
            $this->get(route('learn.demo'))->assertOk()
                ->assertSee('1,300')->assertSee('90.50%')
                ->assertSee('Test and coverage figures published by CI on')
                ->assertSee('CI run passed for commit 0123456.')
                ->assertSee('https://github.com/Sumitkc74/learn_to_drive/actions/runs/12345')
                ->assertSee('View the CI run')
                ->assertDontSee('dated snapshot');

            // Bogus CI provenance is dropped field by field, never
            // displayed: unknown status, non-SHA hash, non-GitHub URL.
            file_put_contents($path, json_encode(['generated_at' => '2026-12-24', 'source' => 'CI',
                'ci' => ['status' => 'green', 'commit_sha' => 'not-a-sha',
                    'run_url' => 'https://example.com/actions/runs/1'],
                'tests' => ['total' => 1300, 'passed' => 1299, 'failed' => 0, 'skipped' => 1],
                'coverage' => ['line_percent' => 90.5, 'lines_covered' => 9000, 'lines_total' => 9945]]));
            $this->assertSame(['status' => null, 'commit_sha' => null, 'run_url' => null],
                app(TestMetrics::class)->current()['ci']);
            $this->get(route('learn.demo'))->assertOk()
                ->assertDontSee('CI run passed')
                ->assertDontSee('View the CI run')
                ->assertDontSee('example.com');
        } finally {
            @unlink($path);
        }
    }

    // Tested vs deployed commit are shown separately; the deployed
    // commit comes only from APP_DEPLOYED_COMMIT config and is
    // "not recorded" when unset or invalid, never the tested commit.
    public function test_demo_page_shows_tested_and_deployed_commits_separately(): void
    {
        $path = storage_path('app/test-metrics-commits.json');
        file_put_contents($path, json_encode(['generated_at' => '2026-12-30', 'source' => 'CI',
            'ci' => ['status' => 'success',
                'commit_sha' => 'adc29b636a343aa48e45020990b05e714ba35ea0',
                'run_url' => 'https://github.com/Sumitkc74/learn_to_drive/actions/runs/52661903068'],
            'tests' => ['total' => 1419, 'passed' => 1412, 'failed' => 0, 'skipped' => 7],
            'coverage' => ['line_percent' => 90.53, 'lines_covered' => 11069, 'lines_total' => 12227]]));
        config(['quality.test_metrics_path' => $path]);
        try {
            config(['quality.deployed_commit' => null]);
            $metrics = app(TestMetrics::class)->current();
            $this->assertSame('adc29b636a343aa48e45020990b05e714ba35ea0', $metrics['tested_commit']);
            $this->assertNull($metrics['deployed_commit']);
            $this->get(route('learn.demo'))->assertOk()
                ->assertSee('Tested commit: adc29b6.')
                ->assertSee('Deployed commit: not recorded.');

            config(['quality.deployed_commit' => '6A5CEBE1234567890abcdef1234567890abcdef1']);
            $this->assertSame('6a5cebe1234567890abcdef1234567890abcdef1',
                app(TestMetrics::class)->current()['deployed_commit']);
            $this->get(route('learn.demo'))->assertOk()
                ->assertSee('Tested commit: adc29b6.')
                ->assertSee('Deployed commit: 6a5cebe.');

            // A branch name / placeholder is not a commit: dropped.
            config(['quality.deployed_commit' => 'master']);
            $this->assertNull(app(TestMetrics::class)->current()['deployed_commit']);
            $this->get(route('learn.demo'))->assertOk()
                ->assertSee('Deployed commit: not recorded.');
        } finally {
            @unlink($path);
        }
    }

    public function test_demo_page_labels_dated_snapshot_fallback(): void
    {
        // The committed file is the single source: a dated snapshot
        // until CI overwrites it with source "CI", labelled either way.
        $metrics = app(TestMetrics::class)->current();
        $this->assertNotNull($metrics['tests']['total']);
        $this->assertSame($metrics['source'] === 'dated snapshot', $metrics['is_fallback']);
        $this->get(route('learn.demo'))->assertOk()
            ->assertSee(number_format($metrics['tests']['total']))
            ->assertSee($metrics['is_fallback'] ? 'dated snapshot' : 'published by CI');

        // No second copy may drift from it.
        $this->assertFileDoesNotExist(base_path('../.github/test-metrics.json'));

        // Missing/invalid file: figures are unpublished, never a
        // hard-coded stale copy from code.
        config(['quality.test_metrics_path' => storage_path('app/no-such-metrics.json')]);
        $missing = app(TestMetrics::class)->current();
        $this->assertTrue($missing['is_fallback']);
        $this->assertNull($missing['tests']['total']);
        $this->assertNull($missing['coverage']['line_percent']);
        $this->get(route('learn.demo'))->assertOk()
            ->assertSee('not published yet');

        $path = storage_path('app/test-metrics-invalid.json');
        file_put_contents($path, '{"tests":{"total":"many"}}');
        config(['quality.test_metrics_path' => $path]);
        try {
            $this->assertNull(app(TestMetrics::class)->current()['tests']['total']);
        } finally {
            @unlink($path);
        }
    }

    public function test_metrics_writer_script_parses_junit_and_clover(): void
    {
        $dir = storage_path('app/test-metrics-script');
        @mkdir($dir, 0777, true);
        file_put_contents($dir.'/junit.xml', '<?xml version="1.0"?><testsuites><testsuite tests="10" failures="0" errors="0" skipped="1"></testsuite></testsuites>');
        file_put_contents($dir.'/coverage.xml', '<?xml version="1.0"?><coverage><project><metrics statements="200" coveredstatements="180"/></project></coverage>');
        $output = $dir.'/out.json';
        $writer = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/write-test-metrics.php'))
            .' '.escapeshellarg($dir.'/junit.xml').' '.escapeshellarg($dir.'/coverage.xml')
            .' '.escapeshellarg($output).' 2>&1';
        // Outside GitHub Actions the ci fields stay null (the env is
        // cleared explicitly: this test itself runs in CI, where the
        // writer would otherwise inherit the real GITHUB_* values).
        exec('GITHUB_ACTIONS= GITHUB_SHA= GITHUB_RUN_ID= GITHUB_REPOSITORY= GITHUB_SERVER_URL= '
            .$writer, $lines, $code);
        $this->assertSame(0, $code, implode("\n", $lines));
        $data = json_decode(file_get_contents($output), true);
        $this->assertSame(['total' => 10, 'passed' => 9, 'failed' => 0, 'skipped' => 1], $data['tests']);
        $this->assertEqualsWithDelta(90.0, $data['coverage']['line_percent'], 0.001);
        $this->assertSame('CI', $data['source']);
        $this->assertSame(['status' => null, 'commit_sha' => null, 'run_url' => null], $data['ci']);

        // In GitHub Actions the writer records the run that measured
        // the figures: status, measured commit and run link.
        exec('GITHUB_ACTIONS=true GITHUB_SHA=0123456789abcdef0123456789abcdef01234567'
            .' GITHUB_RUN_ID=12345 GITHUB_REPOSITORY=Sumitkc74/learn_to_drive'
            .' GITHUB_SERVER_URL=https://github.com '.$writer, $ciLines, $ciCode);
        $this->assertSame(0, $ciCode, implode("\n", $ciLines));
        $data = json_decode(file_get_contents($output), true);
        $this->assertSame(['status' => 'success',
            'commit_sha' => '0123456789abcdef0123456789abcdef01234567',
            'run_url' => 'https://github.com/Sumitkc74/learn_to_drive/actions/runs/12345'], $data['ci']);

        // A red run must publish nothing: non-zero exit, output untouched.
        file_put_contents($dir.'/junit.xml', '<?xml version="1.0"?><testsuites><testsuite tests="10" failures="1" errors="0" skipped="1"></testsuite></testsuites>');
        exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/write-test-metrics.php'))
            .' '.escapeshellarg($dir.'/junit.xml').' '.escapeshellarg($dir.'/coverage.xml')
            .' '.escapeshellarg($output).' 2>&1', $redLines, $redCode);
        $this->assertNotSame(0, $redCode);
        $this->assertSame($data, json_decode(file_get_contents($output), true));
        foreach (glob($dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }

    // Item 15: changelog latest question corrections + demo isolation.
    public function test_changelog_lists_question_corrections_and_demo_isolation(): void
    {
        $this->get(route('learn.changelog'))->assertOk()
            ->assertSee('Question corrections')
            ->assertSee('1,116 published questions')
            ->assertSee('17 previously malformed questions')
            ->assertSee('Demo isolation')
            ->assertSee('isolated demo account')
            ->assertSee('demo admin is read-only');
        $ne = json_decode(file_get_contents(lang_path('ne.json')), true);
        foreach (array_keys($ne) as $key) {
            if (str_starts_with($key, 'Question corrections') || str_starts_with($key, 'Demo isolation')) {
                $this->assertNotSame($key, $ne[$key]);
            }
        }
    }

    // Item 17: structured channels, sanitization, admin health page.
    public function test_monitoring_channels_exist_and_sanitize_secrets(): void
    {
        foreach (['errors', 'jobs', 'external'] as $channel) {
            $this->assertSame('daily', config("logging.channels.{$channel}.driver"));
            $this->assertSame(\Monolog\Formatter\JsonFormatter::class, config("logging.channels.{$channel}.formatter"));
        }
        $clean = app(Monitoring::class)->sanitize([
            'service' => 'khalti', 'api_key' => 'should-not-log', 'password' => 'nope',
            'nested' => ['token' => 'nope', 'operation' => 'verify'],
            'message' => str_repeat('x', 900),
        ]);
        $this->assertArrayNotHasKey('api_key', $clean);
        $this->assertArrayNotHasKey('password', $clean);
        $this->assertSame(['operation' => 'verify'], $clean['nested']);
        $this->assertSame(500, mb_strlen($clean['message']));
    }

    public function test_monitoring_writes_and_reads_back_structured_entries(): void
    {
        $dir = storage_path('app/monitoring-test');
        @mkdir($dir, 0777, true);
        foreach (['errors', 'jobs', 'external'] as $channel) {
            config(["logging.channels.{$channel}.path" => $dir.'/'.$channel.'.log',
                "logging.channels.{$channel}.driver" => 'single']);
        }
        app()->forgetInstance('log');
        $monitoring = app(Monitoring::class);
        $monitoring->externalFailure('khalti', 'premium_verify', new \RuntimeException('Lookup failed'), ['api_key' => 'secret-value']);
        $monitoring->jobFailed('App\\Jobs\\Example', 'database', 'default', new \RuntimeException('Boom'));
        $monitoring->error(new \RuntimeException('Unhandled thing'));

        $external = $monitoring->recent('external');
        $this->assertSame('khalti', $external[0]['context']['service']);
        $this->assertSame('premium_verify', $external[0]['context']['operation']);
        $this->assertStringNotContainsString('secret-value', file_get_contents($dir.'/external.log'));
        $this->assertSame('App\\Jobs\\Example', $monitoring->recent('jobs')[0]['context']['job']);
        $this->assertSame('Unhandled thing', $monitoring->recent('errors')[0]['context']['message']);
        foreach (glob($dir.'/*') as $file) {
            unlink($file);
        }
        rmdir($dir);
    }

    public function test_admin_health_page_shows_failed_jobs_and_no_secrets(): void
    {
        config(['pdf-translation.gemini_key' => 'gemini-secret-value-123',
            'payments.khalti_key' => 'khalti-secret-value-456']);
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\CheckSourceRevision']),
            'exception' => "RuntimeException: Source check failed\n#0 /secret/path.php(1)",
            'failed_at' => now(),
        ]);

        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->get(route('admin.health'))->assertForbidden();

        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->get(route('admin.health'))->assertOk()
            ->assertSee('Health')
            ->assertSee('Failed jobs')
            ->assertSee('App\\Jobs\\CheckSourceRevision')
            ->assertSee('Source check failed')
            ->assertSee('External services')
            ->assertSee('Gemini (study chat / translation)')
            ->assertDontSee('gemini-secret-value-123')
            ->assertDontSee('khalti-secret-value-456')
            ->assertDontSee('/secret/path.php');
    }
}

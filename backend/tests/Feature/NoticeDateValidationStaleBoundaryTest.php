<?php

namespace Tests\Feature;

use App\Models\{GovernmentNoticeImport, Notice};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Artisan, DB};
use Tests\TestCase;

/**
 * Item 8 gap: the exact 7-day stale boundary and the never-synced
 * state (NoticeFreshnessFiltersSchoolSourceReportTest already
 * covers 2 days fresh / 8 days stale). Item 9: the read-only
 * notices:validate-dates report — future/missing/inconsistent
 * dates are reported, never invented or backfilled.
 */
class NoticeDateValidationStaleBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function notice(array $attributes = []): Notice
    {
        return Notice::create($attributes + [
            'title' => 'Licence notice', 'description' => 'Details',
            'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण',
            'status' => 'Published', 'publish_at' => now()->subDay(),
        ]);
    }

    private function syncRun(string $status, $finishedAt): void
    {
        DB::table('content_source_runs')->insert([
            'source' => 'government-notices', 'status' => $status,
            'added' => 0, 'known' => 0,
            'started_at' => $finishedAt, 'finished_at' => $finishedAt,
        ]);
    }

    public function test_exactly_seven_days_since_success_is_not_stale_but_a_minute_more_is(): void
    {
        $this->travelTo(now()->startOfMinute());
        $this->notice();
        $this->syncRun('Success', now()->subDays(7));

        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertViewHas('noticeStale', false)
            ->assertDontSee('may be out of date');

        DB::table('content_source_runs')->update(['finished_at' => now()->subDays(7)->subMinute()]);
        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertViewHas('noticeStale', true)
            ->assertSee('These notices may be out of date.');
    }

    public function test_never_synced_or_only_failed_checks_warn_as_stale(): void
    {
        $this->notice();

        // No run at all: last synced is honestly unknown, not faked.
        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertViewHas('lastSynced', null)
            ->assertViewHas('noticeStale', true)
            ->assertSee('These notices may be out of date.');

        // A failed check does not make the notices fresh.
        $this->syncRun('Failed', now());
        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertViewHas('lastSynced', null)
            ->assertViewHas('noticeStale', true);
    }

    private function import(array $attributes = []): GovernmentNoticeImport
    {
        return GovernmentNoticeImport::create($attributes + [
            'source_name' => 'Department of Transport Management, Nepal',
            'source_url' => 'https://dotm.gov.np/notice/1', 'source_domain' => 'dotm.gov.np',
            'title' => 'Imported notice', 'content_hash' => uniqid('hash-'),
            'status' => 'Approved', 'fetched_at' => now()->subDays(3),
            'source_published_at' => now()->subDays(30),
        ]);
    }

    public function test_validate_dates_passes_clean_notices(): void
    {
        $this->notice();
        $import = $this->import();
        $this->notice(['government_notice_import_id' => $import->id,
            'publish_at' => $import->source_published_at]);

        $this->assertSame(0, Artisan::call('notices:validate-dates'));
        $this->assertStringContainsString('Notice date validation passed.', Artisan::output());
        $this->assertSame(0, Artisan::call('notices:validate-dates', ['--strict' => true]));
    }

    public function test_validate_dates_reports_impossible_dates_as_errors(): void
    {
        // Original date in the future (and therefore after the fetch).
        $future = $this->import(['source_published_at' => now()->addDays(10)]);
        $this->notice(['government_notice_import_id' => $future->id]);
        // Expiry at/before publication.
        $this->notice(['publish_at' => now()->subDays(2), 'expires_at' => now()->subDays(2)]);

        $this->assertSame(1, Artisan::call('notices:validate-dates', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);
        $this->assertFalse($report['ok']);
        $types = array_column($report['errors'], 'type');
        $this->assertContains('future_original_date', $types);
        $this->assertContains('original_after_import', $types);
        $this->assertContains('expiry_not_after_publish', $types);
    }

    public function test_validate_dates_warns_on_missing_and_future_dates_without_inventing_any(): void
    {
        // Published with no publish date (legacy row; bypass the
        // model's auto-stamp the way such a row would already exist).
        $missing = $this->notice();
        $missing->forceFill(['publish_at' => null])->saveQuietly();
        // Scheduled: future publish date is legitimate but flagged.
        $scheduled = $this->notice(['publish_at' => now()->addDays(5)]);
        // Imported with no recorded original date.
        $import = $this->import(['source_published_at' => null]);
        $imported = $this->notice(['government_notice_import_id' => $import->id]);

        // Warnings alone pass; --strict fails.
        $this->assertSame(0, Artisan::call('notices:validate-dates', ['--json' => true]));
        $report = json_decode(Artisan::output(), true);
        $this->assertSame([], $report['errors']);
        $types = array_column($report['warnings'], 'type');
        $this->assertContains('missing_publish_date', $types);
        $this->assertContains('future_publish_date', $types);
        $this->assertContains('missing_original_date', $types);
        $this->assertSame(1, Artisan::call('notices:validate-dates', ['--strict' => true]));

        // Read-only: nothing was backfilled or "corrected".
        $this->assertNull($missing->fresh()->publish_at);
        $this->assertTrue($scheduled->fresh()->publish_at->equalTo($scheduled->publish_at));
        $this->assertNull($import->fresh()->source_published_at);
        $this->assertNotNull($imported->fresh());
    }
}

<?php

namespace Tests\Feature;

use App\Models\GovernmentNoticeImport;
use App\Models\Notice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * An imported notice with no recorded original publication date must
 * say the date is unknown: its import, site-publish and created dates
 * are never shown as a guessed publication date. An admin-written
 * announcement shows its own publish date, labelled as announcement.
 */
class NoticeOriginalDateUnknownTest extends TestCase
{
    use RefreshDatabase;

    private function import(?Carbon $sourcePublishedAt, ?Carbon $fetchedAt = null): GovernmentNoticeImport
    {
        return GovernmentNoticeImport::create([
            'source_name' => 'Department of Transport Management, Nepal',
            'source_url' => 'https://dotm.gov.np/notice/'.uniqid(),
            'source_domain' => 'dotm.gov.np',
            'title' => 'Imported notice',
            'content_hash' => hash('sha256', uniqid()),
            'status' => 'Approved',
            'fetched_at' => $fetchedAt ?? now(),
            'source_published_at' => $sourcePublishedAt,
        ]);
    }

    private function notice(array $overrides = []): Notice
    {
        return Notice::create(array_merge([
            'title' => 'Licence notice',
            'description' => 'Details',
            'nepaliTitle' => 'सूचना',
            'nepaliDescription' => 'विवरण',
            'status' => 'Published',
        ], $overrides));
    }

    private function unknownImported(array $overrides = []): Notice
    {
        $import = $this->import(null, Carbon::parse('2026-11-20', 'Asia/Kathmandu')->utc());

        return $this->notice(array_merge([
            'title' => 'Imported exam notice',
            'government_notice_import_id' => $import->id,
            'source_name' => $import->source_name,
            // Site-publish date differs from both import and original.
            'publish_at' => Carbon::parse('2026-11-25', 'Asia/Kathmandu')->utc(),
        ], $overrides));
    }

    public function test_unknown_original_date_is_labelled_unknown_in_list_and_detail(): void
    {
        $notice = $this->unknownImported();

        $this->assertNull($notice->fresh()->displayDate());
        $this->assertTrue($notice->hasUnknownOriginalDate());

        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertSee('Original publication date unknown')
            ->assertSee('Imported to Learn to Drive on 20 Nov 2026')
            ->assertDontSee('Published · 25 Nov 2026')
            ->assertDontSee('Originally published · 25 Nov 2026')
            ->assertDontSee('25 Nov 2026');

        $this->get(route('learn.detail', ['notice', $notice->id]))->assertOk()
            ->assertSee('Original publication date unknown')
            ->assertSee('Imported to Learn to Drive')
            ->assertDontSee('25 Nov 2026');
    }

    public function test_known_original_date_is_the_display_date_not_import_or_publish(): void
    {
        $import = $this->import(
            Carbon::parse('2026-05-15', 'Asia/Kathmandu')->utc(),
            Carbon::parse('2026-11-20', 'Asia/Kathmandu')->utc());
        $notice = $this->notice([
            'government_notice_import_id' => $import->id,
            'publish_at' => Carbon::parse('2026-11-25', 'Asia/Kathmandu')->utc(),
        ]);

        $this->assertSame('2026-05-15', $notice->fresh()->displayDate()->timezone('Asia/Kathmandu')->format('Y-m-d'));
        $this->assertFalse($notice->hasUnknownOriginalDate());

        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertSee('Originally published · 15 May 2026')
            ->assertDontSee('Original publication date unknown');
    }

    public function test_announcement_shows_its_own_publish_date_labelled_announcement(): void
    {
        $notice = $this->notice([
            'title' => 'New practice mode',
            'publish_at' => Carbon::parse('2026-11-25', 'Asia/Kathmandu')->utc(),
        ]);

        $this->assertTrue($notice->isAnnouncement());
        $this->assertSame('2026-11-25', $notice->displayDate()->timezone('Asia/Kathmandu')->format('Y-m-d'));

        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertSee('Announcement published · 25 Nov 2026')
            ->assertSee('Announcement published on 25 Nov 2026')
            ->assertDontSee('Original publication date unknown');

        $this->get(route('learn.detail', ['notice', $notice->id]))->assertOk()
            ->assertSee('Announcement published')
            ->assertSee('25 Nov 2026');
    }

    public function test_unknown_sorts_last_and_is_excluded_from_published_period_filter(): void
    {
        $unknown = $this->unknownImported(['publish_at' => now()]);
        $announcement = $this->notice(['title' => 'Announcement today', 'publish_at' => now()]);
        $knownImport = $this->import(now()->subDays(60));
        $known = $this->notice(['title' => 'Known old original',
            'government_notice_import_id' => $knownImport->id, 'publish_at' => now()]);

        $ids = $this->get(route('learn.library', 'notice'))->assertOk()
            ->viewData('items')->pluck('id')->all();
        $this->assertSame([$announcement->id, $known->id, $unknown->id], $ids);

        $recentIds = $this->get(route('learn.library', ['type' => 'notice', 'period' => '30d']))
            ->assertOk()->viewData('items')->pluck('id')->all();
        $this->assertSame([$announcement->id], $recentIds);
    }

    public function test_guest_bell_labels_unknown_date_instead_of_publish_date(): void
    {
        $this->unknownImported();

        $this->get(route('learn.home'))->assertOk()
            ->assertSee('Imported exam notice')
            ->assertSee('Original publication date unknown')
            ->assertDontSee('25 Nov 2026');
    }

    public function test_apis_report_unknown_without_guessing_a_display_date(): void
    {
        $unknown = $this->unknownImported();
        $announcement = $this->notice(['title' => 'Announcement today', 'publish_at' => now()]);

        $notices = collect($this->getJson('/api/notice')->assertOk()->json('data.notices'))
            ->keyBy('title');
        $this->assertNull($notices['Imported exam notice']['original_published_at']);
        $this->assertNull($notices['Imported exam notice']['display_date']);
        $this->assertTrue($notices['Imported exam notice']['original_date_unknown']);
        $this->assertFalse($notices['Imported exam notice']['is_announcement']);
        $this->assertNotNull($notices['Announcement today']['display_date']);
        $this->assertTrue($notices['Announcement today']['is_announcement']);
        $this->assertFalse($notices['Announcement today']['original_date_unknown']);

        $this->getJson('/api/learner/library/notice/'.$unknown->id)->assertOk()
            ->assertJsonPath('data.display_date', null)
            ->assertJsonPath('data.original_published_at', null)
            ->assertJsonPath('data.original_date_unknown', true)
            ->assertJsonPath('data.is_announcement', false);
        $this->getJson('/api/learner/library/notice/'.$announcement->id)->assertOk()
            ->assertJsonPath('data.is_announcement', true)
            ->assertJsonPath('data.original_date_unknown', false);
    }

    public function test_offline_pack_reports_unknown_without_guessing_a_published_date(): void
    {
        $this->unknownImported();
        $this->notice(['title' => 'Announcement today', 'publish_at' => now()]);

        $notices = collect($this->get(route('learn.offline-pack.json'))->assertOk()->json('notices'))
            ->keyBy('title');
        $this->assertNull($notices['Imported exam notice']['published_at']);
        $this->assertNull($notices['Imported exam notice']['original_published_at']);
        $this->assertTrue($notices['Imported exam notice']['original_date_unknown']);
        $this->assertNotNull($notices['Announcement today']['published_at']);
        $this->assertTrue($notices['Announcement today']['is_announcement']);

        $this->get(route('learn.offline-pack'))->assertOk()
            ->assertSee('Original publication date unknown', false)
            ->assertSee('Announcement published:', false);
    }

    public function test_unknown_label_is_translated_to_nepali(): void
    {
        $this->unknownImported();

        $this->withSession(['learner_locale' => 'ne'])
            ->get(route('learn.library', 'notice'))->assertOk()
            ->assertSee('मूल प्रकाशन मिति थाहा छैन');
    }
}

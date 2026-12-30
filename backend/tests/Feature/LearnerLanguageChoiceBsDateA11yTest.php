<?php

namespace Tests\Feature;

use App\Models\GovernmentNoticeImport;
use App\Models\Notice;
use App\Models\TrafficSign;
use App\Services\DotmNoticeImporter;
use App\Support\NepaliDate;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * First-visit language choice, BS dates beside AD on notices, and the
 * accessibility basics around them (skip-link target, closed auth
 * dialogs inert, flashcard alt text that does not name the sign).
 */
class LearnerLanguageChoiceBsDateA11yTest extends TestCase
{
    use RefreshDatabase;

    public function test_bs_conversion_matches_known_pairs_both_ways(): void
    {
        // [BS y-m-d, AD Y-m-d] from the published Nepali calendar.
        $pairs = [
            [[2078, 1, 1], '2021-04-14'],
            [[2081, 1, 1], '2024-04-13'], // 366-day year starts a day early
            [[2082, 9, 8], '2025-12-23'],
            [[2083, 1, 1], '2026-04-14'],
            [[2083, 2, 1], '2026-05-15'], // recorded in the app for a DoTM notice
            [[2083, 4, 1], '2026-07-17'],
            [[2083, 6, 1], '2026-09-17'],
            [[2083, 6, 31], '2026-10-17'],
            [[2083, 9, 15], '2026-12-30'],
            [[2083, 12, 30], '2027-04-13'],
            [[2080, 2, 32], '2023-06-15'], // Jestha really has 32 days in 2080
        ];
        foreach ($pairs as [$bs, $ad]) {
            $this->assertSame($ad, NepaliDate::toAd(...$bs)?->timezone('Asia/Kathmandu')->format('Y-m-d'),
                implode('-', $bs).' BS');
            $this->assertSame(['year' => $bs[0], 'month' => $bs[1], 'day' => $bs[2]],
                NepaliDate::fromAd(Carbon::parse($ad, 'Asia/Kathmandu')), $ad.' AD');
        }

        // Invalid days and dates outside the published table are refused,
        // never guessed.
        $this->assertNull(NepaliDate::toAd(2083, 6, 32)); // Ashwin 2083 has 31 days
        $this->assertNull(NepaliDate::toAd(2083, 13, 1));
        $this->assertNull(NepaliDate::toAd(2077, 1, 1));
        $this->assertNull(NepaliDate::fromAd(Carbon::parse('2021-04-13', 'Asia/Kathmandu')));
        $this->assertSame('13 Apr 2021', NepaliDate::formatBoth(Carbon::parse('2021-04-13', 'Asia/Kathmandu'), 'en'));

        $this->assertSame('15 May 2026 · 1 Jestha 2083 BS',
            NepaliDate::formatBoth(Carbon::parse('2026-05-15', 'Asia/Kathmandu'), 'en'));
        $this->assertSame('१ जेठ २०८३ वि.सं.',
            NepaliDate::formatBs(Carbon::parse('2026-05-15', 'Asia/Kathmandu'), 'ne'));
    }

    public function test_notice_importer_bs_dates_use_the_published_month_lengths(): void
    {
        $importer = app(DotmNoticeImporter::class);
        // Ashwin/Shrawan starts were a day late under the old fixed lengths.
        $this->assertSame('2026-09-17', $importer->parseSourceDate('मिति: २०८३-०६-०१')?->timezone('Asia/Kathmandu')->format('Y-m-d'));
        $this->assertSame('2026-07-17', $importer->parseSourceDate('2083-04-01')?->timezone('Asia/Kathmandu')->format('Y-m-d'));
        $this->assertSame('2025-12-23', $importer->parseSourceDate('मिति: २०८२-०९-०८')?->timezone('Asia/Kathmandu')->format('Y-m-d'));
    }

    public function test_first_visit_shows_language_choice_and_returning_visitors_do_not_see_it(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('data-language-choice', false)
            ->assertSee('Choose your language')
            ->assertSee('आफ्नो भाषा छान्नुहोस्')
            ->assertSee('data-language-choice-dismiss', false);

        // A saved cookie (chosen or dismissed) means no banner.
        $this->withCookie('learner_locale', 'en')->get('/')
            ->assertOk()->assertDontSee('data-language-choice', false);
        $this->withCookie('learner_locale', 'ne')->get('/')
            ->assertOk()->assertDontSee('data-language-choice', false);

        // So does a language already chosen this session.
        $this->withSession(['learner_locale' => 'ne'])->get('/')
            ->assertOk()->assertDontSee('data-language-choice', false);

        // Choosing from the banner uses the existing remembered route.
        $this->post(route('learn.language'), ['locale' => 'ne', 'return_to' => '/'])
            ->assertRedirect('/')->assertCookie('learner_locale', 'ne');
        $this->get('/')->assertOk()->assertDontSee('data-language-choice', false)
            ->assertSee('lang="ne"', false);
    }

    public function test_notice_list_and_detail_show_bs_date_beside_ad(): void
    {
        $import = GovernmentNoticeImport::create([
            'source_name' => 'Department of Transport Management, Nepal',
            'source_url' => 'https://dotm.gov.np/notice/licences-ready', 'source_domain' => 'dotm.gov.np',
            'title' => 'Licences ready', 'content_hash' => 'hash-bs-dates', 'status' => 'Approved',
            'fetched_at' => Carbon::parse('2026-11-25', 'Asia/Kathmandu')->utc(),
            'source_published_at' => Carbon::parse('2026-05-15', 'Asia/Kathmandu')->utc(),
        ]);
        $notice = Notice::create([
            'title' => 'Licences ready', 'description' => 'Details',
            'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण',
            'status' => 'Published', 'government_notice_import_id' => $import->id,
            'source_name' => $import->source_name,
            'publish_at' => Carbon::parse('2026-11-25', 'Asia/Kathmandu')->utc(),
        ]);

        $this->get(route('learn.library', 'notice'))->assertOk()
            ->assertSee('15 May 2026 · 1 Jestha 2083 BS')
            ->assertSee('25 Nov 2026 · 9 Mangsir 2083 BS');
        $this->get(route('learn.detail', ['notice', $notice->id]))->assertOk()
            ->assertSee('15 May 2026 · 1 Jestha 2083 BS')
            ->assertSee('datetime="2026-05-15"', false);

        $this->withSession(['learner_locale' => 'ne'])
            ->get(route('learn.detail', ['notice', $notice->id]))->assertOk()
            ->assertSee('१ जेठ २०८३ वि.सं.');
    }

    public function test_closed_auth_dialogs_are_inert_and_skip_link_target_takes_focus(): void
    {
        $html = $this->get('/')->assertOk()
            ->assertSee('class="skip" href="#main"', false)
            ->assertSee('<main id="main" class="container" tabindex="-1">', false)
            ->getContent();
        foreach (['signin', 'signup'] as $id) {
            $this->assertMatchesRegularExpression(
                '/<dialog class="auth-dialog" id="auth-'.$id.'" aria-labelledby="title-'.$id.'" inert>/', $html);
        }

        // The dialog script removes inert only while open, traps via
        // showModal (native Esc), and returns focus to the opener.
        $js = file_get_contents(public_path('js/learner-auth.js'));
        $this->assertStringContainsString("dialog.removeAttribute('inert')", $js);
        $this->assertStringContainsString("dialog.setAttribute('inert', '')", $js);
        $this->assertStringContainsString('dialog.showModal()', $js);
        $this->assertStringContainsString('target.focus()', $js);

        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('.auth-dialog:not([open]){display:none}', $css);
        $this->assertStringContainsString(':focus-visible{outline:3px solid #a38b00', $css);
    }

    public function test_flashcard_alt_text_gives_category_without_naming_the_sign(): void
    {
        Storage::fake('public');
        $sign = TrafficSign::create(['name' => 'Petrol pump', 'nepaliSignName' => 'पेट्रोल पम्प',
            'description' => 'A filling station is nearby.', 'image' => '', 'category' => 'Information']);
        $sign->addMedia(UploadedFile::fake()->image('sign.png'))->toMediaCollection('default', 'public');

        $html = $this->get(route('learn.flashcards'))->assertOk()->getContent();
        $this->assertStringContainsString('alt="Information traffic sign to identify"', $html);
        $this->assertStringNotContainsString('alt="Petrol pump"', $html);
    }
}

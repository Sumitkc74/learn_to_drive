<?php

namespace Tests\Feature;

use App\Models\{Notice, Question};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gaps around already-shipped pieces: the guest sample questions on
 * the practice page carried no per-question Report link (the
 * signed-in attempt view and the public report form already had
 * one), the offline pack had no no-external-resource assertion,
 * learner pages had no structural a11y/mobile assertions (admin
 * pages do), and the PWA checks did not cover the apple touch
 * icon or the service worker's safety guards.
 */
class GuestReportOfflineA11yPwaTest extends TestCase
{
    use RefreshDatabase;

    private function question(string $text = 'What does a red light mean?'): Question
    {
        return Question::create(['question' => $text, 'option1' => 'Stop',
            'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn',
            'correctOption' => 'A', 'explanation' => 'Stop at the line.',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);
    }

    public function test_guest_sample_questions_each_carry_a_report_link_with_the_question_id(): void
    {
        $question = $this->question();

        $response = $this->get(route('learn.practice'))->assertOk();
        $response->assertSee('Try a few sample questions');
        $response->assertSee(route('learn.report', ['question', $question->id]), false);
        $response->assertSee('Report an issue with this question ↗');
        $this->assertSame(1, substr_count($response->getContent(), 'class="report-link"'));

        // The link opens the public form: no account needed.
        $this->get(route('learn.report', ['question', $question->id]))->assertOk()
            ->assertSee('You do not need an account to send a report.');
    }

    public function test_guest_sample_report_link_is_translated_in_nepali(): void
    {
        $question = $this->question('रातो बत्तीले के जनाउँछ?');
        $this->assertSame('ne', $question->language);

        $this->withSession(['learner_locale' => 'ne'])
            ->get(route('learn.practice'))->assertOk()
            ->assertSee(route('learn.report', ['question', $question->id]), false)
            ->assertSee('यो प्रश्नको समस्या जानकारी गराउनुहोस् ↗')
            ->assertSee('<html lang="ne">', false);
    }

    public function test_offline_pack_loads_no_external_resources(): void
    {
        $this->question();
        Notice::create(['title' => 'Licence notice', 'description' => 'Details',
            'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण',
            'link' => 'https://dotm.gov.np/notice/1', 'status' => 'Published',
            'publish_at' => now()->subDay()]);

        $html = $this->get(route('learn.offline-pack'))->assertOk()->getContent();

        // Nothing in the downloaded file may fetch from the network:
        // no external src/href, stylesheet/script links, CSS imports
        // or fetch/XHR calls. The notice source link stays inert
        // data inside the embedded JSON; it is never rendered as a
        // clickable or loadable reference.
        $this->assertDoesNotMatchRegularExpression('/\b(?:src|href)\s*=\s*["\'](?:https?:)?\/\//i', $html);
        $this->assertStringNotContainsString('<link', $html);
        $this->assertDoesNotMatchRegularExpression('/<script[^>]+\bsrc\s*=/i', $html);
        $this->assertStringNotContainsString('@import', $html);
        $this->assertDoesNotMatchRegularExpression('/\burl\(\s*["\']?(?:https?:)?\/\//i', $html);
        $this->assertStringNotContainsString('fetch(', $html);
        $this->assertStringNotContainsString('XMLHttpRequest', $html);
        $this->assertStringNotContainsString('href="https://dotm.gov.np/notice/1"', $html);

        // Embedded diagrams, when present, are data URIs only.
        $pack = $this->get(route('learn.offline-pack.json'))->assertOk()->json();
        foreach ($pack['images'] as $image) {
            $this->assertStringStartsWith('data:image/', $image);
        }

        // The standalone file is still a usable mobile page.
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('<meta name="viewport" content="width=device-width,initial-scale=1">', $html);
    }

    public function test_learner_pages_meet_structural_accessibility_and_mobile_invariants(): void
    {
        $this->question();
        Notice::create(['title' => 'Licence notice', 'description' => 'Details',
            'nepaliTitle' => 'सूचना', 'nepaliDescription' => 'विवरण',
            'status' => 'Published', 'publish_at' => now()->subDay()]);

        foreach (['/', route('learn.practice'), route('learn.library', 'notice'), route('learn.login')] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertLearnerHtml($html, $url);
        }

        // Nepali locale is declared to assistive technology too.
        $html = $this->withSession(['learner_locale' => 'ne'])->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<html lang="ne">', $html);

        // Mobile layout rules ship in the learner stylesheet.
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertMatchesRegularExpression('/@media\s*\(max-width:/', $css);
    }

    private function assertLearnerHtml(string $html, string $page): void
    {
        $this->assertMatchesRegularExpression('/<html lang="(en|ne)">/', $html, "[$page] html lang missing");
        $this->assertSame(1, substr_count($html, '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'),
            "[$page] viewport meta missing or duplicated");
        $this->assertStringContainsString('class="skip" href="#main"', $html, "[$page] skip link missing");
        $this->assertStringContainsString('<main id="main"', $html, "[$page] main landmark missing");
        // Mobile nav toggle is a real labelled disclosure control.
        $this->assertMatchesRegularExpression('/data-nav-toggle aria-controls="main-nav" aria-expanded="false" aria-label="[^"]+"/',
            $html, "[$page] nav toggle lacks aria-controls/expanded/label");

        preg_match_all('/<h([1-6])[\s>]/', $html, $headings);
        $levels = array_map('intval', $headings[1]);
        $this->assertNotEmpty($levels, "[$page] has no headings");
        $this->assertSame(1, $levels[0], "[$page] first heading is not h1");
        $this->assertCount(1, array_filter($levels, fn ($level) => $level === 1), "[$page] must have exactly one h1");

        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        $duplicates = array_filter(array_count_values($ids[1]), fn ($count) => $count > 1);
        $this->assertSame([], $duplicates, "[$page] duplicate ids: ".implode(', ', array_keys($duplicates)));

        preg_match_all('/<img\b[^>]*>/', $html, $images);
        foreach ($images[0] as $img) {
            $this->assertStringContainsString('alt=', $img, "[$page] image without alt: $img");
        }

        // Labelled controls: wrapped in a label, matched by label
        // for=, or carrying an aria-label(ledby).
        preg_match_all('/<label\b[^>]*>.*?<\/label>/s', $html, $labelBlocks, PREG_OFFSET_CAPTURE);
        preg_match_all('/<label\b[^>]*\bfor="([^"]+)"/', $html, $forMatches);
        $wrappedRanges = array_map(
            fn ($block) => [$block[1], $block[1] + strlen($block[0])],
            $labelBlocks[0]
        );
        preg_match_all('/<(input|select|textarea)\b[^>]*>/', $html, $controls, PREG_OFFSET_CAPTURE);
        foreach ($controls[0] as [$tag, $offset]) {
            if (preg_match('/type="(hidden|submit|button)"/', $tag)
                || str_contains($tag, 'aria-label') || str_contains($tag, 'aria-labelledby')
                || (preg_match('/\bid="([^"]+)"/', $tag, $idMatch) && in_array($idMatch[1], $forMatches[1], true))) {
                continue;
            }
            $wrapped = collect($wrappedRanges)->contains(fn ($range) => $offset >= $range[0] && $offset <= $range[1]);
            $this->assertTrue($wrapped, "[$page] unlabelled control: $tag");
        }

        preg_match_all('/<button\b([^>]*)>(.*?)<\/button>/s', $html, $buttons);
        foreach ($buttons[0] as $index => $button) {
            $this->assertTrue(trim(strip_tags($buttons[2][$index])) !== '' || str_contains($buttons[1][$index], 'aria-label'),
                "[$page] button without a name: $button");
        }
        preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/s', $html, $links);
        foreach ($links[0] as $index => $link) {
            $hasImgAlt = (bool) preg_match('/<img\b[^>]*alt="[^"]+"/', $links[2][$index]);
            $this->assertTrue(trim(strip_tags($links[2][$index])) !== '' || str_contains($links[1][$index], 'aria-label') || $hasImgAlt,
                "[$page] link without a name: $link");
        }
    }

    public function test_pwa_apple_icon_and_service_worker_guards(): void
    {
        // iOS ignores the manifest icons; the touch icon must be
        // linked from the layout and be a real 180x180 PNG.
        $icon = public_path('icons/apple-touch-icon.png');
        $this->assertFileExists($icon);
        [$width, $height] = getimagesize($icon);
        $this->assertSame([180, 180], [$width, $height]);
        $this->get('/')->assertOk()
            ->assertSee('<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">', false);

        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);
        $this->assertSame('/', $manifest['id'] ?? null);
        $this->assertNotEmpty($manifest['description'] ?? null);
        $this->assertNotEmpty($manifest['lang'] ?? null);
        foreach ($manifest['icons'] as $manifestIcon) {
            // Icons are same-origin paths, never external URLs.
            $this->assertStringStartsWith('/', $manifestIcon['src']);
            $this->assertFileExists(public_path(ltrim($manifestIcon['src'], '/')));
        }
        // Manifest theme matches the layout theme-color meta.
        $this->get('/')->assertOk()
            ->assertSee('<meta name="theme-color" content="'.$manifest['theme_color'].'">', false);

        $sw = file_get_contents(public_path('sw.js'));
        $this->assertStringContainsString("addEventListener('activate'", $sw);
        $this->assertStringContainsString('skipWaiting()', $sw);
        $this->assertStringContainsString('clients.claim()', $sw);
        // Only same-origin GET requests are ever handled/cached, so
        // signed-in POSTs and third-party requests are untouched.
        $this->assertStringContainsString("request.method !== 'GET'", $sw);
        $this->assertStringContainsString('url.origin !== location.origin', $sw);
        // Offline navigation falls back to the offline page, which
        // is precached and actually served.
        $this->assertStringContainsString("caches.match('/learn/offline')", $sw);
        $this->assertStringContainsString("'/learn/offline'", $sw);
        $this->get(route('learn.offline'))->assertOk();
        // Every precached static file exists in public/.
        foreach (['css/learner.css', 'dist/img/logo.svg'] as $static) {
            $this->assertStringContainsString('/'.$static, $sw);
            $this->assertFileExists(public_path($static));
        }
        // Old caches are deleted on activate (versioned cache name).
        $this->assertMatchesRegularExpression("/const CACHE = 'learn-to-drive-v\d+';/", $sw);
        $this->assertStringContainsString('caches.delete(k)', $sw);
    }
}

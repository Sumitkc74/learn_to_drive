<?php

namespace Tests\Feature;

use App\Models\Question;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Slice D item 12 gap coverage: the service worker's exact cache
 * lists and guest-safety guard, the offline download page, and the
 * downloaded pack's progress tools. Manifest/icon/installability
 * basics live in PwaOfflinePackTest and
 * GuestReportOfflineA11yPwaTest; this file pins what those do not.
 * Physical-device install/offline behaviour cannot be proven here —
 * see docs/pwa-offline-physical-checklist.md.
 */
class PwaOfflineSliceDTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function swList(string $code, string $const): array
    {
        $this->assertMatchesRegularExpression(
            "/const {$const} = \\[([^\\]]*)\\];/", $code, "sw.js {$const} list not found");
        preg_match("/const {$const} = \\[([^\\]]*)\\];/", $code, $m);
        preg_match_all("/'([^']+)'/", $m[1], $items);

        return $items[1];
    }

    public function test_service_worker_cache_lists_are_exact_and_guest_safe(): void
    {
        $code = file_get_contents(public_path('sw.js'));

        // Only these guest-safe pages may ever be stored; adding a
        // signed-in page here would cache personal HTML on device.
        $this->assertSame(
            ['/learn/practice', '/learn/library', '/learn/sign-flashcards', '/learn/offline-pack.json'],
            $this->swList($code, 'CACHEABLE_PAGES')
        );
        $this->assertSame(
            ['/css/learner.css', '/dist/img/logo.svg', '/learn/offline'],
            $this->swList($code, 'STATIC')
        );

        // The guard refuses to store any response showing signed-in
        // markers, and only OK responses are considered at all.
        $this->assertStringContainsString('if (!response.ok) return;', $code);
        foreach (['Sign out', 'My account', 'demo-student', '@example'] as $marker) {
            $this->assertStringContainsString($marker, $code, "guest-safety marker {$marker} missing");
        }
        // Push notifications open the payload URL, defaulting to the
        // notifications page, and reuse an open window when present.
        $this->assertStringContainsString("addEventListener('push'", $code);
        $this->assertStringContainsString("addEventListener('notificationclick'", $code);
        $this->assertStringContainsString("data.url || '/learn/notifications'", $code);
    }

    public function test_cacheable_pages_serve_guest_html_without_signed_in_markers(): void
    {
        foreach (['/learn/practice', '/learn/library', '/learn/sign-flashcards'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            foreach (['Sign out', 'My account'] as $marker) {
                $this->assertStringNotContainsString($marker, $html,
                    "Guest {$url} shows '{$marker}', so the service worker would refuse to cache it");
            }
        }

        // The same page signed in DOES carry a marker, which is what
        // keeps personal HTML out of the cache on a shared device.
        $user = User::factory()->create(['is_active' => true]);
        $html = $this->actingAs($user)->get('/learn/practice')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/Sign out|My account/', $html);
    }

    public function test_offline_page_offers_both_packs_with_version_and_counts(): void
    {
        Question::create(['question' => 'What does a red light mean?', 'option1' => 'Stop',
            'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);

        $pack = $this->get(route('learn.offline-pack.json'))->assertOk()->json();
        $this->get(route('learn.offline'))->assertOk()
            ->assertSee('Download the offline study pack')
            ->assertSee('Pack version '.$pack['version'])
            ->assertSee('1 questions, 0 traffic signs, 0 notices')
            ->assertSee('href="'.route('learn.offline-pack').'"', false)
            ->assertSee('href="'.route('learn.offline-pack.json').'"', false)
            ->assertSee('Export it there and import it on another device');
    }

    public function test_downloaded_pack_carries_versioned_progress_tools(): void
    {
        Question::create(['question' => 'What does a red light mean?', 'option1' => 'Stop',
            'option2' => 'Go', 'option3' => 'Wait', 'option4' => 'Turn', 'correctOption' => 'A',
            'category' => 'Traffic Signals', 'difficulty' => 'Easy', 'status' => 'Published']);

        $html = $this->get(route('learn.offline-pack'))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="learn-to-drive-offline-pack.html"')
            ->getContent();

        foreach (['id="export"', 'id="import"', 'id="restart"', 'id="import-file"',
            'accept="application/json"', 'learn-to-drive-progress.json',
            'localStorage.getItem(KEY)', 'localStorage.setItem(KEY'] as $needle) {
            $this->assertStringContainsString($needle, $html, "offline pack missing {$needle}");
        }
        // Progress is keyed by pack version, so a newer pack does not
        // silently inherit answers to a different question order.
        $this->assertMatchesRegularExpression(
            '/const KEY="ltd-offline-progress-"\+PACK\.version;/', $html);
        // A foreign progress file is rejected in plain English.
        $this->assertStringContainsString('That file is not a Learn to Drive progress file.', $html);
    }

    public function test_manifest_identity_fields_are_consistent(): void
    {
        $manifest = json_decode(file_get_contents(public_path('manifest.webmanifest')), true);
        $this->assertSame($manifest['scope'], $manifest['id']);
        $this->assertStringStartsWith($manifest['scope'], $manifest['start_url']);
        $this->assertSame('en', $manifest['lang']);
        foreach (['theme_color', 'background_color'] as $field) {
            $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/i', $manifest[$field]);
        }
        // A maskable icon exists alongside the plain any-purpose ones
        // so Android adaptive-icon cropping cannot cut the logo.
        $purposes = array_column($manifest['icons'], 'purpose');
        $this->assertContains('maskable', $purposes);
        $this->assertContains('any', $purposes);
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Slice 1 small-screen device-emulation audit (360/390px, touch,
 * PWA, offline; 25 Dec 2026). The browser evidence lives in
 * e2e/tests/device-emulation.spec.ts and
 * docs/device-emulation-audit.md; this file pins the source-level
 * fixes so they cannot silently regress. Emulation is a phone
 * substitute, not proof on hardware — see
 * docs/pwa-offline-physical-checklist.md for what remains blocked.
 */
class DeviceEmulationAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_service_worker_clones_before_reading_the_body(): void
    {
        $code = file_get_contents(public_path('sw.js'));

        // Regression: cacheIfGuestSafe used to read a clone's text and
        // then clone the original again for cache.put. By then the
        // page was consuming the original body, the clone threw, and
        // no cacheable page was ever stored — offline practice,
        // library and flashcards all fell back to the offline page.
        $this->assertStringContainsString(
            'event.waitUntil(cacheIfGuestSafe(request, response.clone()));', $code);
        $cloneAt = strpos($code, 'const forCache = response.clone();');
        $readAt = strpos($code, 'const text = await response.text();');
        $this->assertNotFalse($cloneAt, 'cache clone missing');
        $this->assertNotFalse($readAt, 'body read missing');
        $this->assertLessThan($readAt, $cloneAt, 'cache clone must happen before the body is read');
        $this->assertStringContainsString('await cache.put(request.url, forCache);', $code);
        // Cache version bumped so devices drop the never-populated v3.
        $this->assertStringContainsString("const CACHE = 'learn-to-drive-v4';", $code);
    }

    public function test_learner_layout_declares_pwa_install_meta(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString(
            '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">', $html);
        $this->assertStringContainsString('<meta name="mobile-web-app-capable" content="yes">', $html);
        $this->assertStringContainsString('<meta name="apple-mobile-web-app-capable" content="yes">', $html);
        $this->assertStringContainsString('<meta name="apple-mobile-web-app-title" content="Learn to Drive">', $html);
        $this->assertStringContainsString('<link rel="manifest" href="/manifest.webmanifest">', $html);
        $this->assertStringContainsString('<link rel="apple-touch-icon" href="/icons/apple-touch-icon.png">', $html);
    }

    public function test_small_screen_css_fixes_are_present(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));

        // Drawer links were #292929 on the #292929 drawer (invisible
        // in light theme at 360 and 390px).
        $this->assertStringContainsString('html.js .main-nav{color:#f5f5f5}', $css);
        $this->assertStringContainsString('html.js body.nav-open .nav-toggle{color:#fff', $css);
        // 360px header: brand text was clipped and the theme toggle
        // shrank to 35px; controls keep full size, logo yields.
        $this->assertMatchesRegularExpression(
            '/@media \(max-width:380px\)\{[^}]*\.brand-logo\{display:none\}/s', $css);
        // 44px touch targets on coarse pointers for the controls the
        // audit measured below 44px (brand 34, text links 23,
        // directory pills 40, breadcrumbs 23, compare/terms labels).
        $this->assertStringContainsString('@media (pointer:coarse){', $css);
        foreach ([
            '.brand{min-height:44px}',
            '.text-link{display:inline-flex;align-items:center;min-height:44px}',
            '.directory-pill,.directory-icon-button{min-height:44px}',
            '.breadcrumbs a{display:inline-flex;align-items:center;min-height:44px}',
            '.directory-check{min-height:44px}',
            '.terms-agree{min-height:44px',
            '.notice-bell summary{min-width:44px;min-height:44px',
            'input[type=checkbox],input[type=radio]{width:20px;height:20px',
        ] as $rule) {
            $this->assertStringContainsString($rule, $css, "missing touch-target rule: {$rule}");
        }
    }
}

<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LighthouseFixesTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pages_have_meta_description_and_canonical(): void
    {
        foreach (['/', '/learn/schools', '/learn/privacy', '/learn/library', '/learn/login'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('<meta name="description" content="', false)
                ->assertSee('<link rel="canonical"', false)
                ->assertDontSee('css/upload.css', false)
                ->assertDontSee('js/upload-dropzone.js', false);
        }
    }

    public function test_legal_pages_use_h2_headings(): void
    {
        $this->get('/learn/privacy')->assertOk()
            ->assertSee('<h2 class="legal-heading">', false)
            ->assertDontSee('<h3>', false);
    }

    public function test_sitemap_lists_public_pages_and_schools(): void
    {
        $school = DrivingSchool::create([
            'name' => 'Nepal Driving Center', 'address' => 'Chabahil', 'status' => 'Approved',
        ]);
        $this->get('/sitemap.xml')->assertOk()
            ->assertHeader('Content-Type', 'application/xml')
            ->assertSee('/learn/schools/'.$school->id, false)
            ->assertSee('/learn/privacy', false);
    }

    public function test_carousel_dots_have_tap_target_css(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('.school-carousel-dot{width:26px;height:24px', $css);
        $this->assertStringContainsString('color:#7c6600', $css);
    }

    public function test_one_system_font_stack_everywhere(): void
    {
        $stack = 'system-ui';
        foreach (['css/learner.css', 'dist/css/admin-theme.css'] as $file) {
            $css = file_get_contents(public_path($file));
            $this->assertStringContainsString($stack, $css, $file);
            $this->assertStringNotContainsString('Nunito', $css, $file);
            $this->assertStringNotContainsString('Source Sans', $css, $file);
        }
        // No webfont downloads left in the layouts.
        foreach (['layouts/app.blade.php', 'admin/layout/css.blade.php'] as $view) {
            $blade = file_get_contents(resource_path('views/'.$view));
            $this->assertStringNotContainsString('fonts.googleapis', $blade, $view);
            $this->assertStringNotContainsString('fonts.bunny', $blade, $view);
        }
    }

    public function test_schools_first_paint_matches_map_js_state(): void
    {
        DrivingSchool::create([
            'name' => 'Nepal Driving Center', 'address' => 'Chabahil', 'status' => 'Approved',
            'latitude' => 27.7, 'longitude' => 85.3,
        ]);
        $content = $this->get('/learn/schools')->assertOk()->getContent();
        // Leaflet CSS loads in <head>, not mid-body after the toolbar.
        $this->assertLessThan(
            strpos($content, 'school-layout'),
            strpos($content, 'vendor/leaflet/leaflet.css'));
        $this->assertLessThan(
            strpos($content, '</head>'),
            strpos($content, 'vendor/leaflet/leaflet.css'));
        $css = file_get_contents(public_path('css/learner.css'));
        // Mobile starts map-hidden + grid (the JS end state), so the
        // list does not flip layout after load.
        $this->assertStringContainsString(
            '.school-directory:not(.school-map-open) .school-map-wrap { display: none; }', $css);
        $this->assertStringContainsString(
            '.school-directory:not(.school-map-open) .school-list { display: grid;', $css);
        // Reserved space: toolbar (toggle appears), card photo, map.
        $this->assertStringContainsString('.directory-toolbar { min-height: 68px; }', $css);
        $this->assertStringContainsString(
            '.school-result .school-photo { aspect-ratio: 4/3;', $css);
        $this->assertStringContainsString('.school-map-panel { min-height:', $css);
        $js = file_get_contents(public_path('js/school-map.js'));
        $this->assertStringContainsString("classList.toggle('school-map-open', visible)", $js);
    }

    public function test_login_cls_and_target_css(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('scrollbar-gutter:stable', $css);
        $this->assertStringContainsString('input[type=password]{padding-right:2.6rem}', $css);
        $this->assertStringContainsString('.theme-toggle{width:44px;height:44px}', $css);
        $this->get('/learn/login')->assertOk()
            ->assertSee('Sign in to Learn to Drive to continue', false);
    }
}

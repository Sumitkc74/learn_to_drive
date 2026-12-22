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
}

<?php
namespace Tests\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class ChangelogPageTest extends TestCase {
    use RefreshDatabase;
    public function test_changelog_page_is_public_and_lists_dated_entries(): void {
        $this->get(route('learn.changelog'))->assertOk()
            ->assertSee('Changelog')
            ->assertSee('December 23, 2026')
            ->assertSee('89.34%');
    }
    public function test_changelog_is_linked_from_footer_and_sitemap(): void {
        $this->get(route('learn.terms'))->assertOk()
            ->assertSee(route('learn.changelog'), false);
        $this->get('/sitemap.xml')->assertOk()
            ->assertSee('/learn/changelog', false);
    }
    public function test_changelog_strings_have_nepali_translations(): void {
        $ne = json_decode(file_get_contents(lang_path('ne.json')), true);
        $this->assertIsArray($ne);
        foreach (['Changelog', 'WHAT IS NEW', 'December 23, 2026'] as $key) {
            $this->assertArrayHasKey($key, $ne);
            $this->assertNotSame($key, $ne[$key]);
        }
    }
}

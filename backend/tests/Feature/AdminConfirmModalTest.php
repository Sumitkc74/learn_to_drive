<?php

namespace Tests\Feature;

use App\Models\Tutorial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminConfirmModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_tutorials_list_uses_in_page_confirm_modal_not_native_confirm(): void
    {
        $admin = User::where('is_seed_admin', true)->firstOrFail();
        $this->actingAs($admin);
        Tutorial::create([
            'title' => 'Mirror checks before lane changes',
            'description' => 'How to check mirrors and blind spots.',
            'videoLink' => 'https://www.youtube.com/watch?v=aqz-KE-bpKQ',
        ]);

        $response = $this->get(route('allTutorial'))->assertOk();

        // Shared modal and its assets are on the page.
        $response->assertSee('id="ltd-confirm-modal"', false);
        $response->assertSee('js/confirm-modal.js', false);
        $response->assertSee('css/confirm-modal.css', false);

        // Bulk and per-row deletes ask through the modal.
        $response->assertSee('data-confirm="Delete the selected tutorials? This cannot be undone."', false);
        $response->assertSee('data-confirm="Delete this tutorial?"', false);

        // No native confirm() popup remains on the page.
        $response->assertDontSee('return confirm(', false);
    }

    public function test_no_admin_view_uses_native_confirm(): void
    {
        $views = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/admin'))
        );

        foreach ($views as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $contents = file_get_contents($file->getPathname());
            $this->assertStringNotContainsString(
                'return confirm(',
                $contents,
                $file->getPathname().' still uses the native confirm() popup'
            );
        }
    }
}

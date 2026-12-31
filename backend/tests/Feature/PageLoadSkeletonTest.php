<?php
namespace Tests\Feature;
use App\Models\{DemoSession,DrivingSchool,User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Every navigation opens as a skeleton instead of only a spinning
 * favicon, and entering a demo does not pay five bcrypt hashes. */
class PageLoadSkeletonTest extends TestCase {
    use RefreshDatabase;

    public function test_learner_skeleton_covers_all_navigations_not_only_schools(): void {
        $js = file_get_contents(public_path('js/learner-skeleton.js'));
        // Links and form submits (demo entry is a POST) both count.
        $this->assertStringContainsString("addEventListener('click'", $js);
        $this->assertStringContainsString("addEventListener('submit'", $js);
        $this->assertStringContainsString('skeleton-overlay', $js);
        $this->assertStringContainsString('pageshow', $js);
        // Held submits (chat, flashcards, dialogs) and opt-outs skip.
        $this->assertStringContainsString('event.defaultPrevented', $js);
        $this->assertStringContainsString('data-no-loading', $js);
        // The old schools-only gate is gone.
        $this->assertStringNotContainsString('isSchoolPath', $js);

        $css = file_get_contents(public_path('css/learner.css'));
        $this->assertStringContainsString('.skeleton-overlay', $css);
        $this->assertStringContainsString('.skeleton-grid', $css);

        // Ships on learner pages generally, not only the directory.
        $this->get(route('learn.home'))->assertOk()
            ->assertSee('learner-skeleton.js', false);
        $this->get(route('learn.demo'))->assertOk()
            ->assertSee('data-loading-label', false)
            ->assertSee('Opening your demo', false);
    }

    public function test_admin_skeleton_overlay_ships_with_admin_pages(): void {
        $js = file_get_contents(public_path('js/admin-loading.js'));
        $this->assertStringContainsString('ltd-skeleton-overlay', $js);
        $this->assertStringContainsString('showSkeleton', $js);

        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertStringContainsString('.ltd-skeleton-overlay', $css);
        $this->assertStringContainsString('.ltd-skeleton-card', $css);
    }

    public function test_demo_entry_hashes_once_for_all_five_role_accounts(): void {
        DrivingSchool::create(['name'=>'Real Listed School','address'=>'Chabahil, Kathmandu',
            'phone'=>'01-1234567','status'=>'Approved','booking_mode'=>'practice']);
        $this->post(route('learn.demo-login.role', 'admin'))
            ->assertRedirect(route('adminDashboard'));
        $users = User::where('demo_session_id', DemoSession::sole()->id)->get();
        $this->assertCount(5, $users);
        // One shared hash of an unknown random password: entry is the
        // one-click session, never a password sign-in.
        $this->assertCount(1, $users->pluck('password')->unique());
        foreach (['password', 'admin', 'demo', 'learntodrive'] as $guess) {
            $this->assertFalse(Hash::check($guess, $users->first()->password));
        }
    }
}

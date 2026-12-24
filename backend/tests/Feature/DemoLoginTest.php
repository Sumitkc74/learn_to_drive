<?php
namespace Tests\Feature;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
class DemoLoginTest extends TestCase {
    use RefreshDatabase;
    public function test_demo_student_is_isolated_and_signed_in(): void {
        $this->post(route('learn.demo-login.student'))->assertRedirect(route('learn.account'));
        $user = User::where('is_demo', true)->first();
        $this->assertNotNull($user);
        $this->assertSame('PremiumUser', $user->role);
        $this->assertAuthenticatedAs($user);
    }
    public function test_demo_admin_is_read_only(): void {
        $this->post(route('learn.demo-login.admin'))->assertRedirect(route('adminDashboard'));
        $user = User::where('is_demo', true)->first();
        $this->assertSame('Admin', $user->role);
        $this->post('/admin/schools', [])->assertForbidden();
    }
}

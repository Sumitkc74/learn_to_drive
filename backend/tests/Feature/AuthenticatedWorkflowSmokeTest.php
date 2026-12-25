<?php

namespace Tests\Feature;

use App\Models\DrivingSchool;
use App\Models\SchoolMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Smoke coverage for the three authenticated workflows (student,
 * school owner, admin): login destination, key pages return 200 for
 * the right role, and the other roles are denied. Deeper behaviour
 * lives in LoginDestinationTest, AdminAuthorizationTest,
 * SchoolManagementTest and DemoLoginTest.
 */
class AuthenticatedWorkflowSmokeTest extends TestCase
{
    use RefreshDatabase;

    public function test_student_login_lands_on_account_and_key_pages_load(): void
    {
        $student = User::factory()->create(['role' => 'User', 'is_active' => true]);

        $this->post('/learn/login', ['email' => $student->email, 'password' => 'password'])
            ->assertRedirect(route('learn.account'));
        $this->assertAuthenticatedAs($student);

        foreach (['learn.account', 'learn.settings', 'learn.saved', 'learn.notifications', 'learn.lessons.bookings'] as $route) {
            $this->assertSame(200, $this->get(route($route))->status(), $route);
        }
        // Signed-in learners are sent from the guest home page to
        // their account; public learning pages stay reachable.
        $this->get(route('learn.home'))->assertRedirect(route('learn.account'));
        foreach (['learn.schools', 'learn.lessons', 'learn.practice'] as $route) {
            $this->assertSame(200, $this->get(route($route))->status(), $route);
        }
    }

    public function test_wrong_password_does_not_sign_in(): void
    {
        $student = User::factory()->create(['role' => 'User', 'is_active' => true]);

        $this->post('/learn/login', ['email' => $student->email, 'password' => 'not-the-password'])
            ->assertSessionHasErrors();
        $this->assertGuest();
    }

    public function test_guests_are_redirected_from_authenticated_pages(): void
    {
        foreach (['learn.account', 'learn.settings', 'learn.school.dashboard', 'learn.lessons.bookings'] as $route) {
            $this->get(route($route))->assertRedirect(route('learn.login'));
        }
        $this->get('/admin')->assertRedirect('/login');
    }

    public function test_plain_student_is_denied_school_and_admin_areas(): void
    {
        $student = User::factory()->create(['role' => 'User', 'is_active' => true]);

        $this->actingAs($student)->get(route('learn.school.dashboard'))->assertForbidden();
        $this->actingAs($student)->get('/admin')->assertForbidden();
    }

    public function test_school_owner_login_reaches_school_dashboard_but_not_admin(): void
    {
        $owner = User::factory()->create(['role' => 'User', 'is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Smoke Owner School', 'status' => 'Approved']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);

        // School staff land on their school dashboard after login.
        $this->post('/learn/login', ['email' => $owner->email, 'password' => 'password'])
            ->assertRedirect(route('learn.school.dashboard'));

        $this->get(route('learn.school.dashboard'))->assertOk()->assertSee('Smoke Owner School');
        $this->get(route('learn.school.centre'))->assertOk();
        $this->get(route('learn.school.partner', $school))->assertOk();
        $this->get('/admin')->assertForbidden();
    }

    public function test_admin_login_lands_on_dashboard_and_key_pages_load(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);

        $this->post('/login', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(route('adminDashboard'));
        $this->assertAuthenticatedAs($admin);

        $this->get(route('adminDashboard'))->assertOk();
        $this->get(route('admin.schools.index'))->assertOk();
        $this->get(route('allUser'))->assertOk();
    }
}

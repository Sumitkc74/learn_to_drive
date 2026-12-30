<?php

namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PremiumPayment, PrivateLessonRequest, Question, SchoolLessonPayment, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Item 4: demo isolation. DemoLoginTest covers the dashboard/revenue
 * exclusion maths and one read-only route; this file covers the
 * write side end to end — a demo admin cannot change production
 * records through any admin write route, and a demo student's own
 * booking / enrollment / payment simulation stays scoped to the
 * demo account (practice mode, no live payment, no school-side
 * records or notifications, excluded from admin stats).
 */
class DemoIsolationTest extends TestCase
{
    use RefreshDatabase;

    private function schoolWithLesson(string $bookingMode = 'practice', string $name = 'Isolation Driving School'): array
    {
        $instructor = User::factory()->create(['is_active' => true, 'name' => 'Sita Tamang', 'email' => 'sita.tamang@gmail.com']);
        $owner = User::factory()->create(['is_active' => true, 'name' => 'Hari Bahadur', 'email' => 'hari.bahadur@gmail.com']);
        $school = DrivingSchool::create([
            'name' => $name, 'address' => 'Chabahil, Kathmandu',
            'status' => 'Approved', 'booking_mode' => $bookingMode,
        ]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);
        $vehicle = LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'BA1PA9999', 'transmission' => 'Manual',
        ]);
        $lesson = DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3)->setTime(9, 0), 'ends_at' => now()->addDays(3)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil, Kathmandu', 'cancelled' => false,
        ]);

        return [$school, $instructor, $owner, $vehicle, $lesson];
    }

    private function demoStudent(): User
    {
        $response = $this->post(route('learn.demo-login.student'))->assertRedirect(route('learn.account'));
        // Browsers retain the visitor cookie; tests must opt in.
        $this->withCookie('demo_session', $response->getCookie('demo_session')->getValue());

        return User::where('is_demo', true)->where('role', 'PremiumUser')->latest('id')->firstOrFail();
    }

    public function test_demo_admin_write_routes_are_blocked_and_db_unchanged(): void
    {
        Http::fake();
        [$school, , $owner, , $lesson] = $this->schoolWithLesson();
        $pending = DrivingSchool::create(['name' => 'Pending Academy', 'status' => 'Pending']);
        $real = User::factory()->create(['name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com', 'is_active' => true]);
        $question = Question::create(['question' => 'Sample?', 'option1' => 'One', 'option2' => 'Two', 'option3' => 'Three', 'option4' => 'Four', 'correctOption' => 'A', 'status' => 'Published', 'category' => 'General', 'difficulty' => 'Easy']);
        $payment = PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $real->id, 'gateway' => 'manual', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Paid', 'paid_at' => now()]);
        $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id, 'learner_id' => $real->id, 'status' => 'Booked', 'booking_mode' => 'live']);
        $schoolPayment = new SchoolLessonPayment;
        $schoolPayment->forceFill(['id' => (string) Str::uuid(), 'lesson_booking_id' => $booking->id, 'amount_paisa' => 100000, 'commission_paisa' => 10000, 'school_payout_paisa' => 90000, 'gateway' => 'manual', 'live' => true, 'status' => 'Paid', 'paid_at' => now()])->save();

        $this->post(route('learn.demo-login.admin'))->assertRedirect(route('adminDashboard'));
        $demoAdmin = User::where('is_demo', true)->where('role', 'Admin')->firstOrFail();

        // Reads still work.
        $this->get(route('adminDashboard'))->assertOk();
        $this->get(route('admin.schools.index'))->assertOk();
        $this->get(route('allUser'))->assertOk();

        $before = [
            'schools' => DrivingSchool::count(),
            'users' => User::count(),
            'questions' => Question::count(),
            'premium_payments' => PremiumPayment::count(),
            'school_payments' => SchoolLessonPayment::count(),
            'bookings' => LessonBooking::count(),
        ];

        // Every flavour of admin write: create, approve/update,
        // delete, user control, refund, revenue exclusion, grants,
        // lesson cancel, AI chat, demo-scenario reset. The tightest
        // throttles go first: unnamed throttle buckets are shared per
        // user, so a late low-limit route would answer 429 (still
        // blocked, but not the read-only 403 under test).
        $this->post(route('admin.demo-scenarios.reset'))->assertForbidden();
        $this->post(route('admin.school-payments.refund', $schoolPayment->id), ['reason' => 'Demo refund'])->assertForbidden();
        $this->post(route('admin.schools.store'), ['name' => 'Demo Created School', 'owner_email' => $owner->email])->assertForbidden();
        $this->patch(route('admin.schools.update', $pending), ['name' => 'Pending Academy', 'status' => 'Approved'])->assertForbidden();
        $this->patch(route('admin.schools.update', $school), ['name' => 'Renamed By Demo', 'status' => 'Suspended'])->assertForbidden();
        $this->delete(route('admin.schools.destroy', $pending))->assertForbidden();
        $this->post(route('insertUser'), ['name' => 'Demo Made', 'email' => 'demo.made@gmail.com', 'password' => 'password123', 'role' => 'User'])->assertForbidden();
        $this->patch(route('suspendUser', $real->id))->assertForbidden();
        $this->delete(route('deleteUser', $real->id))->assertForbidden();
        $this->delete(route('deleteQuestion', $question->id))->assertForbidden();
        $this->post(route('admin.payments.refund', $payment), ['reason' => 'Demo refund'])->assertForbidden();
        $this->post(route('admin.payments.revenue-exclusion', $payment), ['excluded' => 1, 'reason' => 'Demo exclusion'])->assertForbidden();
        $this->post(route('admin.school-payments.revenue-exclusion', $schoolPayment->id), ['excluded' => 1, 'reason' => 'Demo exclusion'])->assertForbidden();
        $this->post(route('admin.payments.grant-free'), ['email' => $real->email, 'reason' => 'Demo grant'])->assertForbidden();
        $this->post(route('admin.payments.record-manual'), ['email' => $real->email, 'amount_rs' => 500, 'method' => 'bank', 'reference' => 'DEMO-1'])->assertForbidden();
        $this->delete(route('admin.lessons.cancel', $lesson))->assertForbidden();
        $this->post(route('admin.ai-chat.send'), ['message' => 'How many users?'])->assertForbidden();
        // Even its own profile cannot be changed while read-only.
        $this->patch(route('profile.name.update'), ['name' => 'Renamed Demo Admin'])->assertForbidden();

        // Nothing in the database moved.
        $this->assertSame($before['schools'], DrivingSchool::count());
        $this->assertSame($before['users'], User::count());
        $this->assertSame($before['questions'], Question::count());
        $this->assertSame($before['premium_payments'], PremiumPayment::count());
        $this->assertSame($before['school_payments'], SchoolLessonPayment::count());
        $this->assertSame($before['bookings'], LessonBooking::count());
        $this->assertSame('Pending', $pending->fresh()->status);
        $this->assertSame('Isolation Driving School', $school->fresh()->name);
        $this->assertSame('Approved', $school->fresh()->status);
        $this->assertTrue((bool) $real->fresh()->is_active);
        $this->assertSame('Paid', $payment->fresh()->status);
        $this->assertNull($payment->fresh()->excluded_from_revenue_at);
        $this->assertSame('Paid', $schoolPayment->fresh()->status);
        $this->assertNull($schoolPayment->fresh()->excluded_from_revenue_at);
        $this->assertSame('Booked', $booking->fresh()->status);
        $this->assertFalse((bool) $lesson->fresh()->cancelled);
        $this->assertSame('Demo Admin', $demoAdmin->fresh()->name);
        Http::assertNothingSent();

        // Signing out is the one mutating request still allowed.
        $this->post(route('learn.logout'))->assertRedirect();
        $this->assertGuest();
    }

    public function test_demo_student_practice_booking_and_enrollment_create_no_real_records(): void
    {
        [$school, $instructor, $owner, , $lesson] = $this->schoolWithLesson('practice');
        $demo = $this->demoStudent();

        // Public school is sample-view only; writes stay in the clone.
        $this->post(route('learn.schools.enroll', $school->id))->assertSessionHasErrors('school');
        $this->post(route('learn.lessons.book', $lesson->id))->assertSessionHasErrors('lesson');

        // Its writes exist, but only as practice records owned by the
        // demo account.
        $membership = SchoolMembership::where('user_id', $demo->id)->sole();
        $this->assertSame('practice', $membership->booking_mode);
        $booking = LessonBooking::where('learner_id', $demo->id)->sole();
        $this->assertSame('practice', $booking->booking_mode);
        $this->assertSame('Booked', $booking->status);

        // No real money or school-side records: no lesson payment, no
        // premium payment, no enrollment-fee ledger row, and nobody
        // at the school was notified.
        $this->assertSame(0, SchoolLessonPayment::count());
        $this->assertSame(0, PremiumPayment::count());
        $this->assertSame(0, DB::table('school_enrollment_fee_ledger')->count());
        $this->assertSame(0, DB::table('school_notifications')->whereIn('user_id', [$instructor->id, $owner->id])->count());
        $this->assertSame(0, DB::table('school_notifications')->whereIn('user_id', [$instructor->id, $owner->id])->count());

        // Practice bookings cannot be turned into a real checkout.
        $this->post(route('learn.lesson-payment.checkout', $booking->id), ['gateway' => 'khalti'])->assertStatus(422);
        $this->assertSame(0, SchoolLessonPayment::count());

        // Excluded from admin stats: dashboard counts and revenue.
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('operations', fn ($ops) => $ops['lesson_bookings'] === 0)
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['enrollment_fees_paisa'] === 0 && $r['bookings_paisa'] === 0);
    }

    public function test_demo_student_cannot_book_or_enroll_at_a_live_school(): void
    {
        [$school, $instructor, $owner, $vehicle, $lesson] = $this->schoolWithLesson('live', 'Live Isolation School');
        // Free live enrollment/package (no fee/price) are the paths
        // that would otherwise activate real records for a demo
        // account without a verified payment.
        $school->update(['enrollment_fee_paisa' => 0, 'package_14_price_paisa' => 0]);
        $demo = $this->demoStudent();

        $this->post(route('learn.lessons.book', $lesson->id))->assertSessionHasErrors('lesson');
        $this->post(route('learn.schools.enroll', $school->id))->assertSessionHasErrors('school');
        $this->post(route('learn.private-lessons.store'), [
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now('Asia/Kathmandu')->addDays(3)->setTime(11, 0)->format('Y-m-d\TH:i'),
            'duration' => 60, 'meeting_point' => 'Chabahil, Kathmandu',
        ])->assertSessionHasErrors('driving_school_id');
        // Even with a pre-existing active membership, no live package.
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $demo->id, 'role' => 'Student', 'enrollment_status' => 'Active', 'booking_mode' => 'live']);
        $this->post(route('learn.schools.packages', $school->id), [
            'days' => 14, 'start_date' => now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertSessionHasErrors('days');

        // No live booking holding the seat, no private request, no
        // package, and the school was never contacted.
        $this->assertSame(0, LessonBooking::where('learner_id', $demo->id)->where('driving_lesson_id',$lesson->id)->count());
        $this->assertSame(0, PrivateLessonRequest::where('learner_id', $demo->id)->count());
        $this->assertSame(0, ClassPackage::where('user_id', $demo->id)->count());
        $this->assertSame(0, DB::table('school_notifications')->whereIn('user_id', [$instructor->id, $owner->id])->count());
        $this->assertSame(0, DB::table('school_enrollment_fee_ledger')->count());

        // The seat is still free for a real learner.
        $real = User::factory()->create(['is_active' => true, 'name' => 'Bikash Thapa', 'email' => 'bikash.thapa@gmail.com']);
        $this->actingAs($real)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'));
        $this->assertSame('live', LessonBooking::where('learner_id', $real->id)->sole()->booking_mode);
    }

    public function test_demo_student_cannot_start_premium_payment(): void
    {
        config(['payments.enabled' => true, 'payments.live' => true, 'payments.amount_paisa' => 50000,
            'payments.days' => 0, 'payments.lifetime' => true, 'payments.manual.enabled' => true,
            'payments.manual.demo' => false, 'payments.manual.esewa_id' => 'ESEWA-OWNER-1',
            'payments.khalti_secret' => 'khalti-secret', 'payments.khalti_public' => 'khalti-public']);
        $demo = $this->demoStudent();

        // Manual submission and gateway checkout are both refused in
        // plain English; no payment row is created either way.
        $this->post(route('learn.payments.manual'), [
            'method' => 'esewa', 'sender_name' => 'Demo Student', 'sender' => '9800000001', 'reference' => 'TXN-SHARED-1',
        ])->assertRedirect(route('learn.premium'))->assertSessionHas('error', 'Demo accounts already have Premium, so payments are turned off for them. Create a real account to pay.');
        $this->post(route('learn.payments.checkout'), ['gateway' => 'khalti'])
            ->assertRedirect(route('learn.premium'))->assertSessionHas('error');
        $this->assertSame(0, PremiumPayment::where('user_id', $demo->id)->count());

        // API checkout (mobile) refuses too.
        $token = $demo->createToken('demo')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/payment', ['gateway' => 'khalti'])
            ->assertForbidden()->assertJsonPath('message', 'Demo accounts already have Premium, so payments are turned off for them. Create a real account to pay.');
        $this->assertSame(0, PremiumPayment::where('user_id', $demo->id)->count());

        // A real learner can still submit the same reference.
        $real = User::factory()->create(['is_active' => true, 'name' => 'Chitra Rai', 'email' => 'chitra.rai@gmail.com']);
        $this->actingAs($real)->post(route('learn.payments.manual'), [
            'method' => 'esewa', 'sender_name' => 'Chitra Rai', 'sender' => '9800000002', 'reference' => 'TXN-SHARED-1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue((bool) PremiumPayment::where('user_id', $real->id)->sole()->live);
    }

    public function test_demo_student_cannot_touch_real_learner_records_or_admin_areas(): void
    {
        [, , , , $lesson] = $this->schoolWithLesson('practice');
        $real = User::factory()->create(['is_active' => true, 'name' => 'Deepak KC', 'email' => 'deepak.kc@gmail.com']);
        $realBooking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id, 'learner_id' => $real->id, 'status' => 'Booked', 'booking_mode' => 'practice']);
        $realPayment = PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $real->id, 'gateway' => 'manual', 'live' => true, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Paid', 'paid_at' => now()]);

        $demo = $this->demoStudent();

        // Another learner's booking/payment are invisible (404), and
        // cancelling someone else's booking changes nothing.
        $this->delete(route('learn.lessons.cancel', $realBooking->id))->assertNotFound();
        $this->get(route('learn.payments.show', $realPayment->id))->assertNotFound();
        $this->post(route('learn.lesson-payment.checkout', $realBooking->id), ['gateway' => 'khalti'])->assertNotFound();
        $this->assertSame('Booked', $realBooking->fresh()->status);
        $this->assertSame($lesson->id, $realBooking->fresh()->active_lesson_id);

        // No admin or school-staff areas for a demo student.
        $this->get('/admin')->assertForbidden();
        $this->get(route('learn.school.dashboard'))->assertForbidden();
        $this->post(route('admin.schools.store'), ['name' => 'Demo Student School'])->assertForbidden();
        $this->assertSame(1, DrivingSchool::publicListing()->count()); // +1 private demo clone

        // A second demo student is a fresh account that cannot see
        // or cancel the first demo student's booking either.
        $secondLesson = DrivingLesson::create([
            'lesson_vehicle_id' => $lesson->lesson_vehicle_id,
            'starts_at' => now()->addDays(4)->setTime(9, 0), 'ends_at' => now()->addDays(4)->setTime(10, 0),
            'price_npr' => 1000, 'meeting_point' => 'Chabahil, Kathmandu', 'cancelled' => false,
        ]);
        // Demo writes stay in the private copy: public practice
        // lessons are view-only sample data for demo visitors.
        $this->post(route('learn.lessons.book', $secondLesson->id))->assertSessionHasErrors('lesson');
        $demoBooking = LessonBooking::where('learner_id', $demo->id)->sole();

        // Same visitor cookie reuses the same private copy.
        $this->post(route('learn.logout'))->assertRedirect();
        $second = $this->demoStudent();
        $this->assertSame($demo->id, $second->id);
        // Exit deletes the copy; a fresh demo is a different visitor.
        $this->post(route('learn.demo.exit'))->assertRedirect(route('learn.demo'));
        $this->withCookie('demo_session', '');
        $this->assertDatabaseMissing('lesson_bookings', ['id' => $demoBooking->id]);
        $third = $this->demoStudent();
        $this->assertNotSame($demo->id, $third->id);
        $this->delete(route('learn.lessons.cancel', $demoBooking->id))->assertNotFound();
    }
}

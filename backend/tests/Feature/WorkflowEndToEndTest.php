<?php

namespace Tests\Feature;

use App\Models\{AiUsageLog, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PremiumChatTurn, PremiumPayment, SchoolLessonPayment, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Item 11: complete workflows chained end to end. The individual
 * steps are covered in isolation elsewhere (PracticeJourneyTest,
 * ManualPremiumPaymentTest, LearnerChatRagTest,
 * SchoolLessonPaymentTest, SchoolManagementTest,
 * AdminRevenueControlsTest); these tests prove the steps compose:
 * enroll -> book -> payment simulation -> AI assistant -> cancel ->
 * seat freed, the live booking -> gateway payment -> refund chain,
 * and the admin approve-school -> revenue -> exclude -> refund chain.
 * All provider calls are faked; no real API is contacted.
 */
class WorkflowEndToEndTest extends TestCase
{
    use RefreshDatabase;

    private function schoolWithLesson(string $bookingMode = 'practice', string $name = 'Workflow Driving School', int $priceNpr = 1000): array
    {
        $instructor = User::factory()->create(['is_active' => true, 'name' => 'Sita Tamang', 'email' => 'sita.tamang@gmail.com']);
        $school = DrivingSchool::create([
            'name' => $name, 'address' => 'Chabahil, Kathmandu',
            'status' => 'Approved', 'booking_mode' => $bookingMode,
        ]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $instructor->id, 'role' => 'Instructor']);
        $vehicle = LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Maruti Suzuki Alto', 'registration' => 'BA1PA8888', 'transmission' => 'Manual',
        ]);
        $lesson = DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(3)->setTime(9, 0), 'ends_at' => now()->addDays(3)->setTime(10, 0),
            'price_npr' => $priceNpr, 'meeting_point' => 'Chabahil, Kathmandu', 'cancelled' => false,
        ]);

        return [$school, $instructor, $lesson];
    }

    public function test_complete_practice_journey_enroll_book_simulate_pay_ai_cancel_and_seat_freed(): void
    {
        config(['payments.enabled' => false, 'payments.live' => false, 'payments.amount_paisa' => 50000,
            'payments.days' => 0, 'payments.lifetime' => true, 'payments.manual.enabled' => true,
            'payments.manual.demo' => true, 'payments.manual.esewa_id' => 'ESEWA-OWNER-1',
            'pdf-translation.gemini_key' => 'fake-key']);
        Http::preventStrayRequests();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Stop at the line and check both sides.']]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'totalTokenCount' => 15],
        ])]);
        [$school, , $lesson] = $this->schoolWithLesson('practice');
        $learner = User::factory()->create(['is_active' => true, 'name' => 'Asha Sharma', 'email' => 'asha.sharma@gmail.com']);
        $this->assertFalse($learner->hasPremium());

        // 1. Enroll (simulated payment) -> Premium while enrolled.
        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))->assertRedirect();
        $this->assertTrue($learner->fresh()->hasPremium());

        // 2. Book the lesson -> practice booking on the bookings page.
        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'))
            ->assertSessionHas('success', 'Practice booking confirmed');
        $booking = LessonBooking::where('learner_id', $learner->id)->sole();
        $this->actingAs($learner)->get(route('learn.lessons.bookings'))
            ->assertOk()->assertSee('Practice booking confirmed')->assertSee('Workflow Driving School');

        // 3. Payment simulation: a practice booking cannot be paid
        // online, and the manual Premium simulation is not live money.
        $this->actingAs($learner)->post(route('learn.lesson-payment.checkout', $booking->id), ['gateway' => 'khalti'])
            ->assertStatus(422);
        $this->assertSame(0, SchoolLessonPayment::count());
        $this->actingAs($learner)->post(route('learn.payments.manual'), [
            'method' => 'esewa', 'sender_name' => 'Asha Sharma', 'sender' => '9800000001', 'reference' => 'SIM-TXN-1',
        ])->assertRedirect();
        $payment = PremiumPayment::where('user_id', $learner->id)->sole();
        $this->assertFalse((bool) $payment->live);
        $this->assertSame('Pending', $payment->status);

        // 4. Admin approves the simulated payment -> lifetime Premium,
        // still zero real revenue.
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $payment))
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Paid', $payment->fresh()->status);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['simulated_paisa'] === 50000);

        // 5. AI assistant with a fake provider: turn completes, the
        // answer is shown, and usage is logged. No real API call.
        $this->actingAs($learner)->post(route('learn.premium.message'), ['message' => 'What should I do at a stop sign?'])
            ->assertRedirect();
        $turn = PremiumChatTurn::where('user_id', $learner->id)->sole();
        $this->assertSame('Complete', $turn->status);
        $this->assertSame('Stop at the line and check both sides.', $turn->answer);
        $this->actingAs($learner)->get(route('learn.premium.chat'))->assertOk()
            ->assertSee('Stop at the line and check both sides.');
        $log = AiUsageLog::where('feature', 'learner_chat')->sole();
        $this->assertSame('success', $log->status);
        $this->assertSame($learner->id, $log->user_id);
        Http::assertSentCount(1);

        // 6. Cancel -> seat freed for another learner.
        $this->actingAs($learner)->delete(route('learn.lessons.cancel', $booking->id))->assertRedirect();
        $this->assertSame('Cancelled', $booking->fresh()->status);
        $this->assertNull($booking->fresh()->active_lesson_id);
        $other = User::factory()->create(['is_active' => true, 'name' => 'Bikash Thapa', 'email' => 'bikash.thapa@gmail.com']);
        $this->actingAs($other)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'))
            ->assertSessionHas('success', 'Practice booking confirmed');
        $this->assertSame('Booked', LessonBooking::where('learner_id', $other->id)->sole()->status);
    }

    public function test_live_booking_gateway_payment_then_cancel_and_admin_refund(): void
    {
        config(['schools.payments_enabled' => true, 'schools.payments_live' => true,
            'payments.khalti_key' => 'test-secret', 'payments.esewa_code' => 'EPAYTEST', 'payments.esewa_secret' => 'test-secret']);
        Http::preventStrayRequests();
        Http::fake([
            '*/epayment/initiate/' => Http::response(['pidx' => 'pidx-workflow', 'payment_url' => 'https://test-pay.khalti.com/checkout/workflow']),
            '*/epayment/lookup/' => Http::response(['status' => 'Completed', 'pidx' => 'pidx-workflow', 'total_amount' => 150000, 'transaction_id' => 'txn-workflow', 'refunded' => false]),
        ]);
        [, $instructor, $lesson] = $this->schoolWithLesson('live', 'Live Workflow School', 1500);
        $learner = User::factory()->create(['is_active' => true, 'name' => 'Chitra Rai', 'email' => 'chitra.rai@gmail.com']);

        // Book over HTTP (live mode), then checkout at the server price.
        $this->actingAs($learner)->post(route('learn.lessons.book', $lesson->id))
            ->assertRedirect(route('learn.lessons.bookings'));
        $booking = LessonBooking::where('learner_id', $learner->id)->sole();
        $this->assertSame('live', $booking->booking_mode);
        $this->actingAs($learner)->post(route('learn.lesson-payment.checkout', $booking->id), ['gateway' => 'khalti', 'amount' => 1])
            ->assertRedirect();
        $payment = SchoolLessonPayment::sole();
        $this->assertSame(150000, $payment->amount_paisa);
        $this->assertTrue((bool) $payment->live);

        // Start sends the learner to the (faked) gateway; verify is
        // what marks it Paid, with the commission/payout split.
        $this->actingAs($learner)->post(route('learn.lesson-payment.start', $payment->id))
            ->assertRedirect('https://test-pay.khalti.com/checkout/workflow');
        $this->assertSame('Pending', $payment->fresh()->status);
        $this->actingAs($learner)->post(route('learn.lesson-payment.verify', $payment->id))
            ->assertSessionHas('success');
        $payment->refresh();
        $this->assertSame('Paid', $payment->status);
        $this->assertSame(15000, $payment->commission_paisa);
        $this->assertSame(135000, $payment->school_payout_paisa);
        Http::assertSentCount(2);

        // Dashboard revenue counts only the commission slice.
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 15000 && $r['commission_paisa'] === 15000
                && $r['bookings_paisa'] === 150000 && $r['school_payout_paisa'] === 135000);

        // Cancelling requests a refund; the admin records it and the
        // revenue disappears. The instructor was notified of the
        // live booking (unlike practice).
        $this->actingAs($learner)->delete(route('learn.lessons.cancel', $booking->id))->assertRedirect();
        $this->assertSame('RefundRequested', $payment->fresh()->status);
        $this->actingAs($admin)->post(route('admin.school-payments.refund', $payment->id), [
            'refund_reference' => 'refund-workflow', 'confirmed' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('Refunded', $payment->fresh()->status);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['bookings_paisa'] === 0);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $instructor->id]);
    }

    public function test_admin_workflow_approve_school_revenue_exclusion_and_refund(): void
    {
        config(['payments.lifetime' => true]);
        Http::preventStrayRequests();
        Http::fake();
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $owner = User::factory()->create(['is_active' => true, 'name' => 'Hari Bahadur', 'email' => 'hari.bahadur@gmail.com']);

        // Create -> Pending (owner locked out) -> approve -> owner in
        // -> suspend -> owner locked out again -> approve again.
        $this->actingAs($admin)->post(route('admin.schools.store'), [
            'name' => 'Admin Workflow Academy', 'owner_email' => $owner->email,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $school = DrivingSchool::where('name', 'Admin Workflow Academy')->firstOrFail();
        $this->assertSame('Pending', $school->status);
        $this->actingAs($owner)->get(route('learn.school.dashboard'))->assertForbidden();

        $this->actingAs($admin)->patch(route('admin.schools.update', $school), [
            'name' => $school->name, 'status' => 'Approved',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get(route('learn.school.dashboard'))->assertOk()->assertSee('Admin Workflow Academy');

        $this->actingAs($admin)->patch(route('admin.schools.update', $school), [
            'name' => $school->name, 'status' => 'Suspended',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get(route('learn.school.dashboard'))->assertForbidden();

        $this->actingAs($admin)->patch(route('admin.schools.update', $school), [
            'name' => $school->name, 'status' => 'Approved',
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->get(route('learn.school.dashboard'))->assertOk();

        // Record a real manual Premium payment -> counted as revenue.
        $learner = User::factory()->create(['is_active' => true, 'name' => 'Deepak KC', 'email' => 'deepak.kc@gmail.com']);
        $this->actingAs($admin)->post(route('admin.payments.record-manual'), [
            'email' => $learner->email, 'amount_rs' => 500, 'method' => 'bank', 'reference' => 'TXN-WORKFLOW-1',
        ])->assertRedirect()->assertSessionHas('success');
        $payment = PremiumPayment::where('user_id', $learner->id)->sole();
        $this->assertTrue($learner->fresh()->hasPremium());
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 50000 && $r['premium_manual_paisa'] === 50000);

        // Exclude from revenue -> zero; re-include -> counted again.
        $this->actingAs($admin)->post(route('admin.payments.revenue-exclusion', $payment), [
            'excluded' => 1, 'reason' => 'Owner test payment',
        ])->assertRedirect()->assertSessionHas('success');
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0);
        $this->actingAs($admin)->post(route('admin.payments.revenue-exclusion', $payment), ['excluded' => 0])
            ->assertRedirect()->assertSessionHas('success');
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 50000);

        // Refund the manual payment (recorded, no provider call) ->
        // access revoked and revenue back to zero.
        $this->actingAs($admin)->post(route('admin.payments.refund', $payment), ['reason' => 'Returned to wallet'])
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Refunded', $payment->fresh()->status);
        $this->assertFalse($learner->fresh()->hasPremium());
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertViewHas('revenue', fn ($r) => $r['total_paisa'] === 0 && $r['premium_manual_paisa'] === 0);
        Http::assertNothingSent();
    }
}

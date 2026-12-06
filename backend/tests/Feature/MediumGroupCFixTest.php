<?php
namespace Tests\Feature;

use App\Mail\SupportTicketReply;
use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PremiumPayment, PrivateLessonRequest, SchoolMembership, SupportTicket, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class MediumGroupCFixTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'Admin', 'is_active' => true]);
    }

    private function manualPayment(User $user, bool $live, ?string $reference = null): PremiumPayment
    {
        return PremiumPayment::create([
            'id' => (string) Str::uuid(), 'user_id' => $user->id, 'gateway' => 'manual',
            'live' => $live, 'amount_paisa' => 50000, 'access_days' => 0, 'status' => 'Pending',
            'provider_id' => $reference, 'manual_method' => 'esewa', 'manual_sender' => '9800000001',
            'manual_sender_name' => 'Test Learner',
        ]);
    }

    // Group C 4: demo manual Premium must not be approvable after launch.
    public function test_demo_manual_payment_refused_after_launch_but_approvable_in_demo(): void
    {
        config(['payments.lifetime' => true, 'payments.live' => false, 'payments.manual.demo' => true]);
        $admin = $this->admin();

        $demoUser = User::factory()->create(['is_active' => true]);
        $demo = $this->manualPayment($demoUser, false, 'DEMO-1');
        $this->actingAs($admin)->get(route('admin.premium-payments.index'))->assertOk()->assertSee('demo');
        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $demo))->assertSessionHas('success');
        $this->assertSame('Paid', $demo->fresh()->status);
        $this->assertTrue($demoUser->fresh()->hasPremium());

        // Launch: real receiving details configured (demo mode off).
        config(['payments.manual.demo' => false]);
        $lateUser = User::factory()->create(['is_active' => true]);
        $late = $this->manualPayment($lateUser, false, 'DEMO-2');
        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $late))->assertSessionHas('error');
        $this->assertSame('Pending', $late->fresh()->status);
        $this->assertFalse($lateUser->fresh()->hasPremium());

        // A real (live) manual payment still approves after launch.
        $realUser = User::factory()->create(['is_active' => true]);
        $real = $this->manualPayment($realUser, true, 'REAL-1');
        $this->actingAs($admin)->post(route('admin.payments.manual-approve', $real))->assertSessionHas('success');
        $this->assertSame('Paid', $real->fresh()->status);
    }

    // Group C 4: reference dedupe is normalized across manual payments.
    public function test_manual_reference_dedupe_normalizes_case_spaces_and_hyphens(): void
    {
        config(['payments.amount_paisa' => 50000, 'payments.lifetime' => true, 'payments.manual.enabled' => true,
            'payments.manual.demo' => true, 'payments.manual.esewa_id' => 'ESEWA-1',
            'payments.manual.khalti_id' => null, 'payments.manual.bank_details' => null]);
        $submit = fn (User $user, string $reference) => $this->actingAs($user)
            ->post(route('learn.payments.manual'), ['method' => 'esewa', 'sender_name' => 'Test', 'sender' => '9800000001', 'reference' => $reference]);

        $first = User::factory()->create(['is_active' => true]);
        $submit($first, ' txn-123 ')->assertRedirect();
        $payment = PremiumPayment::firstOrFail();
        $this->assertSame('txn-123', $payment->provider_id);
        $this->assertFalse($payment->live);

        $second = User::factory()->create(['is_active' => true]);
        $submit($second, 'TXN 123')->assertSessionHasErrors('reference');
        $this->assertSame(1, PremiumPayment::where('gateway', 'manual')->count());

        // A gateway payment id does not block a manual reference.
        PremiumPayment::create(['id' => (string) Str::uuid(), 'user_id' => $first->id, 'gateway' => 'khalti',
            'live' => false, 'amount_paisa' => 50000, 'access_days' => 0, 'provider_id' => 'TXN999']);
        $third = User::factory()->create(['is_active' => true]);
        $submit($third, 'txn-999')->assertRedirect();
        $this->assertSame(2, PremiumPayment::where('gateway', 'manual')->count());
    }

    // Group C 5: public deletion/support reply is emailed to the requester.
    public function test_public_ticket_reply_is_emailed_only_when_message_present(): void
    {
        Mail::fake();
        $admin = $this->admin();
        $ticket = SupportTicket::create(['user_id' => null, 'requester_email' => 'gone@example.test',
            'type' => 'Data deletion', 'subject' => 'Data deletion request', 'message' => 'Delete everything.', 'status' => 'New']);

        $this->actingAs($admin)->post('/admin/support/'.$ticket->id,
            ['status' => 'In Progress', 'message' => 'We are checking your request.'])->assertRedirect();
        Mail::assertSent(SupportTicketReply::class, fn ($mail) => $mail->hasTo('gone@example.test')
            && $mail->message === 'We are checking your request.'
            && $mail->envelope()->subject === 'Re: Data deletion request');
        Mail::assertSentCount(1);

        // Status-only update sends no email.
        $this->actingAs($admin)->post('/admin/support/'.$ticket->id, ['status' => 'Resolved'])->assertRedirect();
        Mail::assertSentCount(1);

        // An account ticket is notified in-app, not emailed, even if a
        // requester email happens to be stored.
        $user = User::factory()->create(['is_active' => true]);
        $accountTicket = SupportTicket::create(['user_id' => $user->id, 'requester_email' => 'gone@example.test',
            'type' => 'Other', 'subject' => 'Help', 'message' => 'Broken.', 'status' => 'New']);
        $this->actingAs($admin)->post('/admin/support/'.$accountTicket->id,
            ['status' => 'In Progress', 'message' => 'Looking into it.'])->assertRedirect();
        Mail::assertSentCount(1);
    }

    private function offering(string $mode = 'practice', string $status = 'Approved'): array
    {
        $teacher = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Mode School '.Str::random(6), 'status' => $status, 'booking_mode' => $mode]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $teacher->id, 'role' => 'Instructor']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Car', 'registration' => 'REG-'.Str::random(8), 'transmission' => 'Manual']);
        return [$teacher, $school, $car];
    }

    // Group C 6: practice booking cannot reschedule into a now-live seat.
    public function test_practice_booking_cannot_reschedule_after_school_goes_live(): void
    {
        [$teacher, $school, $car] = $this->offering('practice');
        $learner = User::factory()->create(['is_active' => true]);
        $slots = collect([2, 3])->map(fn ($days) => DrivingLesson::create(['lesson_vehicle_id' => $car->id,
            'starts_at' => now()->addDays($days), 'ends_at' => now()->addDays($days)->addHour(),
            'price_npr' => 1000, 'meeting_point' => 'School']));
        $booking = LessonBooking::create(['driving_lesson_id' => $slots[0]->id, 'active_lesson_id' => $slots[0]->id,
            'learner_id' => $learner->id, 'status' => 'Booked', 'booking_mode' => 'practice']);

        $school->update(['booking_mode' => 'live']);
        $this->actingAs($learner)->post(route('learn.lessons.reschedule.save', $booking), ['lesson_id' => $slots[1]->id])
            ->assertSessionHasErrors('lesson_id');
        $this->assertSame($slots[0]->id, $booking->fresh()->driving_lesson_id);

        // A live booking at the now-live school reschedules as before.
        $booking->update(['booking_mode' => 'live']);
        $this->actingAs($learner)->post(route('learn.lessons.reschedule.save', $booking), ['lesson_id' => $slots[1]->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($slots[1]->id, $booking->fresh()->driving_lesson_id);
    }

    // Group C 6: acceptPrice re-checks school, instructor, vehicle, mode.
    public function test_accept_price_rechecks_offering_and_mode(): void
    {
        $cases = [
            'school no longer approved' => function ($teacher, $school, $car) { $school->update(['status' => 'Suspended']); },
            'instructor left the school' => function ($teacher, $school, $car) {
                SchoolMembership::where('user_id', $teacher->id)->where('driving_school_id', $school->id)->delete();
            },
            'vehicle reassigned' => function ($teacher, $school, $car) {
                $car->update(['instructor_id' => User::factory()->create(['is_active' => true])->id]);
            },
        ];
        foreach ($cases as $label => $mutate) {
            [$teacher, $school, $car] = $this->offering('practice');
            $learner = User::factory()->create(['is_active' => true]);
            $request = PrivateLessonRequest::create(['learner_id' => $learner->id, 'driving_school_id' => $school->id,
                'instructor_id' => $teacher->id, 'lesson_vehicle_id' => $car->id,
                'starts_at' => now()->addDays(2)->setTime(9, 0), 'duration_minutes' => 60,
                'meeting_point' => 'School', 'status' => 'PriceProposed', 'proposed_price_npr' => 1500,
                'booking_mode' => 'practice']);
            $mutate($teacher, $school, $car);
            $this->actingAs($learner)->post(route('learn.private-lessons.accept-price', $request))
                ->assertSessionHasErrors('request');
            $this->assertSame('PriceProposed', $request->fresh()->status, $label);
            $this->assertSame(0, LessonBooking::where('learner_id', $learner->id)->count(), $label);
        }

        // Unchanged practice offering still confirms.
        [$teacher, $school, $car] = $this->offering('practice');
        $learner = User::factory()->create(['is_active' => true]);
        $request = PrivateLessonRequest::create(['learner_id' => $learner->id, 'driving_school_id' => $school->id,
            'instructor_id' => $teacher->id, 'lesson_vehicle_id' => $car->id,
            'starts_at' => now()->addDays(2)->setTime(9, 0), 'duration_minutes' => 60,
            'meeting_point' => 'School', 'status' => 'PriceProposed', 'proposed_price_npr' => 1500,
            'booking_mode' => 'practice']);
        $this->actingAs($learner)->post(route('learn.private-lessons.accept-price', $request))->assertSessionHasNoErrors();
        $this->assertSame('Accepted', $request->fresh()->status);
    }

    // Low: Google/MFA landing for school staff.
    public function test_google_and_mfa_land_school_staff_on_school_dashboard(): void
    {
        [$teacher, $school] = $this->offering('practice');
        $teacher->forceFill(['google_id' => 'google-staff'])->save();

        config(['services.google.client_id' => 'test', 'services.google.client_secret' => 'test',
            'services.google.redirect' => 'http://localhost/learn/auth/google/callback']);
        $profile = (new \Laravel\Socialite\Two\User)->setRaw(['email_verified' => true])
            ->map(['id' => 'google-staff', 'email' => $teacher->email, 'name' => $teacher->name]);
        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('user')->once()->andReturn($profile);
        Socialite::shouldReceive('driver')->with('google')->once()->andReturn($provider);
        $this->withSession(['google_flow' => ['expires' => time() + 600, 'link' => null]])
            ->get(route('learn.google.callback'))->assertRedirect(route('learn.school.dashboard'));

        $secret = (new Google2FA)->generateSecretKey();
        $teacher->forceFill(['mfa_secret' => $secret])->save();
        $this->actingAs($teacher)->post(route('learn.mfa.verify'),
            ['code' => (new Google2FA)->getCurrentOtp($secret)])
            ->assertRedirect(route('learn.school.dashboard'));
    }

    // Low: Premium label follows hasPremium() enrollment rule.
    public function test_account_premium_label_not_included_after_school_flips_live(): void
    {
        $school = DrivingSchool::create(['name' => 'Flip School', 'status' => 'Approved', 'booking_mode' => 'live']);
        $learner = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $learner->id,
            'role' => 'Student', 'enrollment_status' => 'Active', 'booking_mode' => 'practice']);
        $this->assertFalse($learner->fresh()->hasPremium());
        $this->actingAs($learner)->get(route('learn.account'))->assertOk()
            ->assertSee('Not included')->assertDontSee('Included while enrollment is active')
            ->assertDontSee('Included with your school enrollment');

        $liveLearner = User::factory()->create(['is_active' => true]);
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $liveLearner->id,
            'role' => 'Student', 'enrollment_status' => 'Active', 'booking_mode' => 'live']);
        $this->actingAs($liveLearner)->get(route('learn.account'))->assertOk()
            ->assertSee('Included while enrollment is active');
    }

    // Low: dead mobile updateProfile trap removed.
    public function test_mobile_dead_update_profile_removed(): void
    {
        foreach (['lib/Services/Repo/auth_services_repo.dart', 'lib/Controllers/auth_controller.dart', 'lib/Services/globals.dart'] as $file) {
            $contents = file_get_contents(base_path('../mobile/'.$file));
            $this->assertStringNotContainsString('updateProfile', $contents, $file);
        }
    }
}

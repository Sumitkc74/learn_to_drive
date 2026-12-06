<?php
namespace Tests\Feature;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, SchoolJoinRequest, SchoolLessonPayment, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http};
use Tests\TestCase;

class AuditFixEnrollmentTest extends TestCase
{
    use RefreshDatabase;

    private function school(array $attrs = []): array
    {
        $owner = User::factory()->create(['is_active' => true]);
        $teacher = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        $school = DrivingSchool::create($attrs + ['name' => 'Audit Academy', 'status' => 'Approved']);
        foreach ([[$owner, 'Owner'], [$teacher, 'Instructor'], [$student, 'Student']] as [$user, $role]) {
            $school->memberships()->create(['user_id' => $user->id, 'role' => $role]);
        }
        return [$school, $owner, $teacher, $student];
    }

    private function action($user, $school, string $action, array $data = [])
    {
        return $this->actingAs($user)->postJson('/api/school-centre/'.$school->id.'/'.$action, $data);
    }

    private function batch($school, $teacher, string $name = 'Batch'): int
    {
        $course = DB::table('school_courses')->insertGetId(['driving_school_id' => $school->id, 'title' => 'Course '.$name, 'description' => 'Basics']);
        return DB::table('school_batches')->insertGetId(['school_course_id' => $course, 'instructor_id' => $teacher->id,
            'name' => $name, 'starts_on' => now()->subWeek()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(), 'capacity' => 10]);
    }

    public function test_direct_enroll_clears_pending_notifies_staff_and_records_ledger(): void
    {
        config(['schools.enrollment_fee_paisa' => 10000]);
        [$school, $owner] = $this->school();
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->postJson(route('learn.schools.join-request', $school->id))->assertOk();
        // Staff were notified about the join request.
        $this->assertDatabaseHas('school_notifications', ['user_id' => $owner->id]);
        DB::table('school_invitations')->insert(['driving_school_id' => $school->id, 'user_id' => $learner->id,
            'role' => 'Instructor', 'status' => 'Pending', 'expires_at' => now()->addDays(7)]);

        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))->assertRedirect();

        $this->assertDatabaseHas('school_memberships', ['user_id' => $learner->id, 'role' => 'Student',
            'enrollment_source' => 'discovery', 'enrollment_fee_paisa' => 10000, 'enrollment_status' => 'Active']);
        $this->assertDatabaseHas('school_join_requests', ['user_id' => $learner->id, 'status' => 'Expired', 'pending_key' => null]);
        $this->assertDatabaseHas('school_invitations', ['user_id' => $learner->id, 'status' => 'Expired']);
        $this->assertDatabaseHas('school_enrollment_fee_ledger', ['user_id' => $learner->id, 'amount_paisa' => 10000, 'source' => 'discovery']);
        $this->assertSame(2, DB::table('school_notifications')->where('user_id', $owner->id)->count());
    }

    public function test_admin_cannot_enroll_or_join_as_fee_owing_student(): void
    {
        [$school] = $this->school();
        $admin = User::factory()->create(['is_active' => true, 'role' => 'Admin']);
        $this->actingAs($admin)->post(route('learn.schools.enroll', $school->id))->assertForbidden();
        $this->actingAs($admin)->postJson(route('learn.schools.join-request', $school->id))->assertForbidden();
        $this->assertDatabaseMissing('school_memberships', ['user_id' => $admin->id]);
    }

    public function test_join_request_snapshots_fee_expires_and_approve_applies_snapshot_terms(): void
    {
        [$school, $owner, $teacher] = $this->school(['enrollment_fee_paisa' => 25000]);
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->postJson(route('learn.schools.join-request', $school->id))->assertOk();
        $this->actingAs($learner)->postJson(route('learn.schools.join-request', $school->id))->assertUnprocessable();
        $join = SchoolJoinRequest::where('user_id', $learner->id)->firstOrFail();
        $this->assertSame(25000, $join->enrollment_fee_paisa);
        $this->assertNotNull($join->expires_at);
        $this->assertSame($school->id.':'.$learner->id, $join->pending_key);

        // Fee changes after the request; learner meanwhile became an
        // instructor of a batch. Approval applies the snapshot terms.
        $school->update(['enrollment_fee_paisa' => 40000]);
        $school->memberships()->create(['user_id' => $learner->id, 'role' => 'Instructor']);
        $batch = $this->batch($school, $learner);
        $this->action($owner, $school, 'join-approve', ['request_id' => $join->id])->assertOk();
        $this->assertDatabaseHas('school_memberships', ['user_id' => $learner->id, 'role' => 'Student',
            'enrollment_fee_paisa' => 25000, 'enrollment_source' => 'discovery']);
        $this->assertDatabaseHas('school_batches', ['id' => $batch, 'instructor_id' => null]);
        $this->assertDatabaseHas('school_join_requests', ['id' => $join->id, 'status' => 'Approved', 'pending_key' => null]);
        $this->assertDatabaseHas('school_enrollment_fee_ledger', ['user_id' => $learner->id, 'amount_paisa' => 25000]);
    }

    public function test_join_approve_rejects_expired_and_ineligible_applicants(): void
    {
        [$school, $owner] = $this->school();
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->postJson(route('learn.schools.join-request', $school->id))->assertOk();
        $join = SchoolJoinRequest::where('user_id', $learner->id)->firstOrFail();
        DB::table('school_join_requests')->where('id', $join->id)->update(['expires_at' => now()->subDay()]);
        $this->action($owner, $school, 'join-approve', ['request_id' => $join->id])->assertUnprocessable();
        $this->assertDatabaseHas('school_join_requests', ['id' => $join->id, 'status' => 'Expired', 'pending_key' => null]);
        $this->assertDatabaseMissing('school_memberships', ['user_id' => $learner->id]);

        $inactive = User::factory()->create(['is_active' => true]);
        $this->actingAs($inactive)->postJson(route('learn.schools.join-request', $school->id))->assertOk();
        $join2 = SchoolJoinRequest::where('user_id', $inactive->id)->firstOrFail();
        $inactive->update(['is_active' => false]);
        $this->action($owner, $school, 'join-approve', ['request_id' => $join2->id])->assertUnprocessable();
        $this->assertDatabaseMissing('school_memberships', ['user_id' => $inactive->id]);
    }

    public function test_invitation_accept_applies_invited_role_to_existing_student(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $batch = $this->batch($school, $teacher);
        DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $student->id]);
        $invite = DB::table('school_invitations')->insertGetId(['driving_school_id' => $school->id, 'user_id' => $student->id,
            'role' => 'Instructor', 'status' => 'Pending', 'expires_at' => now()->addDays(7)]);
        SchoolJoinRequest::create(['driving_school_id' => $school->id, 'user_id' => $student->id, 'status' => 'Pending',
            'pending_key' => $school->id.':'.$student->id, 'expires_at' => now()->addDays(30)]);

        $this->actingAs($student)->postJson('/api/school-centre/invitations/'.$invite, ['decision' => 'accept'])->assertOk();

        $this->assertDatabaseHas('school_memberships', ['user_id' => $student->id, 'role' => 'Instructor', 'enrollment_status' => 'Ended']);
        $this->assertDatabaseMissing('school_batch_members', ['school_batch_id' => $batch, 'user_id' => $student->id]);
        $this->assertDatabaseHas('school_join_requests', ['user_id' => $student->id, 'status' => 'Expired']);
        $this->assertDatabaseHas('school_invitations', ['id' => $invite, 'status' => 'Accepted']);
    }

    public function test_member_removal_detaches_batches_clears_instructor_and_notifies(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $batch = $this->batch($school, $teacher);
        DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $student->id]);
        $studentMembership = SchoolMembership::where('user_id', $student->id)->firstOrFail();
        $teacherMembership = SchoolMembership::where('user_id', $teacher->id)->firstOrFail();

        $this->actingAs($owner)->delete(route('learn.school.members.remove', $studentMembership->id), ['school_id' => $school->id])->assertRedirect();
        $this->assertDatabaseMissing('school_batch_members', ['school_batch_id' => $batch, 'user_id' => $student->id]);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $student->id]);

        $this->actingAs($owner)->delete(route('learn.school.members.remove', $teacherMembership->id), ['school_id' => $school->id])->assertRedirect();
        $this->assertDatabaseHas('school_batches', ['id' => $batch, 'instructor_id' => null]);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $teacher->id]);
        // Scheduling into an instructor-less batch fails clearly.
        $this->action($owner, $school, 'session', ['batch_id' => $batch,
            'starts_at' => now('Asia/Kathmandu')->addDay()->format('Y-m-d\TH:i'), 'duration' => 60, 'location' => 'School'])
            ->assertUnprocessable();
    }

    public function test_role_demotion_records_fee_and_same_role_is_noop(): void
    {
        [$school, $owner, $teacher] = $this->school(['enrollment_fee_paisa' => 30000]);
        $batch = $this->batch($school, $teacher);
        $before = DB::table('school_notifications')->where('user_id', $teacher->id)->count();
        $this->action($owner, $school, 'role', ['user_id' => $teacher->id, 'role' => 'Instructor'])->assertOk();
        $this->assertSame($before, DB::table('school_notifications')->where('user_id', $teacher->id)->count());

        $this->action($owner, $school, 'role', ['user_id' => $teacher->id, 'role' => 'Student'])->assertOk();
        $this->assertDatabaseHas('school_memberships', ['user_id' => $teacher->id, 'role' => 'Student',
            'enrollment_source' => 'role-change', 'enrollment_fee_paisa' => 30000, 'enrollment_status' => 'Active']);
        $this->assertDatabaseHas('school_enrollment_fee_ledger', ['user_id' => $teacher->id, 'amount_paisa' => 30000, 'source' => 'role-change']);
        $this->assertDatabaseHas('school_batches', ['id' => $batch, 'instructor_id' => null]);
    }

    public function test_end_enrollment_detaches_batches_and_stops_premium(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $batch = $this->batch($school, $teacher);
        DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $student->id]);
        $this->assertTrue($student->hasPremium());
        $this->action($owner, $school, 'end-enrollment', ['user_id' => $student->id])->assertOk();
        $this->assertDatabaseHas('school_memberships', ['user_id' => $student->id, 'enrollment_status' => 'Ended']);
        $this->assertDatabaseMissing('school_batch_members', ['school_batch_id' => $batch, 'user_id' => $student->id]);
        $this->assertDatabaseHas('school_notifications', ['user_id' => $student->id]);
        $this->assertFalse($student->fresh()->hasPremium());
        // Ending again is a no-op with no duplicate notification.
        $count = DB::table('school_notifications')->where('user_id', $student->id)->count();
        $this->action($owner, $school, 'end-enrollment', ['user_id' => $student->id])->assertOk();
        $this->assertSame($count, DB::table('school_notifications')->where('user_id', $student->id)->count());
    }

    public function test_instructor_read_scope_and_proposed_rates_hidden(): void
    {
        [$school, $owner, $teacher, $student] = $this->school(['proposed_commission_percent' => 20,
            'rates_declined_reason' => 'secret reason']);
        $otherTeacher = User::factory()->create(['is_active' => true]);
        $otherStudent = User::factory()->create(['is_active' => true]);
        $school->memberships()->create(['user_id' => $otherTeacher->id, 'role' => 'Instructor']);
        $school->memberships()->create(['user_id' => $otherStudent->id, 'role' => 'Student']);
        $mine = $this->batch($school, $teacher, 'Mine');
        $theirs = $this->batch($school, $otherTeacher, 'Theirs');
        DB::table('school_batch_members')->insert([
            ['school_batch_id' => $mine, 'user_id' => $student->id],
            ['school_batch_id' => $theirs, 'user_id' => $otherStudent->id],
        ]);

        $this->actingAs($teacher)->getJson('/api/school-centre/'.$school->id)->assertOk()
            ->assertJsonCount(1, 'data.batches')
            ->assertJsonPath('data.batches.0.id', $mine)
            ->assertJsonCount(1, 'data.roster')
            ->assertDontSee('proposed_commission_percent')
            ->assertDontSee('secret reason');
        $this->actingAs($student)->getJson('/api/school-centre/'.$school->id)->assertOk()
            ->assertDontSee('proposed_commission_percent');
        $this->actingAs($owner)->getJson('/api/school-centre/'.$school->id)->assertOk()
            ->assertJsonPath('data.school.proposed_commission_percent', 20)
            ->assertJsonCount(2, 'data.batches');

        // Dashboard: instructor sees only own-batch students, no emails.
        $this->actingAs($teacher)->get(route('learn.school.dashboard', ['school_id' => $school->id]))
            ->assertOk()->assertSee($student->name)->assertDontSee($otherStudent->name)
            ->assertDontSee($student->email)->assertDontSee($owner->email);
    }

    public function test_report_counts_completed_excused_paid_at_and_fee_ledger(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $batch = $this->batch($school, $teacher);
        DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $student->id]);
        $inPeriod = now('Asia/Kathmandu')->startOfMonth()->addHours(12)->utc();
        $session = DB::table('school_class_sessions')->insertGetId(['school_batch_id' => $batch,
            'starts_at' => $inPeriod, 'ends_at' => $inPeriod->copy()->addHour(), 'location' => 'School']);
        DB::table('school_attendance')->insert(['school_class_session_id' => $session, 'user_id' => $student->id,
            'status' => 'Excused', 'marked_by' => $teacher->id]);

        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Car', 'registration' => 'AUDIT-1', 'transmission' => 'Manual']);
        foreach (['Booked', 'Completed', 'Cancelled'] as $i => $status) {
            $lesson = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => $inPeriod->copy()->addHours($i),
                'ends_at' => $inPeriod->copy()->addHours($i + 1), 'price_npr' => 1000, 'meeting_point' => 'School']);
            LessonBooking::create(['driving_lesson_id' => $lesson->id, 'learner_id' => $student->id,
                'active_lesson_id' => $status === 'Booked' ? $lesson->id : null, 'status' => $status]);
        }
        // Invoice created last month, paid today: counts in this period.
        $booking = LessonBooking::firstOrFail();
        $payment = new SchoolLessonPayment;
        $payment->forceFill(['id' => (string) \Illuminate\Support\Str::uuid(), 'lesson_booking_id' => $booking->id,
            'amount_paisa' => 100000, 'gateway' => 'khalti', 'live' => true, 'status' => 'Paid',
            'commission_paisa' => 10000, 'school_payout_paisa' => 90000, 'paid_at' => now()])->save();
        DB::table('school_lesson_payments')->where('id', $payment->id)
            ->update(['created_at' => now()->subMonths(2), 'updated_at' => now()->subMonths(2)]);

        $membership = SchoolMembership::where('user_id', $student->id)->firstOrFail();
        DB::table('school_enrollment_fee_ledger')->insert(['driving_school_id' => $school->id, 'user_id' => $student->id,
            'school_membership_id' => $membership->id, 'amount_paisa' => 10000, 'source' => 'discovery',
            'created_at' => now(), 'updated_at' => now()]);
        $membership->update(['enrollment_source' => 'discovery', 'enrollment_fee_paisa' => 10000]);

        $from = now('Asia/Kathmandu')->startOfMonth()->toDateString();
        $to = now('Asia/Kathmandu')->toDateString();
        $this->actingAs($owner)->getJson('/api/school-centre/'.$school->id.'/report?from='.$from.'&to='.$to)
            ->assertOk()
            ->assertJsonPath('data.metrics.Booked lessons', 1)
            ->assertJsonPath('data.metrics.Completed lessons', 1)
            ->assertJsonPath('data.metrics.Booked or completed lessons', 2)
            ->assertJsonPath('data.metrics.Cancelled bookings', 1)
            ->assertJsonPath('data.metrics.Excused attendance', 1)
            ->assertJsonPath('data.metrics.Paid live invoices (NPR)', 1000)
            ->assertJsonPath('data.metrics.Enrollment fees owed (NPR)', 100)
            ->assertJsonPath('data.metrics.Enrollment fees owed — current snapshot (NPR)', 100);
    }

    public function test_attendance_lock_created_at_and_feedback_rules(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $batch = $this->batch($school, $teacher);
        DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $student->id]);
        $session = DB::table('school_class_sessions')->insertGetId(['school_batch_id' => $batch,
            'starts_at' => now()->subHours(2), 'ends_at' => now()->subHour(), 'location' => 'School']);

        $this->action($teacher, $school, 'attendance', ['session_id' => $session, 'user_id' => $student->id, 'status' => 'Present'])->assertOk();
        $createdAt = DB::table('school_attendance')->value('created_at');
        $past = now()->subDays(2);
        DB::table('school_attendance')->update(['created_at' => $past]);
        $this->action($teacher, $school, 'attendance', ['session_id' => $session, 'user_id' => $student->id, 'status' => 'Present'])->assertOk();
        $this->assertSame($past->format('Y-m-d H:i:s'),
            \Carbon\Carbon::parse(DB::table('school_attendance')->value('created_at'))->format('Y-m-d H:i:s'));
        $this->assertNotNull($createdAt);

        // Owner feedback: attributed to batch instructor, recorded by owner;
        // skill case-normalized into one row.
        $base = '/api/school-centre/'.$school->id.'/students/'.$student->id;
        $this->actingAs($owner)->postJson($base.'/feedback', ['session_id' => $session, 'skill' => ' parking ',
            'assessment' => 'Developing', 'notes' => 'Slow control.'])->assertOk();
        $this->actingAs($owner)->postJson($base.'/feedback', ['session_id' => $session, 'skill' => 'PARKING',
            'assessment' => 'Confident', 'notes' => 'Better.'])->assertOk();
        $this->assertDatabaseCount('school_lesson_feedback', 1);
        $this->assertDatabaseHas('school_lesson_feedback', ['skill' => 'Parking', 'instructor_id' => $teacher->id,
            'recorded_by' => $owner->id, 'assessment' => 'Confident']);

        // Present -> Absent removes the feedback from readiness.
        $this->action($teacher, $school, 'attendance', ['session_id' => $session, 'user_id' => $student->id, 'status' => 'Absent'])->assertOk();
        $this->actingAs($owner)->getJson($base.'/readiness')->assertOk()->assertJsonCount(0, 'data.feedback.data');

        // Attendance locks 7 days after the class ends.
        DB::table('school_class_sessions')->where('id', $session)
            ->update(['starts_at' => now()->subDays(9), 'ends_at' => now()->subDays(9)->addHour()]);
        $this->action($teacher, $school, 'attendance', ['session_id' => $session, 'user_id' => $student->id, 'status' => 'Present'])
            ->assertUnprocessable();
    }

    public function test_commission_snapshot_survives_rate_change_before_verification(): void
    {
        config(['schools.payments_enabled' => true, 'schools.payments_live' => false,
            'payments.khalti_key' => 'test-secret', 'payments.esewa_code' => 'EPAYTEST', 'payments.esewa_secret' => 'test-secret']);
        Http::preventStrayRequests();
        [$school, $owner, $teacher, $student] = $this->school(['commission_percent' => 15, 'booking_mode' => 'live']);
        $car = LessonVehicle::create(['driving_school_id' => $school->id, 'instructor_id' => $teacher->id,
            'name' => 'Car', 'registration' => 'AUDIT-2', 'transmission' => 'Manual']);
        $lesson = DrivingLesson::create(['lesson_vehicle_id' => $car->id, 'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(), 'price_npr' => 1000, 'meeting_point' => 'School']);
        $booking = LessonBooking::create(['driving_lesson_id' => $lesson->id, 'learner_id' => $student->id,
            'active_lesson_id' => $lesson->id, 'commission_percent_snapshot' => 15]);
        $this->actingAs($student)->post(route('learn.lesson-payment.checkout', $booking->id), ['gateway' => 'khalti'])->assertRedirect();
        $payment = SchoolLessonPayment::firstOrFail();
        $this->assertSame(15, $payment->commission_percent_snapshot);
        $payment->update(['provider_id' => 'pidx-audit']);
        // Rate changes after booking/checkout, before verification.
        $school->update(['commission_percent' => 50]);
        Http::fake(['*/epayment/lookup/' => Http::response(['status' => 'Completed', 'pidx' => 'pidx-audit',
            'total_amount' => 100000, 'transaction_id' => 'txn-audit', 'refunded' => false])]);
        $this->post(route('learn.lesson-payment.verify', $payment->id))->assertSessionHas('success');
        $this->assertSame(15000, $payment->fresh()->commission_paisa);
        $this->assertSame(85000, $payment->fresh()->school_payout_paisa);
    }

    public function test_rate_proposal_guards_and_dedupe_and_invite_dedupe(): void
    {
        $admin = User::factory()->create(['is_active' => true, 'role' => 'Admin']);
        $pending = DrivingSchool::create(['name' => 'Pending School', 'status' => 'Pending']);
        $this->actingAs($admin)->post(route('admin.schools.propose-rates', $pending->id), ['commission_percent' => 15])
            ->assertSessionHasErrors();
        $ownerless = DrivingSchool::create(['name' => 'Ownerless School', 'status' => 'Approved']);
        $this->actingAs($admin)->post(route('admin.schools.propose-rates', $ownerless->id), ['commission_percent' => 15])
            ->assertSessionHasErrors();

        [$school, $owner] = $this->school();
        $this->actingAs($admin)->post(route('admin.schools.propose-rates', $school->id), ['commission_percent' => 15])->assertRedirect();
        $count = DB::table('school_notifications')->where('user_id', $owner->id)->count();
        $this->actingAs($admin)->post(route('admin.schools.propose-rates', $school->id), ['commission_percent' => 15])->assertRedirect();
        $this->assertSame($count, DB::table('school_notifications')->where('user_id', $owner->id)->count());

        $invitee = User::factory()->create(['is_active' => true]);
        $this->action($owner, $school, 'invite', ['email' => $invitee->email, 'role' => 'Student'])->assertOk();
        $this->action($owner, $school, 'invite', ['email' => $invitee->email, 'role' => 'Student'])->assertOk();
        $this->assertSame(1, DB::table('school_notifications')->where('user_id', $invitee->id)->count());
    }

    public function test_session_create_and_cancel_notify_instructor(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $batch = $this->batch($school, $teacher);
        DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $student->id]);
        $this->action($owner, $school, 'session', ['batch_id' => $batch,
            'starts_at' => now('Asia/Kathmandu')->addDay()->format('Y-m-d\TH:i'), 'duration' => 60, 'location' => 'School'])->assertOk();
        $this->assertDatabaseHas('school_notifications', ['user_id' => $teacher->id]);
        $session = DB::table('school_class_sessions')->value('id');
        $before = DB::table('school_notifications')->where('user_id', $teacher->id)->count();
        $this->action($owner, $school, 'cancel-session', ['session_id' => $session])->assertOk();
        $this->assertSame($before + 1, DB::table('school_notifications')->where('user_id', $teacher->id)->count());
    }

    public function test_long_school_name_notification_truncates_and_timestamps_render_nepal(): void
    {
        $school = DrivingSchool::create(['name' => str_repeat('Very Long School Name ', 7), 'status' => 'Approved']);
        $learner = User::factory()->create(['is_active' => true]);
        $this->actingAs($learner)->post(route('learn.schools.enroll', $school->id))->assertRedirect();
        $message = DB::table('school_notifications')->where('user_id', $learner->id)->value('message');
        $this->assertNotNull($message);
        $this->assertLessThanOrEqual(255, mb_strlen($message));

        DB::table('school_notifications')->insert(['user_id' => $learner->id, 'message' => 'Timing check',
            'created_at' => '2026-01-01 20:00:00', 'updated_at' => '2026-01-01 20:00:00']);
        $this->actingAs($learner)->get(route('learn.school.centre'))->assertOk()
            ->assertSee('02 Jan 2026 01:45');
    }
}

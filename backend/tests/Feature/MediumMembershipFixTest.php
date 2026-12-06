<?php
namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingLesson, DrivingSchool, LessonBooking, LessonSchedule, LessonVehicle, PackageAppointment, PrivateLessonRequest, SchoolJoinRequest, SchoolMembership, User};
use App\Services\RecurringLessonGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MediumMembershipFixTest extends TestCase
{
    use RefreshDatabase;

    private int $vehicleSeq = 0;

    private function school(array $attrs = []): array
    {
        $school = DrivingSchool::create($attrs + ['name' => 'Membership Academy', 'status' => 'Approved']);
        $users = [];
        foreach (['Owner', 'Instructor', 'Student'] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $school->memberships()->create([
                'user_id' => $user->id, 'role' => $role,
                'enrollment_status' => $role === 'Student' ? 'Active' : 'Ended',
                'booking_mode' => $school->booking_mode ?? 'practice',
            ]);
            $users[] = $user;
        }
        return [$school, ...$users];
    }

    private function member(DrivingSchool $school, string $role = 'Student', array $attrs = []): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $school->memberships()->create($attrs + [
            'user_id' => $user->id, 'role' => $role,
            'enrollment_status' => $role === 'Student' ? 'Active' : 'Ended',
            'booking_mode' => $school->booking_mode ?? 'practice',
        ]);
        return $user;
    }

    private function vehicle(DrivingSchool $school, User $instructor): LessonVehicle
    {
        return LessonVehicle::create([
            'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
            'name' => 'Car', 'registration' => 'MEM-'.(++$this->vehicleSeq), 'transmission' => 'Manual',
        ]);
    }

    private function lesson(LessonVehicle $vehicle, $startsAt = null): DrivingLesson
    {
        $start = $startsAt ?? now()->addDays(2);
        return DrivingLesson::create([
            'lesson_vehicle_id' => $vehicle->id, 'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(), 'price_npr' => 1000, 'meeting_point' => 'School',
        ]);
    }

    private function booking(DrivingLesson $lesson, User $learner, string $mode = 'live'): LessonBooking
    {
        return LessonBooking::create([
            'driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id,
            'learner_id' => $learner->id, 'status' => 'Booked', 'booking_mode' => $mode,
        ]);
    }

    private function paidPayment(LessonBooking $booking): string
    {
        $id = (string) Str::uuid();
        DB::table('school_lesson_payments')->insert([
            'id' => $id, 'lesson_booking_id' => $booking->id, 'amount_paisa' => 100000,
            'gateway' => 'khalti', 'live' => true, 'status' => 'Paid',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        return $id;
    }

    private function package(DrivingSchool $school, User $learner, User $instructor, LessonVehicle $vehicle): ClassPackage
    {
        $package = ClassPackage::create([
            'user_id' => $learner->id, 'driving_school_id' => $school->id, 'days' => 14,
            'start_date' => now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'daily_time' => '09:00', 'session_minutes' => 60,
            'price_paisa' => 100000, 'status' => 'Active', 'booking_mode' => 'live',
        ]);
        PackageAppointment::create([
            'class_package_id' => $package->id,
            'appointment_date' => now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'starts_at' => now()->addDays(3), 'ends_at' => now()->addDays(3)->addHour(),
            'instructor_id' => $instructor->id, 'lesson_vehicle_id' => $vehicle->id, 'status' => 'Booked',
        ]);
        return $package;
    }

    private function privateRequest(DrivingSchool $school, User $learner, User $instructor, LessonVehicle $vehicle, string $status = 'Pending'): PrivateLessonRequest
    {
        return PrivateLessonRequest::create([
            'learner_id' => $learner->id, 'driving_school_id' => $school->id,
            'instructor_id' => $instructor->id, 'lesson_vehicle_id' => $vehicle->id,
            'starts_at' => now()->addDays(4), 'duration_minutes' => 60,
            'meeting_point' => 'School', 'status' => $status, 'booking_mode' => 'live',
        ]);
    }

    private function action(User $user, DrivingSchool $school, string $action, array $data = [])
    {
        return $this->actingAs($user)->postJson('/api/school-centre/'.$school->id.'/'.$action, $data);
    }

    public function test_removed_instructor_cannot_decline_cancel_or_manage_schedules_and_generator_stops(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $vehicle = $this->vehicle($school, $teacher);
        $lesson = $this->lesson($vehicle);
        $request = $this->privateRequest($school, $student, $teacher, $vehicle);
        $schedule = LessonSchedule::create([
            'instructor_id' => $teacher->id, 'lesson_vehicle_id' => $vehicle->id, 'active' => true,
            'days_of_week' => [0, 1, 2, 3, 4, 5, 6], 'start_time' => '09:00',
            'duration_minutes' => 60, 'price_npr' => 1000, 'meeting_point' => 'School',
        ]);

        // Membership gone (stale records remain): every action is refused.
        $school->memberships()->where('user_id', $teacher->id)->delete();

        $this->actingAs($teacher)
            ->post(route('learn.instructor.private-lesson-requests.decline', $request->id))
            ->assertForbidden();
        $this->assertSame('Pending', $request->fresh()->status);

        $this->delete(route('learn.instructor.lessons.cancel', $lesson->id))->assertForbidden();
        $this->assertFalse($lesson->fresh()->cancelled);

        $this->post(route('learn.instructor.lesson-schedules.toggle', $schedule->id))->assertForbidden();
        $this->assertTrue($schedule->fresh()->active);

        $this->delete(route('learn.instructor.lesson-schedules.destroy', $schedule->id))->assertForbidden();
        $this->assertDatabaseHas('lesson_schedules', ['id' => $schedule->id]);

        // The recurring generator must not publish for a removed instructor.
        $this->assertSame(0, RecurringLessonGenerator::generateFor($schedule->fresh()));
        $this->assertSame(0, DrivingLesson::where('lesson_schedule_id', $schedule->id)->count());

        // Nor for a suspended school, even with membership restored.
        $school->memberships()->create(['user_id' => $teacher->id, 'role' => 'Instructor']);
        $school->update(['status' => 'Suspended']);
        $this->assertSame(0, RecurringLessonGenerator::generateFor($schedule->fresh()));
        $this->actingAs($teacher)
            ->post(route('learn.instructor.lesson-schedules.toggle', $schedule->id))
            ->assertForbidden();
    }

    public function test_end_enrollment_cancels_future_holds_and_requests_refund(): void
    {
        [$school, $owner, $teacher, $student] = $this->school(['booking_mode' => 'live']);
        $vehicle = $this->vehicle($school, $teacher);
        $booking = $this->booking($this->lesson($vehicle), $student);
        $paymentId = $this->paidPayment($booking);
        $package = $this->package($school, $student, $teacher, $vehicle);
        $request = $this->privateRequest($school, $student, $teacher, $vehicle, 'PriceProposed');

        // Waitlist hold on another lesson, with someone behind them.
        $waitLesson = $this->lesson($vehicle, now()->addDays(5));
        $other = $this->member($school);
        DB::table('lesson_waitlist')->insert([
            ['driving_lesson_id' => $waitLesson->id, 'user_id' => $student->id, 'status' => 'Offered',
             'queued_at' => now()->subHour(), 'held_until' => now()->addHours(5),
             'created_at' => now(), 'updated_at' => now()],
            ['driving_lesson_id' => $waitLesson->id, 'user_id' => $other->id, 'status' => 'Waiting',
             'queued_at' => now(), 'held_until' => null,
             'created_at' => now(), 'updated_at' => now()],
        ]);

        // A booking at a different school is untouched.
        [$otherSchool, , $otherTeacher] = $this->school(['booking_mode' => 'live']);
        $otherBooking = $this->booking($this->lesson($this->vehicle($otherSchool, $otherTeacher)), $student);

        $this->action($owner, $school, 'end-enrollment', ['user_id' => $student->id])->assertOk();

        $this->assertSame('Cancelled', $booking->fresh()->status);
        $this->assertNull($booking->fresh()->active_lesson_id);
        $this->assertDatabaseHas('school_lesson_payments', ['id' => $paymentId, 'status' => 'RefundRequested']);
        $this->assertSame('Cancelled', $package->fresh()->status);
        $this->assertSame(0, $package->appointments()->where('status', 'Booked')->count());
        $this->assertSame('Cancelled', $request->fresh()->status);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $student->id, 'status' => 'Cancelled']);
        $this->assertDatabaseHas('lesson_waitlist', ['user_id' => $other->id, 'status' => 'Offered']);
        $this->assertSame('Booked', $otherBooking->fresh()->status);
        $this->assertGreaterThan(0, DB::table('school_notifications')->where('user_id', $student->id)->count());
    }

    public function test_removing_instructor_cancels_lessons_private_requests_packages_and_schedules(): void
    {
        [$school, $owner, $teacher, $student] = $this->school(['booking_mode' => 'live']);
        $vehicle = $this->vehicle($school, $teacher);
        $lesson = $this->lesson($vehicle);
        $booking = $this->booking($lesson, $student);
        $paymentId = $this->paidPayment($booking);
        $package = $this->package($school, $student, $teacher, $vehicle);
        $request = $this->privateRequest($school, $student, $teacher, $vehicle);
        $schedule = LessonSchedule::create([
            'instructor_id' => $teacher->id, 'lesson_vehicle_id' => $vehicle->id, 'active' => true,
            'days_of_week' => [1, 3, 5], 'start_time' => '09:00',
            'duration_minutes' => 60, 'price_npr' => 1000, 'meeting_point' => 'School',
        ]);
        // The teacher also holds a learner booking with another instructor.
        $secondTeacher = $this->member($school, 'Instructor');
        $ownBooking = $this->booking($this->lesson($this->vehicle($school, $secondTeacher), now()->addDays(6)), $teacher);

        $membership = SchoolMembership::where('driving_school_id', $school->id)
            ->where('user_id', $teacher->id)->firstOrFail();
        $this->actingAs($owner)
            ->delete(route('learn.school.members.remove', $membership->id), ['school_id' => $school->id])
            ->assertRedirect();

        $this->assertTrue($lesson->fresh()->cancelled);
        $this->assertSame('Cancelled', $booking->fresh()->status);
        $this->assertDatabaseHas('school_lesson_payments', ['id' => $paymentId, 'status' => 'RefundRequested']);
        $this->assertSame('Declined', $request->fresh()->status);
        $this->assertSame('Cancelled', $package->fresh()->status);
        $this->assertFalse($schedule->fresh()->active);
        $this->assertSame('Cancelled', $ownBooking->fresh()->status);
        $this->assertGreaterThan(0, DB::table('school_notifications')->where('user_id', $student->id)->count());
        $this->assertDatabaseMissing('school_memberships', ['id' => $membership->id]);
    }

    public function test_join_approve_and_invitation_do_not_flip_active_practice_membership_to_live(): void
    {
        [$school, $owner, $teacher, $student] = $this->school(['booking_mode' => 'live', 'enrollment_fee_paisa' => 10000]);
        $school->memberships()->where('user_id', $student->id)
            ->update(['booking_mode' => 'practice', 'enrollment_status' => 'Active']);
        $join = SchoolJoinRequest::create([
            'driving_school_id' => $school->id, 'user_id' => $student->id, 'status' => 'Pending',
            'enrollment_fee_paisa' => 10000, 'expires_at' => now()->addDays(30),
            'pending_key' => $school->id.':'.$student->id,
        ]);

        // Paid live gate applies to an active practice membership.
        $this->action($owner, $school, 'join-approve', ['request_id' => $join->id])->assertUnprocessable();
        $this->assertDatabaseHas('school_memberships', [
            'user_id' => $student->id, 'booking_mode' => 'practice', 'enrollment_status' => 'Active',
        ]);
        $this->assertSame('Pending', $join->fresh()->status);

        // With no fee owed, approval still preserves the practice mode.
        $join->update(['enrollment_fee_paisa' => 0]);
        $this->action($owner, $school, 'join-approve', ['request_id' => $join->id])->assertOk();
        $this->assertDatabaseHas('school_memberships', [
            'user_id' => $student->id, 'role' => 'Student', 'booking_mode' => 'practice',
        ]);

        // Invitation acceptance likewise preserves an active practice mode.
        $invited = $this->member($school, 'Student', ['booking_mode' => 'practice']);
        $inviteId = DB::table('school_invitations')->insertGetId([
            'driving_school_id' => $school->id, 'user_id' => $invited->id, 'role' => 'Student',
            'status' => 'Pending', 'expires_at' => now()->addDays(7),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->actingAs($invited)->postJson('/api/school-centre/invitations/'.$inviteId, ['decision' => 'accept'])
            ->assertOk();
        $this->assertDatabaseHas('school_memberships', [
            'user_id' => $invited->id, 'role' => 'Student', 'booking_mode' => 'practice',
        ]);
    }

    public function test_batch_reassignment_checks_instructor_conflicts(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $newTeacher = $this->member($school, 'Instructor');
        $course = DB::table('school_courses')->insertGetId([
            'driving_school_id' => $school->id, 'title' => 'Course', 'description' => 'Basics',
        ]);
        $batch = DB::table('school_batches')->insertGetId([
            'school_course_id' => $course, 'instructor_id' => $teacher->id, 'name' => 'Batch',
            'starts_on' => now()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(), 'capacity' => 10,
        ]);
        $start = now()->addDays(2)->setTime(9, 0);
        DB::table('school_class_sessions')->insert([
            'school_batch_id' => $batch, 'starts_at' => $start, 'ends_at' => $start->copy()->addHour(),
            'location' => 'School', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // The candidate already teaches a lesson at the session time.
        $this->lesson($this->vehicle($school, $newTeacher), $start->copy()->addMinutes(30));

        $this->action($owner, $school, 'batch-instructor', ['batch_id' => $batch, 'instructor_id' => $newTeacher->id])
            ->assertUnprocessable();
        $this->assertDatabaseHas('school_batches', ['id' => $batch, 'instructor_id' => $teacher->id]);

        // A free instructor can be assigned.
        $freeTeacher = $this->member($school, 'Instructor');
        $this->action($owner, $school, 'batch-instructor', ['batch_id' => $batch, 'instructor_id' => $freeTeacher->id])
            ->assertOk();
        $this->assertDatabaseHas('school_batches', ['id' => $batch, 'instructor_id' => $freeTeacher->id]);
    }

    public function test_learner_can_cancel_package_when_school_suspended_but_cannot_book(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $package = $this->package($school, $student, $teacher, $this->vehicle($school, $teacher));
        $school->update(['status' => 'Suspended']);

        $this->actingAs($student)
            ->post(route('learn.schools.packages.cancel', [$school->id, $package->id]))
            ->assertRedirect()->assertSessionHas('success');
        $this->assertSame('Cancelled', $package->fresh()->status);
        $this->assertSame(0, $package->appointments()->where('status', 'Booked')->count());

        $this->post(route('learn.schools.packages', $school->id), [
            'days' => 14, 'start_date' => now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'daily_time' => '09:00', 'session_minutes' => 60,
        ])->assertNotFound();
    }

    public function test_instructor_student_records_scoped_to_active_enrollment_and_current_batch_without_email(): void
    {
        [$school, $owner, $teacher, $student] = $this->school();
        $ended = $this->member($school, 'Student', ['enrollment_status' => 'Ended', 'enrollment_ends_at' => now()]);
        $staleBatchStudent = $this->member($school);
        $course = DB::table('school_courses')->insertGetId([
            'driving_school_id' => $school->id, 'title' => 'Course', 'description' => 'Basics',
        ]);
        $currentBatch = DB::table('school_batches')->insertGetId([
            'school_course_id' => $course, 'instructor_id' => $teacher->id, 'name' => 'Current',
            'starts_on' => now()->subWeek()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(), 'capacity' => 10,
        ]);
        $finishedBatch = DB::table('school_batches')->insertGetId([
            'school_course_id' => $course, 'instructor_id' => $teacher->id, 'name' => 'Finished',
            'starts_on' => now()->subMonths(2)->toDateString(), 'ends_on' => now()->subDay()->toDateString(), 'capacity' => 10,
        ]);
        foreach ([[$currentBatch, $student], [$currentBatch, $ended], [$finishedBatch, $staleBatchStudent]] as [$batch, $user]) {
            DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $user->id]);
        }
        $base = '/api/school-centre/'.$school->id.'/students';

        // Current batch + active enrollment: readable, but no email.
        $this->actingAs($teacher)->getJson($base.'/'.$student->id)
            ->assertOk()->assertJsonPath('data.student.email', null);
        $this->getJson($base)->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.user.email', null)
            ->assertDontSee($student->email);

        // Ended enrollment and finished batch grant no access.
        $this->getJson($base.'/'.$ended->id)->assertNotFound();
        $this->getJson($base.'/'.$staleBatchStudent->id)->assertNotFound();

        // Owner keeps historical access; email only while enrolled.
        $this->actingAs($owner)->getJson($base.'/'.$ended->id)
            ->assertOk()->assertJsonPath('data.student.email', null);
        $this->getJson($base.'/'.$student->id)
            ->assertOk()->assertJsonPath('data.student.email', $student->email);
    }

    public function test_email_case_normalized_for_create_student_invite_and_owner_lookup(): void
    {
        [$school, $owner] = $this->school();
        $existing = User::factory()->create(['is_active' => true, 'email' => 'case@example.com']);

        // Mixed-case duplicate fails validation instead of colliding.
        $this->action($owner, $school, 'create-student', [
            'name' => 'Duplicate', 'email' => 'CASE@Example.COM', 'phoneNumber' => '9800000001',
            'password' => 'initial-pass-1', 'password_confirmation' => 'initial-pass-1',
        ])->assertUnprocessable();
        $this->assertSame(1, User::whereRaw('LOWER(email) = ?', ['case@example.com'])->count());

        // New accounts are stored normalized.
        $this->action($owner, $school, 'create-student', [
            'name' => 'New Student', 'email' => 'NewStudent@Example.COM', 'phoneNumber' => '9800000002',
            'password' => 'initial-pass-1', 'password_confirmation' => 'initial-pass-1',
        ])->assertOk();
        $this->assertDatabaseHas('users', ['email' => 'newstudent@example.com']);

        // Invite lookup is case-insensitive.
        $invitee = User::factory()->create(['is_active' => true, 'email' => 'inviteme@example.com']);
        $this->action($owner, $school, 'invite', ['email' => 'InviteMe@Example.COM', 'role' => 'Student'])
            ->assertOk();
        $this->assertDatabaseHas('school_invitations', [
            'driving_school_id' => $school->id, 'user_id' => $invitee->id, 'status' => 'Pending',
        ]);

        // Admin owner lookup is case-insensitive.
        $admin = User::factory()->create(['is_active' => true, 'role' => 'Admin']);
        $this->actingAs($admin)->post(route('admin.schools.store'), [
            'name' => 'Owner Case Academy', 'owner_email' => 'CASE@example.com',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $created = DrivingSchool::where('name', 'Owner Case Academy')->firstOrFail();
        $this->assertDatabaseHas('school_memberships', [
            'driving_school_id' => $created->id, 'user_id' => $existing->id, 'role' => 'Owner',
        ]);
    }
}

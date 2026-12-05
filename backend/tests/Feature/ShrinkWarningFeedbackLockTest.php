<?php

namespace Tests\Feature;

use App\Models\{ClassPackage, DrivingSchool, PackageAppointment, SchoolMembership, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ShrinkWarningFeedbackLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_shrink_requires_confirmation_then_proceeds(): void
    {
        $admin = User::factory()->create(['role' => 'Admin', 'is_active' => true]);
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'status' => 'Approved',
            'package_14_price_paisa' => 1500000]);
        $learner = User::factory()->create(['is_active' => true]);
        $package = ClassPackage::create(['user_id' => $learner->id, 'driving_school_id' => $school->id,
            'days' => 14, 'start_date' => now('Asia/Kathmandu')->addDays(3)->toDateString(),
            'daily_time' => '09:00', 'session_minutes' => 60, 'price_paisa' => 1500000, 'status' => 'Active']);
        $start = now('Asia/Kathmandu')->addDays(3)->setTime(9, 0)->utc();
        PackageAppointment::create(['class_package_id' => $package->id,
            'appointment_date' => $start->toDateString(), 'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(), 'status' => 'Booked']);

        $payload = ['name' => $school->name, 'status' => 'Approved',
            'package_14_price_rs' => 15000, 'class_start_time' => '10:00', 'class_end_time' => '19:00'];
        // 09:00 appointment falls outside new 10:00 start: refused first.
        $this->actingAs($admin)->patch('/admin/schools/'.$school->id, $payload)
            ->assertSessionHasErrors('confirm_shrink');
        $this->assertNull($school->fresh()->class_start_time);

        $this->actingAs($admin)->patch('/admin/schools/'.$school->id, $payload + ['confirm_shrink' => 1])
            ->assertSessionHas('success');
        $this->assertSame('10:00', $school->fresh()->class_start_time);
    }

    public function test_feedback_locks_seven_days_after_session(): void
    {
        $school = DrivingSchool::create(['name' => 'Nepal Driving Center', 'status' => 'Approved']);
        $owner = User::factory()->create(['is_active' => true]);
        $teacher = User::factory()->create(['is_active' => true]);
        $student = User::factory()->create(['is_active' => true]);
        foreach ([[$owner, 'Owner'], [$teacher, 'Instructor']] as [$user, $role]) {
            SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $user->id, 'role' => $role]);
        }
        SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $student->id,
            'role' => 'Student', 'enrollment_status' => 'Active']);
        $course = DB::table('school_courses')->insertGetId(['driving_school_id' => $school->id, 'title' => 'Course', 'description' => 'Basics']);
        $batch = DB::table('school_batches')->insertGetId(['school_course_id' => $course,
            'instructor_id' => $teacher->id, 'name' => 'Batch', 'starts_on' => now()->subWeek()->toDateString(), 'ends_on' => now()->addMonth()->toDateString(), 'capacity' => 10]);
        DB::table('school_batch_members')->insert(['school_batch_id' => $batch, 'user_id' => $student->id]);
        $session = DB::table('school_class_sessions')->insertGetId(['school_batch_id' => $batch,
            'starts_at' => now()->subDays(9), 'ends_at' => now()->subDays(9)->addHour(), 'location' => 'School']);
        DB::table('school_attendance')->insert(['school_class_session_id' => $session,
            'user_id' => $student->id, 'status' => 'Present', 'marked_by' => $teacher->id]);

        $base = '/api/school-centre/'.$school->id.'/students/'.$student->id;
        $this->actingAs($owner)->postJson($base.'/feedback', ['session_id' => $session,
            'skill' => 'Parking', 'assessment' => 'Developing', 'notes' => 'Late.'])
            ->assertUnprocessable()->assertJsonValidationErrors('session_id');
        $this->assertDatabaseCount('school_lesson_feedback', 0);
    }
}

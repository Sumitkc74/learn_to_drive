<?php

namespace Database\Seeders;

use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PrivateLessonRequest, SchoolMembership, User};
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB, Hash};
use Illuminate\Support\Str;

/**
 * Repeatable booking scenarios for reviewers on a demo deployment:
 * one available course, one full course with a waitlist, and one private
 * session waiting on a proposed price.
 *
 * Opt-in only (DEMO_SCENARIOS_ENABLED). The entrypoint runs this on every
 * boot; when disabled it does nothing. Scenarios sit on a real approved
 * school with plain school, instructor, and vehicle names; the practice
 * notice at confirmation explains that payments are simulated and no
 * real seat is reserved.
 *
 * Re-running restores the three scenarios instead of duplicating them:
 * dates roll forward once they are within 48 hours, a booked-out available
 * seat is freed, the full course is booked with one learner waiting again,
 * and an answered price proposal returns to PriceProposed. Only rows tied
 * to the marker meeting points below are reset.
 */
class DemoScenarioSeeder extends Seeder
{
    private const AVAILABLE = 'Available course — Academy reception';
    private const FULL = 'Full course — Academy reception';
    private const PRIVATE_SESSION = 'Private session — Academy reception';
    // Pre-practice-mode markers, migrated in place on the next run.
    private const OLD_SCHOOL = '[DEMO] Kathmandu Driving Academy';
    private const OLD_AVAILABLE = '[DEMO] Available course — Academy reception';
    private const OLD_FULL = '[DEMO] Full course — Academy reception';
    private const OLD_PRIVATE_SESSION = '[DEMO] Private session — Academy reception';

    // Reviewer reset: always move the scenarios to the fresh
    // predictable dates (+7/+8/+9 days, 09:00 Nepal time) instead of
    // only rolling them forward once they are within 48 hours.
    private bool $forceFreshDates = false;

    public function withForceFreshDates(): static
    {
        $this->forceFreshDates = true;

        return $this;
    }

    public function run(): void
    {
        if (! config('demo.scenarios_enabled')) {
            return;
        }

        DB::transaction(function () {
            $accounts = $this->accounts();

            $school = $this->realSchool();

            foreach ($accounts as $key => $user) {
                SchoolMembership::updateOrCreate(
                    ['driving_school_id' => $school->id, 'user_id' => $user->id],
                    ['role' => $key === 'instructor' ? 'Instructor' : 'Student', 'enrollment_status' => 'Active']
                );
            }

            $vehicle = LessonVehicle::firstOrCreate(
                ['registration' => 'DEMO-SCENARIO-1'],
                [
                    'driving_school_id' => $school->id,
                    'instructor_id' => $accounts['instructor']->id,
                    'name' => 'Training hatchback',
                    'transmission' => 'Manual',
                ]
            );
            if (! $vehicle->wasRecentlyCreated && ! in_array($vehicle->name, ['Training hatchback', '[DEMO] Training hatchback'], true)) {
                throw new \RuntimeException('Demo scenario vehicle registration is already used by a non-demo vehicle.');
            }
            $vehicle->forceFill([
                'driving_school_id' => $school->id,
                'instructor_id' => $accounts['instructor']->id,
                'name' => 'Training hatchback',
                'transmission' => 'Manual',
            ])->save();
            $this->retireOldDemoSchool($school, $accounts);

            $available = $this->lesson($vehicle, self::AVAILABLE, 7);
            $this->resetAvailable($available);

            $full = $this->lesson($vehicle, self::FULL, 8);
            $this->resetFull($full, $accounts['booked'], $accounts['waitlist']);

            $this->resetPrivateProposal($school, $vehicle, $accounts['instructor'], $accounts['proposal']);
        });
    }


    // Scenarios use real school information: the first approved school
    // (Nepal Driving Center when present). Only a deployment with no
    // approved school at all gets a plainly named academy created.
    private function realSchool(): DrivingSchool
    {
        $school = DrivingSchool::where('status', 'Approved')->where('name', 'Nepal Driving Center')->first()
            ?? DrivingSchool::where('status', 'Approved')->where('name', '!=', self::OLD_SCHOOL)->orderBy('id')->first();
        if ($school) return $school;
        return DrivingSchool::firstOrCreate(
            ['name' => 'Kathmandu Driving Academy'],
            ['address' => 'Kathmandu', 'status' => 'Approved', 'latitude' => 27.7172, 'longitude' => 85.3240]
        );
    }

    // Move scenario rows off the old fictional school and remove it once
    // nothing scenario-owned remains there.
    private function retireOldDemoSchool(DrivingSchool $school, array $accounts): void
    {
        $old = DrivingSchool::where('name', self::OLD_SCHOOL)->first();
        if (! $old || $old->id === $school->id) return;
        SchoolMembership::where('driving_school_id', $old->id)
            ->whereIn('user_id', collect($accounts)->pluck('id'))->delete();
        PrivateLessonRequest::where('driving_school_id', $old->id)
            ->whereIn('meeting_point', [self::PRIVATE_SESSION, self::OLD_PRIVATE_SESSION])
            ->update(['driving_school_id' => $school->id]);
        if (! SchoolMembership::where('driving_school_id', $old->id)->exists()
            && ! LessonVehicle::where('driving_school_id', $old->id)->exists()) {
            $old->delete();
        }
    }

    /** @return array<string, User> */
    private function accounts(): array
    {
        $definitions = [
            'instructor' => ['demo.scenario.instructor@example.test', 'Anisha Sharma', '9800000101'],
            'booked' => ['demo.scenario.booked@example.test', 'Rohan Shrestha', '9800000102'],
            'waitlist' => ['demo.scenario.waitlist@example.test', 'Priya Gurung', '9800000103'],
            'proposal' => ['demo.scenario.proposal@example.test', 'Bibek Thapa', '9800000104'],
        ];
        $configuredPassword = config('demo.scenarios_password');
        $accounts = [];

        foreach ($definitions as $key => [$email, $name, $phone]) {
            $user = User::firstOrCreate(['email' => $email], [
                'name' => $name,
                'phoneNumber' => $phone,
                'password' => Hash::make($configuredPassword ?: Str::random(32)),
                'role' => 'User',
                'is_active' => true,
                'profileImage' => '',
            ]);
            if (! in_array($user->name, [$name, '[DEMO] '.$name], true)) {
                throw new \RuntimeException('Scenario email is already used by another account.');
            }
            $user->forceFill([
                'name' => $name,
                'phoneNumber' => $phone,
                'role' => 'User',
                'is_active' => true,
                'profileImage' => $user->profileImage ?: '',
                'email_verified_at' => $user->email_verified_at ?: now(),
            ]);
            // A configured password is the owner's way to give reviewers a
            // known login; applying it on every run also repairs a changed
            // demo password. Without one, existing passwords are untouched.
            if ($configuredPassword) {
                $user->password = Hash::make($configuredPassword);
            }
            $user->save();
            $accounts[$key] = $user;
        }

        return $accounts;
    }

    private function lesson(LessonVehicle $vehicle, string $meetingPoint, int $daysAhead): DrivingLesson
    {
        $oldMeetingPoint = '[DEMO] '.$meetingPoint;
        $lesson = DrivingLesson::where('lesson_vehicle_id', $vehicle->id)
            ->whereIn('meeting_point', [$meetingPoint, $oldMeetingPoint])->first()
            ?? new DrivingLesson(['lesson_vehicle_id' => $vehicle->id, 'meeting_point' => $meetingPoint]);
        $lesson->meeting_point = $meetingPoint;
        if ($this->forceFreshDates || ! $lesson->exists || $lesson->starts_at->lte(now()->addHours(48))) {
            $start = now('Asia/Kathmandu')->addDays($daysAhead)->setTime(9, 0)->second(0)->utc();
            $lesson->starts_at = $start;
            $lesson->ends_at = $start->copy()->addHour();
        }
        $lesson->forceFill([
            'ends_at' => $lesson->starts_at->copy()->addHour(),
            'price_npr' => 1000,
            'cancelled' => false,
        ])->save();

        return $lesson;
    }

    private function resetAvailable(DrivingLesson $lesson): void
    {
        DB::table('lesson_waitlist')->where('driving_lesson_id', $lesson->id)->delete();
        LessonBooking::where('driving_lesson_id', $lesson->id)
            ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
    }

    private function resetFull(DrivingLesson $lesson, User $booked, User $waitlist): void
    {
        // Free the unique active claim before restoring the demo booking.
        LessonBooking::where('driving_lesson_id', $lesson->id)
            ->where('learner_id', '!=', $booked->id)
            ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
        LessonBooking::updateOrCreate(
            ['driving_lesson_id' => $lesson->id, 'learner_id' => $booked->id],
            ['status' => 'Booked', 'active_lesson_id' => $lesson->id]
        );

        DB::table('lesson_waitlist')->where('driving_lesson_id', $lesson->id)->delete();
        DB::table('lesson_waitlist')->insert([
            'driving_lesson_id' => $lesson->id,
            'user_id' => $waitlist->id,
            'status' => 'Waiting',
            'held_until' => null,
            'queued_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function resetPrivateProposal(DrivingSchool $school, LessonVehicle $vehicle, User $instructor, User $learner): void
    {
        $request = PrivateLessonRequest::where('learner_id', $learner->id)
            ->whereIn('meeting_point', [self::PRIVATE_SESSION, self::OLD_PRIVATE_SESSION])->first()
            ?? new PrivateLessonRequest(['learner_id' => $learner->id, 'meeting_point' => self::PRIVATE_SESSION]);
        $request->meeting_point = self::PRIVATE_SESSION;

        // If a reviewer accepted the proposal, retire the lesson it created
        // before returning the request to the price-decision state.
        if ($request->driving_lesson_id) {
            LessonBooking::where('driving_lesson_id', $request->driving_lesson_id)
                ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
            DrivingLesson::whereKey($request->driving_lesson_id)->update(['cancelled' => true]);
        }

        $startsAt = $request->starts_at;
        if ($this->forceFreshDates || ! $request->exists || ! $startsAt || Carbon::parse($startsAt)->lte(now()->addHours(48))) {
            $startsAt = now('Asia/Kathmandu')->addDays(9)->setTime(9, 0)->second(0)->utc();
        }

        $request->forceFill([
            'driving_school_id' => $school->id,
            'instructor_id' => $instructor->id,
            'lesson_vehicle_id' => $vehicle->id,
            'driving_lesson_id' => null,
            'starts_at' => $startsAt,
            'duration_minutes' => 60,
            'note' => 'Price proposal scenario for review.',
            'status' => 'PriceProposed',
            'proposed_price_npr' => 1500,
            'decline_reason' => null,
        ])->save();
    }
}

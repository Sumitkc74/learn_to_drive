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
 * boot; when disabled it does nothing. Every record is clearly labelled
 * [DEMO] and belongs to a fictional school, so no real school, instructor,
 * or learner is impersonated.
 *
 * Re-running restores the three scenarios instead of duplicating them:
 * dates roll forward once they are within 48 hours, a booked-out available
 * seat is freed, the full course is booked with one learner waiting again,
 * and an answered price proposal returns to PriceProposed. Only rows tied
 * to the marker meeting points below are reset.
 */
class DemoScenarioSeeder extends Seeder
{
    private const SCHOOL = '[DEMO] Kathmandu Driving Academy';
    private const AVAILABLE = '[DEMO] Available course — Academy reception';
    private const FULL = '[DEMO] Full course — Academy reception';
    private const PRIVATE_SESSION = '[DEMO] Private session — Academy reception';

    public function run(): void
    {
        if (! config('demo.scenarios_enabled')) {
            return;
        }

        DB::transaction(function () {
            $accounts = $this->accounts();

            $school = DrivingSchool::firstOrCreate(
                ['name' => self::SCHOOL],
                [
                    'address' => 'Demonstration location, Kathmandu (not a real school)',
                    'email' => 'demo.scenario.school@example.test',
                    'status' => 'Approved',
                    'latitude' => 27.7172,
                    'longitude' => 85.3240,
                ]
            );
            $school->forceFill([
                'address' => 'Demonstration location, Kathmandu (not a real school)',
                'status' => 'Approved',
                'latitude' => 27.7172,
                'longitude' => 85.3240,
            ])->save();

            foreach ($accounts as $key => $user) {
                SchoolMembership::updateOrCreate(
                    ['driving_school_id' => $school->id, 'user_id' => $user->id],
                    ['role' => $key === 'instructor' ? 'Instructor' : 'Student']
                );
            }

            $vehicle = LessonVehicle::firstOrCreate(
                ['registration' => 'DEMO-SCENARIO-1'],
                [
                    'driving_school_id' => $school->id,
                    'instructor_id' => $accounts['instructor']->id,
                    'name' => '[DEMO] Training hatchback',
                    'transmission' => 'Manual',
                ]
            );
            if (! $vehicle->wasRecentlyCreated && ! str_starts_with($vehicle->name, '[DEMO]')) {
                throw new \RuntimeException('Demo scenario vehicle registration is already used by a non-demo vehicle.');
            }
            $vehicle->forceFill([
                'driving_school_id' => $school->id,
                'instructor_id' => $accounts['instructor']->id,
                'name' => '[DEMO] Training hatchback',
                'transmission' => 'Manual',
            ])->save();

            $available = $this->lesson($vehicle, self::AVAILABLE, 7);
            $this->resetAvailable($available);

            $full = $this->lesson($vehicle, self::FULL, 8);
            $this->resetFull($full, $accounts['booked'], $accounts['waitlist']);

            $this->resetPrivateProposal($school, $vehicle, $accounts['instructor'], $accounts['proposal']);
        });
    }

    /** @return array<string, User> */
    private function accounts(): array
    {
        $definitions = [
            'instructor' => ['demo.scenario.instructor@example.test', '[DEMO] Anisha Sharma', '9800000101'],
            'booked' => ['demo.scenario.booked@example.test', '[DEMO] Rohan Shrestha', '9800000102'],
            'waitlist' => ['demo.scenario.waitlist@example.test', '[DEMO] Priya Gurung', '9800000103'],
            'proposal' => ['demo.scenario.proposal@example.test', '[DEMO] Bibek Thapa', '9800000104'],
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
            if (! str_starts_with($user->name, '[DEMO]')) {
                throw new \RuntimeException('Demo scenario email is already used by a non-demo account.');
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
        $lesson = DrivingLesson::firstOrNew([
            'lesson_vehicle_id' => $vehicle->id,
            'meeting_point' => $meetingPoint,
        ]);
        if (! $lesson->exists || $lesson->starts_at->lte(now()->addHours(48))) {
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
        $request = PrivateLessonRequest::firstOrNew([
            'learner_id' => $learner->id,
            'meeting_point' => self::PRIVATE_SESSION,
        ]);

        // If a reviewer accepted the proposal, retire the lesson it created
        // before returning the request to the price-decision state.
        if ($request->driving_lesson_id) {
            LessonBooking::where('driving_lesson_id', $request->driving_lesson_id)
                ->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
            DrivingLesson::whereKey($request->driving_lesson_id)->update(['cancelled' => true]);
        }

        $startsAt = $request->starts_at;
        if (! $request->exists || ! $startsAt || Carbon::parse($startsAt)->lte(now()->addHours(48))) {
            $startsAt = now('Asia/Kathmandu')->addDays(9)->setTime(9, 0)->second(0)->utc();
        }

        $request->forceFill([
            'driving_school_id' => $school->id,
            'instructor_id' => $instructor->id,
            'lesson_vehicle_id' => $vehicle->id,
            'driving_lesson_id' => null,
            'starts_at' => $startsAt,
            'duration_minutes' => 60,
            'note' => '[DEMO] Price proposal scenario for review.',
            'status' => 'PriceProposed',
            'proposed_price_npr' => 1500,
            'decline_reason' => null,
        ])->save();
    }
}

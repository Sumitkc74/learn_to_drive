<?php

namespace Tests\Feature;

use App\Http\Controllers\Learner\BookingToolsController;
use App\Http\Controllers\Learner\DrivingLessonController;
use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, SchoolMembership, User};
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

// True parallel races: forked children, separate Postgres
// connections, real controller code, released together by a barrier
// file. SQLite/local runs skip (no row locks, no pcntl guarantee);
// CI backend-postgres executes them. DatabaseMigrations (not
// RefreshDatabase) so seed rows are committed and visible to the
// children.
class PostgresParallelConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::connection()->getDriverName() !== 'pgsql' || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('Parallel races need PostgreSQL + pcntl (CI backend-postgres).');
        }
    }

    private function school(): DrivingSchool
    {
        return DrivingSchool::create([
            'name' => 'Parallel Academy', 'address' => 'Baneshwor, Kathmandu',
            'phone' => '01-1234567', 'status' => 'Approved', 'booking_mode' => 'practice',
            'package_14_price_paisa' => 1000000, 'package_30_price_paisa' => 1800000,
        ]);
    }

    private function slot(DrivingSchool $school, $startsAt, ?User $teacher = null, ?LessonVehicle $car = null): DrivingLesson
    {
        $teacher ??= User::factory()->create(['is_active' => true]);
        SchoolMembership::firstOrCreate(['driving_school_id' => $school->id, 'user_id' => $teacher->id],
            ['role' => 'Instructor']);
        $car ??= LessonVehicle::create(['driving_school_id' => $school->id,
            'instructor_id' => $teacher->id, 'name' => 'Training car',
            'registration' => 'REG-'.$teacher->id.'-'.uniqid(), 'transmission' => 'Manual']);
        return DrivingLesson::create(['lesson_vehicle_id' => $car->id,
            'starts_at' => $startsAt, 'ends_at' => $startsAt->copy()->addHour(),
            'price_npr' => 1500, 'meeting_point' => 'Reception']);
    }

    /** Run $jobs (closures) in forked children released together; return outcome strings. */
    private function race(array $jobs): array
    {
        $dir = sys_get_temp_dir().'/ltd-race-'.uniqid();
        mkdir($dir);
        $pids = [];
        foreach ($jobs as $i => $job) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                // Child: fresh connection, wait for the barrier, run, record.
                try {
                    DB::purge();
                    DB::reconnect();
                    $deadline = microtime(true) + 10;
                    while (!file_exists($dir.'/go') && microtime(true) < $deadline) {
                        usleep(1000);
                    }
                    $job();
                    file_put_contents($dir.'/'.$i, 'ok');
                } catch (ValidationException) {
                    file_put_contents($dir.'/'.$i, 'validation');
                } catch (\Throwable $e) {
                    file_put_contents($dir.'/'.$i, 'error:'.get_class($e).':'.$e->getMessage());
                }
                exit(0);
            }
            $pids[] = $pid;
        }
        file_put_contents($dir.'/go', '1');
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::purge();
        DB::reconnect();
        $outcomes = [];
        foreach (array_keys($jobs) as $i) {
            $outcomes[] = file_exists($dir.'/'.$i) ? file_get_contents($dir.'/'.$i) : 'missing';
            @unlink($dir.'/'.$i);
        }
        @unlink($dir.'/go');
        @rmdir($dir);
        return $outcomes;
    }

    private function bookJob(int $userId, int $lessonId): \Closure
    {
        return function () use ($userId, $lessonId) {
            $request = Request::create('/learn/lessons/'.$lessonId.'/book', 'POST');
            $request->setUserResolver(fn () => User::findOrFail($userId));
            (new DrivingLessonController)->book($request, $lessonId);
        };
    }

    public function test_parallel_last_seat_exactly_one_winner(): void
    {
        $slot = $this->slot($this->school(), now()->addDays(2));
        $jobs = [];
        foreach (range(1, 8) as $n) {
            $jobs[] = $this->bookJob(User::factory()->create(['is_active' => true])->id, $slot->id);
        }
        $outcomes = $this->race($jobs);
        $this->assertSame(1, count(array_filter($outcomes, fn ($o) => $o === 'ok')), implode(',', $outcomes));
        $this->assertSame(7, count(array_filter($outcomes, fn ($o) => $o === 'validation')), implode(',', $outcomes));
        $this->assertSame(1, LessonBooking::where('status', 'Booked')->count());
    }

    public function test_parallel_same_learner_same_lesson_double_submit_one_booking(): void
    {
        // Double-click / retry storm: the same learner submits the
        // same lesson from parallel requests. book() serialises on
        // the learner row and returns the existing booking, so every
        // request succeeds idempotently and exactly one Booked row
        // exists — never a duplicate, never a 500.
        $slot = $this->slot($this->school(), now()->addDays(2));
        $learner = User::factory()->create(['is_active' => true]);
        $jobs = array_fill(0, 6, $this->bookJob($learner->id, $slot->id));
        $outcomes = $this->race($jobs);
        $this->assertSame(6, count(array_filter($outcomes, fn ($o) => $o === 'ok')), implode(',', $outcomes));
        $this->assertSame(1, LessonBooking::where('learner_id', $learner->id)
            ->where('driving_lesson_id', $slot->id)->where('status', 'Booked')->count());
        $this->assertSame(1, LessonBooking::count());
    }

    public function test_parallel_same_learner_overlapping_lessons_one_winner(): void
    {
        $school = $this->school();
        $start = now()->addDays(2)->startOfHour();
        $a = $this->slot($school, $start);
        $b = $this->slot($school, $start->copy()->addMinutes(30));
        $learner = User::factory()->create(['is_active' => true]);
        $outcomes = $this->race([$this->bookJob($learner->id, $a->id), $this->bookJob($learner->id, $b->id)]);
        $this->assertSame(1, LessonBooking::where('learner_id', $learner->id)->where('status', 'Booked')->count(),
            implode(',', $outcomes));
    }

    public function test_parallel_instructor_and_vehicle_never_double_booked(): void
    {
        $school = $this->school();
        $start = now()->addDays(3)->startOfHour();
        // Same instructor, two vehicles, overlapping lessons.
        $teacher = User::factory()->create(['is_active' => true]);
        $a = $this->slot($school, $start, $teacher);
        $b = $this->slot($school, $start->copy()->addMinutes(30), $teacher);
        // Same vehicle (its instructor), overlapping lessons a day later.
        $car = LessonVehicle::findOrFail($a->lesson_vehicle_id);
        $c = $this->slot($school, $start->copy()->addDay(), $teacher, $car);
        $d = $this->slot($school, $start->copy()->addDay()->addMinutes(30), $teacher, $car);

        $jobs = [];
        foreach ([$a, $b, $c, $d] as $lesson) {
            $jobs[] = $this->bookJob(User::factory()->create(['is_active' => true])->id, $lesson->id);
        }
        $outcomes = $this->race($jobs);
        // Availability treats any overlapping published lesson as
        // instructor/vehicle-busy, so these may all lose; the
        // invariant under race is never two overlapping winners
        // sharing the instructor or the vehicle, and no 500s.
        foreach ($outcomes as $o) {
            $this->assertContains($o, ['ok', 'validation'], implode(',', $outcomes));
        }
        $booked = LessonBooking::where('status', 'Booked')->with('lesson')->get();
        foreach ($booked as $x) {
            foreach ($booked as $y) {
                if ($x->id >= $y->id) {
                    continue;
                }
                $overlap = $x->lesson->starts_at < $y->lesson->ends_at
                    && $y->lesson->starts_at < $x->lesson->ends_at;
                $this->assertFalse($overlap, 'Overlapping winners share instructor/vehicle');
            }
        }
    }

    public function test_parallel_waitlist_join_same_learner_one_row_and_cancel_offers_once(): void
    {
        $slot = $this->slot($this->school(), now()->addDays(2));
        $owner = User::factory()->create(['is_active' => true]);
        $this->bookJob($owner->id, $slot->id)();
        $booking = LessonBooking::where('status', 'Booked')->firstOrFail();
        $waiter = User::factory()->create(['is_active' => true]);

        $join = function () use ($waiter, $slot) {
            $request = Request::create('/learn/lessons/'.$slot->id.'/waitlist', 'POST', ['action' => 'join']);
            $request->setUserResolver(fn () => User::findOrFail($waiter->id));
            (new BookingToolsController)->waitlist($request, $slot->id);
        };
        $outcomes = $this->race([$join, $join, $join, $join, $join, $join]);
        foreach ($outcomes as $o) {
            $this->assertContains($o, ['ok', 'validation'], implode(',', $outcomes));
        }
        $this->assertSame(1, DB::table('lesson_waitlist')->where('user_id', $waiter->id)->count());

        // Owner cancel racing a second learner's join: at most one
        // offer outstanding, never a booked seat plus an offer.
        $second = User::factory()->create(['is_active' => true]);
        $cancel = function () use ($owner, $booking) {
            $request = Request::create('/learn/lessons/bookings/'.$booking->id, 'DELETE');
            $request->setUserResolver(fn () => User::findOrFail($owner->id));
            (new DrivingLessonController)->cancel($request, $booking->id);
        };
        $joinSecond = function () use ($second, $slot) {
            $request = Request::create('/learn/lessons/'.$slot->id.'/waitlist', 'POST', ['action' => 'join']);
            $request->setUserResolver(fn () => User::findOrFail($second->id));
            (new BookingToolsController)->waitlist($request, $slot->id);
        };
        $this->race([$cancel, $joinSecond]);
        $this->assertLessThanOrEqual(1,
            DB::table('lesson_waitlist')->where('status', 'Offered')->count());
        $this->assertSame(0, LessonBooking::where('status', 'Booked')->count());
    }
}

<?php
namespace App\Services;
use App\Models\{DrivingLesson, LessonSchedule, PrivateLessonRequest, User};
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
class RecurringLessonGenerator {
    // How far ahead a pattern keeps lesson times published.
    public const HORIZON_DAYS = 28;

    // Publish every missing slot for all active patterns.
    public static function generateAll(): int {
        $count = 0;
        foreach (LessonSchedule::where('active', true)->get() as $schedule) $count += self::generateFor($schedule);
        return $count;
    }

    // Publish every missing slot for one pattern, from today through the
    // horizon. Returns the count created. Idempotent: a slot is keyed by
    // pattern + start time, so a second run creates nothing new.
    public static function generateFor(LessonSchedule $schedule): int {
        if (!$schedule->active) return 0;
        $vehicle = $schedule->vehicle;
        if (!$vehicle || (int) $vehicle->instructor_id !== (int) $schedule->instructor_id) return 0;
        $count = 0;
        $day = now('Asia/Kathmandu')->startOfDay();
        $last = $day->copy()->addDays(self::HORIZON_DAYS);
        for ($date = $day->copy(); $date->lte($last); $date->addDay()) {
            if (!in_array($date->dayOfWeek, array_map('intval', (array) $schedule->days_of_week), true)) continue;
            $start = Carbon::parse($date->toDateString().' '.substr((string) $schedule->start_time, 0, 5), 'Asia/Kathmandu')->second(0)->utc();
            if (!$start->isFuture()) continue;
            $end = $start->copy()->addMinutes((int) $schedule->duration_minutes);
            // Check and create under the instructor lock, the same lock
            // private-session acceptance and one-off publishing take, so
            // a proposal cannot be raced by a generated slot.
            $created = DB::transaction(function () use ($schedule, $start, $end) {
                User::whereKey($schedule->instructor_id)->lockForUpdate()->firstOrFail();
                if (self::instructorBusyAt((int) $schedule->instructor_id, (int) $schedule->lesson_vehicle_id, $start, $end)) return null;
                return DrivingLesson::firstOrCreate(
                    ['lesson_schedule_id' => $schedule->id, 'starts_at' => $start],
                    ['lesson_vehicle_id' => $schedule->lesson_vehicle_id, 'ends_at' => $end,
                        'price_npr' => $schedule->price_npr, 'meeting_point' => $schedule->meeting_point]);
            });
            if ($created?->wasRecentlyCreated) $count++;
        }
        return $count;
    }

    // The same clash rule as the one-off publish form: the instructor must
    // not already have a lesson, a class session, or a private request
    // awaiting an answer at this time.
    private static function instructorBusyAt(int $instructorId, int $vehicleId, Carbon $start, Carbon $end): bool {
        // Lessons, class sessions, private requests, and class packages.
        return Availability::instructorBusy($instructorId, $start, $end)
            || Availability::vehicleBusy($vehicleId, $start, $end);
    }
}

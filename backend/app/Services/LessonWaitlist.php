<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
class LessonWaitlist {
    // An offered seat is held exclusively for this long.
    public const HOLD_HOURS = 24;

    // Offer the seat to the earliest waiting learner, one at a time.
    // 'Notified' rows predate the queue: they are still waiting in line,
    // in join order, and get offered like any other waiter. Returns true
    // when an offer went out.
    public static function released(int $lesson): bool {
        return DB::transaction(fn () => self::releasedLocked($lesson));
    }

    private static function releasedLocked(int $lesson): bool {
        // Serialize offers per lesson: lock the lesson row so two
        // concurrent releases cannot both pass the active-offer check.
        $row = DB::table('driving_lessons')->where('id', $lesson)->lockForUpdate()->first();
        if (!$row || $row->cancelled || \Carbon\Carbon::parse($row->starts_at)->isPast()) return false;
        if (DB::table('lesson_bookings')->where('driving_lesson_id', $lesson)
            ->where('status', 'Booked')->exists()) return false;
        if (self::activeOffer($lesson)) return false;
        $entry = DB::table('lesson_waitlist')->where('driving_lesson_id', $lesson)
            ->whereIn('status', ['Waiting', 'Notified'])
            ->orderBy('queued_at')->orderBy('id')->lockForUpdate()->first();
        if (!$entry) return false;
        // The hold never outlives the lesson: booking closes at the
        // start time, so a same-day release quotes the earlier of
        // 24 hours and the lesson start.
        $startsAt = \Carbon\Carbon::parse($row->starts_at);
        $until = now()->addHours(self::HOLD_HOURS);
        if ($startsAt->lt($until)) $until = $startsAt;
        DB::table('lesson_waitlist')->where('id', $entry->id)->update(['status' => 'Offered', 'held_until' => $until, 'updated_at' => now()]);
        SchoolNotifications::send($entry->user_id, 'A lesson on your waitlist is available. You have until '.$until->copy()->timezone('Asia/Kathmandu')->format('d M Y H:i').' Nepal time (GMT+5:45) to accept it.',
            'waitlist-offer', route('learn.lessons', ['lesson' => $lesson]).'#lesson-'.$lesson);
        return true;
    }

    // The live offer for a lesson, if its hold has not expired.
    public static function activeOffer(int $lesson): ?object {
        return DB::table('lesson_waitlist')->where('driving_lesson_id', $lesson)->where('status', 'Offered')->where('held_until', '>', now())->orderBy('id')->first();
    }

    // The active offer held by someone other than this learner, if any.
    // Stale holds are advanced first, so a missed deadline never blocks
    // the seat forever.
    public static function heldByOther(int $lesson, int $userId): ?object {
        self::advanceExpiredFor($lesson);
        $offer = self::activeOffer($lesson);
        return $offer && (int) $offer->user_id !== $userId ? $offer : null;
    }

    public static function advanceExpiredFor(int $lesson): void {
        foreach (DB::table('lesson_waitlist')->where('driving_lesson_id', $lesson)->where('status', 'Offered')->where('held_until', '<=', now())->get() as $entry) {
            self::advanceOne($entry);
        }
    }

    public static function advanceExpired(): int {
        $advanced = 0;
        foreach (DB::table('lesson_waitlist')->where('status', 'Offered')->where('held_until', '<=', now())->get() as $entry) {
            if (self::advanceOne($entry)) $advanced++;
        }
        return $advanced;
    }

    // One expired hold: the learner goes to the back of the queue, and
    // the next learner in line is offered the seat — unless the expired
    // learner was the only one waiting, in which case the hold simply
    // lapses and the seat opens to everyone.
    private static function advanceOne(object $entry): bool {
        return DB::transaction(function () use ($entry) {
            DB::table('driving_lessons')->where('id', $entry->driving_lesson_id)->lockForUpdate()->first();
            $row = DB::table('lesson_waitlist')->where('id', $entry->id)->lockForUpdate()->first();
            if (!$row || $row->status !== 'Offered' || $row->held_until > now()) return false;
            // Back of the queue means strictly after every current
            // entry: same-second joins share a timestamp, so now() alone
            // can tie and the lower id would win the tiebreak.
            $max = DB::table('lesson_waitlist')->where('driving_lesson_id', $row->driving_lesson_id)->max('queued_at');
            $back = \Carbon\Carbon::parse($max ?? now())->addSecond();
            DB::table('lesson_waitlist')->where('id', $row->id)->update(['status' => 'Waiting', 'held_until' => null, 'queued_at' => $back, 'updated_at' => now()]);
            $others = DB::table('lesson_waitlist')->where('driving_lesson_id', $row->driving_lesson_id)->whereIn('status', ['Waiting', 'Notified'])->where('id', '!=', $row->id)->exists();
            return $others ? self::released($row->driving_lesson_id) : false;
        });
    }
}

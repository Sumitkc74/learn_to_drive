<?php
namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\{DrivingLesson, LessonBooking, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DrivingLessonController extends Controller
{
    public function index(Request $request)
    {
        // Advance expired holds on view too: the hourly scheduler is
        // not guaranteed to run on free hosting.
        \App\Services\LessonWaitlist::advanceExpired();
        // A fresh reviewer must always find a bookable practice course,
        // even after the previous reviewer took the scenario seat.
        try {
            \App\Services\DemoScenarioMaintenance::ensureBookablePracticeCourse();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Demo course maintenance failed', ['error' => $e->getMessage()]);
        }
        $data = $request->validate(['transmission' => ['nullable', Rule::in(['Manual', 'Automatic'])],
            'date' => ['nullable', 'date_format:Y-m-d'], 'car' => ['nullable', 'string', 'max:100'],
            'instructor' => ['nullable', 'string', 'max:100'],
            'school' => ['nullable', 'integer', 'min:1'], 'availability'=>['nullable','in:available,booked'],
            'month' => ['nullable', 'date_format:Y-m']]);
        $school = isset($data['school']) ? \App\Models\DrivingSchool::where('status', 'Approved')->where(fn($q)=>$q->whereNull('demo_session_id')->when($request->user()?->demo_session_id,fn($d,$id)=>$d->orWhere('demo_session_id',$id)))->findOrFail($data['school']) : null;
        $schools = \App\Models\DrivingSchool::where('status', 'Approved')->where(fn($q)=>$q->whereNull('demo_session_id')->when($request->user()?->demo_session_id,fn($d,$id)=>$d->orWhere('demo_session_id',$id)))->orderBy('name')->get(['id', 'name','demo_session_id']);
        // Dropdown options: cars/instructors with an upcoming course at
        // the selected institute, or across all institutes when none is
        // selected, so every option leads to at least one course.
        $upcomingVehicles = \App\Models\LessonVehicle::whereHas('school', fn ($s) => $s->where('status', 'Approved')->where(fn($q)=>$q->where(fn($p)=>$p->whereNull('demo_session_id')->whereHas('partnerMemberships'))->when($request->user()?->is_demo,fn($d)=>$d->orWhere(fn($x)=>$x->whereNull('demo_session_id')->whereDoesntHave('partnerMemberships'))->when($request->user()?->demo_session_id,fn($y,$id)=>$y->orWhere('demo_session_id',$id)))))
            ->whereHas('instructor', fn ($u) => $u->where('is_active', true)
                ->whereHas('schoolMemberships', fn ($m) => $m->where('role', 'Instructor')
                    ->whereColumn('school_memberships.driving_school_id', 'lesson_vehicles.driving_school_id')))
            ->whereHas('lessons', fn ($l) => $l->where('cancelled', false)->where('starts_at', '>', now()))
            ->when($school, fn ($q) => $q->where('driving_school_id', $school->id));
        $cars = (clone $upcomingVehicles)->with('school:id,name')->orderBy('name')->get(['id', 'name', 'driving_school_id']);
        $instructors = User::whereIn('id', (clone $upcomingVehicles)->select('instructor_id'))
            ->orderBy('name')->get(['id', 'name']);
        $viewerId = $request->user()?->id;
        $lessons = \App\Services\SampleSchoolData::lessonVisibility(DrivingLesson::availableProvider(), $request->user())->where('cancelled', false)->where('starts_at', '>', now())
            ->when(($data['availability']??'available')==='booked',
                fn($q)=>$q->whereHas('bookings',fn($b)=>$b->where('status','Booked')),
                // "Available" must mean bookable by this viewer: a seat
                // held for another waitlisted learner is excluded for
                // guests and non-holders, while the offer holder still
                // sees it (as Accept seat offer). The mobile courses API
                // delegates here, so it inherits the same rule.
                fn($q)=>$q->whereDoesntHave('bookings',fn($b)=>$b->where('status','Booked'))
                    ->whereNotExists(function ($sub) use ($viewerId) {
                        $sub->select(DB::raw(1))->from('lesson_waitlist')
                            ->whereColumn('lesson_waitlist.driving_lesson_id', 'driving_lessons.id')
                            ->where('lesson_waitlist.status', 'Offered')
                            ->where('lesson_waitlist.held_until', '>', now())
                            ->when($viewerId, fn ($s) => $s->where('lesson_waitlist.user_id', '!=', $viewerId));
                    }))
            ->when($school, fn ($q) => $q->whereHas('vehicle', fn ($v) => $v->where('driving_school_id', $school->id)))
            ->when($data['transmission'] ?? null, fn ($q, $type) => $q->whereHas('vehicle', fn ($v) => $v->where('transmission', $type)))
            // Dropdowns submit ids; a non-numeric value still works as
            // the old free-text name search, so saved links keep working.
            // An unknown id simply matches no course.
            ->when($data['car'] ?? null, fn ($q, $car) => $q->whereHas('vehicle', fn ($v) => ctype_digit($car)
                ? $v->whereKey((int) $car)
                : $v->where('name', \App\Support\SearchLike::operator($v), '%'.$car.'%')))
            ->when($data['instructor'] ?? null, fn ($q, $name) => $q->whereHas('vehicle', fn ($v) => ctype_digit($name)
                ? $v->where('instructor_id', (int) $name)
                : $v->whereHas('instructor', fn ($u) => $u->where('name', \App\Support\SearchLike::operator($u), '%'.$name.'%'))))
            // "Starting date": the Nepal date the course starts.
            ->when($data['date'] ?? null, function ($q, $date) {
                $start = \Carbon\Carbon::parse($date, 'Asia/Kathmandu')->startOfDay()->utc();
                $q->where('starts_at', '>=', $start)->where('starts_at', '<', $start->copy()->addDay());
            })->with(['vehicle.school.media', 'vehicle.instructor'])
            // Reviewer scenario slot first so it is never paginated away
            // as more demo schools are added; then by start time.
            ->orderByRaw("CASE WHEN scenario_key = 'available' THEN 0 ELSE 1 END")
            ->orderBy('starts_at')->paginate(12)->withQueryString();
        $waiting=$request->user()?collect():collect();
        if ($request->user()) {
            // Each entry the viewer holds on a listed lesson, with their
            // place in that lesson's queue (join order) and the hold
            // deadline when the seat is offered to them.
            $rows=\Illuminate\Support\Facades\DB::table('lesson_waitlist')->whereIn('driving_lesson_id',$lessons->pluck('id'))
                ->whereIn('status',['Waiting','Notified','Offered'])->orderBy('queued_at')->orderBy('id')->get();
            foreach ($rows->groupBy('driving_lesson_id') as $lessonId => $entries) {
                $mine=$entries->firstWhere('user_id',$request->user()->id);
                if (!$mine) continue;
                $waiting[$lessonId]=['status'=>$mine->status,
                    'position'=>$entries->values()->search(fn ($e) => $e->id===$mine->id)+1,
                    'held_until'=>$mine->held_until?\Carbon\Carbon::parse($mine->held_until):null];
            }
        }
        // A guest returning from sign-in (the sign-in link carries lesson=<id>)
        // lands with this card's confirmation open. Not a validated filter:
        // an absent, invalid, or unmatched id simply opens nothing.
        // A seat held for the next waitlisted learner looks available
        // (no booking yet) but cannot be booked by anyone else; surface
        // the reason on the card instead of only after a failed attempt.
        $heldOffers = DB::table('lesson_waitlist')->whereIn('driving_lesson_id', $lessons->pluck('id'))
            ->where('status', 'Offered')->where('held_until', '>', now())->get()
            ->keyBy('driving_lesson_id');
        $openLessonId = $request->integer('lesson') ?: null;
        $calendar = $this->bookingCalendar($request, $data, $school);
        return view('learner.lessons.index', compact('lessons', 'school', 'schools', 'cars', 'instructors', 'waiting', 'heldOffers', 'openLessonId', 'calendar'));
    }

    /**
     * Month view of real course availability for the booking calendar
     * (learner.lessons.booking-calendar). Days are Nepal dates. The
     * school/car/instructor/transmission filters match the course list
     * below it, but the date and availability filters do not apply
     * here: the calendar is how a day is chosen, and a day whose
     * courses are all booked or held must still show as full (its
     * link opens that day's waitlist view) instead of disappearing.
     * A seat held for another waitlisted learner counts as full for
     * this viewer, exactly as in the available list; the offer holder
     * still sees the day as available.
     *
     * @return array{month:\Carbon\Carbon, prevMonth:?string, nextMonth:string,
     *     today:string, selected:?string, leadingBlanks:int,
     *     days:list<array{date:\Carbon\Carbon, key:string, status:string,
     *     available:int, full:int, bsDay:?int, bsLabel:?string}>}
     */
    private function bookingCalendar(Request $request, array $data, $school): array
    {
        $tz = 'Asia/Kathmandu';
        $today = \Carbon\Carbon::now($tz)->startOfDay();
        $month = isset($data['month'])
            ? \Carbon\Carbon::createFromFormat('Y-m', $data['month'], $tz)->startOfMonth()
            : (isset($data['date'])
                ? \Carbon\Carbon::parse($data['date'], $tz)->startOfMonth()
                : $today->copy()->startOfMonth());
        // Past months are not bookable; clamp instead of rendering a
        // calendar of dead days. Past days in the current month still
        // render, marked past and not linked.
        if ($month->lt($today->copy()->startOfMonth())) {
            $month = $today->copy()->startOfMonth();
        }
        $monthEnd = $month->copy()->addMonth();
        $viewerId = $request->user()?->id;
        $monthLessons = \App\Services\SampleSchoolData::lessonVisibility(DrivingLesson::availableProvider(), $request->user())
            ->where('cancelled', false)->where('starts_at', '>', now())
            ->where('starts_at', '>=', $month->copy()->utc())
            ->where('starts_at', '<', $monthEnd->copy()->utc())
            ->when($school, fn ($q) => $q->whereHas('vehicle', fn ($v) => $v->where('driving_school_id', $school->id)))
            ->when($data['transmission'] ?? null, fn ($q, $type) => $q->whereHas('vehicle', fn ($v) => $v->where('transmission', $type)))
            ->when($data['car'] ?? null, fn ($q, $car) => $q->whereHas('vehicle', fn ($v) => ctype_digit($car)
                ? $v->whereKey((int) $car)
                : $v->where('name', \App\Support\SearchLike::operator($v), '%'.$car.'%')))
            ->when($data['instructor'] ?? null, fn ($q, $name) => $q->whereHas('vehicle', fn ($v) => ctype_digit($name)
                ? $v->where('instructor_id', (int) $name)
                : $v->whereHas('instructor', fn ($u) => $u->where('name', \App\Support\SearchLike::operator($u), '%'.$name.'%'))))
            ->withExists(['bookings as is_booked' => fn ($b) => $b->where('status', 'Booked')])
            ->get(['id', 'starts_at']);
        $heldBy = DB::table('lesson_waitlist')->whereIn('driving_lesson_id', $monthLessons->pluck('id'))
            ->where('status', 'Offered')->where('held_until', '>', now())
            ->pluck('user_id', 'driving_lesson_id');
        $byDay = [];
        foreach ($monthLessons as $lesson) {
            $key = $lesson->starts_at->copy()->timezone($tz)->format('Y-m-d');
            $heldForOther = isset($heldBy[$lesson->id]) && (int) $heldBy[$lesson->id] !== (int) $viewerId;
            $byDay[$key] ??= ['available' => 0, 'full' => 0];
            $byDay[$key][($lesson->is_booked || $heldForOther) ? 'full' : 'available']++;
        }
        $days = [];
        for ($day = $month->copy(); $day->lt($monthEnd); $day->addDay()) {
            $key = $day->format('Y-m-d');
            $counts = $byDay[$key] ?? ['available' => 0, 'full' => 0];
            $status = $day->lt($today) ? 'past'
                : ($counts['available'] > 0 ? 'available'
                : ($counts['full'] > 0 ? 'full' : 'unavailable'));
            $bs = \App\Support\NepaliDate::fromAd($day);
            $days[] = ['date' => $day->copy(), 'key' => $key, 'status' => $status,
                'available' => $counts['available'], 'full' => $counts['full'],
                'bsDay' => $bs['day'] ?? null,
                'bsLabel' => \App\Support\NepaliDate::formatBs($day)];
        }
        return ['month' => $month,
            'prevMonth' => $month->gt($today->copy()->startOfMonth()) ? $month->copy()->subMonth()->format('Y-m') : null,
            'nextMonth' => $monthEnd->format('Y-m'),
            'today' => $today->format('Y-m-d'),
            'selected' => $data['date'] ?? null,
            // Nepal weeks start on Sunday.
            'leadingBlanks' => (int) $month->dayOfWeek,
            'days' => $days];
    }

    public function bookings(Request $request)
    {
        \App\Services\LessonWaitlist::advanceExpired();
        $bookings = LessonBooking::where('learner_id', $request->user()->id)
            ->withExists(['lesson as provider_available' => fn ($q) => $q->availableProvider()])
            ->with(['lesson.vehicle.school.media', 'lesson.vehicle.instructor', 'payment'])->latest('id')->paginate(15);
        $waitlist = DB::table('lesson_waitlist')->where('user_id', $request->user()->id)
            ->whereIn('status', ['Waiting', 'Notified', 'Offered'])->orderBy('queued_at')->orderBy('id')->get()
            ->map(function ($entry) {
                $entry->lesson = DrivingLesson::with(['vehicle.school', 'vehicle.instructor'])->find($entry->driving_lesson_id);
                return $entry;
            })->filter(fn ($entry) => $entry->lesson && ! $entry->lesson->cancelled && $entry->lesson->starts_at->isFuture());
        return view('learner.lessons.bookings', compact('bookings', 'waitlist'));
    }

    public function book(Request $request, int $lesson)
    {
        $result = DB::transaction(function () use ($request, $lesson) {
            // Serialize this learner's requests, then claim the unique lesson slot.
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            $slot = DrivingLesson::availableProvider()->lockForUpdate()->findOrFail($lesson);
            // Idempotent retry: a double-click or a resubmit after a
            // slow response finds the learner's own existing booking
            // and returns it with a notice instead of erroring or
            // creating a second record/notification. The unique
            // active_lesson_id claim is the race-proof backstop.
            $existing = LessonBooking::where('driving_lesson_id', $slot->id)
                ->where('learner_id', $request->user()->id)->where('status', 'Booked')->first();
            if ($existing) {
                return ['practice' => $existing->isPracticeBooking(), 'existing' => true];
            }
            if ($slot->vehicle->instructor_id === $request->user()->id) {
                throw ValidationException::withMessages(['lesson' => __('You can\'t book a lesson you\'re teaching.')]);
            }
            // Demo accounts are isolated: they may only make practice
            // bookings, never hold a real seat at a live school.
            if (($request->user()->is_demo ?? false) && (int)($slot->vehicle->school->demo_session_id ?? 0) !== (int)($request->user()->demo_session_id ?? 0)) {
                throw ValidationException::withMessages(['lesson' => __('Demo changes stay in your private demo copy. Book a course at your demo school.')]);
            }
            if (($request->user()->is_demo ?? false) && !$slot->vehicle->school->isPracticeBooking()) {
                throw ValidationException::withMessages(['lesson' => __('Demo accounts can only make practice bookings. This school takes live bookings, so a demo account cannot reserve a real seat.')]);
            }
            if ($slot->cancelled || !$slot->starts_at->isFuture() || $slot->bookings()->where('status', 'Booked')->exists()) {
                throw ValidationException::withMessages(['lesson' => __('This course is no longer available.')]);
            }
            if (LessonBooking::where('learner_id', $request->user()->id)->where('status', 'Booked')
                ->whereHas('lesson', fn ($q) => $q->overlapping($slot->starts_at, $slot->ends_at))->exists()) {
                throw ValidationException::withMessages(['lesson' => __('You already have a booking at this time.')]);
            }
            // A seat offered to the next learner in line is held for them
            // until the hold ends; anyone else is turned away with the
            // deadline instead of racing them for it.
            if ($held = \App\Services\LessonWaitlist::heldByOther($slot->id, $request->user()->id)) {
                throw ValidationException::withMessages(['lesson' => __('This seat is held for the next learner in line until :time Nepal time.', ['time' => \Carbon\Carbon::parse($held->held_until)->timezone('Asia/Kathmandu')->format('d M Y H:i')])]);
            }
            // Class packages block the learner, instructor, and vehicle too.
            if (\App\Services\Availability::learnerBusy($request->user()->id, $slot->starts_at, $slot->ends_at, ['excludeLessonId' => $slot->id])
                || \App\Services\Availability::instructorBusy($slot->vehicle->instructor_id, $slot->starts_at, $slot->ends_at, ['excludeLessonId' => $slot->id])
                || \App\Services\Availability::vehicleBusy($slot->lesson_vehicle_id, $slot->starts_at, $slot->ends_at, ['excludeLessonId' => $slot->id])) {
                throw ValidationException::withMessages(['lesson' => __('You already have a booking at this time.')]);
            }
            if(DB::table('school_class_sessions as s')->join('school_batch_members as m','m.school_batch_id','=','s.school_batch_id')
                ->where('m.user_id',$request->user()->id)->where('s.cancelled',false)->where('s.starts_at','<',$slot->ends_at)->where('s.ends_at','>',$slot->starts_at)->exists()) {
                throw ValidationException::withMessages(['lesson'=>__('You already have a booking at this time.')]);
            }
            DB::table('lesson_waitlist')->where('driving_lesson_id',$slot->id)->where('user_id',$request->user()->id)->delete();
            $practice = $slot->vehicle->school->isPracticeBooking();
            $booking = LessonBooking::create(['driving_lesson_id' => $slot->id, 'active_lesson_id' => $slot->id, 'learner_id' => $request->user()->id,
                'booking_mode' => $practice ? 'practice' : 'live',
                'commission_percent_snapshot' => $slot->vehicle->school->effectiveCommissionPercent()]);
            // Practice bookings do not contact the school: only a live
            // booking notifies the instructor.
            if (!$practice) {
                \App\Services\SchoolNotifications::send($slot->vehicle->instructor_id, 'A learner booked your driving lesson. Check your lesson schedule.');
            }
            \App\Services\SchoolNotifications::send($request->user()->id,
                ($practice ? 'Practice booking confirmed at ' : 'Booking confirmed at ')
                .$slot->vehicle->school->name.' with '.$slot->vehicle->instructor->name.' on '
                .$slot->starts_at->copy()->timezone('Asia/Kathmandu')->format('d M Y, H:i').' Nepal time. Status: '
                .($practice ? 'Practice booking confirmed. Payments are simulated, and this practice booking does not reserve a real seat or contact a school.' : 'Confirmed.'),
                'booking', route('learn.lessons.bookings').'#booking-'.$booking->id);
            return ['practice' => $practice, 'existing' => false];
        });
        if ($result['existing']) {
            return redirect()->route('learn.lessons.bookings')->with('success', __('You already have this booking.'));
        }
        return redirect()->route('learn.lessons.bookings')->with('success', __($result['practice'] ? 'Practice booking confirmed' : 'Driving lesson booked.'));
    }

    public function cancel(Request $request, int $booking)
    {
        $record = LessonBooking::where('learner_id', $request->user()->id)->findOrFail($booking);
        DB::transaction(function () use ($record) {
            $slot = DrivingLesson::whereKey($record->driving_lesson_id)->lockForUpdate()->firstOrFail();
            abort_unless($slot->starts_at->isFuture(), 422);
            $record=LessonBooking::whereKey($record->id)->lockForUpdate()->firstOrFail();
            abort_unless($record->driving_lesson_id===$slot->id,409);
            if($record->status!=='Booked')return;
            $record->update(['status' => 'Cancelled', 'active_lesson_id' => null]);
            \App\Models\SchoolLessonPayment::where('lesson_booking_id',$record->id)->where('status','Paid')->update(['status'=>'RefundRequested']);
            \App\Services\LessonWaitlist::released($slot->id);
            if (!$record->isPracticeBooking()) {
                \App\Services\SchoolNotifications::send($slot->vehicle->instructor_id, 'A learner cancelled their driving lesson booking.');
            }
        });
        return back()->with('success', __('Booking cancelled.'));
    }
}

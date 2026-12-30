<?php
namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\{DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PrivateLessonRequest, User};
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrivateLessonController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'school' => ['nullable', 'integer', 'min:1'], 'instructor' => ['nullable', 'integer', 'min:1'],
            'vehicle' => ['nullable', 'integer', 'min:1'], 'day' => ['nullable', 'date_format:Y-m-d'],
            'time' => ['nullable', 'date_format:H:i'], 'duration' => ['nullable', 'integer', 'min:15', 'max:180'],
            'meeting_point' => ['nullable', 'string', 'max:255'],
        ]);
        $schools = DrivingSchool::where('status', 'Approved')->where(fn($q)=>$q->whereNull('demo_session_id')->when($request->user()?->demo_session_id,fn($d,$id)=>$d->orWhere('demo_session_id',$id)))->orderBy('name')->get(['id', 'name','demo_session_id']);
        $school = isset($data['school']) ? DrivingSchool::where('status', 'Approved')->where(fn($q)=>$q->whereNull('demo_session_id')->when($request->user()?->demo_session_id,fn($d,$id)=>$d->orWhere('demo_session_id',$id)))->withCount('partnerMemberships')->findOrFail($data['school']) : null;
        $sampleData = $school ? \App\Services\SampleSchoolData::payload($request->user(), $school) : null;
        $visibleSchoolIds = $schools->filter(fn($x)=>\App\Services\SampleSchoolData::canView($request->user(), $x->loadCount('partnerMemberships')))->pluck('id');
        $instructorIds = LessonVehicle::query()->whereIn('driving_school_id',$visibleSchoolIds)->when($school, fn ($q) => $q->where('driving_school_id', $school->id))->distinct()->pluck('instructor_id');
        $instructors = User::whereIn('id', $instructorIds)->where('is_active', true)
            ->whereHas('schoolMemberships', fn ($m) => $m->where('role', 'Instructor')
                ->when($school, fn ($q) => $q->where('driving_school_id', $school->id))
                ->whereHas('school', fn ($s) => $s->where('status', 'Approved')))
            ->orderBy('name')->get(['id', 'name']);
        $instructor = isset($data['instructor']) ? $instructors->firstWhere('id', (int) $data['instructor']) : null;
        $vehicles = LessonVehicle::query()->whereIn('driving_school_id',$visibleSchoolIds)->when($school, fn ($q) => $q->where('driving_school_id', $school->id))
            ->when($instructor, fn ($q) => $q->where('instructor_id', $instructor->id))
            ->with(['instructor:id,name', 'school:id,name'])->orderBy('name')->get(['id', 'name', 'transmission', 'driving_school_id', 'instructor_id']);
        $vehicle = isset($data['vehicle']) ? $vehicles->firstWhere('id', (int) $data['vehicle']) : null;
        $vehicle ??= $vehicles->first();
        // Tap-first picker data. Day chips cover the next 14 days (the
        // date input under them reaches any later day); time chips
        // are the instructor's usual start times taken from their upcoming
        // available lessons (clock times, so any chosen day works), falling
        // back to common daytime slots when the instructor has no lessons
        // yet. Past times are dropped when the chosen day is today.
        $dayChips = collect(range(0, 13))->map(fn ($i) => now()->timezone('Asia/Kathmandu')->addDays($i)->toDateString())->all();
        $day = ($data['day'] ?? null) && Carbon::parse($data['day'], 'Asia/Kathmandu')->toDateString() >= now()->timezone('Asia/Kathmandu')->toDateString() ? $data['day'] : null;
        $timeChips = [];
        if ($instructor) {
            $timeChips = DrivingLesson::availableProvider()->where('cancelled', false)->where('starts_at', '>', now())
                ->whereDoesntHave('bookings', fn ($b) => $b->where('status', 'Booked'))
                ->whereHas('vehicle', fn ($v) => $v->where('instructor_id', $instructor->id)
                    ->when($school, fn ($q) => $q->where('driving_school_id', $school->id)))
                ->orderBy('starts_at')->take(30)->pluck('starts_at')
                ->map(fn ($s) => $s->copy()->timezone('Asia/Kathmandu')->format('H:i'))->unique()->sort()->values()->all();
        }
        if (empty($timeChips)) $timeChips = ['09:00', '11:00', '13:00', '15:00', '17:00'];
        if ($day === now()->timezone('Asia/Kathmandu')->toDateString()) {
            $nowTime = now()->timezone('Asia/Kathmandu')->format('H:i');
            $timeChips = array_values(array_filter($timeChips, fn ($t) => $t > $nowTime));
        }
        $time = $data['time'] ?? null;
        $duration = (int) ($data['duration'] ?? 60);
        // A time chip must be a time the instructor is actually free:
        // drop any start time where the proposed slot would overlap one
        // of their lessons, class sessions, or pending private requests
        // — the same overlap test store() applies, so a chip never leads
        // to a rejected request. Only the chosen day can be tested, so
        // without a day the chips stay as they are. If every derived
        // time is busy that day, fall back to the usual daytime slots,
        // filtered the same way.
        if ($instructor && $day) {
            $isFree = fn (string $t) => $this->instructorFreeAt($instructor, $day, $t, $duration);
            $timeChips = array_values(array_filter($timeChips, $isFree));
            if (empty($timeChips)) {
                $timeChips = array_values(array_filter(['09:00', '11:00', '13:00', '15:00', '17:00'], $isFree));
            }
            if ($day === now()->timezone('Asia/Kathmandu')->toDateString()) {
                $nowTime = now()->timezone('Asia/Kathmandu')->format('H:i');
                $timeChips = array_values(array_filter($timeChips, fn ($t) => $t > $nowTime));
            }
            // A time picked before the day was chosen may now be busy:
            // clear it so the summary cannot offer a slot the request
            // would reject.
            if ($time && !$isFree($time)) $time = null;
        }
        // Meeting-point presets: the school's address first, then the
        // instructor's most recent lesson meeting points.
        $meetingPresets = collect();
        if ($school?->address) $meetingPresets->push($school->address);
        if ($instructor) {
            $meetingPresets = $meetingPresets->merge(DrivingLesson::whereHas('vehicle', fn ($v) => $v->where('instructor_id', $instructor->id))
                ->where('cancelled', false)->orderByDesc('starts_at')->take(20)->pluck('meeting_point')->unique()->filter());
        }
        $meetingPresets = $meetingPresets->unique()->take(4)->values();
        $meetingPoint = $data['meeting_point'] ?? null;
        if (!$meetingPoint && $school?->address) $meetingPoint = $school->address;
        $canSubmit = $school && $instructor && $vehicle && $day && $time && $meetingPoint;
        $myRequests = $request->user() ? PrivateLessonRequest::where('learner_id', $request->user()->id)
            ->with(['school:id,name', 'instructor:id,name', 'vehicle', 'lesson'])->latest('id')->paginate(15) : null;
        return view('learner.private-lessons', compact('schools', 'school', 'sampleData', 'instructors', 'instructor', 'vehicles', 'vehicle',
            'dayChips', 'day', 'timeChips', 'time', 'duration', 'meetingPresets', 'meetingPoint', 'canSubmit', 'myRequests'));
    }

    // True when the instructor has no lesson, class session, or pending
    // private request overlapping the proposed slot — the same three
    // overlap checks store() applies before accepting a request.
    private function instructorFreeAt(User $instructor, string $day, string $time, int $duration): bool
    {
        $start = Carbon::parse($day.' '.$time, 'Asia/Kathmandu')->second(0)->utc();
        $end = $start->copy()->addMinutes($duration);
        if (DrivingLesson::where('cancelled', false)->whereHas('vehicle', fn ($q) => $q->where('instructor_id', $instructor->id))
                ->overlapping($start, $end)->exists()) return false;
        if (DB::table('school_class_sessions as s')->join('school_batches as b', 'b.id', '=', 's.school_batch_id')
                ->where('b.instructor_id', $instructor->id)->where('s.cancelled', false)->where('s.starts_at', '<', $end)->where('s.ends_at', '>', $start)->exists()) return false;
        if (! PrivateLessonRequest::where('instructor_id', $instructor->id)->whereIn('status', ['Pending', 'PriceProposed'])->get()
            ->contains(fn ($r) => $r->starts_at < $end && $r->endsAt() > $start)) {
            // Class packages block the instructor too.
            return ! \App\Services\Availability::instructorBusy($instructor->id, $start, $end);
        }
        return false;
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'driving_school_id' => ['required', 'integer'],
            'instructor_id' => ['required', 'integer'],
            'lesson_vehicle_id' => ['required', 'integer'],
            'starts_at' => ['required', 'date_format:Y-m-d\\TH:i'],
            'duration' => ['required', 'integer', 'min:15', 'max:180'],
            'meeting_point' => ['required', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $record = DB::transaction(function () use ($request, $data) {
            // Lock both user rows in id order before the school:
            // locking the instructor only after the school could
            // deadlock against the instructor's own booking/request
            // transaction holding their user row.
            User::whereIn('id', [$request->user()->id, $data['instructor_id']])
                ->orderBy('id')->lockForUpdate()->get(['id']);
            User::whereKey($request->user()->id)->firstOrFail();
            $school = DrivingSchool::where('status', 'Approved')->lockForUpdate()->findOrFail($data['driving_school_id']);
            // Demo accounts are isolated: practice requests only,
            // never a real request at a live school.
            if (($request->user()->is_demo ?? false) && (int)($school->demo_session_id ?? 0) !== (int)($request->user()->demo_session_id ?? 0)) {
                throw ValidationException::withMessages(['driving_school_id' => __('Demo changes stay in your private demo copy. Request a session at your demo school.')]);
            }
            if (($request->user()->is_demo ?? false) && !$school->isPracticeBooking()) {
                throw ValidationException::withMessages(['driving_school_id' => __('Demo accounts can only make practice requests. This school takes live bookings, so a demo account cannot request a real session.')]);
            }
            $instructor = User::where('is_active', true)->lockForUpdate()->findOrFail($data['instructor_id']);
            abort_if($instructor->id === $request->user()->id, 403);
            if (!$instructor->schoolMemberships()->where('role', 'Instructor')->where('driving_school_id', $school->id)->exists()) {
                throw ValidationException::withMessages(['instructor_id' => __('This instructor does not teach at the chosen school.')]);
            }
            $vehicle = LessonVehicle::lockForUpdate()->findOrFail($data['lesson_vehicle_id']);
            if ($vehicle->instructor_id !== $instructor->id || $vehicle->driving_school_id !== $school->id) {
                throw ValidationException::withMessages(['lesson_vehicle_id' => __('This vehicle does not belong to the chosen instructor.')]);
            }
            $start = Carbon::createFromFormat('Y-m-d\\TH:i', $data['starts_at'], 'Asia/Kathmandu')->second(0)->utc();
            // Validated form values arrive as strings from a real browser;
            // Carbon 3 rejects a string here, so cast before adding.
            $end = $start->copy()->addMinutes((int) $data['duration']);
            if (!$start->isFuture() || $start->greaterThan(now()->addYear())) {
                throw ValidationException::withMessages(['starts_at' => __('Choose a future time within the next year.')]);
            }
            if (\App\Services\Availability::instructorBusy($instructor->id, $start, $end)
                || \App\Services\Availability::vehicleBusy($vehicle->id, $start, $end)) {
                throw ValidationException::withMessages(['starts_at' => __('This instructor already has a lesson at this time.')]);
            }
            if (PrivateLessonRequest::where('instructor_id', $instructor->id)->whereIn('status', ['Pending', 'PriceProposed'])->get()
                    ->contains(fn ($r) => $r->starts_at < $end && $r->endsAt() > $start)) {
                throw ValidationException::withMessages(['starts_at' => __('This instructor already has a private session request at this time.')]);
            }
            if (\App\Services\Availability::learnerBusy($request->user()->id, $start, $end)) {
                throw ValidationException::withMessages(['starts_at' => __('You already have a booking at this time.')]);
            }
            if (PrivateLessonRequest::where('learner_id', $request->user()->id)->whereIn('status', ['Pending', 'PriceProposed'])->get()
                    ->contains(fn ($r) => $r->starts_at < $end && $r->endsAt() > $start)) {
                throw ValidationException::withMessages(['starts_at' => __('You already have a pending request at this time.')]);
            }
            $record = PrivateLessonRequest::create([
                'learner_id' => $request->user()->id, 'driving_school_id' => $school->id, 'instructor_id' => $instructor->id,
                'lesson_vehicle_id' => $vehicle->id, 'starts_at' => $start, 'duration_minutes' => (int) $data['duration'],
                'meeting_point' => $data['meeting_point'], 'note' => $data['note'] ?? null,
                'booking_mode' => $school->isPracticeBooking() ? 'practice' : 'live',
            ]);
            // The instructor must still propose a price in the demo
            // flow, so a practice request is labelled as practice
            // instead of looking like a real reservation request. A
            // demo account's request never notifies the instructor.
            \App\Services\SchoolNotifications::send($instructor->id, $record->isPracticeBooking()
                    ? 'Practice request: a learner requested a simulated private session. No real seat is reserved.'
                    : 'A learner requested a private session. Check your lesson schedule.');
            return $record;
        });
        return redirect()->route('learn.private-lessons')->with('success', __('Request sent.'));
    }

    public function cancel(Request $request, int $privateRequest)
    {
        DB::transaction(function () use ($request, $privateRequest) {
            $record = PrivateLessonRequest::where('learner_id', $request->user()->id)
                ->lockForUpdate()->findOrFail($privateRequest);
            abort_unless($record->status === 'Pending', 422);
            $record->update(['status' => 'Cancelled']);
        });
        return back()->with('success', __('Private session request cancelled.'));
    }

    // The learner accepts the instructor's proposed price: only now is
    // the lesson created and the booking made, at the proposed price.
    // The overlap checks run again here — the slot may have changed
    // between the proposal and the learner's answer.
    public function acceptPrice(Request $request, int $privateRequest)
    {
        DB::transaction(function () use ($request, $privateRequest) {
            $peek = PrivateLessonRequest::where('learner_id', $request->user()->id)->findOrFail($privateRequest);
            // Serialize with the instructor publishing a lesson and
            // with the learner's own other bookings (both lock the
            // user row), so the overlap re-checks below cannot race
            // a new lesson or a second overlapping booking. Users in
            // id order first (as in store()), then the request row,
            // then school/vehicle below. The request's learner,
            // instructor, school and vehicle never change after
            // creation, so locking by the peeked ids is safe; status
            // is re-checked on the locked row below.
            User::whereIn('id', [$peek->learner_id, $peek->instructor_id])
                ->orderBy('id')->lockForUpdate()->get(['id']);
            $record = PrivateLessonRequest::where('learner_id', $request->user()->id)->lockForUpdate()->findOrFail($privateRequest);
            if ($record->status !== 'PriceProposed') {
                throw ValidationException::withMessages(['request' => __('This request is no longer waiting for a price decision.')]);
            }
            // Re-check the offering at accept time: the school,
            // instructor, vehicle, or booking mode may have changed
            // since the price was proposed.
            $school = \App\Models\DrivingSchool::whereKey($record->driving_school_id)->lockForUpdate()->first();
            if (!$school || $school->status !== 'Approved') {
                throw ValidationException::withMessages(['request' => __('This school is no longer available. Please send a new request.')]);
            }
            // A practice request confirmed after the flip stays a
            // labelled practice booking (stored mode); it creates its
            // own lesson rather than taking live inventory.
            $instructor = User::whereKey($record->instructor_id)->first();
            if (!$instructor || !$instructor->is_active
                || !$instructor->schoolMemberships()->where('role', 'Instructor')->where('driving_school_id', $school->id)->exists()) {
                throw ValidationException::withMessages(['request' => __('This instructor no longer teaches at this school. Please send a new request.')]);
            }
            $vehicle = LessonVehicle::whereKey($record->lesson_vehicle_id)->lockForUpdate()->first();
            if (!$vehicle || $vehicle->driving_school_id !== $school->id || $vehicle->instructor_id !== $record->instructor_id) {
                throw ValidationException::withMessages(['request' => __('This vehicle is no longer available for this session. Please send a new request.')]);
            }
            $start = $record->starts_at->copy()->utc();
            $end = $start->copy()->addMinutes((int) $record->duration_minutes);
            if (!$start->isFuture()) {
                throw ValidationException::withMessages(['starts_at' => __('Choose a future time within the next year.')]);
            }
            if (\App\Services\Availability::instructorBusy($record->instructor_id, $start, $end, ['excludePrivateRequestId' => $record->id])
                || \App\Services\Availability::vehicleBusy($record->lesson_vehicle_id, $start, $end, ['excludePrivateRequestId' => $record->id])) {
                throw ValidationException::withMessages(['starts_at' => __('The instructor already has a lesson at this time.')]);
            }
            if (\App\Services\Availability::learnerBusy($record->learner_id, $start, $end, ['excludePrivateRequestId' => $record->id])) {
                throw ValidationException::withMessages(['starts_at' => __('You already have a booking at this time.')]);
            }
            $lesson = DrivingLesson::create(['lesson_vehicle_id' => $record->lesson_vehicle_id, 'starts_at' => $start, 'ends_at' => $end,
                'price_npr' => (int) $record->proposed_price_npr, 'meeting_point' => $record->meeting_point]);
            LessonBooking::create(['driving_lesson_id' => $lesson->id, 'active_lesson_id' => $lesson->id, 'learner_id' => $record->learner_id,
                'booking_mode' => $record->booking_mode ?? 'practice',
                'commission_percent_snapshot' => $record->school->effectiveCommissionPercent()]);
            $record->update(['status' => 'Accepted', 'driving_lesson_id' => $lesson->id]);
            \App\Services\SchoolNotifications::send($record->learner_id, ($record->isPracticeBooking() ? 'Practice booking confirmed. Your private session is simulated and does not reserve a real seat. View My driving bookings.' : 'Your private session is confirmed. View My driving bookings.'), 'booking', route('learn.lessons.bookings'));
            \App\Services\SchoolNotifications::send($record->instructor_id, $record->isPracticeBooking()
                ? 'Practice booking: the learner accepted your proposed price for the simulated private session.'
                : 'The learner accepted your proposed price for the private session.');
        });
        return back()->with('success', __('Private session confirmed.'));
    }

    public function declinePrice(Request $request, int $privateRequest)
    {
        $data = $request->validate(['decline_reason' => ['nullable', 'string', 'max:500']]);
        DB::transaction(function () use ($request, $privateRequest, $data) {
            $record = PrivateLessonRequest::where('learner_id', $request->user()->id)
                ->lockForUpdate()->findOrFail($privateRequest);
            if ($record->status !== 'PriceProposed') {
                throw ValidationException::withMessages(['request' => __('This request is no longer waiting for a price decision.')]);
            }
            $record->update(['status' => 'Declined', 'decline_reason' => $data['decline_reason'] ?? null]);
            \App\Services\SchoolNotifications::send($record->instructor_id, $record->isPracticeBooking()
                ? 'Practice request: the learner declined your proposed price for the simulated private session.'
                : 'The learner declined your proposed price for the private session.');
        });
        return back()->with('success', __('You declined the proposed price.'));
    }
}

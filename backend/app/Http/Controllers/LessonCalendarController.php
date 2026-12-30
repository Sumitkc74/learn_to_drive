<?php

namespace App\Http\Controllers;

use App\Models\DrivingLesson;
use App\Models\LessonBooking;
use App\Models\LessonVehicle;
use App\Models\PackageAppointment;
use App\Models\PrivateLessonRequest;
use App\Services\LessonWaitlist;
use App\Services\SampleSchoolData;
use App\Support\DemoPrivacy;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LessonCalendarController extends Controller
{
    private const ZONE = 'Asia/Kathmandu';

    private const LIMIT = 1000;

    public function index(Request $request)
    {
        $admin = $request->routeIs('admin.lessons.calendar');
        $moving = null;
        if (! $admin && $request->filled('reschedule')) {
            $request->validate(['reschedule' => ['integer', 'min:1']]);
            $moving = LessonBooking::where('learner_id', $request->user()->id)->where('status', 'Booked')
                ->whereHas('lesson', fn ($q) => $q->where('starts_at', '>', now())->where('cancelled', false))
                ->with('lesson.vehicle.school')->findOrFail($request->integer('reschedule'));
            $request->merge(['scope' => 'browse', 'school' => $moving->lesson->vehicle->driving_school_id, 'status' => 'Available']);
        }
        $calendar = $this->calendar($request, $admin, $moving);
        $calendar['moving'] = $moving;
        $calendar['batches'] = collect();
        $calendar['vehicles'] = collect();
        if (in_array($calendar['scope'], ['school', 'teach'], true)) {
            $teaching = $calendar['scope'] === 'teach';
            $schools = $request->user()->schoolMemberships()
                ->whereIn('role', $teaching ? ['Instructor'] : ['Owner', 'Manager'])
                ->whereHas('school', fn ($q) => $q->where('status', 'Approved'))
                ->when($request->filled('school'), fn ($q) => $q->where('driving_school_id', $request->integer('school')))
                ->pluck('driving_school_id');
            $calendar['batches'] = DB::table('school_batches as b')
                ->join('school_courses as c', 'c.id', '=', 'b.school_course_id')
                ->join('driving_schools as d', 'd.id', '=', 'c.driving_school_id')
                ->whereIn('d.id', $schools)->whereNotNull('b.instructor_id')
                ->when($teaching, fn ($q) => $q->where('b.instructor_id', $request->user()->id))
                ->where('b.starts_on', '<=', $calendar['date'])->where('b.ends_on', '>=', $calendar['date'])
                ->select('b.id', 'b.name', 'd.id as school_id', 'd.name as school_name')
                ->orderBy('b.name')->get()->groupBy('school_id');
            if ($teaching) {
                $calendar['vehicles'] = LessonVehicle::whereIn('driving_school_id', $schools)
                    ->where('instructor_id', $request->user()->id)->orderBy('name')->get();
            }
        }

        return response()->view('lesson-calendar', $calendar)->header('Cache-Control', 'private, no-store');
    }

    public function mobile(Request $request)
    {
        return response()->json(['data' => $this->calendar($request, false)]);
    }

    private function calendar(Request $request, bool $admin, ?LessonBooking $moving = null): array
    {
        $user = $request->user();
        $members = $user->schoolMemberships()->whereHas('school', fn ($q) => $q->where('status', 'Approved'))->get();
        $teaching = $members->where('role', 'Instructor')->pluck('driving_school_id');
        $managed = $members->whereIn('role', ['Owner', 'Manager'])->pluck('driving_school_id');
        $scopes = $admin ? ['admin'] : ['mine', 'browse'];
        if (! $admin && $teaching->isNotEmpty()) {
            $scopes[] = 'teach';
        }
        if (! $admin && $managed->isNotEmpty()) {
            $scopes[] = 'school';
        }
        $args = $request->validate([
            'scope' => ['sometimes', 'string', Rule::in($scopes)],
            'view' => ['sometimes', 'in:month,week,day,agenda'],
            'date' => ['sometimes', 'date_format:Y-m-d', 'after:1900-01-01', 'before:2200-01-01'],
            'school' => ['nullable', 'integer', 'min:1'],
            'car' => ['nullable', 'integer', 'min:1'],
            'instructor' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:Available,Booked,Pending,Completed,Cancelled,Recurring,Scheduled,Seat held,Past'],
        ]);
        $scope = $args['scope'] ?? $scopes[0];
        $view = $args['view'] ?? 'month';
        $now = CarbonImmutable::now(self::ZONE);
        $date = isset($args['date']) ? CarbonImmutable::parse($args['date'], self::ZONE) : $now->startOfDay();
        $start = match ($view) {
            'week' => $date->startOfWeek(CarbonImmutable::SUNDAY),
            'day' => $date,
            default => $date->startOfMonth(),
        };
        $end = match ($view) {
            'week' => $start->addWeek(),
            'day' => $start->addDay(),
            default => $start->addMonth(),
        };
        $from = $start->utc();
        $until = $end->utc();
        $schoolIds = match ($scope) {
            'teach' => $teaching,
            'school' => $managed,
            default => null,
        };
        $filters = array_filter(array_intersect_key($args, array_flip(['school', 'car', 'instructor', 'status'])));
        $events = collect();
        $truncated = false;
        $load = function ($query, $column = 'starts_at') use ($from, $until, &$truncated) {
            $rows = $query->where($column, '>=', $from)->where($column, '<', $until)
                ->orderBy($column)->limit(self::LIMIT + 1)->get();
            if ($rows->count() > self::LIMIT) {
                $truncated = true;
            }

            return $rows->take(self::LIMIT);
        };

        // Scope every query before loading records. Display filters never grant access.
        if ($scope === 'browse') {
            LessonWaitlist::advanceExpired();
        }
        $slots = DrivingLesson::with(['vehicle.school' => fn ($q) => $q->withCount('partnerMemberships'), 'vehicle.instructor',
            'bookings' => fn ($q) => $scope === 'mine'
                ? $q->where('learner_id', $user->id)->orderByDesc('id')
                : $q->whereIn('status', ['Booked', 'Completed'])])
            ->when($moving, fn ($q) => $q->where('id', '!=', $moving->driving_lesson_id)
                ->where('price_npr', $moving->lesson->price_npr)
                ->whereHas('vehicle', fn ($v) => $v->where('driving_school_id', $moving->lesson->vehicle->driving_school_id))
                ->whereDoesntHave('bookings', fn ($b) => $b->where('status', 'Booked')))
            ->when($scope === 'mine', fn ($q) => $q->whereHas('bookings', fn ($b) => $b->where('learner_id', $user->id)))
            ->when($scope === 'browse', fn ($q) => $q->availableProvider()->where('cancelled', false)
                ->where('starts_at', '>', $now->utc()))
            ->whereHas('vehicle', fn ($v) => $v
                ->when($schoolIds !== null, fn ($q) => $q->whereIn('driving_school_id', $schoolIds))
                ->when($scope === 'teach', fn ($q) => $q->where('instructor_id', $user->id))
                ->when($scope === 'browse', fn ($q) => $q->where('instructor_id', '!=', $user->id)));
        if ($scope === 'browse') {
            SampleSchoolData::lessonVisibility($slots, $user);
        }
        $lessons = $load($slots);
        $holds = DB::table('lesson_waitlist')->whereIn('driving_lesson_id', $lessons->modelKeys())
            ->where('status', 'Offered')->where('held_until', '>', $now->utc())->pluck('user_id', 'driving_lesson_id');
        foreach ($lessons as $lesson) {
            $booking = $lesson->bookings->first();
            $holder = $holds->get($lesson->id);
            $status = match (true) {
                $lesson->cancelled || $booking?->status === 'Cancelled' => 'Cancelled',
                $booking?->status === 'Completed' => 'Completed',
                $lesson->ends_at->isPast() => 'Past',
                $booking !== null => 'Booked',
                $holder && ($scope !== 'browse' || (int) $holder !== $user->id) => 'Seat held',
                $lesson->starts_at->isPast() => 'Scheduled',
                default => 'Available',
            };
            if ($scope === 'browse' && $status === 'Seat held') {
                continue;
            }
            if ($moving && $moving->isPracticeBooking() && ! $lesson->vehicle->school->isPracticeBooking()) {
                continue;
            }
            $events->push($this->event('lesson', $lesson->vehicle, $lesson->starts_at, $lesson->ends_at, $status) + [
                'sample' => $scope === 'browse' && SampleSchoolData::isSample($lesson->vehicle->school),
                'canBook' => ! $user->is_demo || ($lesson->vehicle->school->isPracticeBooking() && (int) $lesson->vehicle->school->demo_session_id === (int) $user->demo_session_id),
                'id' => $lesson->id, 'recurring' => (bool) $lesson->lesson_schedule_id,
                'price' => $lesson->price_npr, 'future' => $lesson->starts_at->isFuture(),
                'practice' => $scope === 'mine' ? $booking->isPracticeBooking() : $lesson->vehicle->school->isPracticeBooking(),
                'booking' => $scope === 'mine' ? $booking->id : null,
                'own' => $booking?->learner_id === $user->id,
            ]);
        }

        if ($scope !== 'browse') {
            $requests = PrivateLessonRequest::with(['vehicle.school', 'vehicle.instructor'])
                ->whereIn('status', ['Pending', 'PriceProposed'])
                ->when($scope === 'mine', fn ($q) => $q->where('learner_id', $user->id))
                ->when($scope === 'teach', fn ($q) => $q->where('instructor_id', $user->id))
                ->when($schoolIds !== null, fn ($q) => $q->whereIn('driving_school_id', $schoolIds));
            foreach ($load($requests) as $row) {
                if ($row->vehicle) {
                    $events->push($this->event('request', $row->vehicle, $row->starts_at, $row->endsAt(), 'Pending'));
                }
            }
            $appointments = PackageAppointment::with(['vehicle.school', 'vehicle.instructor'])
                ->when($scope === 'mine', fn ($q) => $q->whereHas('package', fn ($p) => $p->where('user_id', $user->id)))
                ->when($scope === 'teach', fn ($q) => $q->where('instructor_id', $user->id))
                ->when($schoolIds !== null, fn ($q) => $q->whereHas('package', fn ($p) => $p->whereIn('driving_school_id', $schoolIds)));
            foreach ($load($appointments) as $row) {
                if (! $row->vehicle) {
                    continue;
                }
                $status = $row->status === 'Booked' && $row->ends_at->isPast() ? 'Past' : $row->status;
                $events->push($this->event('package', $row->vehicle, $row->starts_at, $row->ends_at, $status));
            }
            $studentSchools = $members->filter(fn ($m) => $m->role === 'Student' && $m->isEnrollmentActive())->pluck('driving_school_id');
            $classes = DB::table('school_class_sessions as s')->join('school_batches as b', 'b.id', '=', 's.school_batch_id')
                ->join('school_courses as c', 'c.id', '=', 'b.school_course_id')
                ->join('driving_schools as d', 'd.id', '=', 'c.driving_school_id')
                ->leftJoin('users as u', 'u.id', '=', 'b.instructor_id')
                ->when($scope === 'mine', fn ($q) => $q->whereIn('d.id', $studentSchools)
                    ->whereExists(fn ($m) => $m->selectRaw('1')->from('school_batch_members')
                        ->whereColumn('school_batch_id', 'b.id')->where('user_id', $user->id)))
                ->when($scope === 'teach', fn ($q) => $q->where('b.instructor_id', $user->id))
                ->when($schoolIds !== null, fn ($q) => $q->whereIn('d.id', $schoolIds))
                ->select('s.id as session_id', 's.starts_at', 's.ends_at', 's.cancelled', 'b.name', 'b.instructor_id', 'u.name as teacher', 'd.id', 'd.name as school');
            foreach ($load($classes, 's.starts_at') as $row) {
                $events->push([
                    'kind' => 'class', 'id' => $row->session_id, 'future' => CarbonImmutable::parse($row->starts_at, 'UTC')->isFuture(), 'title' => $row->name, 'school' => $row->id, 'schoolName' => $row->school,
                    'car' => null, 'instructor' => $row->instructor_id, 'teacher' => $row->teacher,
                    'start' => CarbonImmutable::parse($row->starts_at, 'UTC')->timezone(self::ZONE)->format('Y-m-d H:i'),
                    'end' => CarbonImmutable::parse($row->ends_at, 'UTC')->timezone(self::ZONE)->format('Y-m-d H:i'),
                    'status' => $row->cancelled ? 'Cancelled' : (CarbonImmutable::parse($row->ends_at, 'UTC')->isPast() ? 'Past' : 'Scheduled'),
                ]);
            }
        }
        if (DemoPrivacy::isDemoAdmin($user)) {
            $events = $events->map(fn ($e) => array_replace($e, ['teacher' => null, 'instructor' => null]));
        }
        $options = [];
        foreach (['school' => 'schoolName', 'car' => 'title', 'instructor' => 'teacher'] as $key => $label) {
            $options[$key] = $events->whereNotNull($key)->pluck($label, $key)->sort()->all();
        }
        $events = $events->filter(function ($event) use ($filters) {
            foreach ($filters as $key => $value) {
                if ($value === 'Recurring' ? empty($event['recurring']) : $event[$key] != $value) {
                    return false;
                }
            }

            return true;
        })->sortBy('start')->values();

        return compact('admin', 'scope', 'scopes', 'view', 'events', 'options', 'filters', 'truncated') + [
            'date' => $date->toDateString(), 'today' => $now->toDateString(),
            'start' => $start->toDateString(), 'end' => $end->toDateString(),
        ];
    }

    private function event($kind, $vehicle, $start, $end, $status): array
    {
        return [
            'kind' => $kind, 'title' => $vehicle->name, 'school' => $vehicle->driving_school_id,
            'schoolName' => $vehicle->school->name, 'car' => $vehicle->id,
            'instructor' => $vehicle->instructor_id, 'teacher' => $vehicle->instructor?->name,
            'start' => $start->copy()->timezone(self::ZONE)->format('Y-m-d H:i'),
            'end' => $end->copy()->timezone(self::ZONE)->format('Y-m-d H:i'),
            'status' => $status,
        ];
    }
}

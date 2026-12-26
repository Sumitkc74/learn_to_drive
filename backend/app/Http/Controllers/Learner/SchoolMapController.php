<?php

namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\{ClassPackage, DrivingLesson, LessonBooking, DrivingSchool, LessonVehicle, PackageAppointment, PackageSwapRequest, PrivateLessonRequest, SchoolJoinRequest, SchoolMembership, User};
use App\Services\Availability;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SchoolMapController extends Controller
{
    // Per-request memoisation: slot maths asks for the same school's
    // instructors/vehicles hundreds of times (slots x days); without
    // this each ask was 2 DB queries and the detail page timed out
    // on small instances.
    private array $instructorCache = [];
    private array $packageVehicleCache = [];
    private array $vehicleIdCache = [];

    public function index(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'transmission' => ['nullable', 'in:Manual,Automatic'], 'available' => ['nullable', 'boolean'], 'max_price' => ['nullable', 'integer', 'in:8000,10000,15000'], 'min_price' => ['nullable', 'integer', 'in:0,8000,10000'], 'location' => ['nullable', 'string', 'max:100']]);
        $maxPrice = isset($data['max_price']) ? (int) $data['max_price'] : null;
        $minPrice = isset($data['min_price']) ? (int) $data['min_price'] : null;
        $location = trim($data['location'] ?? '');
        $transmission = $data['transmission'] ?? null;
        $availableOnly = !empty($data['available']);
        $search = trim($data['q'] ?? '');
        // Only asc/desc are valid; anything else falls back to A-Z
        // instead of failing validation on a hand-edited URL.
        $sort = in_array($request->query('sort'), ['asc', 'desc'], true)
            ? $request->query('sort') : 'asc';
        // Public directory + map data cached; membership/enrolment
        // below are per-user and stay uncached. Sort is part of the
        // cache key so A-Z and Z-A results stay distinct.
        $like = \App\Support\SearchLike::operator(DrivingSchool::query());
        $schools = \App\Support\PublicCache::remember('schools',
            'list2:'.md5($search.'|'.$sort.'|'.$transmission.'|'.($availableOnly ? 1 : 0).'|'.$maxPrice.'|'.$minPrice.'|'.$location.'|'.max(1, (int) $request->query('page', 1))),
            \App\Support\PublicCache::TTL_SCHOOLS,
            fn () => DrivingSchool::where('status', 'Approved')
                ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                    ->where('name', $like, '%'.$search.'%')->orWhere('address', $like, '%'.$search.'%')))
                ->when($transmission, fn ($query) => $query->whereExists(fn ($sub) => $sub->select(DB::raw(1))
                    ->from('lesson_vehicles')
                    ->whereColumn('lesson_vehicles.driving_school_id', 'driving_schools.id')
                    ->where('lesson_vehicles.transmission', $transmission)))
                ->when($maxPrice, fn ($query) => $query->whereNotNull('package_14_price_paisa')->where('package_14_price_paisa', '<=', $maxPrice * 100))
                ->when($minPrice, fn ($query) => $query->whereNotNull('package_14_price_paisa')->where('package_14_price_paisa', '>=', $minPrice * 100))
                ->when($location !== '', fn ($query) => $query->where('address', $like, '%'.$location.'%'))
                ->when($availableOnly, fn ($query) => $query->whereExists(fn ($sub) => $sub->select(DB::raw(1))
                    ->from('driving_lessons')
                    ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
                    ->whereColumn('lesson_vehicles.driving_school_id', 'driving_schools.id')
                    ->where('driving_lessons.cancelled', false)
                    ->where('driving_lessons.starts_at', '>', now())))
                ->with('media')->withCount('partnerMemberships')
                ->orderBy('name', $sort)->orderBy('id', $sort)->paginate(24, ['id', 'name', 'address', 'phone', 'email', 'latitude', 'longitude', 'booking_mode', 'enrollment_fee_paisa', 'status', 'source_name', 'source_url', 'last_verified_at'])
                ->withQueryString());
        // Staff is public data, so it rides the same 10-minute
        // public cache as the list instead of two fresh DB queries
        // on every visit. Course counts stay live: seats fill and
        // courses are added, and the cards must not lie about that.
        // Location filter grouped by city: addresses are
        // "Area, City" (sometimes "Area, City, District"), so the
        // last part is the city/district and the first is the area.
        // Each group offers the whole city plus its areas.
        $locationGroups = \App\Support\PublicCache::remember('schools', 'location-groups',
            \App\Support\PublicCache::TTL_SCHOOLS,
            function () {
                $groups = [];
                foreach (DrivingSchool::where('status', 'Approved')->whereNotNull('address')->pluck('address') as $address) {
                    $parts = array_values(array_filter(array_map('trim', explode(',', $address))));
                    if ($parts === []) continue;
                    $city = preg_replace('/-\d+$/', '', end($parts));
                    $area = preg_replace('/-\d+$/', '', $parts[0]);
                    $groups[$city]['count'] = ($groups[$city]['count'] ?? 0) + 1;
                    if ($area !== $city) $groups[$city]['areas'][$area] = ($groups[$city]['areas'][$area] ?? 0) + 1;
                }
                ksort($groups);
                foreach ($groups as &$group) {
                    $group['areas'] = $group['areas'] ?? [];
                    ksort($group['areas']);
                }
                return $groups;
            });
        $schoolIds = $schools->pluck('id')->all();
        $schoolStaff = \App\Support\PublicCache::remember('schools',
            'staff:'.md5(implode(',', $schoolIds)),
            \App\Support\PublicCache::TTL_SCHOOLS,
            fn () => $this->schoolStaff($schoolIds));
        $upcomingCourseCounts = $this->upcomingCourseCounts(
            $schoolIds, $request->user()?->id);
        foreach ($schools as $school) {
            $school->primeMediaUrlParents();
        }
        // One membership query serves both the member list and the
        // enrolment state (was two round-trips to the remote DB).
        $memberships = $request->user()
            ? $request->user()->schoolMemberships()->get() : collect();
        $memberSchoolIds = $memberships->pluck('driving_school_id')->all();
        $enrollments = $memberships->where('role', 'Student')->keyBy('driving_school_id');

        return response()->view('learner.schools', compact('schools', 'search', 'sort', 'transmission', 'availableOnly', 'maxPrice', 'minPrice', 'location', 'locationGroups', 'memberSchoolIds', 'enrollments', 'upcomingCourseCounts', 'schoolStaff'))
            ->header('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    // Instructors and their cars for every school on the page, in two
    // queries total (the profile dialog shows them on the right).
    // Same rule as the detail page: active instructors of the school,
    // cars registered at the school and owned by one of them.
    public function compare(Request $request)
    {
        $data = $request->validate(['ids' => ['nullable', 'array', 'max:3'], 'ids.*' => ['integer']]);
        $ids = array_values(array_unique($data['ids'] ?? []));
        $schools = DrivingSchool::where('status', 'Approved')->whereIn('id', $ids)->withCount('partnerMemberships')->get()
            ->sortBy(fn ($s) => array_search($s->id, $ids))->values();
        $staff = $this->schoolStaff($schools->pluck('id')->all());
        $upcoming = $this->upcomingCourseCounts($schools->pluck('id')->all(), $request->user()?->id);
        return view('learner.school-compare', compact('schools', 'staff', 'upcoming'));
    }

    private function schoolStaff(array $schoolIds): array
    {
        if ($schoolIds === []) {
            return [];
        }
        $instructors = SchoolMembership::where('role', 'Instructor')
            ->whereIn('driving_school_id', $schoolIds)
            ->whereHas('user', fn ($u) => $u->where('is_active', true))
            ->with('user:id,name')->get()
            ->groupBy('driving_school_id')
            ->map(fn ($rows) => $rows->map->user->sortBy('name')->values());
        $vehicles = LessonVehicle::whereIn('driving_school_id', $schoolIds)
            ->orderBy('name')->get()->groupBy('driving_school_id');
        $staff = [];
        foreach ($schoolIds as $id) {
            $schoolInstructors = $instructors[$id] ?? collect();
            $ids = $schoolInstructors->pluck('id')->all();
            $staff[$id] = [
                'instructors' => $schoolInstructors,
                'vehicles' => ($vehicles[$id] ?? collect())
                    ->filter(fn ($v) => in_array($v->instructor_id, $ids))->values(),
            ];
        }
        return $staff;
    }

    // Courses a visitor would actually see on the lessons page for
    // each school (future, not cancelled, seat not booked or held for
    // someone else), so cards/dialogs can say "no upcoming courses"
    // up front instead of sending the user to an empty list.
    private function upcomingCourseCounts(array $schoolIds, ?int $viewerId): array
    {
        if ($schoolIds === []) {
            return [];
        }
        // Guests all see the same counts, so cache them briefly:
        // this was the one uncached query left on the schools page
        // (nested provider/bookings/waitlist checks against a remote
        // database). Signed-in counts stay live because a waitlist
        // hold for the viewer changes what they see. Lesson and
        // booking saves invalidate the schools group, and the short
        // TTL bounds staleness from waitlist changes.
        if ($viewerId === null) {
            return \App\Support\PublicCache::remember('schools',
                'course-counts:'.md5(implode(',', $schoolIds)),
                \App\Support\PublicCache::TTL_COURSE_COUNTS,
                fn () => $this->upcomingCourseCountsLive($schoolIds, null));
        }

        return $this->upcomingCourseCountsLive($schoolIds, $viewerId);
    }

    private function upcomingCourseCountsLive(array $schoolIds, ?int $viewerId): array
    {
        return DrivingLesson::availableProvider()
            ->where('driving_lessons.cancelled', false)
            ->where('driving_lessons.starts_at', '>', now())
            ->whereDoesntHave('bookings', fn ($b) => $b->where('status', 'Booked'))
            ->whereNotExists(function ($sub) use ($viewerId) {
                $sub->select(DB::raw(1))->from('lesson_waitlist')
                    ->whereColumn('lesson_waitlist.driving_lesson_id', 'driving_lessons.id')
                    ->where('lesson_waitlist.status', 'Offered')
                    ->where('lesson_waitlist.held_until', '>', now())
                    ->when($viewerId, fn ($q) => $q->where('lesson_waitlist.user_id', '!=', $viewerId));
            })
            ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
            ->whereIn('lesson_vehicles.driving_school_id', $schoolIds)
            ->groupBy('lesson_vehicles.driving_school_id')
            ->selectRaw('lesson_vehicles.driving_school_id as school_id, count(*) as total')
            ->pluck('total', 'school_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    // Full school page: everything the popup shows, plus instructors and
    // vehicles. The popup stays as the quick view from Find Schools.
    public function show(Request $request, int $school)
    {
        // Public school parts cached; enrolment, packages, swaps and
        // slot availability below are per-user/live and stay uncached.
        [$school, $instructors, $vehicles] = \App\Support\PublicCache::remember('schools',
            'detail2:'.$school, \App\Support\PublicCache::TTL_SCHOOLS,
            function () use ($school) {
                $school = DrivingSchool::whereKey($school)->where('status', 'Approved')
                    ->with('media')->withCount('partnerMemberships')->firstOrFail();
                return [$school, $this->schoolInstructors($school),
                    LessonVehicle::where('driving_school_id', $school->id)
                        ->with('instructor:id,name')->orderBy('name')->get()];
            });
        $school->primeMediaUrlParents();
        // Prime the slot-maths caches from the cached detail data:
        // instructors/vehicles were already loaded above, so
        // packageCapacity/busyIntervals must not re-query them
        // (3 remote round-trips on every detail load).
        $this->instructorCache[$school->id] = $instructors;
        $instructorIds = $instructors->pluck('id')->all();
        $this->packageVehicleCache[$school->id] = $vehicles
            ->filter(fn ($v) => in_array($v->instructor_id, $instructorIds))->values();
        $this->vehicleIdCache[$school->id] = $vehicles->pluck('id')->all();
        // Guests never see slots or swaps (the booking form is
        // signed-in only), so skip the swap-expiry write and all
        // slot computation for them — that was ~9 live queries
        // (~1.5s against the remote DB) for data never rendered.
        if ($request->user()) {
            $this->expireStaleSwapsThrottled($school->id);
        }
        // One membership query serves enrolment + member state.
        $membership = $request->user()
            ? $request->user()->schoolMemberships()
                ->where('driving_school_id', $school->id)->first()
            : null;
        $enrollment = $membership?->role === 'Student' ? $membership : null;
        $isMember = $membership !== null;

        $packageDays = in_array((int) $request->query('package_days', 14), [14, 30], true)
            ? (int) $request->query('package_days', 14) : 14;
        $packageMinutes = in_array((int) $request->query('package_minutes', 60), [30, 60], true)
            ? (int) $request->query('package_minutes', 60) : 60;
        $packageStart = $request->query('package_start');
        if (!is_string($packageStart) || !$this->isRealDate($packageStart)) {
            $packageStart = now('Asia/Kathmandu')->addDay()->toDateString();
        }
        $capacity = $this->packageCapacity($school);
        $effectiveSeats = $capacity;
        // Slot seats render only inside the signed-in booking form;
        // guests get an empty list and none of the live queries.
        $slots = collect();
        if ($request->user()) {
        $rangeStart = Carbon::parse($packageStart.' 00:00', 'Asia/Kathmandu')->utc();
        $intervals = $this->busyIntervals($school, $rangeStart,
            $rangeStart->copy()->addDays($packageDays + 1), $request->user()->id);
        $holds = $this->activeHolds($school);
        // Each daily time is its own class: seats are per time slot, so
        // different learners can hold different times on the same day.
        // Seats left also reflects instructors/vehicles blocked by
        // lessons, private sessions, and class sessions.
        $dates = [];
        for ($i = 0; $i < $packageDays; $i++) {
            $dates[] = Carbon::parse($packageStart, 'Asia/Kathmandu')->addDays($i)->toDateString();
        }
        $slots = collect(self::packageSlots($school, $packageMinutes))->map(
            function ($time) use ($school, $capacity, $dates, $packageMinutes, $intervals, $holds, $request) {
                $seatsLeft = $capacity;
                foreach ($dates as $date) {
                    if ($seatsLeft < 1) break; // locked; later days cannot reopen it
                    $start = $this->utcStart($date, $time);
                    $end = $start->copy()->addMinutes($packageMinutes);
                    $overlap = $this->overlappingIntervals($intervals, $start, $end);
                    $taken = count(array_filter($overlap,
                        fn ($x) => $x['kind'] === 'package' && $x['school_id'] === $school->id));
                    $left = min($capacity - $taken, $this->freePairCount($school, $overlap));
                    if ($this->holdBlocks($holds, $request->user()?->id, $date, $time, $packageMinutes)) {
                        $left = min($left, max(0, ($capacity - 1) - $taken));
                    }
                    $seatsLeft = min($seatsLeft, max(0, $left));
                }
                return ['time' => $time, 'seats_left' => $seatsLeft, 'locked' => $seatsLeft < 1];
            });
        }
        $myPackages = $request->user()
            ? ClassPackage::where('user_id', $request->user()->id)
                ->where('driving_school_id', $school->id)
                ->with(['appointments.instructor:id,name', 'appointments.vehicle:id,name'])
                ->latest('id')->get()
            : collect();
        $myPackages->each(fn ($package) => $package->refreshCompletion());

        // One swap query split in PHP (incoming pending for me +
        // outgoing mine); relations load only for the incoming set.
        $swapRequests = $request->user()
            ? PackageSwapRequest::where('driving_school_id', $school->id)
                ->where(fn ($q) => $q
                    ->where(fn ($q2) => $q2->where('target_user_id', $request->user()->id)
                        ->where('status', 'Pending'))
                    ->orWhere('requester_id', $request->user()->id))
                ->latest('id')->get()
            : collect();
        $incomingSwapRequests = $swapRequests
            ->filter(fn ($s) => $s->target_user_id === $request->user()?->id
                && $s->status === 'Pending')->values();
        if ($incomingSwapRequests->isNotEmpty()) {
            $incomingSwapRequests->load(['requester:id,name', 'conflictingPackage']);
        }
        $outgoingSwapRequests = $swapRequests
            ->filter(fn ($s) => $s->requester_id === $request->user()?->id)->values();

        $alternatives = session('package_alternatives');
        if (!is_array($alternatives) || ($alternatives['school_id'] ?? null) !== $school->id) {
            $alternatives = null;
        }

        $upcomingCourseCount = $this->upcomingCourseCounts([$school->id], $request->user()?->id)[$school->id] ?? 0;

        return view('learner.school', compact('school', 'instructors', 'vehicles', 'enrollment', 'isMember', 'upcomingCourseCount',
            'packageDays', 'packageMinutes', 'packageStart', 'slots', 'myPackages', 'alternatives',
            'incomingSwapRequests', 'outgoingSwapRequests', 'effectiveSeats'));
    }

    // Daily start times inside the school's operating window, on
    // half-hour steps, excluding sessions that would cross a break or
    // the end time. The school only sets start/end/breaks; how many
    // slots exist follows from that and the registered vehicles.
    public static function packageSlots(?DrivingSchool $school = null, int $minutes = 30): array
    {
        $school ??= new DrivingSchool;
        $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        $slots = [];
        for ($m = $toMinutes($school->classWindowStart()); $m + $minutes <= $toMinutes($school->classWindowEnd()); $m += 30) {
            $time = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            if ($school->sessionFitsWindow($time, $minutes)) {
                $slots[] = $time;
            }
        }
        return $slots;
    }

    private function isRealDate(string $date): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m)) return false;
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    // Package times are entered in Nepal time and stored in UTC, like
    // every other booking system.
    private function utcStart(string $date, string $time): Carbon
    {
        return Carbon::parse($date.' '.$time, 'Asia/Kathmandu')->second(0)->utc();
    }

    private function schoolInstructors(DrivingSchool $school)
    {
        return $this->instructorCache[$school->id] ??= User::where('is_active', true)
            ->whereHas('schoolMemberships', fn ($m) => $m
                ->where('role', 'Instructor')->where('driving_school_id', $school->id))
            ->orderBy('name')->get(['id', 'name']);
    }

    // Vehicles that can actually run a package session: registered at
    // the school and owned by one of its active instructors. A session
    // always pairs a vehicle with its own instructor.
    private function packageVehicles(DrivingSchool $school)
    {
        if (!isset($this->packageVehicleCache[$school->id])) {
            $instructorIds = $this->schoolInstructors($school)->pluck('id')->all();
            $this->packageVehicleCache[$school->id] = LessonVehicle::where('driving_school_id', $school->id)
                ->whereIn('instructor_id', $instructorIds)->orderBy('name')->get();
        }
        return $this->packageVehicleCache[$school->id];
    }

    // Count-only free pairs for the detail page: same result as
    // count(freePairs(...)) without the least-loaded sort.
    private function freePairCount(DrivingSchool $school, array $overlap): int
    {
        $busyInstructors = array_filter(array_column($overlap, 'instructor_id'));
        $busyVehicles = array_filter(array_column($overlap, 'vehicle_id'));
        return $this->packageVehicles($school)
            ->reject(fn ($v) => in_array($v->id, $busyVehicles)
                || in_array($v->instructor_id, $busyInstructors))->count();
    }

    // Effective seats per class time: the school's chosen seats, never
    // more than the instructor/vehicle pairs actually available.
    private function packageCapacity(DrivingSchool $school): int
    {
        $pairs = $this->packageVehicles($school)->pluck('instructor_id')->unique()->count();
        return $school->class_seats ? min((int) $school->class_seats, $pairs) : $pairs;
    }

    /**
     * Busy intervals from every booking system in [from, to), as plain
     * arrays with UTC timestamps, loaded once so slot checks run in PHP.
     */
    private function busyIntervals(DrivingSchool $school, Carbon $from, Carbon $to, ?int $learnerId = null, ?int $excludePackageId = null): array
    {
        $instructorIds = $this->schoolInstructors($school)->pluck('id')->all();
        $vehicleIds = $this->vehicleIdCache[$school->id]
            ??= LessonVehicle::where('driving_school_id', $school->id)->pluck('id')->all();
        $intervals = [];
        $add = function ($start, $end, $instructorId, $vehicleId, $learner, $kind, $packageId = null, $schoolId = null) use (&$intervals) {
            $intervals[] = ['start' => Carbon::parse($start)->timestamp,
                'end' => Carbon::parse($end)->timestamp,
                'instructor_id' => $instructorId ? (int) $instructorId : null,
                'vehicle_id' => $vehicleId ? (int) $vehicleId : null,
                'learner_id' => $learner ? (int) $learner : null,
                'kind' => $kind, 'package_id' => $packageId, 'school_id' => $schoolId];
        };
        foreach (DrivingLesson::where('cancelled', false)->overlapping($from, $to)
            ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
            ->where(fn ($q) => $q->whereIn('lesson_vehicles.instructor_id', $instructorIds)
                ->orWhereIn('driving_lessons.lesson_vehicle_id', $vehicleIds))
            ->select('driving_lessons.*', 'lesson_vehicles.instructor_id as vehicle_instructor_id')->get() as $lesson) {
            $add($lesson->starts_at, $lesson->ends_at, $lesson->vehicle_instructor_id,
                $lesson->lesson_vehicle_id, null, 'lesson');
        }
        // Booking intervals only ever matter for the signed-in learner;
        // guests previously loaded every booking in the window.
        foreach ($learnerId ? LessonBooking::where('status', 'Booked')
            ->where('learner_id', $learnerId)
            ->whereHas('lesson', fn ($q) => $q->where('cancelled', false)->overlapping($from, $to))
            ->with('lesson')->get() : [] as $booking) {
            $add($booking->lesson->starts_at, $booking->lesson->ends_at, null, null,
                $booking->learner_id, 'booking');
        }
        foreach (PrivateLessonRequest::whereIn('status', ['Pending', 'PriceProposed'])
            ->where('starts_at', '<', $to)->where('starts_at', '>', $from->copy()->subHours(4))
            ->where(fn ($q) => $q->whereIn('instructor_id', $instructorIds)
                ->orWhereIn('lesson_vehicle_id', $vehicleIds)
                ->when($learnerId, fn ($q2) => $q2->orWhere('learner_id', $learnerId)))
            ->get() as $req) {
            if ($req->endsAt() <= $from) continue;
            if (!in_array($req->instructor_id, $instructorIds) && !in_array($req->lesson_vehicle_id, $vehicleIds)
                && $req->learner_id !== $learnerId) continue;
            $add($req->starts_at, $req->endsAt(), $req->instructor_id,
                $req->lesson_vehicle_id, $req->learner_id, 'private');
        }
        // Batch membership rides the sessions query as an exists
        // flag + subquery instead of a separate round-trip.
        foreach (DB::table('school_class_sessions as s')
            ->join('school_batches as b', 'b.id', '=', 's.school_batch_id')
            ->where('s.cancelled', false)->where('s.starts_at', '<', $to)->where('s.ends_at', '>', $from)
            ->where(fn ($q) => $q->whereIn('b.instructor_id', $instructorIds)
                ->when($learnerId, fn ($q2) => $q2->orWhereExists(fn ($sub) => $sub
                    ->select(DB::raw(1))->from('school_batch_members as m')
                    ->whereColumn('m.school_batch_id', 's.school_batch_id')
                    ->where('m.user_id', $learnerId))))
            ->select('s.starts_at', 's.ends_at', 'b.instructor_id', 's.school_batch_id')
            ->when($learnerId, fn ($q) => $q->selectSub(fn ($sub) => $sub
                ->select(DB::raw(1))->from('school_batch_members as m')
                ->whereColumn('m.school_batch_id', 's.school_batch_id')
                ->where('m.user_id', $learnerId)->limit(1), 'is_member'))
            ->get() as $session) {
            $members = $learnerId && !empty($session->is_member);
            if (!in_array((int) $session->instructor_id, $instructorIds) && !$members) continue;
            $add($session->starts_at, $session->ends_at, $session->instructor_id, null,
                $members ? $learnerId : null, 'class');
        }
        foreach (PackageAppointment::where('status', 'Booked')
            ->where('starts_at', '<', $to)->where('ends_at', '>', $from)
            ->when($excludePackageId, fn ($q) => $q->where('class_package_id', '!=', $excludePackageId))
            ->where(fn ($q) => $q->whereIn('instructor_id', $instructorIds)
                ->orWhereIn('lesson_vehicle_id', $vehicleIds)
                ->orWhereHas('package', fn ($p) => $p->where('driving_school_id', $school->id)
                    ->when($learnerId, fn ($p2) => $p2->orWhere('user_id', $learnerId))))
            ->with('package:id,user_id,driving_school_id')->get() as $appt) {
            if (!in_array($appt->instructor_id, $instructorIds)
                && !in_array($appt->lesson_vehicle_id, $vehicleIds)
                && $appt->package?->user_id !== $learnerId
                && $appt->package?->driving_school_id !== $school->id) continue;
            $add($appt->starts_at, $appt->ends_at, $appt->instructor_id,
                $appt->lesson_vehicle_id, $appt->package?->user_id, 'package',
                $appt->class_package_id, $appt->package?->driving_school_id);
        }
        return $intervals;
    }

    private function overlappingIntervals(array $intervals, Carbon $start, Carbon $end): array
    {
        $s = $start->timestamp;
        $e = $end->timestamp;
        return array_values(array_filter($intervals,
            fn ($i) => $i['start'] < $e && $i['end'] > $s));
    }

    private function packageOverlapCount(array $intervals, int $schoolId, Carbon $start, Carbon $end): int
    {
        return count(array_filter($this->overlappingIntervals($intervals, $start, $end),
            fn ($i) => $i['kind'] === 'package' && $i['school_id'] === $schoolId));
    }

    // Free instructor/vehicle pairs (vehicle with its own instructor)
    // at [start, end), least-loaded that Nepal day first.
    private function freePairs(DrivingSchool $school, array $intervals, Carbon $start, Carbon $end, array $planned = []): array
    {
        $overlap = array_merge($this->overlappingIntervals($intervals, $start, $end),
            $this->overlappingIntervals($planned, $start, $end));
        $busyInstructors = array_filter(array_column($overlap, 'instructor_id'));
        $busyVehicles = array_filter(array_column($overlap, 'vehicle_id'));
        $dayStart = $start->copy()->timezone('Asia/Kathmandu')->startOfDay()->utc()->timestamp;
        $dayEnd = $dayStart + 86400;
        $load = [];
        foreach (array_merge($intervals, $planned) as $i) {
            if ($i['vehicle_id'] && $i['start'] >= $dayStart && $i['start'] < $dayEnd) {
                $load[$i['vehicle_id']] = ($load[$i['vehicle_id']] ?? 0) + 1;
            }
        }
        return $this->packageVehicles($school)
            ->reject(fn ($v) => in_array($v->id, $busyVehicles)
                || in_array($v->instructor_id, $busyInstructors))
            ->sortBy(fn ($v) => $load[$v->id] ?? 0)->values()->all();
    }

    private function activeHolds(DrivingSchool $school)
    {
        return PackageSwapRequest::where('driving_school_id', $school->id)
            ->where('status', 'Accepted')->whereNotNull('held_until')
            ->where('held_until', '>', now())->get();
    }

    // A freed slot held for a swap requester blocks everyone else from
    // taking the last seat at that daily time.
    private function holdBlocks($holds, ?int $userId, string $date, string $time, int $minutes): bool
    {
        if (!$holds || (is_countable($holds) && count($holds) === 0)) return false;
        $start = Carbon::parse($date.' '.$time, 'Asia/Kathmandu');
        $end = $start->copy()->addMinutes($minutes);
        foreach ($holds as $hold) {
            if ($hold->requester_id === $userId) continue;
            $holdStart = Carbon::parse($date.' '.$hold->daily_time, 'Asia/Kathmandu');
            $holdEnd = $holdStart->copy()->addMinutes((int) $hold->session_minutes);
            $rangeEnd = Carbon::parse($hold->start_date->toDateString(), 'Asia/Kathmandu')
                ->addDays((int) $hold->days);
            if ($date >= $hold->start_date->toDateString()
                && Carbon::parse($date, 'Asia/Kathmandu')->lt($rangeEnd)
                && $start->lt($holdEnd) && $end->gt($holdStart)) {
                return true;
            }
        }
        return false;
    }

    // Detail page: the expiry UPDATE ran on every signed-in load.
    // Stale-pending only matters at the date boundary, so run it at
    // most once per 5 minutes per school (local file cache via
    // PublicCache; group invalidation may reset it sooner).
    private function expireStaleSwapsThrottled(int $schoolId): void
    {
        \App\Support\PublicCache::remember('schools', 'swap-expiry:'.$schoolId, 300,
            function () use ($schoolId) {
                $this->expireStaleSwaps($schoolId);
                return true;
            });
    }

    private function expireStaleSwaps(?int $schoolId = null): void
    {
        PackageSwapRequest::where('status', 'Pending')
            ->when($schoolId, fn ($q) => $q->where('driving_school_id', $schoolId))
            ->where('start_date', '<', now('Asia/Kathmandu')->toDateString())
            ->update(['status' => 'Expired']);
    }

    private function requireEnrolledLearner(Request $request, DrivingSchool $school): void
    {
        $membership = $request->user()->schoolMemberships()
            ->where('driving_school_id', $school->id)->first();
        if ($membership && $membership->role === 'Instructor') {
            throw ValidationException::withMessages(['days' =>
                __('Instructors cannot book class packages at their own school.')]);
        }
        if (!$membership || $membership->role !== 'Student'
            || !$membership->isEnrollmentActive()) {
            throw ValidationException::withMessages(['days' =>
                __('Enroll at this school before booking a class package.')]);
        }
    }

    private function validatePackageInput(array $data): void
    {
        if (!$this->isRealDate($data['start_date'])) {
            throw ValidationException::withMessages(['start_date' => __('Choose a real calendar date.')]);
        }
        if ($data['start_date'] > now('Asia/Kathmandu')->addYear()->toDateString()) {
            throw ValidationException::withMessages(['start_date' =>
                __('Choose a start date within the next year.')]);
        }
    }

    // Segments are [daily time, minutes] pairs; a split session has two.
    private function segmentsFit(DrivingSchool $school, array $intervals, int $capacity,
        string $startDate, int $days, array $segments, ?int $learnerId, $holds): bool
    {
        if ($capacity < 1) return false;
        for ($i = 0; $i < $days; $i++) {
            $date = Carbon::parse($startDate, 'Asia/Kathmandu')->addDays($i)->toDateString();
            foreach ($segments as [$time, $minutes]) {
                $start = $this->utcStart($date, $time);
                $end = $start->copy()->addMinutes($minutes);
                if ($this->packageOverlapCount($intervals, $school->id, $start, $end) >= $capacity) {
                    return false;
                }
                if ($this->freePairs($school, $intervals, $start, $end) === []) return false;
                if ($learnerId && Availability::learnerBusy($learnerId, $start, $end)) return false;
                if ($this->holdBlocks($holds, $learnerId, $date, $time, $minutes)
                    && $this->packageOverlapCount($intervals, $school->id, $start, $end) >= $capacity - 1) {
                    return false;
                }
            }
        }
        return true;
    }

    // Best split of a 60-minute session into two 30-minute halves around
    // existing bookings, closest to the requested time. Null if no pair
    // of halves fits every day.
    private function bestSplit(DrivingSchool $school, array $intervals, int $capacity, array $data, ?int $learnerId, $holds): ?array
    {
        if ((int) $data['session_minutes'] !== 60) return null;
        $starts = self::packageSlots($school, 30);
        $requested = (int) substr($data['daily_time'], 0, 2) * 60 + (int) substr($data['daily_time'], 3, 2);
        $best = null;
        $bestScore = null;
        foreach ($starts as $a) {
            foreach ($starts as $b) {
                if ($b <= $a) continue;
                $aMin = (int) substr($a, 0, 2) * 60 + (int) substr($a, 3, 2);
                $bMin = (int) substr($b, 0, 2) * 60 + (int) substr($b, 3, 2);
                if ($bMin < $aMin + 30) continue;
                // Keep the halves near the requested hour, not scattered.
                if ($bMin > $requested + 120 || $aMin < $requested - 60) continue;
                if (!$this->segmentsFit($school, $intervals, $capacity, $data['start_date'],
                    (int) $data['days'], [[$a, 30], [$b, 30]], $learnerId, $holds)) {
                    continue;
                }
                $score = abs($aMin - $requested) + abs($bMin - ($requested + 30));
                if ($bestScore === null || $score < $bestScore) {
                    $best = [$a, $b];
                    $bestScore = $score;
                }
            }
        }
        return $best;
    }

    // Ordered alternatives when the requested time cannot fit whole:
    // ask the other learner, other vehicle (checked), split session,
    // next available time / private sessions. No personal data included.
    private function packageAlternatives(DrivingSchool $school, array $intervals, int $capacity, array $data, int $requesterId, $holds): array
    {
        $conflictOwner = null;
        $otherVehicleAvailable = false;
        $vehicles = $this->packageVehicles($school);
        for ($i = 0; $i < (int) $data['days']; $i++) {
            $date = Carbon::parse($data['start_date'], 'Asia/Kathmandu')->addDays($i)->toDateString();
            $start = $this->utcStart($date, $data['daily_time']);
            $end = $start->copy()->addMinutes((int) $data['session_minutes']);
            $overlap = $this->overlappingIntervals($intervals, $start, $end);
            $packageOverlap = array_filter($overlap,
                fn ($x) => $x['kind'] === 'package' && $x['school_id'] === $school->id);
            if (count($packageOverlap) >= $capacity) {
                foreach ($packageOverlap as $appt) {
                    if ($appt['learner_id'] !== $requesterId) {
                        $conflictOwner = $appt['learner_id'];
                        break;
                    }
                }
            }
            $busyVehicles = array_filter(array_column($overlap, 'vehicle_id'));
            if ($vehicles->contains(fn ($v) => !in_array($v->id, $busyVehicles))) {
                $otherVehicleAvailable = true;
            }
        }
        $next = null;
        $slots = self::packageSlots($school, (int) $data['session_minutes']);
        $ordered = array_merge(
            array_filter($slots, fn ($s) => $s > $data['daily_time']),
            array_filter($slots, fn ($s) => $s < $data['daily_time']));
        foreach ($ordered as $time) {
            if ($this->segmentsFit($school, $intervals, $capacity, $data['start_date'],
                (int) $data['days'], [[$time, (int) $data['session_minutes']]], $requesterId, $holds)) {
                $next = $time;
                break;
            }
        }
        return [
            'school_id' => $school->id,
            'days' => (int) $data['days'],
            'start_date' => $data['start_date'],
            'daily_time' => $data['daily_time'],
            'session_minutes' => (int) $data['session_minutes'],
            'swap_possible' => $conflictOwner !== null,
            'other_vehicle_checked' => true,
            'other_vehicle_available' => $otherVehicleAvailable,
            'split_times' => $this->bestSplit($school, $intervals, $capacity, $data, $requesterId, $holds),
            'next_available_time' => $next,
        ];
    }

    public function bookPackage(Request $request, int $school)
    {
        $data = $request->validate([
            'days' => ['required', 'integer', 'in:14,30'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'daily_time' => ['required', 'regex:/^([01]\d|2[0-3]):(00|30)$/'],
            'session_minutes' => ['required', 'integer', 'in:30,60'],
            'allow_split' => ['nullable', 'boolean'],
            'split_times' => ['nullable', 'regex:/^([01]\d|2[0-3]):(00|30),([01]\d|2[0-3]):(00|30)$/'],
        ]);
        $this->validatePackageInput($data);
        $user = $request->user();
        $result = DB::transaction(function () use ($school, $user, $data, $request) {
            // Serialize this learner first (user -> school, the same
            // order as lesson booking and private requests): without
            // it, two overlapping packages at different schools — or a
            // package racing a lesson booking — could both pass the
            // learner-busy check. The school lock then serializes
            // seat capacity at this school.
            \App\Models\User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $school = DrivingSchool::whereKey($school)->where('status', 'Approved')
                ->lockForUpdate()->firstOrFail();
            $this->requireEnrolledLearner($request, $school);
            $price = $school->packagePricePaisa((int) $data['days']);
            if ($price === null) {
                throw ValidationException::withMessages(['days' => __('This package is not offered by the school yet.')]);
            }
            // Server-side payment gate, like live enrollment: a paid
            // live package may only consume seats on a verified
            // payment. No package checkout exists yet, so refuse
            // instead of activating unpaid (practice mode keeps the
            // simulated booking, and a free live package needs no
            // payment).
            if (!$school->isPracticeBooking() && $price > 0) {
                throw ValidationException::withMessages(['days' =>
                    __('Verified payment is required before a live class package can be booked. Online package payment is not available yet; contact the school.')]);
            }
            // Demo accounts are isolated: practice packages only,
            // never real seats at a live school.
            if (($user->is_demo ?? false) && !$school->isPracticeBooking()) {
                throw ValidationException::withMessages(['days' =>
                    __('Demo accounts can only book practice packages. This school takes live bookings, so a demo account cannot reserve real seats.')]);
            }
            $capacity = $this->packageCapacity($school);
            if ($capacity < 1) {
                throw ValidationException::withMessages(['daily_time' => __('No instructor or vehicle is available at this school yet.')]);
            }
            $rangeStart = $this->utcStart($data['start_date'], '00:00');
            $intervals = $this->busyIntervals($school, $rangeStart,
                $rangeStart->copy()->addDays((int) $data['days'] + 1), $user->id);
            $holds = $this->activeHolds($school);

            // Segments per day: one whole session, or two validated
            // halves when the learner accepted a split. An invalid
            // split is rejected, never silently replaced.
            $segments = [[$data['daily_time'], (int) $data['session_minutes']]];
            if (!empty($data['split_times']) && empty($data['allow_split'])) {
                throw ValidationException::withMessages(['split_times' => __('Choose the split session option to book two halves.')]);
            }
            if (!empty($data['allow_split'])) {
                if ((int) $data['session_minutes'] !== 60) {
                    throw ValidationException::withMessages(['split_times' => __('Only a 1-hour session can be split.')]);
                }
                $split = !empty($data['split_times'])
                    ? explode(',', $data['split_times'])
                    : $this->bestSplit($school, $intervals, $capacity, $data, $user->id, $holds);
                if (!$split) {
                    throw ValidationException::withMessages(['split_times' => __('No split session fits around the existing bookings.')]);
                }
                $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
                $requested = $toMinutes($data['daily_time']);
                if ($split[0] === $split[1] || $toMinutes($split[1]) < $toMinutes($split[0]) + 30
                    || $toMinutes($split[0]) < $requested - 60
                    || $toMinutes($split[1]) > $requested + 120) {
                    throw ValidationException::withMessages(['split_times' =>
                        __('Split halves must be two different times near your requested time.')]);
                }
                $segments = [[$split[0], 30], [$split[1], 30]];
            }
            foreach ($segments as [$time, $minutes]) {
                if (!$school->sessionFitsWindow($time, $minutes)) {
                    throw ValidationException::withMessages(['daily_time' => __('That time is outside class hours or crosses a break.')]);
                }
                $first = $this->utcStart($data['start_date'], $time);
                if ($first->lt(now()->addHours(24))) {
                    throw ValidationException::withMessages(['start_date' => __('Book at least 24 hours before your first session.')]);
                }
            }

            $plan = [];
            $planned = [];
            for ($i = 0; $i < (int) $data['days']; $i++) {
                $date = Carbon::parse($data['start_date'], 'Asia/Kathmandu')->addDays($i)->toDateString();
                foreach ($segments as [$time, $minutes]) {
                    $start = $this->utcStart($date, $time);
                    $end = $start->copy()->addMinutes($minutes);
                    if (Availability::learnerBusy($user->id, $start, $end)) {
                        throw ValidationException::withMessages(['daily_time' =>
                            __('You already have a booking at this time.')]);
                    }
                    $taken = $this->packageOverlapCount($intervals, $school->id, $start, $end);
                    if ($this->holdBlocks($holds, $user->id, $date, $time, $minutes)
                        && $taken >= $capacity - 1 && $taken < $capacity) {
                        throw ValidationException::withMessages(['daily_time' =>
                            __('That time is held for another learner for 24 hours.')]);
                    }
                    $pairs = $this->freePairs($school, $intervals, $start, $end, $planned);
                    if ($taken >= $capacity || $pairs === []) {
                        return ['alternatives' => $this->packageAlternatives(
                            $school, $intervals, $capacity, $data, $user->id, $holds),
                            'locked_date' => $date];
                    }
                    $vehicle = $pairs[0];
                    $plan[] = [$date, $start, $end, $vehicle->instructor_id, $vehicle->id];
                    $planned[] = ['start' => $start->timestamp, 'end' => $end->timestamp,
                        'instructor_id' => $vehicle->instructor_id, 'vehicle_id' => $vehicle->id,
                        'learner_id' => $user->id, 'kind' => 'package',
                        'package_id' => null, 'school_id' => $school->id];
                }
            }
            $package = ClassPackage::create([
                'user_id' => $user->id, 'driving_school_id' => $school->id,
                'days' => (int) $data['days'], 'start_date' => $data['start_date'],
                'daily_time' => $segments[0][0], 'session_minutes' => (int) $data['session_minutes'],
                'price_paisa' => $price, 'status' => 'Active',
                'booking_mode' => $school->isPracticeBooking() ? 'practice' : 'live',
            ]);
            foreach ($plan as [$date, $start, $end, $instructorId, $vehicleId]) {
                PackageAppointment::create([
                    'class_package_id' => $package->id,
                    'appointment_date' => $date,
                    'starts_at' => $start, 'ends_at' => $end,
                    'instructor_id' => $instructorId, 'lesson_vehicle_id' => $vehicleId,
                    'status' => 'Booked',
                ]);
            }
            // Booking the held time consumes the requester's hold.
            foreach ($holds as $hold) {
                if ($hold->requester_id === $user->id
                    && $this->holdBlocks(collect([$hold]), null, $data['start_date'],
                        $segments[0][0], (int) $data['session_minutes'])) {
                    $hold->update(['held_until' => null]);
                }
            }
            $times = count($segments) === 2
                ? $segments[0][0].' and '.$segments[1][0] : $segments[0][0];
            \App\Services\SchoolNotifications::send($user->id,
                ($package->isPracticeBooking() ? 'Practice package booked. ' : '')
                .'Your '.$data['days'].'-day class package at '.$school->name.' starts '.$data['start_date']
                .' at '.$times.' ('.$data['session_minutes'].' minutes daily).'
                .($package->isPracticeBooking() ? ' Payments are simulated and no real seat is reserved.' : ''),
                'package', route('learn.schools.show', $school->id));
            if (!$package->isPracticeBooking()) {
                // A real (free) live booking must not be invisible to
                // the school: tell the assigned instructors and the
                // Owner/Managers, not only the learner.
                $staffIds = collect($plan)->pluck(3)
                    ->merge(SchoolMembership::where('driving_school_id', $school->id)
                        ->whereIn('role', ['Owner', 'Manager'])->pluck('user_id'))
                    ->map(fn ($id) => (int) $id)->unique()
                    ->reject(fn ($id) => $id === (int) $user->id);
                foreach ($staffIds as $staffId) {
                    \App\Services\SchoolNotifications::send($staffId,
                        $user->name.' booked a '.$data['days'].'-day class package at '.$school->name
                        .' starting '.$data['start_date'].' at '.$times
                        .' ('.$data['session_minutes'].' minutes daily).',
                        'package', route('learn.schools.show', $school->id));
                }
            }
            return ['package' => $package];
        });

        if (isset($result['alternatives'])) {
            return back()->withInput()
                ->withErrors(['daily_time' => __('That time is locked on :date. Choose another time.', ['date' => $result['locked_date']])])
                ->with('package_alternatives', $result['alternatives']);
        }
        return back()->with('success', __('Package booked. Your daily appointment is locked in.'));
    }

    public function cancelPackage(Request $request, int $school, int $package)
    {
        // Cancelling stays available when the school is suspended:
        // suspension stops new bookings, it must not trap a learner in
        // a package they can no longer use or free.
        $schoolModel = DrivingSchool::whereKey($school)->firstOrFail();
        DB::transaction(function () use ($request, $school, $package, $schoolModel) {
            $record = ClassPackage::whereKey($package)->where('driving_school_id', $school)
                ->where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $record->refreshCompletion();
            if ($record->status !== 'Active') {
                throw ValidationException::withMessages(['package' =>
                    __('Only an active package can be cancelled.')]);
            }
            $record->appointments()->where('status', 'Booked')
                ->where('starts_at', '>', now())->update(['status' => 'Cancelled']);
            $record->update(['status' => 'Cancelled']);
            PackageSwapRequest::where('class_package_id', $record->id)
                ->where('status', 'Pending')->update(['status' => 'Expired']);
            \App\Services\SchoolNotifications::send($request->user()->id,
                ($record->isPracticeBooking() ? 'Practice package cancelled. ' : '')
                .'Your class package at '.$schoolModel->name.' was cancelled. Future sessions are freed.',
                'package', $schoolModel->status === 'Approved' ? route('learn.schools.show', $school) : null);
        });
        return back()->with('success', __('Package cancelled. Future sessions are freed.'));
    }

    // Option 1 on a conflict: ask the learner holding the overlapping
    // session to move. Their identity is never shown to the requester.
    // Only when the slot is actually full, and only once per request.
    public function requestPackageSwap(Request $request, int $school)
    {
        $data = $request->validate([
            'days' => ['required', 'integer', 'in:14,30'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'daily_time' => ['required', 'regex:/^([01]\d|2[0-3]):(00|30)$/'],
            'session_minutes' => ['required', 'integer', 'in:30,60'],
        ]);
        $this->validatePackageInput($data);
        $school = DrivingSchool::whereKey($school)->where('status', 'Approved')->firstOrFail();
        $this->requireEnrolledLearner($request, $school);
        $this->expireStaleSwaps($school->id);
        if (PackageSwapRequest::where('requester_id', $request->user()->id)
            ->where('driving_school_id', $school->id)->where('status', 'Pending')
            ->whereDate('start_date', $data['start_date'])->where('daily_time', $data['daily_time'])
            ->where('days', $data['days'])->where('session_minutes', $data['session_minutes'])->exists()) {
            throw ValidationException::withMessages(['daily_time' =>
                __('You already sent this swap request.')]);
        }
        $capacity = $this->packageCapacity($school);
        $rangeStart = $this->utcStart($data['start_date'], '00:00');
        $intervals = $this->busyIntervals($school, $rangeStart,
            $rangeStart->copy()->addDays((int) $data['days'] + 1), $request->user()->id);
        $target = null;
        for ($i = 0; $i < (int) $data['days'] && $target === null; $i++) {
            $date = Carbon::parse($data['start_date'], 'Asia/Kathmandu')->addDays($i)->toDateString();
            $start = $this->utcStart($date, $data['daily_time']);
            $end = $start->copy()->addMinutes((int) $data['session_minutes']);
            $overlap = array_filter($this->overlappingIntervals($intervals, $start, $end),
                fn ($x) => $x['kind'] === 'package' && $x['school_id'] === $school->id);
            if (count($overlap) < $capacity) continue;
            foreach ($overlap as $appt) {
                if ($appt['learner_id'] !== $request->user()->id) {
                    $target = $appt;
                    break;
                }
            }
        }
        if ($target === null) {
            throw ValidationException::withMessages(['daily_time' => __('That time is not locked. Try booking it again.')]);
        }
        PackageSwapRequest::create([
            'requester_id' => $request->user()->id,
            'target_user_id' => $target['learner_id'],
            'driving_school_id' => $school->id,
            'class_package_id' => $target['package_id'],
            'days' => (int) $data['days'], 'start_date' => $data['start_date'],
            'daily_time' => $data['daily_time'],
            'session_minutes' => (int) $data['session_minutes'], 'status' => 'Pending',
        ]);
        \App\Services\SchoolNotifications::send($target['learner_id'],
            'Another learner asked if you could move your class session at '.$school->name
            .' ('.$data['daily_time'].', '.$data['session_minutes'].' minutes, from '.$data['start_date']
            .') so they can book that time. No change has been made to your booking.',
            'package-swap', route('learn.schools.show', $school->id));

        return back()->with('success', __('Request sent to the other learner. Your booking is not confirmed yet.'));
    }

    // Only the learner who was asked to move may answer, and only while
    // the request is still Pending and not stale.
    private function pendingSwapForTarget(Request $request, int $school, int $swap): PackageSwapRequest
    {
        $swapRequest = PackageSwapRequest::whereKey($swap)
            ->where('driving_school_id', $school)->lockForUpdate()->firstOrFail();
        if ($swapRequest->target_user_id !== $request->user()->id) {
            abort(403);
        }
        if ($swapRequest->status !== 'Pending') {
            throw ValidationException::withMessages(['swap' => __('This swap request has already been answered.')]);
        }
        return $swapRequest;
    }

    public function declinePackageSwap(Request $request, int $school, int $swap)
    {
        $this->expireStaleSwaps($school);
        $schoolModel = DrivingSchool::whereKey($school)->where('status', 'Approved')->firstOrFail();
        DB::transaction(function () use ($request, $school, $swap, $schoolModel) {
            $swapRequest = $this->pendingSwapForTarget($request, $school, $swap);
            $swapRequest->update(['status' => 'Declined']);
            \App\Services\SchoolNotifications::send($swapRequest->requester_id,
                'Your request to move a class session at '.$schoolModel->name.' ('.$swapRequest->daily_time
                .') was declined. That time is still locked.',
                'package-swap', route('learn.schools.show', $school));
        });

        return back()->with('success', __('Swap request declined. Your booking is unchanged.'));
    }

    // Accepting moves the target's whole package to the next available
    // daily time that fits every remaining day, freeing the requested
    // time for the requester (held for them for 24 hours). If no time
    // fits, nothing changes and the request stays Pending.
    public function acceptPackageSwap(Request $request, int $school, int $swap)
    {
        $this->expireStaleSwaps($school);
        $result = DB::transaction(function () use ($request, $school, $swap) {
            $schoolModel = DrivingSchool::whereKey($school)->where('status', 'Approved')
                ->lockForUpdate()->firstOrFail();
            $swapRequest = $this->pendingSwapForTarget($request, $school, $swap);
            $package = $swapRequest->class_package_id
                ? ClassPackage::whereKey($swapRequest->class_package_id)->lockForUpdate()->first() : null;
            if (!$package || $package->user_id !== $request->user()->id || $package->status !== 'Active') {
                throw ValidationException::withMessages(['swap' => __('Your package for this request could not be found.')]);
            }
            $future = $package->appointments()->where('status', 'Booked')
                ->where('starts_at', '>', now())->orderBy('starts_at')->get();
            if ($future->isEmpty()) {
                throw ValidationException::withMessages(['swap' => __('Your package has no upcoming sessions to move.')]);
            }
            // Re-verify the conflict still exists; a package that
            // already moved makes this request moot.
            $stillConflicts = false;
            for ($i = 0; $i < (int) $swapRequest->days && !$stillConflicts; $i++) {
                $date = Carbon::parse($swapRequest->start_date->toDateString(), 'Asia/Kathmandu')
                    ->addDays($i)->toDateString();
                $start = $this->utcStart($date, $swapRequest->daily_time);
                $end = $start->copy()->addMinutes((int) $swapRequest->session_minutes);
                $stillConflicts = $future->contains(
                    fn ($a) => $a->starts_at->lt($end) && $a->ends_at->gt($start));
            }
            if (!$stillConflicts) {
                $swapRequest->update(['status' => 'Expired']);
                return ['moved_to' => null, 'expired' => true];
            }
            // Minimum notice: sessions starting within 24 hours do not move.
            if ($future->first()->starts_at->lte(now()->addHours(24))) {
                throw ValidationException::withMessages(['swap' =>
                    __('Sessions starting within 24 hours cannot be moved, so the request stays pending.')]);
            }
            $capacity = $this->packageCapacity($schoolModel);
            $rangeStart = $future->first()->starts_at->copy()->subDay();
            $rangeEnd = $future->last()->ends_at->copy()->addDay();
            $intervals = $this->busyIntervals($schoolModel, $rangeStart, $rangeEnd,
                $request->user()->id, $package->id);
            $holds = $this->activeHolds($schoolModel);

            $current = $package->daily_time;
            $slots = self::packageSlots($schoolModel, (int) $package->session_minutes);
            $ordered = array_merge(
                array_filter($slots, fn ($s) => $s > $current),
                array_filter($slots, fn ($s) => $s < $current));
            $ordered = array_values(array_filter($ordered,
                fn ($s) => $s !== $current && $s !== $swapRequest->daily_time));
            $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);

            foreach ($ordered as $candidate) {
                $delta = $toMinutes($candidate) - $toMinutes($current);
                $plan = [];
                $planned = [];
                $fits = true;
                foreach ($future as $appt) {
                    $start = $appt->starts_at->copy()->addMinutes($delta);
                    $end = $appt->ends_at->copy()->addMinutes($delta);
                    $nepal = $start->copy()->timezone('Asia/Kathmandu');
                    $minutes = (int) $start->diffInMinutes($end);
                    if (!$schoolModel->sessionFitsWindow($nepal->format('H:i'), $minutes)) {
                        $fits = false;
                        break;
                    }
                    // The moved sessions must not land back on the
                    // requested time.
                    $reqStart = $this->utcStart($nepal->toDateString(), $swapRequest->daily_time);
                    $reqEnd = $reqStart->copy()->addMinutes((int) $swapRequest->session_minutes);
                    if ($nepal->toDateString() >= $swapRequest->start_date->toDateString()
                        && $start->lt($reqEnd) && $end->gt($reqStart)) {
                        $fits = false;
                        break;
                    }
                    if ($this->packageOverlapCount($intervals, $schoolModel->id, $start, $end) >= $capacity) {
                        $fits = false;
                        break;
                    }
                    if ($this->holdBlocks($holds, $request->user()->id,
                        $nepal->toDateString(), $candidate, $minutes)) {
                        $fits = false;
                        break;
                    }
                    if (Availability::learnerBusy($request->user()->id, $start, $end,
                        ['excludePackageId' => $package->id])) {
                        $fits = false;
                        break;
                    }
                    $pairs = $this->freePairs($schoolModel, $intervals, $start, $end, $planned);
                    if ($pairs === []) {
                        $fits = false;
                        break;
                    }
                    $vehicle = collect($pairs)->firstWhere('id', $appt->lesson_vehicle_id) ?? $pairs[0];
                    $plan[] = [$appt, $nepal->toDateString(), $start, $end,
                        $vehicle->instructor_id, $vehicle->id];
                    $planned[] = ['start' => $start->timestamp, 'end' => $end->timestamp,
                        'instructor_id' => $vehicle->instructor_id, 'vehicle_id' => $vehicle->id,
                        'learner_id' => $request->user()->id, 'kind' => 'package',
                        'package_id' => $package->id, 'school_id' => $schoolModel->id];
                }
                if (!$fits) {
                    continue;
                }
                foreach ($plan as [$appt, $date, $start, $end, $instructorId, $vehicleId]) {
                    $appt->update([
                        'appointment_date' => $date,
                        'starts_at' => $start, 'ends_at' => $end,
                        'instructor_id' => $instructorId, 'lesson_vehicle_id' => $vehicleId,
                    ]);
                }
                $package->update(['daily_time' => $candidate]);
                $swapRequest->update(['status' => 'Accepted', 'held_until' => now()->addHours(24)]);
                // Sibling requests against the same package are moot now.
                $siblings = PackageSwapRequest::where('class_package_id', $package->id)
                    ->where('status', 'Pending')->where('id', '!=', $swapRequest->id)->get();
                foreach ($siblings as $sibling) {
                    $sibling->update(['status' => 'Declined']);
                    \App\Services\SchoolNotifications::send($sibling->requester_id,
                        'Your request to move a class session at '.$schoolModel->name
                        .' was declined because that learner already moved.',
                        'package-swap', route('learn.schools.show', $school));
                }
                \App\Services\SchoolNotifications::send($swapRequest->requester_id,
                    'The other learner moved their class session at '.$schoolModel->name
                    .'. The '.$swapRequest->daily_time.' time you asked for is now free to book'
                    .' and is held for you for 24 hours.',
                    'package-swap', route('learn.schools.show', $school));
                \App\Services\SchoolNotifications::send($request->user()->id,
                    'Your class package at '.$schoolModel->name.' now runs daily at '.$candidate.'.',
                    'package-swap', route('learn.schools.show', $school));
                return ['moved_to' => $candidate];
            }
            return ['moved_to' => null];
        });

        if (!empty($result['expired'])) {
            return back()->withErrors(['swap' => __('That time no longer conflicts with your package.')]);
        }
        if ($result['moved_to'] === null) {
            return back()->withErrors(['swap' => __('No other daily time fits your package right now, so the request stays pending.')]);
        }
        return back()->with('success', __('You moved to :time. The other learner can now book the freed time.', ['time' => $result['moved_to']]));
    }

    // Claim a listed-only directory entry. This never grants access
    // by itself: it opens a 'School claim' support ticket for an
    // admin, who checks the claimant really represents the school
    // (call the listed phone / check documents) before assigning
    // the Owner role in Admin. Partner schools cannot be claimed.
    public function claim(Request $request, int $school)
    {
        $user = $request->user();
        abort_if($user->role === 'Admin' || !$user->is_active || $user->is_demo, 403);
        $data = $request->validate([
            'claim_role' => ['required', 'string', 'max:80'],
            'claim_phone' => ['required', 'string', 'max:30'],
            'claim_proof' => ['required', 'string', 'min:20', 'max:1000'],
        ]);
        $school = DrivingSchool::whereKey($school)->where('status', 'Approved')->firstOrFail();
        if ($school->isPartner()) {
            throw ValidationException::withMessages(['claim_proof' => __('This school already has staff managing it here, so it cannot be claimed. Contact the school or support instead.')]);
        }
        $recent = \App\Models\SupportTicket::where('user_id', $user->id)
            ->where('type', 'School claim')->where('content_type', 'school')
            ->where('content_id', $school->id)->where('status', '!=', 'Resolved')
            ->where('created_at', '>', now()->subDays(30))->exists();
        if ($recent) {
            throw ValidationException::withMessages(['claim_proof' => __('You already have a claim for this school waiting for review.')]);
        }
        \App\Models\SupportTicket::create([
            'user_id' => $user->id, 'type' => 'School claim',
            'subject' => 'Claim listing: '.$school->name.' (#'.$school->id.')',
            'message' => "Role at school: {$data['claim_role']}\nContact phone: {$data['claim_phone']}\nHow to verify: {$data['claim_proof']}",
            'content_type' => 'school', 'content_id' => $school->id, 'status' => 'New',
        ]);
        return back()->with('success', __('Claim sent. An admin will check you represent this school before giving you access. Nothing changes until then.'));
    }

    public function joinRequest(Request $request, int $school)
    {
        $user = $request->user();
        // Admins and inactive accounts never become fee-owing students.
        abort_if($user->role === 'Admin' || !$user->is_active, 403);
        DB::transaction(function () use ($school, $user) {
            $school = DrivingSchool::whereKey($school)->where('status', 'Approved')
                ->lockForUpdate()->firstOrFail();
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            // Stale pending requests expire instead of blocking forever.
            \App\Services\SchoolEnrollment::expireStaleJoinRequests($school->id, $user->id);
            if ($user->schoolMemberships()->where('driving_school_id', $school->id)->exists())
                throw ValidationException::withMessages(['school' => __('You are already a member of this school.')]);
            if (SchoolJoinRequest::where('driving_school_id', $school->id)->where('user_id', $user->id)->where('status', 'Pending')->exists())
                throw ValidationException::withMessages(['school' => __('You already have a pending request to join this school.')]);
            // Snapshot the fee quoted now and an expiry; approval later
            // applies these terms, not whatever the fee is then. The
            // pending_key unique column is the race-proof dedupe.
            SchoolJoinRequest::create(['driving_school_id' => $school->id, 'user_id' => $user->id,
                'status' => 'Pending', 'enrollment_fee_paisa' => $school->effectiveEnrollmentFeePaisa(),
                'expires_at' => now()->addDays(30), 'pending_key' => $school->id.':'.$user->id]);
            \App\Services\SchoolEnrollment::notifyStaff($school->id,
                ($school->isPracticeBooking() ? 'Practice request: ' : '')
                .$user->name.' asked to join '.$school->name.'. Review the request in your school centre.');
        });
        return $request->expectsJson()
            ? response()->json(['message' => __('Join request sent. The school will review it.')])
            : back()->with('success', __('Join request sent. The school will review it.'));
    }

    // Learner enrollment. In practice mode the payment is simulated and
    // approved immediately. In live mode a paid enrollment requires a
    // verified payment first (see the gate in enroll()); it is never
    // simulated. The stored booking_mode keeps a practice enrollment
    // labelled practice after the school flips to live.
    public function enroll(Request $request, int $school)
    {
        $user = $request->user();
        abort_if($user->role === 'Admin' || !$user->is_active, 403);
        $schoolName = null;
        $alreadyActive = DB::transaction(function () use ($school, $user, &$schoolName) {
            $school = DrivingSchool::whereKey($school)->where('status', 'Approved')
                ->lockForUpdate()->firstOrFail();
            $schoolName = $school->name;
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            // Role check inside the transaction, under the locks.
            $existing = SchoolMembership::where('driving_school_id', $school->id)
                ->where('user_id', $user->id)->lockForUpdate()->first();
            if ($existing && $existing->role !== 'Student')
                throw ValidationException::withMessages(['school' => __('You are already a member of this school.')]);
            if ($existing && $existing->isEnrollmentActive())
                return true;
            $fee = $school->effectiveEnrollmentFeePaisa();
            // Server-side payment gate: a paid live enrollment may only
            // activate on a verified payment. No enrollment checkout
            // exists yet, so refuse instead of simulating approval
            // (practice mode keeps the simulated approval, and a free
            // live enrollment needs no payment).
            if (!$school->isPracticeBooking() && $fee > 0) {
                throw ValidationException::withMessages(['school' =>
                    __('Verified payment is required before live enrollment can be activated. Online enrollment payment is not available yet; contact the school.')]);
            }
            // Demo accounts are isolated: practice enrollment only,
            // never a real membership at a live school.
            if (($user->is_demo ?? false) && !$school->isPracticeBooking()) {
                throw ValidationException::withMessages(['school' =>
                    __('Demo accounts can only enroll in practice mode. This school takes live enrollments, so a demo account cannot join it for real.')]);
            }
            // Direct enrolment supersedes any pending join request or
            // invitation, so neither can later re-apply stale terms.
            \App\Services\SchoolEnrollment::clearPending($school->id, $user->id);
            $membership = SchoolMembership::updateOrCreate(
                ['driving_school_id' => $school->id, 'user_id' => $user->id],
                ['role' => 'Student', 'enrollment_status' => 'Active',
                 'enrollment_ends_at' => null,
                 'enrollment_source' => 'discovery',
                 'booking_mode' => $school->isPracticeBooking() ? 'practice' : 'live',
                 'enrollment_fee_paisa' => $fee]
            );
            // A demo enrollment is simulated: no fee-ledger row and
            // no staff notification on the school's records.
            if (!($user->is_demo ?? false))
                \App\Services\SchoolEnrollment::recordFee($membership, $fee, 'discovery');
            \App\Services\SchoolNotifications::send(
                $user->id,
                ($membership->isPracticeBooking() ? 'Practice enrollment confirmed at ' : 'Enrollment confirmed at ')
                .$school->name.'. Your enrollment is Active and Premium access is included while it stays active.'
                .($membership->isPracticeBooking() ? ' Payments are simulated.' : ''),
                'enrollment',
                route('learn.account')
            );
            if (!($user->is_demo ?? false))
                \App\Services\SchoolEnrollment::notifyStaff($school->id,
                    ($membership->isPracticeBooking() ? 'Practice enrollment: ' : '')
                    .$user->name.' enrolled at '.$school->name.'.');
            return false;
        });
        if ($alreadyActive)
            return back()->with('success', __('You are already enrolled at :school.', ['school' => $schoolName]));
        return back()->with('success', __('Enrollment confirmed at :school. Premium access is included while your enrollment is active.', ['school' => $schoolName]));
    }
}

<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Learner\BookingToolsController;
use App\Http\Controllers\Learner\DrivingLessonController;
use App\Http\Controllers\Learner\SchoolMapController;
use App\Models\Question;
use Illuminate\Http\Request;

// Native-mobile parity for the web driving flows. Reads serialize the
// exact data the web controllers prepare; writes delegate to those
// controllers so booking, waitlist, package, swap and enrollment rules
// (including idempotent retries and Nepal-time messages) cannot drift.
class MobileDrivingController extends Controller
{
    public const PRACTICE_NOTICE = 'Practice mode. This action updates your account and notifications. Payments are simulated, and practice bookings do not reserve a real seat or contact a school.';

    private function meta(): array
    {
        return [
            'timezone' => 'Asia/Kathmandu',
            'practice_notice' => __(self::PRACTICE_NOTICE),
            'demo_scenarios_enabled' => (bool) config('demo.scenarios_enabled'),
        ];
    }

    private function lesson($lesson, $waiting = null, $held = null): array
    {
        $school = $lesson->vehicle?->school;
        $booked = $lesson->bookings->contains(fn ($b) => $b->status === 'Booked')
            || \App\Models\LessonBooking::where('driving_lesson_id', $lesson->id)->where('status', 'Booked')->exists();
        $mine = $waiting[$lesson->id] ?? null;
        return [
            'id' => $lesson->id,
            'starts_at' => $lesson->starts_at?->toIso8601String(),
            'ends_at' => $lesson->ends_at?->toIso8601String(),
            'price_npr' => $lesson->price_npr,
            'meeting_point' => $lesson->displayMeetingPoint(),
            'cancelled' => (bool) $lesson->cancelled,
            'booked' => $booked,
            'practice' => $school ? $school->isPracticeBooking() : true,
            ...($school ? \App\Services\SampleSchoolData::payload(request()->user('sanctum'), $school) : ['sample_data'=>false,'sample_data_label'=>null,'sample_data_visible'=>true]),
            'school' => $school ? ['id' => $school->id, 'name' => $school->name, 'booking_mode' => $school->booking_mode] : null,
            'vehicle' => $lesson->vehicle ? ['id' => $lesson->vehicle->id, 'name' => $lesson->vehicle->name, 'transmission' => $lesson->vehicle->transmission, 'registration' => $lesson->vehicle->registration ?? null] : null,
            'instructor' => $lesson->vehicle?->instructor ? ['id' => $lesson->vehicle->instructor->id, 'name' => $lesson->vehicle->instructor->name] : null,
            // Held-seat state, same labels as web: the offer holder
            // accepts, everyone else sees Seat held.
            'seat_held' => $held !== null,
            'held_until' => $held?->held_until ? \Carbon\Carbon::parse($held->held_until)->toIso8601String() : null,
            'held_for_me' => $held !== null && request()->user('sanctum') && (int) $held->user_id === (int) request()->user('sanctum')->id,
            'waitlist' => $mine ? [
                'status' => $mine['status'], 'position' => $mine['position'],
                'held_until' => $mine['held_until']?->toIso8601String(),
            ] : null,
        ];
    }

    public function courses(Request $request)
    {
        // Optional auth: guests browse, signed-in learners get their
        // waitlist/offer state. The web controller reads $request->user().
        if ($user = $request->user('sanctum')) $request->setUserResolver(fn () => $user);
        $data = app(DrivingLessonController::class)->index($request)->getData();
        return response()->json(['data' => [
            ...$this->meta(),
            'schools' => $data['schools']->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values(),
            'courses' => $data['lessons']->getCollection()->map(
                fn ($lesson) => $this->lesson($lesson, $data['waiting'], $data['heldOffers'][$lesson->id] ?? null))->values(),
        ]]);
    }

    public function bookings(Request $request)
    {
        $data = app(DrivingLessonController::class)->bookings($request)->getData();
        return response()->json(['data' => [
            ...$this->meta(),
            'bookings' => $data['bookings']->getCollection()->map(fn ($b) => [
                'id' => $b->id, 'status' => $b->status,
                'booking_mode' => $b->booking_mode ?? 'practice',
                'practice' => $b->isPracticeBooking(),
                'label' => ($b->status === 'Booked' && $b->isPracticeBooking())
                    ? __('Practice booking confirmed') : $b->status,
                'lesson' => $b->lesson ? $this->lesson($b->lesson) : null,
            ])->values(),
            'waitlist' => $data['waitlist']->map(fn ($e) => [
                'status' => $e->status,
                'held_until' => $e->held_until ? \Carbon\Carbon::parse($e->held_until)->toIso8601String() : null,
                'lesson' => $e->lesson ? $this->lesson($e->lesson) : null,
            ])->values(),
        ]]);
    }

    // City is the last comma part of the address ("Area, City",
    // sometimes "Area, City, District"), same rule as the web
    // location filter groups.
    private function cityOf(?string $address): ?string
    {
        $parts = array_values(array_filter(array_map('trim', explode(',', (string) $address))));
        return $parts === [] ? null : preg_replace('/-\d+$/', '', end($parts));
    }

    // Upcoming courses a visitor would actually see (future, not
    // cancelled, approved school with an active instructor, seat not
    // booked or held for someone else) — same rule as the web cards.
    private function upcomingCounts(array $schoolIds, ?int $viewerId): array
    {
        if ($schoolIds === []) return [];
        return \App\Models\DrivingLesson::availableProvider()
            ->where('driving_lessons.cancelled', false)
            ->where('driving_lessons.starts_at', '>', now())
            ->whereDoesntHave('bookings', fn ($b) => $b->where('status', 'Booked'))
            ->whereNotExists(function ($sub) use ($viewerId) {
                $sub->select(\Illuminate\Support\Facades\DB::raw(1))->from('lesson_waitlist')
                    ->whereColumn('lesson_waitlist.driving_lesson_id', 'driving_lessons.id')
                    ->where('lesson_waitlist.status', 'Offered')
                    ->where('lesson_waitlist.held_until', '>', now())
                    ->when($viewerId, fn ($q) => $q->where('lesson_waitlist.user_id', '!=', $viewerId));
            })
            ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
            ->whereIn('lesson_vehicles.driving_school_id', $schoolIds)
            ->groupBy('lesson_vehicles.driving_school_id')
            ->selectRaw('lesson_vehicles.driving_school_id as school_id, count(*) as total')
            ->pluck('total', 'school_id')->map(fn ($total) => (int) $total)->all();
    }

    private function schoolPayload($s, array $ctx): array
    {
        $sample = \App\Services\SampleSchoolData::payload($ctx['user'] ?? null, $s);
        $visible = $sample['sample_data_visible'];
        return [
            ...$sample,
            'id' => $s->id, 'name' => $s->name, 'address' => $s->address,
            'city' => $this->cityOf($s->address),
            'phone' => $s->phone, 'email' => $s->email,
            'booking_mode' => $s->booking_mode, 'practice' => $s->isPracticeBooking(),
            'enrollment_fee_paisa' => $visible ? $s->effectiveEnrollmentFeePaisa() : null,
            'package_14_price_paisa' => $visible ? $s->package_14_price_paisa : null,
            'package_30_price_paisa' => $visible ? $s->package_30_price_paisa : null,
            'upcoming_courses_count' => $visible ? ($ctx['upcoming'][$s->id] ?? 0) : 0,
            'transmissions' => $visible ? ($ctx['transmissions'][$s->id] ?? []) : [],
            'logo_url' => $s->logoUrl(),
            // Partner vs listed + source provenance, same labels as
            // web: partner = real staff manage the page here, listed
            // = directory entry the school has not claimed.
            'is_partner' => $s->isPartner(),
            'listing_type' => $s->listingType(),
            'verification_state' => $s->verificationState(),
            'source_name' => $s->source_name,
            'source_url' => $s->publicSourceUrl(),
            'last_verified_at' => $s->last_verified_at?->toIso8601String(),
            'next_reverification_due' => $s->nextReverificationDue()?->toIso8601String(),
            'member' => in_array($s->id, $ctx['member_ids'], true),
            'enrollment_status' => $ctx['enrollments'][$s->id]->enrollment_status ?? null,
            'enrollment_booking_mode' => $ctx['enrollments'][$s->id]->booking_mode ?? null,
        ];
    }

    private function schoolContext($request, array $schoolIds): array
    {
        $user = $request->user('sanctum');
        $memberships = $user ? $user->schoolMemberships()->get() : collect();
        return [
            'user' => $user,
            'member_ids' => $memberships->pluck('driving_school_id')->all(),
            'enrollments' => $memberships->where('role', 'Student')->keyBy('driving_school_id'),
            'upcoming' => $this->upcomingCounts($schoolIds, $user?->id),
            'transmissions' => $schoolIds === [] ? [] : \App\Models\LessonVehicle::whereIn('driving_school_id', $schoolIds)
                ->whereNotNull('transmission')->distinct()
                ->get(['driving_school_id', 'transmission'])
                ->groupBy('driving_school_id')
                ->map(fn ($rows) => $rows->pluck('transmission')->unique()->sort()->values()->all())->all(),
        ];
    }

    public function schools(Request $request)
    {
        // Same filters as the web Find Schools page. min_price and
        // max_price are NPR rupees against the 14-day package price,
        // exactly like web; city is an alias of location.
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'location' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'transmission' => ['nullable', 'in:Manual,Automatic,manual,automatic'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'courses_available' => ['nullable', 'boolean'],
            'available' => ['nullable', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        if (isset($data['min_price'], $data['max_price']) && $data['min_price'] > $data['max_price']) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'min_price' => __('The minimum price cannot be higher than the maximum price.')]);
        }
        $search = trim($data['q'] ?? '');
        $location = trim($data['location'] ?? $data['city'] ?? '');
        $transmission = isset($data['transmission']) ? ucfirst(strtolower($data['transmission'])) : null;
        $availableOnly = $request->boolean('courses_available') || $request->boolean('available');
        $user = $request->user('sanctum');
        $like = \App\Support\SearchLike::operator(\App\Models\DrivingSchool::query());
        $schools = \App\Models\DrivingSchool::where('status', 'Approved')->where(fn($q)=>$q->whereNull('demo_session_id')->when($user?->demo_session_id,fn($d,$id)=>$d->orWhere('demo_session_id',$id)))
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', $like, '%'.$search.'%')->orWhere('address', $like, '%'.$search.'%')))
            ->when($location !== '', fn ($query) => $query->where('address', $like, '%'.$location.'%'))
            ->when($transmission && !($user?->is_demo), fn ($query) => $query->whereHas('partnerMemberships'))
            ->when($transmission, fn ($query) => $query->whereExists(fn ($sub) => $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                ->from('lesson_vehicles')
                ->whereColumn('lesson_vehicles.driving_school_id', 'driving_schools.id')
                ->where('lesson_vehicles.transmission', $transmission)))
            ->when(isset($data['max_price']) && !($user?->is_demo), fn ($query) => $query->whereHas('partnerMemberships'))
            ->when(isset($data['max_price']), fn ($query) => $query->whereNotNull('package_14_price_paisa')
                ->where('package_14_price_paisa', '<=', $data['max_price'] * 100))
            ->when(isset($data['min_price']) && !($user?->is_demo), fn ($query) => $query->whereHas('partnerMemberships'))
            ->when(isset($data['min_price']) && $data['min_price'] > 0, fn ($query) => $query->whereNotNull('package_14_price_paisa')
                ->where('package_14_price_paisa', '>=', $data['min_price'] * 100))
            ->when($availableOnly && !($user?->is_demo), fn ($query) => $query->whereHas('partnerMemberships'))
            ->when($availableOnly, fn ($query) => $query->whereIn('id',
                \App\Models\DrivingLesson::availableProvider()
                    ->where('driving_lessons.cancelled', false)
                    ->where('driving_lessons.starts_at', '>', now())
                    ->whereDoesntHave('bookings', fn ($b) => $b->where('status', 'Booked'))
                    ->whereNotExists(function ($sub) use ($user) {
                        $sub->select(\Illuminate\Support\Facades\DB::raw(1))->from('lesson_waitlist')
                            ->whereColumn('lesson_waitlist.driving_lesson_id', 'driving_lessons.id')
                            ->where('lesson_waitlist.status', 'Offered')
                            ->where('lesson_waitlist.held_until', '>', now())
                            ->when($user, fn ($q) => $q->where('lesson_waitlist.user_id', '!=', $user->id));
                    })
                    ->join('lesson_vehicles', 'lesson_vehicles.id', '=', 'driving_lessons.lesson_vehicle_id')
                    ->select('lesson_vehicles.driving_school_id')))
            ->with('media')->withCount('partnerMemberships')->orderBy('name')->orderBy('id')->paginate(24);
        foreach ($schools as $s) $s->primeMediaUrlParents();
        $ctx = $this->schoolContext($request, $schools->pluck('id')->all());
        return response()->json(['data' => [
            ...$this->meta(),
            'filters' => [
                'q' => $search ?: null, 'location' => $location ?: null, 'city' => $location ?: null,
                'transmission' => $transmission,
                'min_price' => $data['min_price'] ?? null, 'max_price' => $data['max_price'] ?? null,
                'courses_available' => $availableOnly,
            ],
            'schools' => $schools->getCollection()->map(fn ($s) => $this->schoolPayload($s, $ctx))->values(),
            'next_page' => $schools->hasMorePages() ? $schools->currentPage() + 1 : null,
            'total' => $schools->total(),
        ]]);
    }

    // Compare up to 3 approved schools, in the requested order —
    // same selection rule as the web compare page, plus the staff
    // and upcoming-course data that page shows.
    public function compareSchools(Request $request)
    {
        $data = $request->validate(['ids' => ['nullable', 'array', 'max:3'], 'ids.*' => ['integer']]);
        $ids = array_values(array_unique(array_map('intval', $data['ids'] ?? [])));
        $schools = \App\Models\DrivingSchool::where('status', 'Approved')->where(fn($q)=>$q->whereNull('demo_session_id')->when($request->user('sanctum')?->demo_session_id,fn($d,$id)=>$d->orWhere('demo_session_id',$id)))->whereIn('id', $ids)
            ->with('media')->withCount('partnerMemberships')->get()
            ->sortBy(fn ($s) => array_search($s->id, $ids))->values();
        foreach ($schools as $s) $s->primeMediaUrlParents();
        $ctx = $this->schoolContext($request, $schools->pluck('id')->all());
        $instructors = \App\Models\SchoolMembership::where('role', 'Instructor')
            ->whereIn('driving_school_id', $schools->pluck('id')->all())
            ->whereHas('user', fn ($u) => $u->where('is_active', true))
            ->with('user:id,name')->get()->groupBy('driving_school_id');
        $vehicles = \App\Models\LessonVehicle::whereIn('driving_school_id', $schools->pluck('id')->all())
            ->orderBy('name')->get()->groupBy('driving_school_id');
        return response()->json(['data' => [
            ...$this->meta(),
            'schools' => $schools->map(function ($s) use ($ctx, $instructors, $vehicles) {
                $staff = ($instructors[$s->id] ?? collect())->map->user->sortBy('name')->values();
                $cars = ($vehicles[$s->id] ?? collect())
                    ->filter(fn ($v) => $staff->contains('id', $v->instructor_id))->values();
                return [
                    ...$this->schoolPayload($s, $ctx),
                    'latitude' => $s->latitude, 'longitude' => $s->longitude,
                    'class_seats' => \App\Services\SampleSchoolData::canView($ctx['user'] ?? null,$s) ? $s->class_seats : null,
                    'class_start_time' => $s->classWindowStart(),
                    'class_end_time' => $s->classWindowEnd(),
                    'instructor_count' => \App\Services\SampleSchoolData::canView($ctx['user'] ?? null,$s) ? $staff->count() : 0,
                    'instructors' => \App\Services\SampleSchoolData::canView($ctx['user'] ?? null,$s) ? $staff->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values() : collect(),
                    'vehicle_count' => \App\Services\SampleSchoolData::canView($ctx['user'] ?? null,$s) ? $cars->count() : 0,
                    'vehicles' => \App\Services\SampleSchoolData::canView($ctx['user'] ?? null,$s) ? $cars->map(fn ($v) => [
                        'id' => $v->id, 'name' => $v->name, 'transmission' => $v->transmission,
                    ])->values() : collect(),
                ];
            })->values(),
        ]]);
    }

    public function school(Request $request, int $school)
    {
        if ($user = $request->user('sanctum')) $request->setUserResolver(fn () => $user);
        $data = app(SchoolMapController::class)->show($request, $school)->getData();
        $s = $data['school'];
        return response()->json(['data' => [
            ...$this->meta(),
            'school' => [
                'id' => $s->id, 'name' => $s->name, 'address' => $s->address,
                'phone' => $s->phone, 'email' => $s->email,
                'latitude' => $s->latitude, 'longitude' => $s->longitude,
                'booking_mode' => $s->booking_mode, 'practice' => $s->isPracticeBooking(),
                ...$data['sampleData'],
                'enrollment_fee_paisa' => $data['sampleData']['sample_data_visible'] ? $s->effectiveEnrollmentFeePaisa() : null,
                'logo_url' => $s->logoUrl(),
                'package_14_price_paisa' => $data['sampleData']['sample_data_visible'] ? $s->package_14_price_paisa : null,
                'package_30_price_paisa' => $data['sampleData']['sample_data_visible'] ? $s->package_30_price_paisa : null,
                'class_seats' => $data['sampleData']['sample_data_visible'] ? $data['effectiveSeats'] : null,
                'class_start_time' => $s->classWindowStart(),
                'class_end_time' => $s->classWindowEnd(),
                'class_breaks' => $s->classBreaksList(),
                'is_partner' => $s->isPartner(),
                'listing_type' => $s->listingType(),
                'verification_state' => $s->verificationState(),
                'source_name' => $s->source_name,
                'source_url' => $s->publicSourceUrl(),
                'last_verified_at' => $s->last_verified_at?->toIso8601String(),
                'next_reverification_due' => $s->nextReverificationDue()?->toIso8601String(),
            ],
            'instructors' => $data['instructors']->map(fn ($i) => ['id' => $i->id, 'name' => $i->name])->values(),
            'vehicles' => $data['vehicles']->map(fn ($v) => [
                'id' => $v->id, 'name' => $v->name, 'transmission' => $v->transmission,
                'registration' => $v->registration ?? null,
                'instructor' => $v->instructor ? ['id' => $v->instructor->id, 'name' => $v->instructor->name] : null,
            ])->values(),
            'enrollment' => $data['enrollment'] ? [
                'status' => $data['enrollment']->enrollment_status,
                'active' => $data['enrollment']->isEnrollmentActive(),
                'booking_mode' => $data['enrollment']->booking_mode ?? 'practice',
                'practice' => $data['enrollment']->isPracticeBooking(),
            ] : null,
            'is_member' => (bool) $data['isMember'],
            'package_days' => $data['packageDays'],
            'package_minutes' => $data['packageMinutes'],
            'package_start' => $data['packageStart'],
            'slots' => $data['slots']->values(),
            'my_packages' => $data['myPackages']->map(fn ($p) => [
                'id' => $p->id, 'days' => $p->days, 'start_date' => $p->start_date?->toDateString(),
                'daily_time' => $p->daily_time, 'session_minutes' => $p->session_minutes,
                'price_paisa' => $p->price_paisa, 'status' => $p->status,
                'booking_mode' => $p->booking_mode ?? 'practice', 'practice' => $p->isPracticeBooking(),
                'appointments' => $p->appointments->map(fn ($a) => [
                    'id' => $a->id, 'starts_at' => $a->starts_at?->toIso8601String(),
                    'ends_at' => $a->ends_at?->toIso8601String(), 'status' => $a->status,
                    'instructor' => $a->instructor?->name, 'vehicle' => $a->vehicle?->name,
                ])->values(),
            ])->values(),
            'incoming_swap_requests' => $data['incomingSwapRequests']->map(fn ($r) => [
                'id' => $r->id, 'status' => $r->status,
                'requester_first_name' => str($r->requester?->name ?? '')->before(' ')->toString(),
            ])->values(),
            'outgoing_swap_requests' => $data['outgoingSwapRequests']->map(fn ($r) => [
                'id' => $r->id, 'status' => $r->status,
            ])->values(),
            'alternatives' => $data['alternatives'],
        ]]);
    }

    // Guest sample questions: exactly 5, random each call, nothing
    // recorded — same query as the web practice page.
    public function sampleQuestions(Request $request)
    {
        $language = in_array($request->query('language'), ['en', 'ne'], true)
            ? $request->query('language') : app()->getLocale();
        $base = fn () => Question::where('status', 'Published')
            ->whereIn('correctOption', ['A', 'B', 'C', 'D'])->whereIn('language', ['en', 'ne'])
            ->servableInPractice();
        $samples = $base()->where('language', $language)->inRandomOrder()->limit(5)->get();
        if ($samples->isEmpty()) $samples = $base()->inRandomOrder()->limit(5)->get();
        return response()->json(['data' => [
            ...$this->meta(),
            'questions' => $samples->map(fn ($q) => [
                'id' => $q->id, 'question' => $q->question, 'category' => $q->category,
                'options' => ['A' => $q->option1, 'B' => $q->option2, 'C' => $q->option3, 'D' => $q->option4],
                'correct' => $q->correctOption,
                'explanation' => app(\App\Services\QuestionExplanationDisplay::class)->forQuestion($q)['text'],
                'image_url' => $q->image_url, 'image_alt' => $q->image_url ? $q->imageAltText() : null,
            ])->values(),
        ]]);
    }

    // Writes: run the web action, then translate its redirect/flash
    // (and package alternatives) into JSON. Validation errors already
    // render as JSON through ForceJsonResponse.
    private function delegate(Request $request, callable $action)
    {
        if (! $request->hasSession()) {
            $session = app('session.store');
            $session->start();
            $request->setLaravelSession($session);
        }
        $response = $action();
        if ($response instanceof \Illuminate\Http\JsonResponse) return $response;
        $session = $request->session();
        $alternatives = $session->get('package_alternatives');
        $errors = $session->get('errors');
        if ($errors && $errors->any()) {
            return response()->json([
                'message' => $errors->first(),
                'errors' => $errors->toArray(),
                'alternatives' => $alternatives,
            ], 422);
        }
        return response()->json([
            'message' => $session->get('success') ?? __('Saved.'),
            'alternatives' => $alternatives,
        ]);
    }

    public function book(Request $request, int $lesson)
    {
        return $this->delegate($request, fn () => app(DrivingLessonController::class)->book($request, $lesson));
    }

    public function cancelBooking(Request $request, int $booking)
    {
        return $this->delegate($request, fn () => app(DrivingLessonController::class)->cancel($request, $booking));
    }

    public function waitlist(Request $request, int $lesson)
    {
        return $this->delegate($request, fn () => app(BookingToolsController::class)->waitlist($request, $lesson));
    }

    public function enroll(Request $request, int $school)
    {
        return $this->delegate($request, fn () => app(SchoolMapController::class)->enroll($request, $school));
    }

    public function bookPackage(Request $request, int $school)
    {
        return $this->delegate($request, fn () => app(SchoolMapController::class)->bookPackage($request, $school));
    }

    public function cancelPackage(Request $request, int $school, int $package)
    {
        return $this->delegate($request, fn () => app(SchoolMapController::class)->cancelPackage($request, $school, $package));
    }

    public function requestSwap(Request $request, int $school)
    {
        return $this->delegate($request, fn () => app(SchoolMapController::class)->requestPackageSwap($request, $school));
    }

    public function acceptSwap(Request $request, int $school, int $swap)
    {
        return $this->delegate($request, fn () => app(SchoolMapController::class)->acceptPackageSwap($request, $school, $swap));
    }

    public function declineSwap(Request $request, int $school, int $swap)
    {
        return $this->delegate($request, fn () => app(SchoolMapController::class)->declinePackageSwap($request, $school, $swap));
    }
}

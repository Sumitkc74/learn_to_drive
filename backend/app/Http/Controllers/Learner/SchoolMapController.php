<?php

namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\{ClassPackage, DrivingSchool, LessonVehicle, PackageAppointment, PackageSwapRequest, SchoolJoinRequest, SchoolMembership, User};
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SchoolMapController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = trim($data['q'] ?? '');
        $schools = DrivingSchool::where('status', 'Approved')
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('name', 'like', '%'.$search.'%')->orWhere('address', 'like', '%'.$search.'%')))
            ->with('media')
            ->orderBy('name')->orderBy('id')->paginate(24, ['id', 'name', 'address', 'phone', 'email', 'latitude', 'longitude', 'booking_mode', 'enrollment_fee_paisa', 'status'])
            ->withQueryString();
        $memberSchoolIds = $request->user()?->schoolMemberships()->pluck('driving_school_id')->all() ?? [];
        $enrollments = $request->user()
            ? $request->user()->schoolMemberships()->where('role', 'Student')->get()->keyBy('driving_school_id')
            : collect();

        return response()->view('learner.schools', compact('schools', 'search', 'memberSchoolIds', 'enrollments'))
            ->header('Referrer-Policy', 'strict-origin-when-cross-origin');
    }

    // Full school page: everything the popup shows, plus instructors and
    // vehicles. The popup stays as the quick view from Find Schools.
    public function show(Request $request, int $school)
    {
        $school = DrivingSchool::whereKey($school)->where('status', 'Approved')
            ->with('media')->firstOrFail();
        $instructors = User::where('is_active', true)
            ->whereHas('schoolMemberships', fn ($m) => $m
                ->where('role', 'Instructor')->where('driving_school_id', $school->id))
            ->orderBy('name')->get(['id', 'name']);
        $vehicles = LessonVehicle::where('driving_school_id', $school->id)
            ->with('instructor:id,name')->orderBy('name')->get();
        $enrollment = $request->user()
            ? $request->user()->schoolMemberships()
                ->where('driving_school_id', $school->id)->where('role', 'Student')->first()
            : null;
        $isMember = $request->user()
            ? $request->user()->schoolMemberships()->where('driving_school_id', $school->id)->exists()
            : false;

        $packageDays = in_array((int) $request->query('package_days', 14), [14, 30], true)
            ? (int) $request->query('package_days', 14) : 14;
        $packageMinutes = in_array((int) $request->query('package_minutes', 60), [30, 60], true)
            ? (int) $request->query('package_minutes', 60) : 60;
        $packageStart = $request->query('package_start');
        if (!is_string($packageStart) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $packageStart)) {
            $packageStart = now('Asia/Kathmandu')->addDay()->toDateString();
        }
        $capacity = $this->packageCapacity($school);
        // Each daily time is its own class: seats are per time slot, so
        // different learners can hold different times on the same day.
        $slots = collect(self::packageSlots($school, $packageMinutes))->map(function ($time) use ($school, $capacity, $packageStart, $packageDays, $packageMinutes) {
            $seatsLeft = $capacity;
            for ($i = 0; $i < $packageDays; $i++) {
                $start = \Carbon\Carbon::parse($packageStart.' '.$time, 'Asia/Kathmandu')->addDays($i);
                $taken = $this->overlappingAppointments($school, $start, $start->copy()->addMinutes($packageMinutes))->count();
                $seatsLeft = min($seatsLeft, max(0, $capacity - $taken));
            }
            return ['time' => $time, 'seats_left' => $seatsLeft, 'locked' => $seatsLeft < 1];
        });
        $myPackages = $request->user()
            ? ClassPackage::where('user_id', $request->user()->id)
                ->where('driving_school_id', $school->id)->latest('id')->get()
            : collect();

        $incomingSwapRequests = $request->user()
            ? PackageSwapRequest::where('target_user_id', $request->user()->id)
                ->where('driving_school_id', $school->id)->where('status', 'Pending')
                ->with(['requester:id,name', 'conflictingPackage'])->latest('id')->get()
            : collect();
        $outgoingSwapRequests = $request->user()
            ? PackageSwapRequest::where('requester_id', $request->user()->id)
                ->where('driving_school_id', $school->id)->latest('id')->get()
            : collect();

        $alternatives = session('package_alternatives');
        if (!is_array($alternatives) || ($alternatives['school_id'] ?? null) !== $school->id) {
            $alternatives = null;
        }

        return view('learner.school', compact('school', 'instructors', 'vehicles', 'enrollment', 'isMember',
            'packageDays', 'packageMinutes', 'packageStart', 'slots', 'myPackages', 'alternatives',
            'incomingSwapRequests', 'outgoingSwapRequests'));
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

    private function packageCapacity(DrivingSchool $school): int
    {
        $instructors = User::where('is_active', true)
            ->whereHas('schoolMemberships', fn ($m) => $m
                ->where('role', 'Instructor')->where('driving_school_id', $school->id))->count();
        $vehicles = LessonVehicle::where('driving_school_id', $school->id)->count();
        $available = min($instructors, $vehicles);
        // The school chooses seats per class; never more than the
        // instructors/vehicles actually available at that time.
        return $school->class_seats ? min((int) $school->class_seats, $available) : $available;
    }

    // Booked appointments at this school overlapping [start, end) on a date.
    private function overlappingAppointments(DrivingSchool $school, $start, $end)
    {
        return PackageAppointment::where('status', 'Booked')
            ->whereHas('package', fn ($q) => $q->where('driving_school_id', $school->id))
            ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->get();
    }

    private function slotLocked(DrivingSchool $school, int $capacity, string $startDate, int $days, string $time, int $minutes): bool
    {
        if ($capacity < 1) return true;
        for ($i = 0; $i < $days; $i++) {
            $start = \Carbon\Carbon::parse($startDate.' '.$time, 'Asia/Kathmandu')->addDays($i);
            if ($this->overlappingAppointments($school, $start, $start->copy()->addMinutes($minutes))->count() >= $capacity) {
                return true;
            }
        }
        return false;
    }

    // All booked appointments at the school in a date range, loaded once
    // so slot/alternative checks run in PHP. Times are compared as
    // wall-clock strings (Asia/Kathmandu), matching how they are stored.
    private function appointmentsBetween(DrivingSchool $school, $from, $to)
    {
        return PackageAppointment::where('status', 'Booked')
            ->whereHas('package', fn ($q) => $q->where('driving_school_id', $school->id))
            ->where('starts_at', '<', $to->format('Y-m-d H:i:s'))
            ->where('ends_at', '>', $from->format('Y-m-d H:i:s'))
            ->with('package:id,user_id')->get();
    }

    private function overlapList($appointments, $start, $end)
    {
        $s = $start->format('Y-m-d H:i:s');
        $e = $end->format('Y-m-d H:i:s');
        return $appointments->filter(fn ($a) => $a->starts_at->format('Y-m-d H:i:s') < $e
            && $a->ends_at->format('Y-m-d H:i:s') > $s)->values();
    }

    // Segments are [daily time, minutes] pairs; a split session has two.
    private function segmentsFit($appointments, int $capacity, string $startDate, int $days, array $segments): bool
    {
        if ($capacity < 1) return false;
        for ($i = 0; $i < $days; $i++) {
            foreach ($segments as [$time, $minutes]) {
                $start = \Carbon\Carbon::parse($startDate.' '.$time, 'Asia/Kathmandu')->addDays($i);
                if ($this->overlapList($appointments, $start, $start->copy()->addMinutes($minutes))->count() >= $capacity) {
                    return false;
                }
            }
        }
        return true;
    }

    // Best split of a 60-minute session into two 30-minute halves around
    // existing bookings, closest to the requested time. Null if no pair
    // of halves fits every day.
    private function bestSplit(DrivingSchool $school, $appointments, int $capacity, array $data): ?array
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
                if (!$this->segmentsFit($appointments, $capacity, $data['start_date'], (int) $data['days'],
                    [[$a, 30], [$b, 30]])) {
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
    private function packageAlternatives(DrivingSchool $school, $appointments, int $capacity, array $data, int $requesterId): array
    {
        $first = \Carbon\Carbon::parse($data['start_date'].' '.$data['daily_time'], 'Asia/Kathmandu');
        $conflictOwner = null;
        for ($i = 0; $i < (int) $data['days'] && $conflictOwner === null; $i++) {
            $start = $first->copy()->addDays($i);
            foreach ($this->overlapList($appointments, $start, $start->copy()->addMinutes((int) $data['session_minutes'])) as $appt) {
                if ($appt->package && $appt->package->user_id !== $requesterId) {
                    $conflictOwner = $appt->package->user_id;
                    break;
                }
            }
        }
        $next = null;
        $slots = self::packageSlots($school, (int) $data['session_minutes']);
        $ordered = array_merge(
            array_filter($slots, fn ($s) => $s > $data['daily_time']),
            array_filter($slots, fn ($s) => $s < $data['daily_time']));
        foreach ($ordered as $time) {
            if ($this->segmentsFit($appointments, $capacity, $data['start_date'], (int) $data['days'],
                [[$time, (int) $data['session_minutes']]])) {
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
            // Booking only reaches alternatives after every registered
            // vehicle was checked and none could fit the full session.
            'other_vehicle_checked' => true,
            'other_vehicle_available' => false,
            'split_times' => $this->bestSplit($school, $appointments, $capacity, $data),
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
        $user = $request->user();
        $result = DB::transaction(function () use ($school, $user, $data) {
            $school = DrivingSchool::whereKey($school)->where('status', 'Approved')
                ->lockForUpdate()->firstOrFail();
            $price = $school->packagePricePaisa((int) $data['days']);
            if ($price === null) {
                throw ValidationException::withMessages(['days' => __('This package is not offered by the school yet.')]);
            }
            $first = \Carbon\Carbon::parse($data['start_date'].' '.$data['daily_time'], 'Asia/Kathmandu');
            if ($first->lt(now('Asia/Kathmandu')->addHours(24))) {
                throw ValidationException::withMessages(['start_date' => __('Book at least 24 hours before your first session.')]);
            }
            if (!$school->sessionFitsWindow($data['daily_time'], (int) $data['session_minutes'])
                && empty($data['allow_split'])) {
                throw ValidationException::withMessages(['daily_time' => __('That time is outside class hours or crosses a break.')]);
            }
            $capacity = $this->packageCapacity($school);
            if ($capacity < 1) {
                throw ValidationException::withMessages(['daily_time' => __('No instructor or vehicle is available at this school yet.')]);
            }
            $instructors = User::where('is_active', true)
                ->whereHas('schoolMemberships', fn ($m) => $m
                    ->where('role', 'Instructor')->where('driving_school_id', $school->id))
                ->orderBy('name')->get(['id', 'name']);
            $vehicles = LessonVehicle::where('driving_school_id', $school->id)->orderBy('name')->get();
            $rangeStart = \Carbon\Carbon::parse($data['start_date'].' 00:00', 'Asia/Kathmandu');
            $appointments = $this->appointmentsBetween($school, $rangeStart,
                $rangeStart->copy()->addDays((int) $data['days'] + 1));

            // Segments per day: one whole session, or two halves when the
            // learner accepted a split around an existing booking.
            $segments = [[$data['daily_time'], (int) $data['session_minutes']]];
            if (!empty($data['allow_split']) && (int) $data['session_minutes'] === 60) {
                $split = !empty($data['split_times'])
                    ? explode(',', $data['split_times'])
                    : $this->bestSplit($school, $appointments, $capacity, $data);
                if ($split && $school->sessionFitsWindow($split[0], 30)
                    && $school->sessionFitsWindow($split[1], 30)) {
                    $segments = [[$split[0], 30], [$split[1], 30]];
                }
            }

            $plan = [];
            $planned = collect();
            for ($i = 0; $i < (int) $data['days']; $i++) {
                foreach ($segments as [$time, $minutes]) {
                    $start = \Carbon\Carbon::parse($data['start_date'].' '.$time, 'Asia/Kathmandu')->addDays($i);
                    $end = $start->copy()->addMinutes($minutes);
                    $overlap = $this->overlapList($appointments->concat($planned), $start, $end);
                    if ($overlap->count() >= $capacity) {
                        return ['alternatives' => $this->packageAlternatives(
                            $school, $appointments, $capacity, $data, $user->id),
                            'locked_date' => $start->toDateString()];
                    }
                    // Maximize slots / avoid overlap per vehicle: assign
                    // the least-loaded free vehicle and instructor that
                    // day (best-fit packing), so other vehicles stay
                    // open for other learners. Instructor may vary.
                    $dayAppts = $appointments->concat($planned)
                        ->filter(fn ($a) => $a->appointment_date->toDateString() === $start->toDateString());
                    $busyInstructors = $overlap->pluck('instructor_id')->all();
                    $busyVehicles = $overlap->pluck('lesson_vehicle_id')->all();
                    $freeVehicles = $vehicles->reject(fn ($v) => in_array($v->id, $busyVehicles))
                        ->sortBy(fn ($v) => $dayAppts->where('lesson_vehicle_id', $v->id)->count())->values();
                    $freeInstructors = $instructors->reject(fn ($u) => in_array($u->id, $busyInstructors))
                        ->sortBy(fn ($u) => $dayAppts->where('instructor_id', $u->id)->count())->values();
                    $vehicle = $freeVehicles->first(fn ($v) => $freeInstructors->contains('id', $v->instructor_id))
                        ?? $freeVehicles->first();
                    $instructor = ($vehicle ? $freeInstructors->firstWhere('id', $vehicle->instructor_id) : null)
                        ?? $freeInstructors->first();
                    $plan[] = [$start, $end, $instructor?->id, $vehicle?->id];
                    $planned->push(new PackageAppointment([
                        'appointment_date' => $start->toDateString(),
                        'starts_at' => $start, 'ends_at' => $end,
                        'instructor_id' => $instructor?->id,
                        'lesson_vehicle_id' => $vehicle?->id, 'status' => 'Booked',
                    ]));
                }
            }
            $package = ClassPackage::create([
                'user_id' => $user->id, 'driving_school_id' => $school->id,
                'days' => (int) $data['days'], 'start_date' => $data['start_date'],
                'daily_time' => $segments[0][0], 'session_minutes' => (int) $data['session_minutes'],
                'price_paisa' => $price, 'status' => 'Active',
            ]);
            foreach ($plan as [$start, $end, $instructorId, $vehicleId]) {
                PackageAppointment::create([
                    'class_package_id' => $package->id,
                    'appointment_date' => $start->toDateString(),
                    'starts_at' => $start, 'ends_at' => $end,
                    'instructor_id' => $instructorId, 'lesson_vehicle_id' => $vehicleId,
                    'status' => 'Booked',
                ]);
            }
            \App\Services\SchoolNotifications::send($user->id,
                'Your '.$data['days'].'-day class package at '.$school->name.' starts '.$data['start_date']
                .' at '.$segments[0][0].' ('.$data['session_minutes'].' minutes daily).',
                'package', route('learn.schools.show', $school->id));
            return ['package' => $package];
        });

        if (isset($result['alternatives'])) {
            return back()->withInput()
                ->withErrors(['daily_time' => __('That time is locked on :date. Choose another time.', ['date' => $result['locked_date']])])
                ->with('package_alternatives', $result['alternatives']);
        }
        return back()->with('success', __('Package booked. Your daily appointment is locked in.'));
    }

    // Option 1 on a conflict: ask the learner holding the overlapping
    // session to move. Their identity is never shown to the requester.
    public function requestPackageSwap(Request $request, int $school)
    {
        $data = $request->validate([
            'days' => ['required', 'integer', 'in:14,30'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'daily_time' => ['required', 'regex:/^([01]\d|2[0-3]):(00|30)$/'],
            'session_minutes' => ['required', 'integer', 'in:30,60'],
        ]);
        $school = DrivingSchool::whereKey($school)->where('status', 'Approved')->firstOrFail();
        $rangeStart = \Carbon\Carbon::parse($data['start_date'].' 00:00', 'Asia/Kathmandu');
        $appointments = $this->appointmentsBetween($school, $rangeStart,
            $rangeStart->copy()->addDays((int) $data['days'] + 1));
        $target = null;
        for ($i = 0; $i < (int) $data['days'] && $target === null; $i++) {
            $start = \Carbon\Carbon::parse($data['start_date'].' '.$data['daily_time'], 'Asia/Kathmandu')->addDays($i);
            foreach ($this->overlapList($appointments, $start, $start->copy()->addMinutes((int) $data['session_minutes'])) as $appt) {
                if ($appt->package && $appt->package->user_id !== $request->user()->id) {
                    $target = $appt;
                    break;
                }
            }
        }
        if ($target === null) {
            throw ValidationException::withMessages(['daily_time' => __('That time is no longer locked. Try booking it again.')]);
        }
        PackageSwapRequest::create([
            'requester_id' => $request->user()->id,
            'target_user_id' => $target->package->user_id,
            'driving_school_id' => $school->id,
            'class_package_id' => $target->class_package_id,
            'days' => (int) $data['days'], 'start_date' => $data['start_date'],
            'daily_time' => $data['daily_time'],
            'session_minutes' => (int) $data['session_minutes'], 'status' => 'Pending',
        ]);
        \App\Services\SchoolNotifications::send($target->package->user_id,
            'Another learner asked if you could move your class session at '.$school->name
            .' ('.$data['daily_time'].', '.$data['session_minutes'].' minutes, from '.$data['start_date']
            .') so they can book that time. No change has been made to your booking.',
            'package-swap', route('learn.schools.show', $school->id));

        return back()->with('success', __('Request sent to the other learner. Your booking is not confirmed yet.'));
    }

    // Only the learner who was asked to move may answer, and only while
    // the request is still Pending.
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
    // time for the requester to book. If no time fits, nothing changes
    // and the request stays Pending.
    public function acceptPackageSwap(Request $request, int $school, int $swap)
    {
        $result = DB::transaction(function () use ($request, $school, $swap) {
            $schoolModel = DrivingSchool::whereKey($school)->where('status', 'Approved')
                ->lockForUpdate()->firstOrFail();
            $swapRequest = $this->pendingSwapForTarget($request, $school, $swap);
            $package = $swapRequest->conflictingPackage;
            if (!$package || $package->user_id !== $request->user()->id) {
                throw ValidationException::withMessages(['swap' => __('Your package for this request could not be found.')]);
            }
            $now = now('Asia/Kathmandu')->format('Y-m-d H:i:s');
            $future = $package->appointments()->where('status', 'Booked')
                ->where('starts_at', '>', $now)->orderBy('starts_at')->get();
            if ($future->isEmpty()) {
                throw ValidationException::withMessages(['swap' => __('Your package has no upcoming sessions to move.')]);
            }
            $capacity = $this->packageCapacity($schoolModel);
            $rangeStart = $future->first()->appointment_date->copy()->startOfDay();
            $rangeEnd = $future->last()->appointment_date->copy()->addDay();
            $appointments = $this->appointmentsBetween($schoolModel,
                \Carbon\Carbon::parse($rangeStart->toDateString().' 00:00', 'Asia/Kathmandu'),
                \Carbon\Carbon::parse($rangeEnd->toDateString().' 00:00', 'Asia/Kathmandu'))
                ->reject(fn ($a) => $a->class_package_id === $package->id)->values();
            $instructors = User::where('is_active', true)
                ->whereHas('schoolMemberships', fn ($m) => $m
                    ->where('role', 'Instructor')->where('driving_school_id', $schoolModel->id))
                ->orderBy('name')->get(['id', 'name']);
            $vehicles = LessonVehicle::where('driving_school_id', $schoolModel->id)->orderBy('name')->get();

            // Candidate daily times: after the current time first, then
            // earlier ones; never the current time itself. Each future
            // appointment keeps its duration and its offset from the
            // package daily time (so split sessions shift as a pair).
            $current = $package->daily_time;
            $slots = self::packageSlots($schoolModel, (int) $package->session_minutes);
            $ordered = array_merge(
                array_filter($slots, fn ($s) => $s > $current),
                array_filter($slots, fn ($s) => $s < $current));
            $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);

            foreach ($ordered as $candidate) {
                $delta = $toMinutes($candidate) - $toMinutes($current);
                $plan = [];
                $fits = true;
                foreach ($future as $appt) {
                    $start = $appt->starts_at->copy()->addMinutes($delta);
                    $end = $appt->ends_at->copy()->addMinutes($delta);
                    $minutes = $start->diffInMinutes($end);
                    if (!$schoolModel->sessionFitsWindow($start->format('H:i'), (int) $minutes)) {
                        $fits = false;
                        break;
                    }
                    $overlap = $this->overlapList($appointments, $start, $end);
                    if ($overlap->count() >= $capacity) {
                        $fits = false;
                        break;
                    }
                    // Keep instructor/vehicle when free at the new time,
                    // otherwise reassign the least-loaded free ones.
                    $dayAppts = $appointments->filter(
                        fn ($a) => $a->appointment_date->toDateString() === $start->toDateString());
                    $busyInstructors = $overlap->pluck('instructor_id')->all();
                    $busyVehicles = $overlap->pluck('lesson_vehicle_id')->all();
                    $vehicleId = $appt->lesson_vehicle_id && !in_array($appt->lesson_vehicle_id, $busyVehicles)
                        ? $appt->lesson_vehicle_id
                        : $vehicles->reject(fn ($v) => in_array($v->id, $busyVehicles))
                            ->sortBy(fn ($v) => $dayAppts->where('lesson_vehicle_id', $v->id)->count())
                            ->first()?->id;
                    $instructorId = $appt->instructor_id && !in_array($appt->instructor_id, $busyInstructors)
                        ? $appt->instructor_id
                        : $instructors->reject(fn ($u) => in_array($u->id, $busyInstructors))
                            ->sortBy(fn ($u) => $dayAppts->where('instructor_id', $u->id)->count())
                            ->first()?->id;
                    if ($capacity >= 1 && ($vehicleId === null || $instructorId === null)) {
                        $fits = false;
                        break;
                    }
                    $plan[] = [$appt, $start, $end, $instructorId, $vehicleId];
                }
                if (!$fits) {
                    continue;
                }
                foreach ($plan as [$appt, $start, $end, $instructorId, $vehicleId]) {
                    $appt->update([
                        'starts_at' => $start, 'ends_at' => $end,
                        'instructor_id' => $instructorId, 'lesson_vehicle_id' => $vehicleId,
                    ]);
                }
                $package->update(['daily_time' => $candidate]);
                $swapRequest->update(['status' => 'Accepted']);
                \App\Services\SchoolNotifications::send($swapRequest->requester_id,
                    'The other learner moved their class session at '.$schoolModel->name
                    .'. The '.$swapRequest->daily_time.' time you asked for is now free to book.',
                    'package-swap', route('learn.schools.show', $school));
                \App\Services\SchoolNotifications::send($request->user()->id,
                    'Your class package at '.$schoolModel->name.' now runs daily at '.$candidate.'.',
                    'package-swap', route('learn.schools.show', $school));
                return ['moved_to' => $candidate];
            }
            return ['moved_to' => null];
        });

        if ($result['moved_to'] === null) {
            return back()->withErrors(['swap' => __('No other daily time fits your package right now, so the request stays pending.')]);
        }
        return back()->with('success', __('You moved to :time. The other learner can now book the freed time.', ['time' => $result['moved_to']]));
    }

    public function joinRequest(Request $request, int $school)
    {
        $school = DrivingSchool::whereKey($school)->where('status', 'Approved')->firstOrFail();
        $user = $request->user();
        if ($user->schoolMemberships()->where('driving_school_id', $school->id)->exists())
            throw ValidationException::withMessages(['school' => __('You are already a member of this school.')]);
        if (SchoolJoinRequest::where('driving_school_id', $school->id)->where('user_id', $user->id)->where('status', 'Pending')->exists())
            throw ValidationException::withMessages(['school' => __('You already have a pending request to join this school.')]);
        SchoolJoinRequest::create(['driving_school_id' => $school->id, 'user_id' => $user->id, 'status' => 'Pending']);
        return $request->expectsJson()
            ? response()->json(['message' => __('Join request sent. The school will review it.')])
            : back()->with('success', __('Join request sent. The school will review it.'));
    }

    // Learner enrollment. In practice mode the payment is simulated and
    // approved immediately; when the payment gateway is ready, its
    // verified payment result replaces this simulated approval and the
    // rest of the flow (Active enrollment, Premium while active,
    // notification) stays the same in practice and live modes.
    public function enroll(Request $request, int $school)
    {
        $school = DrivingSchool::whereKey($school)->where('status', 'Approved')->firstOrFail();
        $user = $request->user();
        $existing = $user->schoolMemberships()->where('driving_school_id', $school->id)->first();
        if ($existing && $existing->role !== 'Student')
            throw ValidationException::withMessages(['school' => __('You are already a member of this school.')]);
        if ($existing && ($existing->enrollment_status ?? 'Active') === 'Active')
            return back()->with('success', __('You are already enrolled at :school.', ['school' => $school->name]));

        DB::transaction(function () use ($school, $user) {
            SchoolMembership::updateOrCreate(
                ['driving_school_id' => $school->id, 'user_id' => $user->id],
                ['role' => 'Student', 'enrollment_status' => 'Active',
                 'enrollment_source' => 'discovery',
                 'enrollment_fee_paisa' => $school->effectiveEnrollmentFeePaisa()]
            );
            \App\Services\SchoolNotifications::send(
                $user->id,
                'Enrollment confirmed at '.$school->name.'. Your enrollment is Active and Premium access is included while it stays active.',
                'enrollment',
                route('learn.account')
            );
        });

        return back()->with('success', __('Enrollment confirmed at :school. Premium access is included while your enrollment is active.', ['school' => $school->name]));
    }
}

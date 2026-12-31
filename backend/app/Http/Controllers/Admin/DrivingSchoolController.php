<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\{AuditLog, DrivingLesson, DrivingSchool, LessonBooking, LessonVehicle, PackageAppointment, SchoolJoinRequest, SchoolLessonPayment, SchoolMembership, User};
use App\Support\DemoPrivacy;
use App\Support\SchoolMedia;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DrivingSchoolController extends Controller
{
    public function index(Request $request)
    {
        $status = $request->query('status');
        if (is_string($status)) {
            // The status filter is case-insensitive (?status=approved):
            // normalize to the stored case before validating, so a
            // lowercase value filters instead of erroring with
            // "The selected status is invalid."
            $request->merge(['status' => ucfirst(strtolower($status))]);
        }
        $data = $request->validate(['status' => ['nullable', Rule::in(['Pending', 'Approved', 'Suspended'])], 'search' => ['nullable', 'string', 'max:100']]);
        // Only the columns the list renders (partner state comes
        // from the withCount below, not a per-row exists query).
        $schools = DrivingSchool::publicListing()->select(['id', 'name', 'status', 'last_verified_at'])
            ->withCount(['memberships', 'partnerMemberships'])
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            // Demo admin: contact email/phone are masked on the edit
            // page, so searching them here must not confirm them either.
            ->when($data['search'] ?? null, fn ($q, $search) => $q->where(function ($b) use ($search) {
                $like = \App\Support\SearchLike::operator($b);
                $b->where('name', $like, '%'.$search.'%');
                if (!DemoPrivacy::isDemoAdmin()) {
                    $b->orWhere('address', $like, '%'.$search.'%')
                        ->orWhere('email', $like, '%'.$search.'%')
                        ->orWhere('phone', $like, '%'.$search.'%');
                }
                if (ctype_digit($search)) {
                    $b->orWhere('driving_schools.id', $search);
                }
            }))
            ->latest('id')->paginate(20)->withQueryString();

        return view('admin.schools.index', compact('schools'));
    }

    public function store(Request $request)
    {
        if (is_string($request->input('owner_email'))) $request->merge(['owner_email' => User::normalizeEmail($request->input('owner_email'))]);
        $data = $request->validate($this->rules() + ['owner_email' => ['nullable', 'email', 'max:255'], 'logo' => SchoolMedia::logoRules()] + SchoolMedia::galleryRules());
        $school = DB::transaction(function () use ($data, $request) {
            // The owner is optional: an admin-curated listing (e.g. a real
            // school found on Google Maps) starts Pending with no owner, and
            // an owner can be attached later when the school joins.
            $owner = null;
            if (!empty($data['owner_email'])) {
                $owner = User::whereRaw('LOWER(email) = ?', [$data['owner_email']])->where('is_active', true)
                    ->where('role', '!=', 'Admin')->orderBy('id')->lockForUpdate()->first();
                if (!$owner) {
                    throw ValidationException::withMessages(['owner_email' => __('Choose an existing active non-admin account.')]);
                }
            }
            unset($data['owner_email']);
            $data = $this->convertPackagePrices($data);
            $school = DrivingSchool::create($data + ['status' => 'Pending']);
            if ($owner) {
                SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);
            }
            SchoolMedia::attachLogo($school, $request->file('logo'));
            SchoolMedia::attachGallery($school, $request->file('gallery_images', []), $request->file('gallery_videos', []));
            $this->audit($request, $school, 'school.created', [], ['status' => 'Pending', 'owner_id' => $owner?->id]);
            return $school;
        });

        return redirect()->route('admin.schools.edit', $school)->with('success', __('School created. Review its details before approval.'));
    }

    public function edit(DrivingSchool $school)
    {
        $school->load(['memberships' => fn ($q) => $q->where('role', 'Owner')->with('user:id,name,email'), 'ratesDeclinedBy:id,name', 'media']);
        if (DemoPrivacy::isDemoAdmin()) {
            DemoPrivacy::maskDrivingSchool($school);
        }
        return view('admin.schools.edit', compact('school'));
    }

    public function update(Request $request, DrivingSchool $school)
    {
        if (is_string($request->input('owner_email'))) $request->merge(['owner_email' => User::normalizeEmail($request->input('owner_email'))]);
        $data = $request->validate($this->rules() + ['status' => ['required', Rule::in(['Pending', 'Approved', 'Suspended'])], 'owner_email' => ['nullable', 'email', 'max:255'], 'logo' => SchoolMedia::logoRules(), 'remove_logo' => ['nullable', 'boolean'], 'remove_gallery' => ['nullable', 'array'], 'remove_gallery.*' => ['integer'], 'confirm_shrink' => ['nullable', 'boolean']] + SchoolMedia::galleryRules());
        DB::transaction(function () use ($request, $school, $data) {
            $school = DrivingSchool::whereKey($school->id)->lockForUpdate()->firstOrFail();
            // An owner can be attached later to an ownerless school. A school
            // that already has an owner keeps it — ownership changes go
            // through the transfer flow, not this form.
            $owner = null;
            if (!empty($data['owner_email'])) {
                $owner = User::whereRaw('LOWER(email) = ?', [$data['owner_email']])->where('is_active', true)
                    ->where('role', '!=', 'Admin')->orderBy('id')->lockForUpdate()->first();
                if (!$owner) {
                    throw ValidationException::withMessages(['owner_email' => __('Choose an existing active non-admin account.')]);
                }
                $existingOwner = $school->memberships()->where('role', 'Owner')->first();
                if ($existingOwner && $existingOwner->user_id !== $owner->id) {
                    throw ValidationException::withMessages(['owner_email' => __('This school already has an owner. Use ownership transfer to change it.')]);
                }
            }
            $after = $this->convertPackagePrices($data);
            $this->guardShrink($school, $after, (bool) ($data['confirm_shrink'] ?? false));
            unset($after['confirm_shrink'], $after['owner_email'], $after['logo'], $after['remove_logo'], $after['remove_gallery'], $after['gallery_images'], $after['gallery_videos']);
            // Approving a school snapshots any still-null agreed rate
            // at the current platform default, so its terms stop
            // following live config changes from agreement creation.
            if (($after['status'] ?? null) === 'Approved') {
                $after['commission_percent'] = $school->commission_percent ?? (int) config('schools.commission_percent');
                $after['enrollment_fee_paisa'] = $school->enrollment_fee_paisa ?? (int) config('schools.enrollment_fee_paisa');
            }
            $before = $school->only(array_keys($after));
            $school->update($after);
            if ($owner && !$school->memberships()->where('role', 'Owner')->where('user_id', $owner->id)->exists()) {
                SchoolMembership::create(['driving_school_id' => $school->id, 'user_id' => $owner->id, 'role' => 'Owner']);
                $after['owner_id'] = $owner->id;
            }
            // Removals run before additions so the gallery cap counts the
            // items being kept, not the ones being replaced.
            SchoolMedia::removeGalleryItems($school, $data['remove_gallery'] ?? []);
            SchoolMedia::attachLogo($school, $request->file('logo'), (bool) ($data['remove_logo'] ?? false));
            SchoolMedia::attachGallery($school, $request->file('gallery_images', []), $request->file('gallery_videos', []));
            $this->audit($request, $school, 'school.updated', $before, $after);
        });

        return back()->with('success', __('School details updated.'));
    }

    public function proposeRates(Request $request, DrivingSchool $school)
    {
        // At least one rate is required; a blank field is left out of the
        // proposal and keeps the school's current agreed value on accept.
        $data = $request->validate([
            'commission_percent' => ['nullable', 'integer', 'between:0,100', 'required_without:enrollment_fee_paisa'],
            'enrollment_fee_paisa' => ['nullable', 'integer', 'min:0', 'required_without:commission_percent'],
        ]);
        $data = ['commission_percent' => isset($data['commission_percent']) ? (int) $data['commission_percent'] : null,
            'enrollment_fee_paisa' => isset($data['enrollment_fee_paisa']) ? (int) $data['enrollment_fee_paisa'] : null];
        DB::transaction(function () use ($request, $school, $data) {
            $school = DrivingSchool::whereKey($school->id)->lockForUpdate()->firstOrFail();
            // Rates are only proposed to an approved school that has an
            // owner to accept or decline them.
            if ($school->status !== 'Approved'
                || !$school->memberships()->where('role', 'Owner')
                    ->whereHas('user', fn ($q) => $q->where('is_active', true)->where('role', '!=', 'Admin'))->exists()) {
                throw ValidationException::withMessages(['commission_percent' => __('Rates can only be proposed to an approved school with an owner.')]);
            }
            // Re-proposing the identical pending rates changes nothing:
            // no duplicate notification to the school.
            if ($school->proposed_commission_percent === ($data['commission_percent'] ?? null)
                && $school->proposed_enrollment_fee_paisa === ($data['enrollment_fee_paisa'] ?? null)
                && ($school->proposed_commission_percent !== null || $school->proposed_enrollment_fee_paisa !== null)) {
                return;
            }
            $before = $school->only(['proposed_commission_percent', 'proposed_enrollment_fee_paisa']);
            $school->update([
                'proposed_commission_percent' => $data['commission_percent'] ?? null,
                'proposed_enrollment_fee_paisa' => $data['enrollment_fee_paisa'] ?? null,
                // A fresh proposal starts clean: any earlier decline is
                // resolved by the renegotiation, not left hanging.
                'rates_declined_at' => null,
                'rates_declined_reason' => null,
                'rates_declined_by' => null,
            ]);
            $this->audit($request, $school, 'school.rates-proposed', $before, $school->only(['proposed_commission_percent', 'proposed_enrollment_fee_paisa']));
            // The school must accept before anything changes; tell its
            // Owner and Managers the proposal is waiting in their centre.
            foreach ($school->memberships()->whereIn('role', ['Owner', 'Manager'])->pluck('user_id') as $userId) {
                \App\Services\SchoolNotifications::send($userId, 'The platform proposed new rates for '.$school->name.'. Review them in your school centre.');
            }
        });

        return back()->with('success', __('Rates proposed. The school must accept them before they apply.'));
    }

    // Two-step delete confirmation: a plain page, no JavaScript. The
    // native confirm() it replaces could not be answered by an automated
    // browser (auto-dismiss cancels the delete), so the delete form now
    // lives here and the edit page links here instead.
    public function confirmDelete(DrivingSchool $school)
    {
        return view('admin.schools.delete', compact('school'));
    }

    public function destroy(Request $request, DrivingSchool $school)
    {
        // Check and delete under one lock: several related tables cascade
        // on school delete, so a school with any related rows must be
        // refused before anything is removed.
        $blocking = DB::transaction(function () use ($request, $school) {
            $school = DrivingSchool::whereKey($school->id)->lockForUpdate()->firstOrFail();
            if ($label = $this->blockingRelation($school)) {
                return $label;
            }
            $before = $school->only(['name', 'status', 'address']);
            // Owner memberships go with the school (see blockingRelation):
            // record whose they were so the audit trail shows it.
            $ownerIds = $school->memberships()->where('role', 'Owner')->pluck('user_id')->all();
            if ($ownerIds !== []) {
                $before['owner_user_ids'] = $ownerIds;
            }
            $school->delete();
            $this->audit($request, $school, 'school.deleted', $before, []);
            return null;
        });
        if ($blocking !== null) {
            return back()->with('error', __('This school cannot be deleted because it still has :relation.', ['relation' => $blocking]));
        }

        return redirect()->route('admin.schools.index')->with('success', __('School deleted.'));
    }

    // First related record type that blocks deletion, or null when the
    // school is empty. Courses are checked before batches: a batch always
    // belongs to a course, so a school with batches is caught by the
    // courses check first and the batches check is belt-and-braces.
    //
    // Owner memberships alone do NOT block: deleting the school removes
    // them with it (school_memberships.driving_school_id cascades on
    // delete) while the user accounts themselves are untouched, and a
    // member's memberships at other schools survive. Any other member —
    // student, instructor, manager — still blocks, and the remaining
    // checks still run, so an owner-only school with vehicles, lessons,
    // bookings, payments, join requests, courses or batches is refused.
    private function blockingRelation(DrivingSchool $school): ?string
    {
        if ($school->memberships()->where('role', '!=', 'Owner')->exists()) {
            return __('members');
        }
        if (LessonVehicle::where('driving_school_id', $school->id)->exists()) {
            return __('vehicles');
        }
        if (DrivingLesson::whereHas('vehicle', fn ($q) => $q->where('driving_school_id', $school->id))->exists()) {
            return __('lessons');
        }
        if (LessonBooking::whereHas('lesson.vehicle', fn ($q) => $q->where('driving_school_id', $school->id))->exists()) {
            return __('lesson bookings');
        }
        if (SchoolLessonPayment::whereHas('booking.lesson.vehicle', fn ($q) => $q->where('driving_school_id', $school->id))->exists()) {
            return __('lesson payments');
        }
        if (SchoolJoinRequest::where('driving_school_id', $school->id)->exists()) {
            return __('join requests');
        }
        if (DB::table('school_courses')->where('driving_school_id', $school->id)->exists()) {
            return __('courses');
        }
        if (DB::table('school_batches')->join('school_courses', 'school_batches.school_course_id', '=', 'school_courses.id')->where('school_courses.driving_school_id', $school->id)->exists()) {
            return __('batches');
        }

        return null;
    }

    private function rules(): array
    {
        return ['name' => ['required', 'string', 'max:160'], 'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:255'],
            'latitude' => ['nullable', 'required_with:longitude', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'required_with:latitude', 'numeric', 'between:-180,180'],
            'booking_mode' => ['nullable', Rule::in(['practice', 'live'])],
            'package_14_price_rs' => ['nullable', 'numeric', 'min:0'],
            'package_30_price_rs' => ['nullable', 'numeric', 'min:0'],
            'class_seats' => ['nullable', 'integer', 'min:1', 'max:100'],
            'class_start_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):(00|30)$/'],
            'class_end_time' => ['nullable', 'regex:/^([01]\d|2[0-3]):(00|30)$/'],
            'class_breaks_text' => ['nullable', 'string', 'max:500'],
            'source_name' => ['nullable', 'string', 'max:160'],
            'source_url' => ['nullable', 'url:http,https', 'max:2048'],
            'last_verified_at' => ['nullable', 'date']];
    }

    // Package prices are entered in rupees and stored in paisa.
    private function convertPackagePrices(array $data): array
    {
        foreach ([14, 30] as $days) {
            $rs = $data["package_{$days}_price_rs"] ?? null;
            $data["package_{$days}_price_paisa"] = $rs === null || $rs === '' ? null : (int) round($rs * 100);
            unset($data["package_{$days}_price_rs"]);
        }
        return $this->convertClassWindow($data);
    }

    // Operating window: start/end times plus breaks entered as lines
    // like "13:00-14:00", stored as JSON. Blank means the defaults.
    private function convertClassWindow(array $data): array
    {
        $start = $data['class_start_time'] ?? null;
        $end = $data['class_end_time'] ?? null;
        // Validate against the effective window (blank means the
        // 06:00-19:00 defaults), so a lone 20:00 start or 05:00 end
        // cannot silently produce zero bookable slots.
        $effectiveStart = $start ?: '06:00';
        $effectiveEnd = $end ?: '19:00';
        if ($effectiveEnd <= $effectiveStart) {
            throw ValidationException::withMessages([
                'class_end_time' => __('Class end time must be after the start time.')]);
        }
        $breaks = [];
        foreach (preg_split('/\R/', trim($data['class_breaks_text'] ?? '')) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (!preg_match('/^([01]\d|2[0-3]):(00|30)-([01]\d|2[0-3]):(00|30)$/', $line)) {
                throw ValidationException::withMessages([
                    'class_breaks_text' => __('Enter each break as HH:MM-HH:MM on half-hour steps, one per line.')]);
            }
            [$breakStart, $breakEnd] = explode('-', $line);
            if ($breakEnd <= $breakStart) {
                throw ValidationException::withMessages([
                    'class_breaks_text' => __('Each break must end after it starts.')]);
            }
            if ($breakStart < $effectiveStart || $breakEnd > $effectiveEnd) {
                throw ValidationException::withMessages([
                    'class_breaks_text' => __('Breaks must be inside class hours.')]);
            }
            $breaks[] = ['start' => $breakStart, 'end' => $breakEnd];
        }
        usort($breaks, fn ($a, $b) => $a['start'] <=> $b['start']);
        for ($i = 1; $i < count($breaks); $i++) {
            if ($breaks[$i]['start'] < $breaks[$i - 1]['end']) {
                throw ValidationException::withMessages([
                    'class_breaks_text' => __('Breaks must not overlap.')]);
            }
        }
        // At least one 30-minute slot must remain bookable.
        $probe = new DrivingSchool(['class_start_time' => $start,
            'class_end_time' => $end, 'class_breaks' => $breaks]);
        $hasSlot = false;
        $toMinutes = fn (string $t) => (int) substr($t, 0, 2) * 60 + (int) substr($t, 3, 2);
        for ($m = $toMinutes($effectiveStart); $m + 30 <= $toMinutes($effectiveEnd); $m += 30) {
            if ($probe->sessionFitsWindow(sprintf('%02d:%02d', intdiv($m, 60), $m % 60), 30)) {
                $hasSlot = true;
                break;
            }
        }
        if (!$hasSlot) {
            throw ValidationException::withMessages([
                'class_breaks_text' => __('Class hours and breaks leave no bookable slot.')]);
        }
        $data['class_start_time'] = $start ?: null;
        $data['class_end_time'] = $end ?: null;
        $data['class_breaks'] = $breaks ?: null;
        unset($data['class_breaks_text']);
        return $data;
    }

    // Warn-and-confirm: shrinking seats/window/breaks or removing a
    // package price must not silently strand future package
    // appointments outside the new rules. First submit is refused
    // with the affected count; ticking confirm_shrink proceeds.
    private function guardShrink(DrivingSchool $school, array $after, bool $confirmed): void
    {
        $appointments = PackageAppointment::whereHas('package',
                fn ($q) => $q->where('driving_school_id', $school->id)->where('status', 'Active'))
            ->where('status', 'Booked')->where('starts_at', '>', now())->with('package:id,days')->get();
        if ($appointments->isEmpty()) return;
        $probe = new DrivingSchool([
            'class_start_time' => $after['class_start_time'] ?? null,
            'class_end_time' => $after['class_end_time'] ?? null,
            'class_breaks' => $after['class_breaks'] ?? null,
        ]);
        $affected = collect();
        foreach ($appointments as $appointment) {
            $local = $appointment->starts_at->copy()->timezone('Asia/Kathmandu');
            $minutes = (int) $appointment->starts_at->diffInMinutes($appointment->ends_at);
            if (!$probe->sessionFitsWindow($local->format('H:i'), $minutes)) {
                $affected->push($appointment->id);
            }
            // Removing a price while learners hold that package.
            $days = $appointment->package?->days;
            if ($days && $school->packagePricePaisa($days) !== null
                && ($after["package_{$days}_price_paisa"] ?? null) === null) {
                $affected->push($appointment->id);
            }
        }
        $seats = $after['class_seats'] ?? null;
        if ($seats !== null) {
            foreach ($appointments as $appointment) {
                $concurrent = $appointments->filter(fn ($other) =>
                    $other->starts_at->lt($appointment->ends_at)
                    && $other->ends_at->gt($appointment->starts_at))->count();
                if ($concurrent > $seats) $affected->push($appointment->id);
            }
        }
        $count = $affected->unique()->count();
        if ($count > 0 && !$confirmed) {
            throw ValidationException::withMessages(['confirm_shrink' => __(
                'This change leaves :count future package appointment(s) outside the new seats, class hours, breaks, or package prices. Tick the confirmation box and save again to apply it anyway.',
                ['count' => $count])]);
        }
    }

    private function audit(Request $request, DrivingSchool $school, string $event, array $before, array $after): void
    {
        AuditLog::create(['actor_id' => $request->user()->id, 'event' => $event,
            'subject_type' => DrivingSchool::class, 'subject_id' => $school->id, 'subject_label' => $school->name,
            'old_values' => $before, 'new_values' => $after]);
    }
}

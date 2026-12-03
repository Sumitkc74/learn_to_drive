<?php

namespace App\Http\Controllers\Learner;

use App\Http\Controllers\Controller;
use App\Models\{DrivingSchool, SchoolJoinRequest, SchoolMembership};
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

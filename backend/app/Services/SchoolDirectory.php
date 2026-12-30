<?php

namespace App\Services;

use App\Models\{DrivingLesson, DrivingSchool, LessonVehicle, SchoolMembership, User};
use Illuminate\Support\Facades\DB;

/**
 * School directory read models extracted from SchoolMapController
 * (Slice C refactor): instructors/vehicles per school for the list
 * and compare pages, and live upcoming-course counts per school.
 * Behaviour is unchanged; the controller keeps request handling,
 * package slot maths, and booking writes.
 */
class SchoolDirectory
{
    // Instructors and their cars for every school on the page, in two
    // queries total (the profile dialog shows them on the right).
    // Same rule as the detail page: active instructors of the school,
    // cars registered at the school and owned by one of them.
    public function staff(array $schoolIds, ?User $viewer = null): array
    {
        if ($schoolIds === []) {
            return [];
        }
        $schools = DrivingSchool::whereIn('id',$schoolIds)->withCount('partnerMemberships')->get()->keyBy('id');
        $visibleIds = collect($schoolIds)->filter(fn($id)=>isset($schools[$id]) && SampleSchoolData::canView($viewer,$schools[$id]))->all();
        $instructors = SchoolMembership::where('role', 'Instructor')
            ->whereIn('driving_school_id', $visibleIds)
            ->whereHas('user', fn ($u) => $u->where('is_active', true))
            ->with('user:id,name')->get()
            ->groupBy('driving_school_id')
            ->map(fn ($rows) => $rows->map->user->sortBy('name')->values());
        $vehicles = LessonVehicle::whereIn('driving_school_id', $visibleIds)
            ->orderBy('name')->get()->groupBy('driving_school_id');
        $staff = [];
        foreach ($schoolIds as $id) {
            $schoolInstructors = $instructors[$id] ?? collect();
            $ids = $schoolInstructors->pluck('id')->all();
            $staff[$id] = [
                'sample_data' => isset($schools[$id]) ? SampleSchoolData::payload($viewer,$schools[$id]) : [],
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
    public function upcomingCourseCounts(array $schoolIds, ?int $viewerId, ?User $viewer = null): array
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
                fn () => $this->upcomingCourseCountsLive($schoolIds, null, null));
        }

        return $this->upcomingCourseCountsLive($schoolIds, $viewerId, $viewer);
    }

    private function upcomingCourseCountsLive(array $schoolIds, ?int $viewerId, ?User $viewer = null): array
    {
        return SampleSchoolData::lessonVisibility(DrivingLesson::availableProvider(), $viewer)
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
}

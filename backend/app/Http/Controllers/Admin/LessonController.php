<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\DrivingLesson;
use App\Models\DrivingSchool;
use App\Models\LessonBooking;
use App\Services\LessonCancellation;
use App\Support\AdminTable;
use App\Support\DemoPrivacy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class LessonController extends Controller
{
    public function lessons(Request $request)
    {
        $schools = DrivingSchool::publicListing()->orderBy('name')->pluck('name', 'id');
        $lessons = AdminTable::paginate(
            DrivingLesson::with(['vehicle.school', 'vehicle.instructor', 'bookings' => fn ($q) => $q->where('status', 'Booked')->with('learner:id,name,email')])->withCount('bookings'),
            $request,
            ['meeting_point'],
            ['id', 'starts_at', 'ends_at', 'price_npr', 'created_at'],
            [
                'school' => [
                    'allowed' => $schools->keys()->map(fn ($id) => (string) $id)->all(),
                    'apply' => fn ($query, $value) => $query->whereHas('vehicle', fn ($v) => $v->where('driving_school_id', (int) $value)),
                ],
                'status' => [
                    'allowed' => ['scheduled', 'cancelled'],
                    'apply' => fn ($query, $value) => $query->where('cancelled', $value === 'cancelled'),
                ],
            ]
        );

        if (DemoPrivacy::isDemoAdmin()) {
            foreach ($lessons->items() as $lesson) {
                DemoPrivacy::maskUser($lesson->vehicle?->instructor);
                foreach ($lesson->bookings as $booking) {
                    DemoPrivacy::maskUser($booking->learner);
                }
            }
        }

        return view('admin.lessons.index', compact('lessons', 'schools'));
    }

    // Same cancellation the instructor action runs (bookings, refund
    // state, waitlist, notifications), for lessons an admin must remove
    // when the instructor cannot.
    public function cancel(Request $request, int $lesson)
    {
        $cancelled = DB::transaction(function () use ($request, $lesson) {
            $slot = DrivingLesson::with('vehicle.school')->lockForUpdate()->findOrFail($lesson);
            if (! LessonCancellation::cancel($slot, 'admin')) {
                return false;
            }
            AuditLog::create(['actor_id' => $request->user()->id, 'event' => 'lesson.cancelled',
                'subject_type' => DrivingLesson::class, 'subject_id' => $slot->id,
                'subject_label' => $slot->vehicle?->school?->name,
                'old_values' => ['cancelled' => false], 'new_values' => ['cancelled' => true]]);

            return true;
        });

        return back()->with('success', $cancelled
            ? __('Lesson cancelled. Affected bookings are marked cancelled.')
            : __('This lesson is already cancelled.'));
    }

    public function bookings(Request $request)
    {
        $schools = DrivingSchool::publicListing()->orderBy('name')->pluck('name', 'id');
        $bookings = AdminTable::paginate(
            LessonBooking::with(['lesson.vehicle.school', 'lesson.vehicle.instructor', 'learner:id,name,email', 'payment']),
            $request,
            ['status'],
            ['id', 'created_at'],
            [
                'school' => [
                    'allowed' => $schools->keys()->map(fn ($id) => (string) $id)->all(),
                    'apply' => fn ($query, $value) => $query->whereHas('lesson.vehicle', fn ($v) => $v->where('driving_school_id', (int) $value)),
                ],
                'status' => ['allowed' => ['Booked', 'Cancelled', 'Completed']],
            ]
        );

        if (DemoPrivacy::isDemoAdmin()) {
            foreach ($bookings->items() as $booking) {
                DemoPrivacy::maskUser($booking->learner);
                DemoPrivacy::maskUser($booking->lesson?->vehicle?->instructor);
            }
        }

        return view('admin.lessons.bookings', compact('bookings', 'schools'));
    }
}

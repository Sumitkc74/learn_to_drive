<?php
namespace App\Http\Controllers\Learner;

use App\Models\TrafficSign;
use App\Services\{SpacedReview, StudyPlan};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** Due review queue (spaced repetition) and the guided study plan. */
class ReviewController extends \App\Http\Controllers\Controller
{
    public function index(Request $request, SpacedReview $review, StudyPlan $plan)
    {
        $due = $review->due($request->user()->id);
        $summary = $review->summary($request->user()->id);
        return view('learner.review', [
            'due' => $due,
            'summary' => $summary,
            'plan' => $plan->forUser($request->user(), $summary['due']),
        ]);
    }

    public function markSign(Request $request, int $sign, SpacedReview $review)
    {
        $data = $request->validate(['state' => ['required', 'in:known,learning']]);
        TrafficSign::findOrFail($sign);
        $item = $review->markSign($request->user()->id, $sign, $data['state']);
        if ($request->expectsJson()) {
            return response()->json(['state' => $data['state'], 'due_at' => $item?->due_at?->toIso8601String()]);
        }
        return back()->with('success', $data['state'] === 'learning'
            ? __('Saved. This sign will come back tomorrow.')
            : __('Well done. This sign will come back in a few days.'));
    }

    /** One-time import of browser-only flashcard marks after sign-in. */
    public function importSigns(Request $request, SpacedReview $review)
    {
        $data = $request->validate([
            'marks' => ['required', 'array', 'max:200'],
            'marks.*.id' => ['required', 'integer'],
            'marks.*.state' => ['required', 'in:known,learning'],
            'marks.*.due' => ['nullable', 'numeric'],
        ]);
        return response()->json(['imported' => $review->importSigns($request->user()->id, $data['marks'])]);
    }

    public function savePlan(Request $request)
    {
        $today = CarbonImmutable::now('Asia/Kathmandu')->toDateString();
        $data = $request->validate([
            'licence_category' => ['nullable', 'in:A/K,B'],
            'exam_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today,
                'before_or_equal:'.CarbonImmutable::now('Asia/Kathmandu')->addYears(2)->toDateString()],
        ], [
            'exam_date.after_or_equal' => __('Choose your exam date or a later date.'),
        ]);
        $request->user()->forceFill([
            'licence_category' => $data['licence_category'] ?? null,
            'exam_date' => $data['exam_date'] ?? null,
        ])->save();
        return redirect()->route('learn.review')->with('success', __('Your study plan is saved.'));
    }
}

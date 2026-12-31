<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DrivingLesson;
use App\Models\DrivingSchool;
use App\Models\ExamInformation;
use App\Models\ExamPaper;
use App\Models\LessonBooking;
use App\Models\Notice;
use App\Models\Question;
use App\Models\TrafficSign;
use App\Models\Tutorial;
use App\Models\User;
use App\Models\VisionTest;
use App\Support\DemoPrivacy;
use Illuminate\Http\Request;

class SearchController extends Controller
{
    public function index(Request $request)
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $search = trim($validated['q'] ?? '');
        $sections = [];
        if ($search !== '') {
            $demoAdmin = DemoPrivacy::isDemoAdmin();
            // Demo admin search is scoped to the visitor's own copy
            // for people/schools/lessons/bookings (synthetic demo
            // names only; email/phone are never searchable), while
            // shared public content sections stay searchable.
            $visitorUsers = fn ($q) => $q->whereIn('id', DemoPrivacy::visitorUserIds());
            $visitorSchools = fn ($q) => $q->whereIn('id', DemoPrivacy::visitorSchools()->select('driving_schools.id'));
            $visitorLessons = fn ($q) => $q->whereHas('vehicle', fn ($v) => $v->whereIn('driving_school_id', DemoPrivacy::visitorSchools()->select('driving_schools.id')));
            $visitorBookings = fn ($q) => $q->whereIn('learner_id', DemoPrivacy::visitorUserIds());
            foreach ([
                ['Users', User::class, 'allUser', 'name', $demoAdmin ? ['name'] : ['name', 'email', 'phoneNumber'], $demoAdmin ? $visitorUsers : null],
                ['Questions', Question::class, 'allQuestion', 'question', ['question', 'option1', 'option2', 'option3', 'option4', 'category', 'explanation'], null],
                ['Notices', Notice::class, 'allNotice', 'title', ['title', 'nepaliTitle', 'description', 'nepaliDescription'], null],
                ['Traffic Signs', TrafficSign::class, 'allTrafficSign', 'name', ['name', 'nepaliSignName', 'description'], null],
                ['Vision Tests', VisionTest::class, 'allVisionTest', 'testNumber', ['testNumber'], null],
                ['Question Banks', ExamPaper::class, 'allExamPaper', 'name', ['name', 'description'], null],
                ['Exam Information', ExamInformation::class, 'allExamInformation', 'name', ['name', 'description'], null],
                ['Tutorials', Tutorial::class, 'allTutorial', 'title', ['title', 'description', 'videoLink'], null],
                ['Driving Schools', DrivingSchool::class, 'admin.schools.index', 'name', $demoAdmin ? ['name', 'address'] : ['name', 'address', 'email', 'phone'], $demoAdmin ? $visitorSchools : null],
                ['Lessons', DrivingLesson::class, 'admin.lessons.index', 'meeting_point', ['meeting_point'], $demoAdmin ? $visitorLessons : null],
                ['Lesson bookings', LessonBooking::class, 'admin.lesson-bookings.index', 'id', ['status'], $demoAdmin ? $visitorBookings : null],
            ] as [$title, $model, $route, $label, $columns, $scope]) {
                $like = \App\Support\SearchLike::operator($model::query());
                // pattern() escapes the term's own %/_/\ so they match
                // literally; the explicit ESCAPE clause is required on
                // SQLite, whose LIKE has no default escape character
                // (PostgreSQL defaults to backslash, same value here).
                // The escape character is bound, not inlined, because a
                // literal '\' is not portable across drivers' quoting.
                $pattern = \App\Support\SearchLike::pattern($search);
                $query = $model::query()->when($scope, $scope)->where(function ($builder) use ($columns, $pattern, $like) {
                    $grammar = $builder->getQuery()->getGrammar();
                    foreach ($columns as $column) {
                        $builder->orWhereRaw($grammar->wrap($column).' '.$like.' ? ESCAPE ?', [$pattern, '\\']);
                    }
                });
                // One query per section: window count rides with the
                // 5 shown rows instead of a separate COUNT scan.
                $rows = $query->orderByDesc('id')->limit(5)
                    ->get(['id', $label, \Illuminate\Support\Facades\DB::raw('COUNT(*) OVER () AS total_count')]);
                $count = (int) ($rows->first()?->total_count ?? 0);
                $sectionMatches = str_contains(mb_strtolower($title), mb_strtolower($search));
                if ($count || $sectionMatches) {
                    $sections[] = [
                        'title' => $title,
                        'url' => route($route, $sectionMatches ? [] : ['search' => $search]),
                        'count' => $count,
                        'items' => $rows->map(fn ($record) => [
                            'label' => (string) $record->{$label},
                            'url' => route($route, ['search' => $search]),
                        ]),
                    ];
                }
            }
        }

        return view('admin.search', compact('search', 'sections'));
    }
}

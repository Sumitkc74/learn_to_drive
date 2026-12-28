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
            foreach ([
                // Demo admin: no user search at all (labels are names
                // and searching email/phone would confirm who exists).
                ...($demoAdmin ? [] : [['Users', User::class, 'allUser', 'name', ['name', 'email', 'phoneNumber']]]),
                ['Questions', Question::class, 'allQuestion', 'question', ['question', 'option1', 'option2', 'option3', 'option4', 'category', 'explanation']],
                ['Notices', Notice::class, 'allNotice', 'title', ['title', 'nepaliTitle', 'description', 'nepaliDescription']],
                ['Traffic Signs', TrafficSign::class, 'allTrafficSign', 'name', ['name', 'nepaliSignName', 'description']],
                ['Vision Tests', VisionTest::class, 'allVisionTest', 'testNumber', ['testNumber']],
                ['Question Banks', ExamPaper::class, 'allExamPaper', 'name', ['name', 'description']],
                ['Exam Information', ExamInformation::class, 'allExamInformation', 'name', ['name', 'description']],
                ['Tutorials', Tutorial::class, 'allTutorial', 'title', ['title', 'description', 'videoLink']],
                ['Driving Schools', DrivingSchool::class, 'admin.schools.index', 'name', ['name', 'address', 'email', 'phone']],
                ['Lessons', DrivingLesson::class, 'admin.lessons.index', 'meeting_point', ['meeting_point']],
                ['Lesson bookings', LessonBooking::class, 'admin.lesson-bookings.index', 'id', ['status']],
            ] as [$title, $model, $route, $label, $columns]) {
                $like = \App\Support\SearchLike::operator($model::query());
                $query = $model::query()->where(function ($builder) use ($columns, $search, $like) {
                    foreach ($columns as $column) {
                        $builder->orWhere($column, $like, '%'.$search.'%');
                    }
                });
                $count = $query->count();
                $sectionMatches = str_contains(mb_strtolower($title), mb_strtolower($search));
                if ($count || $sectionMatches) {
                    $sections[] = [
                        'title' => $title,
                        'url' => route($route, $sectionMatches ? [] : ['search' => $search]),
                        'count' => $count,
                        'items' => $query->orderByDesc('id')->limit(5)->get(['id', $label])->map(fn ($record) => [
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

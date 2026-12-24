<?php
namespace App\Http\Controllers\Learner;
use App\Models\{LearnerPracticeAttempt, Question, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Hash};
use Illuminate\Support\Str;
/** One-click isolated demo accounts for reviewers. Every click creates a
 *  fresh throwaway user (never a shared account), so reviewers cannot
 *  see or affect each other or real users. Demo admins are read-only
 *  (DemoReadOnly middleware). Old demo users are pruned daily. */
class DemoLoginController extends \App\Http\Controllers\Controller {
    public function student(Request $request) {
        $user = $this->createDemo('PremiumUser', 'Demo Student');
        $this->seedProgress($user);
        Auth::login($user);
        $request->session()->regenerate();
        return redirect()->route('learn.account')->with('status', __('You are exploring a demo student account. Nothing here affects real users.'));
    }
    public function admin(Request $request) {
        $user = $this->createDemo('Admin', 'Demo Admin');
        Auth::login($user);
        $request->session()->regenerate();
        return redirect()->route('adminDashboard');
    }
    private function createDemo(string $role, string $name): User {
        return User::create([
            'name' => $name,
            'email' => 'demo-'.Str::lower(Str::random(16)).'@demo.learntodrive.invalid',
            'password' => Hash::make(Str::random(48)),
            'role' => $role,
            'is_demo' => true,
            'is_active' => true,
            'profileImage' => '',
            'phoneNumber' => '',
            'email_verified_at' => now(),
        ]);
    }
    private function seedProgress(User $user): void {
        $questions = Question::where('status', 'Published')->inRandomOrder()->limit(15)->get();
        foreach ($questions->chunk(5) as $index => $chunk) {
            $snapshot = $chunk->map(fn ($q) => [
                'id' => $q->id, 'text' => $q->question,
                'options' => ['A' => $q->option1, 'B' => $q->option2, 'C' => $q->option3, 'D' => $q->option4],
                'correct' => $q->correctOption, 'explanation' => $q->explanation,
            ])->values()->all();
            $answers = $chunk->mapWithKeys(fn ($q, $i) => [$q->id => $i === 0 ? ($q->correctOption === 'A' ? 'B' : 'A') : $q->correctOption])->all();
            LearnerPracticeAttempt::create([
                'user_id' => $user->id, 'mode' => 'practice',
                'questions' => $snapshot, 'answers' => $answers,
                'score' => max(0, $chunk->count() - 1),
                'created_at' => now()->subDays(2 - $index), 'expires_at' => now()->subDays(2 - $index)->addHour(),
                'completed_at' => now()->subDays(2 - $index)->addMinutes(10),
            ]);
        }
    }
}

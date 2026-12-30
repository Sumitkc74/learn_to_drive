<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\{User,Question,LearnerPracticeAttempt};
use App\Services\{QuestionExplanationDisplay,LearnerProgress};

class LearnerFreeRevisionReadinessTest extends TestCase {
    use RefreshDatabase;
    private function official(array $over=[]){
        return Question::create(array_merge([
            'question'=>'What does this traffic sign indicate?',
            'option1'=>'Stop','option2'=>'Go','option3'=>'Park','option4'=>'Turn',
            'correctOption'=>'A','category'=>'Traffic Signals','difficulty'=>'Medium','status'=>'Published',
            'explanation'=>'From the Department of Transport Management 2082-83 question collection for Category B.',
            'source'=>'dotm-2082-83','licence_category'=>'B','source_number'=>401,'source_page'=>52,
        ],$over));
    }
    private function attempt(User $user,Question $q,string $answer,string $mode='practice'){
        // Hash must match PracticeRevision's content hash so the
        // question counts as a current mistake.
        $hash=hash('sha256',json_encode($q->only(['question','option1','option2','option3','option4','correctOption','explanation'])));
        return LearnerPracticeAttempt::create(['user_id'=>$user->id,'mode'=>$mode,'completed_at'=>now(),'expires_at'=>now()->addHour(),
            'score'=>$answer===$q->correctOption?1:0,
            'questions'=>[['id'=>$q->id,'hash'=>$hash,'text'=>$q->question,
                'options'=>['A'=>$q->option1,'B'=>$q->option2,'C'=>$q->option3,'D'=>$q->option4],
                'correct'=>$q->correctOption,'category'=>$q->category,'licence_category'=>$q->licence_category,
                'explanation'=>$q->explanation,'source'=>$q->source,'source_number'=>$q->source_number,'source_page'=>$q->source_page,'image_url'=>null]],
            'answers'=>[$q->id=>$answer]]);
    }

    public function test_fallback_explanation_derives_only_from_answer_and_source(): void {
        $display=app(QuestionExplanationDisplay::class);
        $sign=$display->forQuestion($this->official());
        $this->assertTrue($sign['is_fallback']);
        $this->assertSame('This sign means “Stop”. Source: DoTM 2082-83 question collection, Category B, question 401 (page 52).',$sign['text']);

        $combined=$display->forQuestion($this->official(['question'=>'What should not be done while driving?',
            'option1'=>'Phone','option2'=>'Smoke','option3'=>'Speed','option4'=>'All of the above','correctOption'=>'D','source_number'=>1]));
        $this->assertStringStartsWith('Every option covered by “All of the above” applies here',$combined['text']);

        $avoid=$display->forQuestion($this->official(['question'=>'In what condition is overtaking not allowed?',
            'option1'=>'On bridges, bends and dark places','correctOption'=>'A','source_number'=>45]));
        $this->assertStringContainsString('Remember the answer to avoid: “On bridges, bends and dark places”.',$avoid['text']);

        $plain=$display->forQuestion($this->official(['question'=>'Which gear is used to start moving?',
            'option1'=>'First gear','correctOption'=>'A','source_number'=>9]));
        $this->assertStringStartsWith('The correct answer is “First gear”.',$plain['text']);

        // A real stored reason is shown unchanged, never replaced.
        $stored=$display->forQuestion($this->official(['explanation'=>'Nepal is a left-hand traffic country.','source'=>null,'licence_category'=>null]));
        $this->assertFalse($stored['is_fallback']);
        $this->assertSame('Nepal is a left-hand traffic country.',$stored['text']);

        // Nepali UI gets the Nepali template around the quoted answer.
        app()->setLocale('ne');
        $this->assertStringStartsWith('यो चिन्हको अर्थ हो: “Stop”।',$display->forQuestion($this->official())['text']);
    }

    public function test_free_sample_and_results_show_fallback_explanation(): void {
        // Plain official question: the sign wording needs a diagram to
        // be servable as a sample.
        $q=$this->official(['question'=>'Which gear is used to start moving?','option1'=>'First gear','source_number'=>9,'source_page'=>5]);
        $this->get(route('learn.practice'))->assertOk()
            ->assertSee('The correct answer is “First gear”. Remember this exact answer for the exam. Source: DoTM 2082-83 question collection, Category B, question 9 (page 5).');
        $user=User::factory()->create(['is_active'=>true]);
        $attempt=$this->attempt($user,$q,'B');
        $this->actingAs($user)->get(route('learn.practice.attempt',$attempt))->assertOk()
            ->assertSee('The correct answer is “First gear”.')
            ->assertSee('Retry what I missed');
    }

    public function test_free_account_can_retry_mistakes_but_not_personalized_set(): void {
        $user=User::factory()->create(['is_active'=>true]);
        $q=$this->official(['question'=>'Which gear is used to start moving?','option1'=>'First gear']);
        $this->attempt($user,$q,'B');
        $this->actingAs($user)->get(route('learn.revision'))->assertOk()
            ->assertSee('Which gear is used to start moving?')
            ->assertSee('Retry this topic')
            ->assertDontSee('Explain with Gemini');
        $this->post(route('learn.practice.start'),['mode'=>'revision','count'=>5])->assertRedirect();
        $retry=LearnerPracticeAttempt::latest('id')->firstOrFail();
        $this->assertSame('revision',$retry->mode);
        $this->assertSame([$q->id],array_column($retry->questions,'id'));
        $this->post(route('learn.practice.start'),['mode'=>'personalized','count'=>5])->assertForbidden();
        // API revision list is free too, with the fallback explanation.
        $this->getJson('/api/learner/revision')->assertOk()
            ->assertJsonPath('data.0.explanation_is_fallback',true)
            ->assertJsonPath('data.0.id',$q->id);
    }

    public function test_readiness_reports_topic_scores_and_recent_mocks_without_a_promise(): void {
        $user=User::factory()->create(['is_active'=>true]);
        $signs=$this->official();
        $rules=$this->official(['question'=>'Which side must you drive on?','option1'=>'Left','category'=>'Vehicle Acts and Rules','source_number'=>2]);
        $this->attempt($user,$signs,'B');            // Traffic Signals 0%
        $this->attempt($user,$rules,'A');            // Rules 100%
        // Three mocks of 1 question: pass, fail, pass (60% mark).
        $this->attempt($user,$rules,'A','mock');
        $this->attempt($user,$rules,'B','mock');
        $this->attempt($user,$rules,'A','mock');
        $progress=app(LearnerProgress::class)->forUser($user->id);
        $this->assertSame(['passed'=>2,'considered'=>3],array_intersect_key($progress['recentMocks'],array_flip(['passed','considered'])));
        $this->assertSame('Traffic Signals',$progress['topicScores'][0]['topic']);
        $this->assertSame(0,$progress['topicScores'][0]['percent']);
        $this->actingAs($user)->get(route('learn.account'))->assertOk()
            ->assertSee('2 of last 3 mocks passed (pass mark 60%).')
            ->assertSee('Topic scores (weakest first)')
            ->assertSee('It does not promise your exam result.');
    }
}

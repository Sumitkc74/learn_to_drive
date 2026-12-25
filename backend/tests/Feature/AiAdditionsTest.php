<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use App\Models\{User,Question,LearnerPracticeAttempt,QuestionExplanation};
use App\Services\{PracticeRevision,ChatEvaluator};
class AiAdditionsTest extends TestCase {
    use RefreshDatabase;
    private function question(array $over=[]){return Question::create(array_merge(['question'=>'Sample question','option1'=>'One','option2'=>'Two','option3'=>'Three','option4'=>'Four','correctOption'=>'A','explanation'=>null,'status'=>'Published','category'=>'General','difficulty'=>'Easy'],$over));}
    private function attempt(User $user,Question $q,string $answer){
        return LearnerPracticeAttempt::create(['user_id'=>$user->id,'mode'=>'practice','completed_at'=>now(),'expires_at'=>now()->addHour(),'score'=>$answer==='A'?1:0,
            'questions'=>[['id'=>$q->id,'hash'=>'x','text'=>$q->question,'options'=>['A'=>'One','B'=>'Two','C'=>'Three','D'=>'Four'],'correct'=>'A','explanation'=>$q->explanation,'image_url'=>null]],
            'answers'=>[$q->id=>$answer]]);
    }
    public function test_explain_uses_stored_explanation_without_ai_or_premium(): void {
        $user=User::factory()->create(['is_active'=>true]);
        $q=$this->question(['explanation'=>'Stored why']);
        $attempt=$this->attempt($user,$q,'B');
        $this->actingAs($user)->postJson(route('learn.practice.explain',$attempt),['question_id'=>$q->id])
            ->assertOk()->assertJson(['explanation'=>'Stored why','source'=>'stored']);
    }
    public function test_explain_ai_is_premium_only_and_cached(): void {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        Http::fake(['*'=>Http::response(['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>'Two is wrong because One is correct.']]]]]])]);
        $q=$this->question();
        $free=User::factory()->create(['is_active'=>true]);
        $this->actingAs($free)->postJson(route('learn.practice.explain',$this->attempt($free,$q,'B')),['question_id'=>$q->id])->assertForbidden();
        $premium=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $attempt=$this->attempt($premium,$q,'B');
        $this->actingAs($premium)->postJson(route('learn.practice.explain',$attempt),['question_id'=>$q->id])
            ->assertOk()->assertJsonPath('source','ai');
        $this->postJson(route('learn.practice.explain',$attempt),['question_id'=>$q->id])
            ->assertOk()->assertJsonPath('source','cache');
        $this->assertSame(1,QuestionExplanation::count());
        Http::assertSentCount(1);
    }
    public function test_weak_topics_ranked_by_wrong_count_then_miss_rate(): void {
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        foreach(range(1,3) as $i){$q=$this->question(['question'=>"Signs $i",'category'=>'Traffic Signals']);$this->attempt($user,$q,'B');}
        foreach(range(1,2) as $i){$q=$this->question(['question'=>"Rules $i",'category'=>'Acts/Rules']);$this->attempt($user,$q,'B');}
        $q=$this->question(['question'=>'Rules right','category'=>'Acts/Rules']);$this->attempt($user,$q,'A');
        $topics=app(PracticeRevision::class)->weakTopics($user->id);
        $this->assertSame('Traffic Signals',$topics[0]['topic']);
        $this->assertSame(3,$topics[0]['wrong']);$this->assertSame(100,$topics[0]['miss_rate']);
        $this->assertSame('Acts/Rules',$topics[1]['topic']);$this->assertSame(67,$topics[1]['miss_rate']);
        $this->actingAs($user)->get(route('learn.practice'))->assertOk()->assertSee('Your weakest topics')->assertSee('Traffic Signals');
    }
    public function test_chat_evaluation_stub_harness(): void {
        $report=app(ChatEvaluator::class)->run(false);
        $this->assertSame(40,$report['total']);
        $this->assertSame(40,$report['passed']);
        $this->assertSame(8,$report['refusals_correct']);
        $this->artisan('chat:evaluate')->assertExitCode(0);
    }
    public function test_chat_evaluation_real_without_key_fails_and_writes_no_report(): void {
        config(['pdf-translation.gemini_key'=>null,'filesystems.disks.learning-content.bucket'=>null]);
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->artisan('chat:evaluate',['--real'=>true])->assertExitCode(1);
        \Illuminate\Support\Facades\Storage::disk('local')->assertMissing('chat-evaluation/report.json');
    }
    public function test_chat_evaluation_limit_is_capped_and_covers_refusals(): void {
        $report=app(ChatEvaluator::class)->run(false,10);
        $this->assertSame(10,$report['total']);
        $this->assertSame(40,$report['dataset_total']);
        $this->assertSame(4,$report['refusals_total']);
        $this->artisan('chat:evaluate',['--limit'=>41])->assertExitCode(1);
        $this->artisan('chat:evaluate',['--limit'=>0])->assertExitCode(1);
    }
}

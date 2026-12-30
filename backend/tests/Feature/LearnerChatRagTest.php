<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Http\Client\ConnectionException;
use App\Models\{User,DrivingLesson,DrivingSchool,LessonVehicle,PremiumChatTurn,Question,SchoolMembership};
use App\Services\LearnerChat;
class LearnerChatRagTest extends TestCase {
    use RefreshDatabase;
    private function schoolWithLesson(string $name,int $price,string $transmission='Manual'): DrivingSchool
    {
        $teacher=User::factory()->create(['is_active'=>true]);
        $school=DrivingSchool::create(['name'=>$name,'status'=>'Approved']);
        SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$teacher->id,'role'=>'Instructor']);
        $car=LessonVehicle::create(['driving_school_id'=>$school->id,'instructor_id'=>$teacher->id,
            'name'=>'Test Car','registration'=>'TEST-'.$teacher->id,'transmission'=>$transmission]);
        DrivingLesson::create(['lesson_vehicle_id'=>$car->id,
            'starts_at'=>now()->addDays(2)->setTime(9,0),'ends_at'=>now()->addDays(2)->setTime(10,0),
            'price_npr'=>$price,'meeting_point'=>$name.', Kathmandu','cancelled'=>false]);
        return $school;
    }
    public function test_fee_question_carries_school_and_lesson_prices_to_gemini(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        Http::fake(['*'=>Http::response(['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>'Nepal Driving Center has the lowest lesson price.']]]]]])]);
        $this->schoolWithLesson('Nepal Driving Center',1000);
        $this->schoolWithLesson('Bagmati Driving Center',1500,'Automatic');
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user);
        $this->post(route('learn.premium.message'),['message'=>'which driving school has the best affordable fee?'])->assertRedirect();
        $this->get(route('learn.premium.chat'))->assertOk()->assertSee('Nepal Driving Center has the lowest lesson price.');
        Http::assertSent(function($request){
            $instruction=$request['systemInstruction']['parts'][0]['text'];
            return str_contains($instruction,'Nepal Driving Center')
                && str_contains($instruction,'1000')
                && str_contains($instruction,'Bagmati Driving Center')
                && str_contains($instruction,'1500')
                && str_contains($instruction,'driving-lesson');
        });
    }
    private function question(): void
    {
        Question::create(['question'=>'A sample study question','option1'=>'One','option2'=>'Two','option3'=>'Three','option4'=>'Four','correctOption'=>'A','explanation'=>'Explanation to study','status'=>'Published','category'=>'General','difficulty'=>'Easy']);
    }
    public function test_learner_prompt_has_role_boundary_and_no_user_totals(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key','payments.amount_paisa'=>50000,'payments.lifetime'=>true]);
        Http::fake(['*'=>Http::response(['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>'That information is only available to admins.']]]]]])]);
        $this->schoolWithLesson('Nepal Driving Center',1000);
        $this->question();
        $this->question();
        User::factory()->count(2)->create(['is_active'=>true]);
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user);
        $this->post(route('learn.premium.message'),['message'=>'how many users are there in total?'])->assertRedirect();
        Http::assertSent(function($request){
            $instruction=$request['systemInstruction']['parts'][0]['text'];
            return str_contains($instruction,'only available to admins')
                && str_contains($instruction,'Premium costs Rs 500')
                && str_contains($instruction,'2 published questions')
                && str_contains($instruction,'1 approved driving schools')
                && !str_contains($instruction,'"users":{"total"');
        });
    }
    public function test_learner_prompt_omits_price_when_unconfigured(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key','payments.amount_paisa'=>0]);
        Http::fake(['*'=>Http::response(['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>'See the Premium page for the current price.']]]]]])]);
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user);
        $this->post(route('learn.premium.message'),['message'=>'how much is Premium?'])->assertRedirect();
        Http::assertSent(fn($request)=>!str_contains($request['systemInstruction']['parts'][0]['text'],'Premium costs Rs'));
    }
    public function test_gemini_failure_reason_is_in_the_exception(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        Http::fake(['*'=>Http::response(['error'=>['status'=>'RESOURCE_EXHAUSTED']],429)]);
        try {
            app(LearnerChat::class)->answer('hello',collect(),collect());
            $this->fail('Expected a RuntimeException.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('429',$e->getMessage());
        }
    }
    public function test_failed_chat_turn_is_reported_to_the_log(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        Http::fake(['*'=>Http::response([],503)]);
        Log::spy();
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user);
        $this->post(route('learn.premium.message'),['message'=>'Explain a concept'])->assertSessionHas('error');
        $this->assertSame(1,PremiumChatTurn::where('status','Failed')->count());
        Log::shouldHaveReceived('error');
    }
    public function test_failed_chat_turn_stores_the_reason(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        Http::fake(['*'=>Http::response([],503)]);
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user);
        $this->post(route('learn.premium.message'),['message'=>'Explain a concept'])->assertSessionHas('error');
        $turn=PremiumChatTurn::where('status','Failed')->firstOrFail();
        $this->assertStringContainsString('The AI provider was unavailable (HTTP 503)',$turn->error);
    }
    public function test_admin_dashboard_shows_failed_chat_reason(): void
    {
        $admin=User::factory()->create(['is_active'=>true,'role'=>'Admin']);
        $learner=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser','name'=>'Test Learner']);
        PremiumChatTurn::create(['user_id'=>$learner->id,'message'=>'which driving school has the best affordable fee?','status'=>'Failed','error'=>'Chat unavailable (HTTP 503, finishReason , blockReason )']);
        $this->actingAs($admin)->get(route('adminDashboard'))->assertOk()
            ->assertSee('Failed Study Chats')
            ->assertSee('Test Learner')
            ->assertSee('The AI provider was unavailable (HTTP 503)');
    }
    public function test_timeout_then_success_retries_once(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        $calls=0;
        Http::fake(function()use(&$calls){
            $calls++;
            if($calls===1)throw new ConnectionException('cURL error 28: Operation timed out after 60002 milliseconds with 0 bytes received');
            return Http::response(['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>'Nepal Driving Center is the cheapest.']]]]]]);
        });
        $answer=app(LearnerChat::class)->answer('hello',collect(),collect());
        $this->assertSame('Nepal Driving Center is the cheapest.',$answer);
        // The thrown first call is not recorded by the fake, so count the
        // stub invocations themselves, not the recorded requests.
        $this->assertSame(2,$calls);
    }
    public function test_server_error_then_success_retries_once(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        $calls=0;
        Http::fake(function()use(&$calls){
            $calls++;
            if($calls===1)return Http::response([],503);
            return Http::response(['candidates'=>[['finishReason'=>'STOP','content'=>['parts'=>[['text'=>'Nepal Driving Center is the cheapest.']]]]]]);
        });
        $answer=app(LearnerChat::class)->answer('hello',collect(),collect());
        $this->assertSame('Nepal Driving Center is the cheapest.',$answer);
        Http::assertSentCount(2);
    }
    public function test_both_attempts_failing_records_retry_in_the_reason(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        Http::fake(['*'=>Http::response([],503)]);
        $user=User::factory()->create(['is_active'=>true,'role'=>'PremiumUser']);
        $this->actingAs($user);
        $this->post(route('learn.premium.message'),['message'=>'Explain a concept'])->assertSessionHas('error');
        $turn=PremiumChatTurn::where('status','Failed')->firstOrFail();
        $this->assertStringContainsString('The AI provider was unavailable (HTTP 503)',$turn->error);
        $this->assertStringContainsString('after 1 retry',$turn->error);
        Http::assertSentCount(2);
    }
}

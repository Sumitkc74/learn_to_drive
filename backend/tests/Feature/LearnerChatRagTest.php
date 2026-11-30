<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Models\{User,DrivingLesson,DrivingSchool,LessonVehicle,PremiumChatTurn,SchoolMembership};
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
}

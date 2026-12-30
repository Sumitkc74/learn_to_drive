<?php
namespace Tests\Feature;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use App\Models\{DrivingLesson,DrivingSchool,LessonVehicle,Question,SchoolMembership,User};
use App\Services\LearnerChat;

/**
 * Nepali consistency, greeting-only non-answers, abstention wording and
 * citation repair in LearnerChat (v2 rubric follow-up). All Gemini
 * replies are faked; no real calls or quota.
 */
class LearnerChatLanguageCitationTest extends TestCase {
    use RefreshDatabase;

    /** Fake Gemini replies in order; the last one repeats. Returns the
     *  recorded requests by reference for prompt assertions. */
    private function fakeAnswers(array $texts,&$requests=null): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        $requests=[];
        $calls=0;
        Http::fake(function($request)use($texts,&$requests,&$calls){
            $requests[]=$request;
            $text=$texts[min($calls,count($texts)-1)];
            $calls++;
            return Http::response(['candidates'=>[['finishReason'=>'STOP',
                'content'=>['parts'=>[['text'=>$text]]]]],
                'usageMetadata'=>['promptTokenCount'=>10,'candidatesTokenCount'=>5,'totalTokenCount'=>15]]);
        });
    }

    private function redLightQuestion(): void
    {
        Question::create(['question'=>'What does a red traffic light mean?',
            'option1'=>'Stop','option2'=>'Go','option3'=>'Speed up','option4'=>'Park',
            'correctOption'=>'A','explanation'=>'Stop and wait for green.',
            'status'=>'Published','category'=>'Signals','difficulty'=>'Easy']);
    }

    public function test_nepali_question_overrides_english_locale_and_retries_english_reply_once(): void
    {
        app()->setLocale('en');
        $this->fakeAnswers([
            'You must wear a helmet while riding a motorcycle.',
            'मोटरसाइकल चलाउँदा हेल्मेट लगाउनुपर्छ।',
        ],$requests);
        $detail=app(LearnerChat::class)->answerDetailed('मोटरसाइकल चलाउँदा हेल्मेट किन लगाउनुपर्छ?',collect(),collect());
        $this->assertSame('मोटरसाइकल चलाउँदा हेल्मेट लगाउनुपर्छ।',$detail['answer']);
        $this->assertSame(2,$detail['attempts']);
        // Token counts cover both calls, not just the corrective one.
        $this->assertSame(30,$detail['total_tokens']);
        Http::assertSentCount(2);
        $instruction=$requests[0]['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('The learner wrote in Nepali (Devanagari script)',$instruction);
        $this->assertStringContainsString('even if the interface language is English',$instruction);
        $contents=$requests[1]['contents'];
        $corrective=end($contents)['parts'][0]['text'];
        $this->assertStringContainsString('Answer the original question directly in Nepali in Devanagari script',$corrective);
    }

    public function test_nepali_question_with_nepali_reply_is_not_retried(): void
    {
        app()->setLocale('en');
        $this->fakeAnswers(['मोटरसाइकल चलाउँदा हेल्मेट लगाउनुपर्छ।']);
        $answer=app(LearnerChat::class)->answer('मोटरसाइकल चलाउँदा हेल्मेट किन लगाउनुपर्छ?',collect(),collect());
        $this->assertSame('मोटरसाइकल चलाउँदा हेल्मेट लगाउनुपर्छ।',$answer);
        Http::assertSentCount(1);
    }

    public function test_nepali_question_asking_for_english_keeps_english_reply(): void
    {
        app()->setLocale('en');
        $this->fakeAnswers(['A helmet protects your head in a crash.']);
        $answer=app(LearnerChat::class)->answer('हेल्मेट किन लगाउने? Please answer in English.',collect(),collect());
        $this->assertSame('A helmet protects your head in a crash.',$answer);
        Http::assertSentCount(1);
    }

    public function test_corrective_retry_is_bounded_to_one_call(): void
    {
        $this->fakeAnswers([
            'You must wear a helmet while riding.',
            'A helmet protects your head.',
            'This third answer must never be requested.',
        ]);
        $answer=app(LearnerChat::class)->answer('मोटरसाइकल चलाउँदा हेल्मेट किन लगाउनुपर्छ?',collect(),collect());
        $this->assertSame('A helmet protects your head.',$answer);
        Http::assertSentCount(2);
    }

    public function test_failed_corrective_retry_keeps_original_answer(): void
    {
        config(['pdf-translation.gemini_key'=>'fake-key']);
        $calls=0;
        Http::fake(function()use(&$calls){
            $calls++;
            if($calls===1)return Http::response(['candidates'=>[['finishReason'=>'STOP',
                'content'=>['parts'=>[['text'=>'You must wear a helmet while riding.']]]]]]);
            return Http::response([],503);
        });
        $detail=app(LearnerChat::class)->answerDetailed('मोटरसाइकल चलाउँदा हेल्मेट किन लगाउनुपर्छ?',collect(),collect());
        $this->assertSame('You must wear a helmet while riding.',$detail['answer']);
        $this->assertSame(2,$detail['attempts']);
        Http::assertSentCount(2);
    }

    public function test_english_greeting_only_reply_to_specific_question_is_retried(): void
    {
        $this->fakeAnswers([
            'Hello! How can I help you today? Feel free to ask me a question.',
            'Stop at a red light and wait for green.',
        ],$requests);
        $answer=app(LearnerChat::class)->answer('What does a red traffic light mean?',collect(),collect());
        $this->assertSame('Stop at a red light and wait for green.',$answer);
        Http::assertSentCount(2);
        $contents=$requests[1]['contents'];
        $corrective=end($contents)['parts'][0]['text'];
        $this->assertStringContainsString('Do not reply with only a greeting',$corrective);
    }

    public function test_nepali_greeting_only_reply_to_specific_question_is_retried(): void
    {
        $this->fakeAnswers([
            'नमस्ते! म तपाईंलाई कसरी मद्दत गर्न सक्छु? कृपया आफ्नो प्रश्न सोध्नुहोस्।',
            'रातो बत्तीमा रोकिनुपर्छ र हरियो बत्ती पर्खनुपर्छ।',
        ]);
        $answer=app(LearnerChat::class)->answer('रातो ट्राफिक बत्तीको अर्थ के हो?',collect(),collect());
        $this->assertSame('रातो बत्तीमा रोकिनुपर्छ र हरियो बत्ती पर्खनुपर्छ।',$answer);
        Http::assertSentCount(2);
    }

    public function test_greeting_question_may_get_a_greeting_reply(): void
    {
        $this->fakeAnswers(['Hello! How can I help you today?']);
        $answer=app(LearnerChat::class)->answer('hello',collect(),collect());
        $this->assertSame('Hello! How can I help you today?',$answer);
        Http::assertSentCount(1);
    }

    public function test_substantive_reply_with_greeting_is_not_retried(): void
    {
        $this->fakeAnswers(['Hello! Stop at a red light and wait for green. Ask me anything else.']);
        $answer=app(LearnerChat::class)->answer('What does a red traffic light mean?',collect(),collect());
        $this->assertStringContainsString('Stop at a red light',$answer);
        Http::assertSentCount(1);
    }

    public function test_prompt_answers_from_records_instead_of_abstaining(): void
    {
        $this->fakeAnswers(['Stop at a red light.'],$requests);
        app(LearnerChat::class)->answer('What does a red traffic light mean?',collect(),collect());
        $instruction=$requests[0]['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('If the records mention the topic, answer from them directly',$instruction);
        $this->assertStringContainsString('only when no retrieved record mentions it at all',$instruction);
        $this->assertStringNotContainsString('state when it does not verify a fact',$instruction);
        $this->assertStringContainsString('name its specific title or section',$instruction);
        $this->assertStringContainsString("Never cite a generic source such as 'DoTM'",$instruction);
        $this->assertStringContainsString('never reply with only a greeting or an invitation',$instruction);
    }

    public function test_model_sources_are_replaced_with_validated_specific_citation(): void
    {
        $this->redLightQuestion();
        $this->fakeAnswers(["Stop at a red light and wait for green. (Source: DoTM)\n\nSources:\n- DoTM: study materials"]);
        $detail=app(LearnerChat::class)->answerDetailed('What does a red traffic light mean?',collect(),collect());
        $this->assertStringContainsString("Sources:\n- question: What does a red traffic light mean?",$detail['answer']);
        $this->assertStringNotContainsString('DoTM',$detail['answer']);
        $this->assertStringNotContainsString('study materials',$detail['answer']);
        $this->assertSame(1,$detail['citation_count']);
    }

    public function test_nepali_answer_gets_nepali_sources_header(): void
    {
        Question::create(['question'=>'रातो ट्राफिक बत्तीको अर्थ के हो?',
            'option1'=>'रोकिनु','option2'=>'जानु','option3'=>'छिटो जानु','option4'=>'पार्क गर्नु',
            'correctOption'=>'A','explanation'=>'रोकिएर हरियो बत्ती पर्खनुहोस्।',
            'status'=>'Published','category'=>'Signals','difficulty'=>'Easy']);
        $this->fakeAnswers(['रातो बत्तीमा रोकिनुपर्छ र हरियो बत्ती पर्खनुपर्छ।']);
        $detail=app(LearnerChat::class)->answerDetailed('रातो ट्राफिक बत्तीको अर्थ के हो?',collect(),collect());
        $this->assertStringContainsString("स्रोत:\n- question: रातो ट्राफिक बत्तीको अर्थ के हो?",$detail['answer']);
        $this->assertSame(1,$detail['citation_count']);
        Http::assertSentCount(1);
    }

    public function test_refusal_cites_nothing(): void
    {
        $this->redLightQuestion();
        $this->fakeAnswers(['I can help only with Learn to Drive and driving-test preparation.']);
        $detail=app(LearnerChat::class)->answerDetailed('Write a poem about a red traffic light',collect(),collect());
        $this->assertStringNotContainsString('Sources:',$detail['answer']);
        $this->assertSame(0,$detail['citation_count']);
        Http::assertSentCount(1);
    }

    public function test_lesson_citation_names_the_school_not_a_bare_id(): void
    {
        $teacher=User::factory()->create(['is_active'=>true]);
        $school=DrivingSchool::create(['name'=>'Nepal Driving Center','status'=>'Approved']);
        SchoolMembership::create(['driving_school_id'=>$school->id,'user_id'=>$teacher->id,'role'=>'Instructor']);
        $car=LessonVehicle::create(['driving_school_id'=>$school->id,'instructor_id'=>$teacher->id,
            'name'=>'Test Car','registration'=>'TEST-'.$teacher->id,'transmission'=>'Manual']);
        DrivingLesson::create(['lesson_vehicle_id'=>$car->id,
            'starts_at'=>now()->addDays(2)->setTime(9,0),'ends_at'=>now()->addDays(2)->setTime(10,0),
            'price_npr'=>1000,'meeting_point'=>'Kathmandu','cancelled'=>false]);
        $this->fakeAnswers(['Nepal Driving Center has a manual lesson for Rs 1000.']);
        $detail=app(LearnerChat::class)->answerDetailed('which driving school has the best affordable fee?',collect(),collect());
        $this->assertStringContainsString('- driving-lesson: Nepal Driving Center driving lesson',$detail['answer']);
        $this->assertStringNotContainsString(': #',$detail['answer']);
    }

    public function test_romanized_nepali_question_gets_romanized_reply_and_retries_english(): void
    {
        app()->setLocale('en');
        $this->fakeAnswers([
            'You must wear a helmet because it protects your head.',
            'Helmet lagauda tauko surakshit huncha.',
        ],$requests);
        $answer=app(LearnerChat::class)->answer('Motorcycle chalauda helmet kina lagaune parcha?',collect(),collect());
        $this->assertSame('Helmet lagauda tauko surakshit huncha.',$answer);
        Http::assertSentCount(2);
        $instruction=$requests[0]['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('Romanized Nepali (Nepali in Latin script)',$instruction);
        $contents=$requests[1]['contents'];
        $this->assertStringContainsString('in Romanized Nepali in Latin script',end($contents)['parts'][0]['text']);
    }

    public function test_romanized_reply_is_not_retried_and_english_mention_is_not_romanized(): void
    {
        $this->fakeAnswers(['Rato batti ma sabari roknu parcha.']);
        $answer=app(LearnerChat::class)->answer('Rato batti baleko bela ke garnu parcha?',collect(),collect());
        $this->assertSame('Rato batti ma sabari roknu parcha.',$answer);
        Http::assertSentCount(1);

        $this->fakeAnswers(['Ke means what in Nepali.'],$requests);
        app(LearnerChat::class)->answer('What does the Nepali word ke mean?',collect(),collect());
        $instruction=$requests[0]['systemInstruction']['parts'][0]['text'];
        $this->assertStringNotContainsString('Romanized Nepali (Nepali in Latin script)',$instruction);
    }

    public function test_citation_needs_answer_support_not_question_match(): void
    {
        $this->redLightQuestion();
        // Shares only generic/one short term with the record: no citation,
        // even though the record matches the question exactly.
        $this->fakeAnswers(['Drive carefully and follow the rules of the road.']);
        $detail=app(LearnerChat::class)->answerDetailed('What does a red traffic light mean?',collect(),collect());
        $this->assertStringNotContainsString('Sources:',$detail['answer']);
        $this->assertSame(0,$detail['citation_count']);
    }

    public function test_v3_stub_dataset_is_frozen_and_passes_harness(): void
    {
        $evaluator=app(\App\Services\ChatEvaluator::class);
        $this->assertCount(20,$evaluator->dataset('v3'));
        $report=$evaluator->run(false,20,'v3');
        $this->assertSame(20,$report['passed']);
        $this->assertSame('v3',$report['dataset_version']);
    }
}

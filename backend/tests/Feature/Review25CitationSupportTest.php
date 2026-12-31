<?php
namespace Tests\Feature;

use App\Models\Question;
use App\Services\{CitationSupport, LearnerChat};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Review 25 (2): claim-sentence citation validation beyond term overlap. */
class Review25CitationSupportTest extends TestCase
{
    use RefreshDatabase;

    private function redLightRecord(): array
    {
        return ['type' => 'question', 'id' => 1, 'question' => 'What does a red traffic light mean?',
            'option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Speed up', 'option4' => 'Park',
            'correctOption' => 'A', 'category' => 'Signals', 'explanation' => 'Stop and wait for green.'];
    }

    public function test_supported_claim_cites_and_scattered_terms_do_not(): void
    {
        $support = app(CitationSupport::class);
        $ok = $support->analyze('Stop at a red light and wait for green.', [$this->redLightRecord()]);
        $this->assertSame([0], $ok['cited_indexes']);
        $this->assertCount(1, $ok['supported']);

        // Terms exist in the record but scattered across wrong options /
        // unrelated fields: whole-record overlap would cite this.
        $scattered = $support->analyze('Speed up and park at the signals category office.',
            [$this->redLightRecord()]);
        $this->assertSame([], $scattered['cited_indexes']);
        $this->assertCount(1, $scattered['unsupported']);
    }

    public function test_antonym_conflict_and_wrong_number_are_specific_unsupported(): void
    {
        $support = app(CitationSupport::class);
        $conflict = $support->analyze('At a red light you should go and wait for green.',
            [$this->redLightRecord()]);
        $this->assertSame([], $conflict['cited_indexes']);
        $this->assertCount(1, $conflict['specific_unsupported']);

        $lesson = ['type' => 'driving-lesson', 'id' => 2, 'school' => 'Nepal Driving Center',
            'price_npr' => 1000, 'transmission' => 'Manual', 'meeting_point' => 'Kathmandu'];
        $fee = $support->analyze('Nepal Driving Center has a manual lesson for Rs 9999.', [$lesson]);
        $this->assertSame([], $fee['cited_indexes'], 'invented fee must not be supported by the real price');
        $this->assertCount(1, $fee['specific_unsupported']);
        $realFee = $support->analyze('Nepal Driving Center has a manual lesson for Rs 1,000.', [$lesson]);
        $this->assertSame([0], $realFee['cited_indexes']);
    }

    public function test_chat_strips_invented_specific_claim_and_keeps_supported_one(): void
    {
        Question::create(['question' => 'What does a red traffic light mean?',
            'option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Speed up', 'option4' => 'Park',
            'correctOption' => 'A', 'explanation' => 'Stop and wait for green.',
            'status' => 'Published', 'category' => 'Signals', 'difficulty' => 'Easy']);
        config(['pdf-translation.gemini_key' => 'fake-key']);
        Http::fake(fn () => Http::response(['candidates' => [['finishReason' => 'STOP',
            'content' => ['parts' => [['text' =>
                'Stop at a red light and wait for green. The fine at a red light is Rs 99999.']]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'totalTokenCount' => 15]]));

        $detail = app(LearnerChat::class)->answerDetailed(
            'What does a red traffic light mean?', collect(), collect());
        $this->assertStringContainsString('Stop at a red light and wait for green.', $detail['answer']);
        $this->assertStringNotContainsString('99999', $detail['answer'],
            'unsupported specific claim is stripped');
        $this->assertSame(1, $detail['citation_count']);
        $this->assertSame(1, $detail['supported_claim_count']);
        $this->assertSame(1, $detail['unsupported_claim_count']);
    }

    public function test_chat_abstains_when_only_claim_is_unsupported_specific(): void
    {
        Question::create(['question' => 'What does a red traffic light mean?',
            'option1' => 'Stop', 'option2' => 'Go', 'option3' => 'Speed up', 'option4' => 'Park',
            'correctOption' => 'A', 'explanation' => 'Stop and wait for green.',
            'status' => 'Published', 'category' => 'Signals', 'difficulty' => 'Easy']);
        config(['pdf-translation.gemini_key' => 'fake-key']);
        Http::fake(fn () => Http::response(['candidates' => [['finishReason' => 'STOP',
            'content' => ['parts' => [['text' => 'The fine at a red light is Rs 99999.']]]]],
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 5, 'totalTokenCount' => 15]]));

        $detail = app(LearnerChat::class)->answerDetailed(
            'What does a red traffic light mean?', collect(), collect());
        $this->assertStringContainsString('could not verify', $detail['answer']);
        $this->assertStringNotContainsString('99999', $detail['answer']);
        $this->assertSame(0, $detail['citation_count']);
    }
}

<?php
namespace App\Services;
use App\Models\{Question,QuestionExplanation,TrafficSign};
class WrongAnswerExplainer {
    public function __construct(private LearnerChat $chat) {}
    /** Returns [explanation, source] where source is stored|cache|ai. */
    public function explain(Question $question, string $chosen, bool $premium): array {
        // A source-only line (official pool) is not a reason, so it
        // must not block the AI explanation the way a stored reason does.
        if (!QuestionExplanationDisplay::isSourceOnly($question->explanation)) {
            return [$question->explanation, 'stored'];
        }
        if (!$premium) {
            throw new \DomainException('premium-required');
        }
        $hash = hash('sha256', json_encode($question->only(['question','option1','option2','option3','option4','correctOption','explanation'])));
        $locale = app()->getLocale();
        $cached = QuestionExplanation::where('question_id',$question->id)
            ->where('chosen_option',$chosen)->where('locale',$locale)
            ->where('content_hash',$hash)->first();
        if ($cached) return [$cached->explanation, 'cache'];
        $sign = null;
        if (stripos((string)$question->category,'sign') !== false) {
            $sign = TrafficSign::query()->get(['name','description'])
                ->first(fn($s) => stripos($question->question, $s->name) !== false);
        }
        $options = ['A'=>$question->option1,'B'=>$question->option2,'C'=>$question->option3,'D'=>$question->option4];
        $prompt = 'Explain this wrong answer using only the matching question record'
            .($sign ? ' and traffic sign record ('.$sign->name.': '.$sign->description.')' : '')
            .($question->image_url ? ' The learner saw the sign/question image shown with the question.' : '')
            .'. The learner chose '.$chosen.' ('.$options[$chosen].'); the correct answer is '
            .$question->correctOption.' ('.$options[$question->correctOption].'). '
            .'In 3-5 short sentences: why the chosen answer is wrong, why the correct answer is right, and one memory tip. '
            .'Do not invent rules beyond the record; say if the record does not verify a detail.';
        $answer = $this->chat->answer($prompt, collect(), collect([$question]));
        QuestionExplanation::create([
            'question_id'=>$question->id,'chosen_option'=>$chosen,'locale'=>$locale,
            'content_hash'=>$hash,'explanation'=>$answer,'model'=>config('premium.chat_model'),
        ]);
        return [$answer, 'ai'];
    }
}

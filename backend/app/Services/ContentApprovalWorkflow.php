<?php
namespace App\Services;
use App\Models\ContentReviewEvent;
use App\Models\Question;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

/**
 * Editorial approval workflow for questions, layered on the existing
 * visibility status (Draft/Published/Archived):
 *
 *   draft -> in_review -> approved -> (publish) Published
 *              |  ^          |
 *              v  |          v (reopen / material edit)
 *        changes_requested  in_review
 *
 * Every transition writes a content_review_events row (actor, note,
 * timestamp) so the approval history is auditable. Publishing through
 * this workflow requires `approved`. The legacy admin edit form can
 * still set Published directly; the Question model then records that
 * as an approval so history never claims a live question is
 * unreviewed. A material edit to a Published question already drops
 * it to Draft (model hook); this workflow additionally moves it back
 * to in_review via syncAfterMaterialEdit().
 */
class ContentApprovalWorkflow
{
    public const STATES = ['draft', 'in_review', 'changes_requested', 'approved'];
    public const TRANSITIONS = [
        'draft' => ['in_review'],
        'in_review' => ['approved', 'changes_requested', 'draft'],
        'changes_requested' => ['in_review', 'draft'],
        'approved' => ['in_review', 'changes_requested'],
    ];

    public function transition(Question $question, string $to, ?int $actorId, ?string $note = null): Question
    {
        $from = $question->review_state ?: 'draft';
        if (! in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            throw ValidationException::withMessages([
                'review_state' => "A question in '{$from}' cannot move to '{$to}'.",
            ]);
        }
        if ($to === 'changes_requested' && trim((string) $note) === '') {
            throw ValidationException::withMessages([
                'note' => 'Say what needs to change before requesting changes.',
            ]);
        }
        return DB::transaction(function () use ($question, $from, $to, $actorId, $note) {
            $question->forceFill(['review_state' => $to])->save();
            $this->record($question, $from, $to, $actorId, $note);
            return $question;
        });
    }

    /**
     * Publish only from approved; approval alone does not publish.
     * Approval is also not enough on its own: duplicate/invalid
     * options or a missing required diagram block publishing here,
     * the same safeguard the admin form and imports apply.
     */
    public function publish(Question $question, ?int $actorId, ?string $note = null): Question
    {
        if (($question->review_state ?: 'draft') !== 'approved') {
            throw ValidationException::withMessages([
                'review_state' => 'Approve the question before publishing it.',
            ]);
        }
        app(ContentReadiness::class)->assertPublishable($question);
        return DB::transaction(function () use ($question, $actorId, $note) {
            $question->forceFill(['status' => 'Published'])->save();
            $this->record($question, 'approved', 'published', $actorId, $note);
            return $question;
        });
    }

    public function record(Question $question, ?string $from, string $to, ?int $actorId, ?string $note = null): void
    {
        if (! Schema::hasTable('content_review_events')) {
            return;
        }
        ContentReviewEvent::create([
            'content_type' => 'question', 'content_id' => $question->id,
            'from_state' => $from, 'to_state' => $to,
            'actor_id' => $actorId, 'note' => $note, 'created_at' => now(),
        ]);
    }

    public function history(Question $question)
    {
        return ContentReviewEvent::with('actor')
            ->where('content_type', 'question')->where('content_id', $question->id)
            ->orderByDesc('id')->get();
    }
}

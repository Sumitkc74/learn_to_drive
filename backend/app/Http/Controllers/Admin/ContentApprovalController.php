<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Services\ContentApprovalWorkflow;
use App\Support\DemoPrivacy;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Draft -> review -> approve actions + history for one question. */
class ContentApprovalController extends Controller
{
    public function __construct() { $this->middleware('auth'); }

    public function transition(Request $request, int $id, ContentApprovalWorkflow $workflow)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['submit', 'approve', 'request_changes', 'back_to_draft', 'publish'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        $question = Question::findOrFail($id);
        $note = trim((string) ($data['note'] ?? '')) ?: null;
        match ($data['action']) {
            'submit' => $workflow->transition($question, 'in_review', auth()->id(), $note),
            'approve' => $workflow->transition($question, 'approved', auth()->id(), $note),
            'request_changes' => $workflow->transition($question, 'changes_requested', auth()->id(), $note),
            'back_to_draft' => $workflow->transition($question, 'draft', auth()->id(), $note),
            'publish' => $workflow->publish($question, auth()->id(), $note),
        };
        return back()->with('success', 'Review state updated: '.$question->fresh()->review_state
            .($data['action'] === 'publish' ? ' (published)' : ''));
    }

    public function history(int $id, ContentApprovalWorkflow $workflow)
    {
        $question = Question::findOrFail($id);
        $events = $workflow->history($question);
        // Demo admin: mask each actor and note before render; the
        // state transitions themselves stay visible.
        if (DemoPrivacy::isDemoAdmin()) {
            foreach ($events as $event) {
                DemoPrivacy::maskContentReviewEvent($event);
            }
        }
        return view('admin.crud.questions.review-history', [
            'question' => $question, 'events' => $events,
        ]);
    }
}

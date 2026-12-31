<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Question;
use App\Models\AppSetting;
use App\Support\AdminTable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class QuestionController extends Controller
{
    //
    public function __construct()
    {
        $this->middleware('auth');
    }

    //show questions from database
    public function allQuestion(Request $request)
    {
        // image_url reads the media relation per row, so eager-load
        // media (and only the rendered columns) for the whole page.
        $questions = AdminTable::paginate(Question::select(['id', 'question', 'correctOption', 'category', 'difficulty', 'status', 'created_by', 'created_at'])
            ->with(['creator:id,name', 'media']), $request,
            ['question', 'option1', 'option2', 'option3', 'option4', 'category', 'explanation'],
            ['id', 'question', 'category', 'difficulty', 'status', 'correctOption', 'created_at'],
            [
                'category' => ['allowed' => ['General', 'Road Signs', 'Traffic Rules', 'Road Safety', 'Vehicle Knowledge']],
                'difficulty' => ['allowed' => ['Easy', 'Medium', 'Hard']],
                'status' => ['allowed' => ['Draft', 'Published', 'Archived']],
            ]
        );
        // Prime each media row's parent so image_url generation
        // does not query the owner again per row.
        foreach ($questions->items() as $row) {
            foreach ($row->media as $media) {
                $media->setRelation('model', $row);
            }
        }
        return view('admin.crud.questions.showQuestion', compact('questions'));
    }

    //show form to add question to database
    public function addQuestion()
    {
        return view('admin.crud.questions.addQuestion');
    }

    public function trashedQuestions(Request $request)
    {
        if (!$request->query->has('sort')) {
            $request->query->set('sort', 'deleted_at');
        }

        $questions = AdminTable::paginate(
            Question::onlyTrashed()->select(['id', 'question', 'category', 'difficulty', 'status', 'deleted_at', 'created_at']),
            $request,
            ['question', 'category', 'explanation'],
            ['id', 'question', 'category', 'difficulty', 'status', 'deleted_at']
        );

        return view('admin.crud.questions.trash', compact('questions'));
    }

    //function to add question to database
    public function insertQuestion(Request $request)
    {
        $sanitized = $request->validate($this->rules());
        unset($sanitized['image']);
        // Publishing safeguard: duplicate/invalid options (including
        // normalized duplicates the exact-match rules miss, such as
        // "Stop" and "stop.") and a missing required diagram block
        // publishing. An image uploaded with the form counts as the
        // diagram; a Road Signs question described in words needs
        // none. Saving as Draft stays allowed so it can be fixed.
        if ($sanitized['status'] === 'Published') {
            app(\App\Services\ContentReadiness::class)
                ->assertPublishable(new Question($sanitized), $request->hasFile('image'));
        }
        // One transaction, and a published question only becomes visible
        // after its image is attached.
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $sanitized) {
            $status = $sanitized['status'];
            if ($request->hasFile('image')) $sanitized['status'] = 'Draft';
            $question = Question::create($sanitized);
            if ($request->hasFile('image')) {
                $question->addMediaFromRequest('image')->toMediaCollection('question-images');
                if ($status !== 'Draft') $question->update(['status' => $status]);
            }
        });
        return redirect()->to('/admin/questions')->with('success','Question Added Successfully');
    }

    //show form to edit question to database
    public function editQuestion($id)
    {
        $edit = Question::findOrFail($id);
        return view('admin.crud.questions.editQuestion', compact('edit'));
    }

    public function previewQuestion($id)
    {
        $question = Question::findOrFail($id);
        return view('admin.crud.questions.preview', compact('question'));
    }

    //update question to database
    public function updateQuestion(Request $request, $id)
    {
        $sanitized = $request->validate($this->rules($id));
        unset($sanitized['image']);
        $question = Question::findOrFail($id);
        // Same publishing safeguard as insert, applied when this save
        // would leave the question Published. A material edit to a
        // live question ends as Draft for re-verification (model
        // hook), so it is not blocked here; an unrelated edit that
        // keeps a legacy invalid question Published is.
        $materialEdit = collect(['question', 'option1', 'option2', 'option3', 'option4', 'correctOption', 'explanation'])
            ->contains(fn ($field) => (string) ($sanitized[$field] ?? '') !== (string) $question->{$field});
        if ($sanitized['status'] === 'Published'
            && ! ($question->status === 'Published' && $materialEdit)) {
            $candidate = clone $question;
            $candidate->forceFill($sanitized);
            $readiness = app(\App\Services\ContentReadiness::class);
            $readiness->assertPublishable($candidate,
                $request->hasFile('image') || $readiness->hasDiagram($question));
        }
        // Save fields first, then add the new image before deleting the
        // old one, all in one transaction: a failure leaves the previous
        // question and image untouched. (A material edit to a published
        // question drops it to Draft in the model saving hook.)
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $question, $sanitized) {
            $question->update($sanitized);
            if ($request->hasFile('image')) {
                \App\Support\ReplaceMedia::inCollection($question, $request->file('image'), 'question-images');
            }
        });
        return redirect()->to('/admin/questions')->with('success','Question Updated Successfully');
    }

    //delete question from database
    public function deleteQuestion($id)
    {
        Question::findOrFail($id)->delete();
        return redirect()->to('/admin/questions')->with('success','Question Deleted Successfully');
    }

    // Delete the selected questions (bulk delete from the list). Reuses the
    // same soft delete as the per-row Delete button, so records go to Trash.
    public function bulkDeleteQuestions(Request $request)
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50', 'distinct'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $result = \App\Support\BulkDelete::run(Question::class, $data['ids']);

        return redirect()->back()->with('success', \App\Support\BulkDelete::message(trans_choice(':count question moved to Trash.|:count questions moved to Trash.', $result['deleted'], ['count' => $result['deleted']]), $result['missing']));
    }

    public function restoreQuestion($id)
    {
        $question = Question::onlyTrashed()->findOrFail($id);
        $question->restore();
        // Restoring must not re-publish a question that could not be
        // published today (duplicate/invalid options, or its required
        // diagram is gone): it comes back as a Draft to fix first.
        if ($question->status === 'Published'
            && app(\App\Services\ContentReadiness::class)->publishIssues($question) !== []) {
            $question->forceFill(['status' => 'Draft', 'review_state' => 'in_review'])->save();

            return redirect()->route('questionTrash')
                ->with('success', 'Question restored as a draft: fix its options or missing diagram before publishing it again.');
        }

        return redirect()->route('questionTrash')->with('success', 'Question restored successfully.');
    }

    public function forceDeleteQuestion($id)
    {
        // Clean up references instead of orphaning them (finding 44):
        // bookmarks and versions go, imports/tickets keep their history
        // with the question link nulled.
        \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
            $question = Question::onlyTrashed()->findOrFail($id);
            \Illuminate\Support\Facades\DB::table('learner_bookmarks')->where('content_type', 'question')->where('content_id', $id)->delete();
            \Illuminate\Support\Facades\DB::table('content_versions')->where('content_type', 'questions')->where('content_id', $id)->delete();
            \Illuminate\Support\Facades\DB::table('pdf_question_imports')->where('question_id', $id)->update(['question_id' => null]);
            \Illuminate\Support\Facades\DB::table('support_tickets')->where('content_type', 'question')->where('content_id', $id)->update(['content_id' => null]);
            $question->forceDelete();
        });

        return redirect()->route('questionTrash')->with('success', 'Question permanently deleted.');
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'question' => ['required', 'string', 'max:500', Rule::unique('questions', 'question')->ignore($ignoreId)],
            'option1' => ['required', 'string', 'max:255'],
            'option2' => ['required', 'string', 'max:255', 'different:option1'],
            'option3' => ['required', 'string', 'max:255', 'different:option1,option2'],
            'option4' => ['required', 'string', 'max:255', 'different:option1,option2,option3'],
            'correctOption' => ['required', 'in:A,B,C,D'],
            'category' => ['required', 'in:General,Road Signs,Traffic Rules,Road Safety,Vehicle Knowledge'],
            'difficulty' => ['required', 'in:Easy,Medium,Hard'],
            'explanation' => ['nullable', 'string', 'max:2000'],
            'status' => ['required', 'in:Draft,Published,Archived'],
            'source_document' => ['nullable', 'string', 'max:255'],
            'source_page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'source_url' => ['nullable', 'url:http,https', 'max:2048'],
            'image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.AppSetting::imageLimitKb()],
        ];
    }
}

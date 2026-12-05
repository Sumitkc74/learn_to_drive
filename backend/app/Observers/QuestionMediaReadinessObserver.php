<?php

namespace App\Observers;

use App\Models\Question;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class QuestionMediaReadinessObserver
{
    public function saved(Media $media): void
    {
        $this->invalidate($media);
    }

    public function deleted(Media $media): void
    {
        $this->invalidate($media);
    }

    private function invalidate(Media $media): void
    {
        if ($media->collection_name !== 'question-images' || $media->model_type !== (new Question)->getMorphClass()) {
            return;
        }
        $question = Question::find($media->model_id);
        if (!$question) return;
        // The first image attached while a question is created is not a
        // change to live content; replacing or removing an image is.
        // (ReplaceMedia adds the new file before deleting the old, so a
        // replacement save sees two media rows.)
        $isFirstAttach = $media->exists && $question->media()->where('collection_name', 'question-images')->count() <= 1
            && !$question->answer_verified_at;
        if ($isFirstAttach) return;
        $changes = ['answer_verified_at' => null, 'answer_verified_by' => null, 'answer_review_hash' => null];
        if ($question->status === 'Published') $changes['status'] = 'Draft';
        if ($question->answer_verified_at || $question->status === 'Published') {
            $question->forceFill($changes)->save();
        }
    }
}

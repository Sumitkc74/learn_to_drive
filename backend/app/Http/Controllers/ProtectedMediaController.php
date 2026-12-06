<?php
namespace App\Http\Controllers;
use App\Models\{LearnerPracticeAttempt, Question};
use Illuminate\Support\Facades\{DB, Storage};
use Spatie\MediaLibrary\MediaCollections\Models\Media;
class ProtectedMediaController extends Controller {
    public function show(Media $media) {
        abort_unless($media->model_type === (new Question)->getMorphClass(),404);
        $owner = Question::withTrashed()->find($media->model_id);
        abort_unless($owner,404);
        $isReview = request()->routeIs('media.review');
        $published = $owner->status === 'Published' && !$owner->trashed() && $media->collection_name === 'question-images';
        // A practice attempt snapshots the image URL (and, for newer
        // attempts, the media id). Unpublishing or materially editing
        // the question afterwards must not 404 the image inside an
        // attempt that already contains it: the attempt owner may keep
        // viewing that snapshot image. Everyone else still gets 404.
        $snapshot = !$isReview && $this->attemptOwnsSnapshot($media, $owner);
        if (!$isReview) abort_unless($published || $snapshot,404);
        // Always stream through the app after the status check above:
        // redirecting to the disk's public URL would hand out a direct
        // link that keeps working after the question is unpublished
        // (finding 37). Run media:protect-questions to also remove the
        // objects from the public bucket.
        $disk=Storage::disk($media->disk);
        abort_unless($disk->exists($media->getPathRelativeToRoot()),404);
        // Published images are public content addressed by media id, so
        // browsers may cache them for an hour (archival revokes access
        // within that window). The admin review route and the private
        // attempt-snapshot path stay no-store.
        return $disk->response($media->getPathRelativeToRoot(),$media->file_name,[
            'Content-Type'=>$media->mime_type,'X-Content-Type-Options'=>'nosniff',
            'Cache-Control'=>($isReview || $snapshot) ? 'private, no-store' : 'public, max-age=3600, must-revalidate',
            'Content-Security-Policy'=>"default-src 'none'; sandbox",
        ]);
    }

    /**
     * True when the signed-in learner (web session or Sanctum token)
     * has a practice attempt whose snapshot references this media for
     * this question. Suspended accounts get no snapshot access.
     */
    private function attemptOwnsSnapshot(Media $media, Question $owner): bool {
        $user = request()->user() ?? auth('sanctum')->user();
        if (!$user || !$user->is_active) return false;
        // Narrow by a text search on the JSON snapshot, then verify the
        // decoded entries exactly (the LIKE can over-match id prefixes).
        $query = LearnerPracticeAttempt::where('user_id', $user->id);
        if (DB::connection()->getDriverName() === 'pgsql') {
            // Tolerate JSON spacing differences in the stored text.
            $query->whereRaw('questions::text ~ ?', ['"id": ?'.(int) $owner->id.'([^0-9]|$)']);
        } else {
            $query->where('questions', 'like', '%"id":'.(int) $owner->id.'%');
        }
        foreach ($query->get(['id', 'questions']) as $attempt) {
            foreach ((array) $attempt->questions as $saved) {
                if (!is_array($saved) || (int) ($saved['id'] ?? 0) !== (int) $owner->id) continue;
                if (isset($saved['image_media_id'])) {
                    if ((int) $saved['image_media_id'] === (int) $media->id) return true;
                    continue;
                }
                if (array_key_exists('image_url', $saved)) {
                    // Older snapshots carry only the URL, which embeds
                    // the media id in the published/review route.
                    $url = (string) ($saved['image_url'] ?? '');
                    if (preg_match('~/media/(?:published|review)/(\d+)(?:[/?#]|$)~', $url, $m)) {
                        if ((int) $m[1] === (int) $media->id) return true;
                    }
                    continue;
                }
                // Legacy snapshots recorded no image reference at all;
                // the attempt still owns this question's image.
                return true;
            }
        }
        return false;
    }
}

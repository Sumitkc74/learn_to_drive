<?php
namespace App\Http\Controllers;
use App\Models\Question;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
class ProtectedMediaController extends Controller {
    public function show(Media $media) {
        abort_unless($media->model_type === (new Question)->getMorphClass(),404);
        $owner = Question::withTrashed()->find($media->model_id);
        abort_unless($owner,404);
        if (!request()->routeIs('media.review')) abort_unless($owner->status === 'Published' && !$owner->trashed(),404);
        $isReview = request()->routeIs('media.review');
        // Always stream through the app after the status check above:
        // redirecting to the disk's public URL would hand out a direct
        // link that keeps working after the question is unpublished
        // (finding 37). Run media:protect-questions to also remove the
        // objects from the public bucket.
        $disk=Storage::disk($media->disk);
        abort_unless($disk->exists($media->getPathRelativeToRoot()),404);
        // Published images are public content addressed by media id, so
        // browsers may cache them for an hour (archival revokes access
        // within that window). The admin review route stays no-store.
        return $disk->response($media->getPathRelativeToRoot(),$media->file_name,[
            'Content-Type'=>$media->mime_type,'X-Content-Type-Options'=>'nosniff',
            'Cache-Control'=>$isReview ? 'private, no-store' : 'public, max-age=3600, must-revalidate',
            'Content-Security-Policy'=>"default-src 'none'; sandbox",
        ]);
    }
}

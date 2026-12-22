<?php
namespace App\Observers;

use App\Models\{DrivingLesson, DrivingSchool, ExamPaper, LessonBooking, LessonVehicle, Notice, Question, SchoolMembership, TrafficSign, User};
use App\Support\PublicCache;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

// Any create/update/delete/status change on public content drops the
// cached public queries that could show it, whichever path made the
// change (admin panel, school centre, import, seeder).
class PublicCacheObserver
{
    public function saved(Model $model): void { $this->invalidate($model); }
    public function deleted(Model $model): void { $this->invalidate($model); }
    public function restored(Model $model): void { $this->invalidate($model); }
    public function forceDeleted(Model $model): void { $this->invalidate($model); }

    private function invalidate(Model $model): void
    {
        match (true) {
            $model instanceof Notice => PublicCache::invalidate('notices'),
            $model instanceof DrivingSchool,
            // Guest course counts ride the schools cache, so a new,
            // cancelled or booked lesson must drop it too.
            $model instanceof DrivingLesson,
            $model instanceof LessonBooking,
            $model instanceof LessonVehicle,
            $model instanceof SchoolMembership => PublicCache::invalidate('schools'),
            // Instructor name/active state shows on the school page;
            // unrelated user saves (logins etc.) must not flush it.
            $model instanceof User => $model->wasChanged(['name', 'is_active'])
                ? PublicCache::invalidate('schools') : null,
            $model instanceof Media => $model->model_type === DrivingSchool::class
                ? PublicCache::invalidate('schools') : null,
            $model instanceof Question,
            $model instanceof TrafficSign,
            $model instanceof ExamPaper => PublicCache::invalidate('home'),
            default => null,
        };
    }
}

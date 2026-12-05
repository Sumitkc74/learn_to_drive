<?php
namespace App\Console\Commands;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
class ProtectQuestionMedia extends \Illuminate\Console\Command {
    protected $signature='media:protect-questions';
    protected $description='Move question images from public/R2 storage into protected storage, preserving media IDs';
    public function handle(): int {
        $target=Storage::disk('protected-media'); $count=0; $failed=0;
        // Any disk other than protected-media is treated as exposed:
        // 'public' locally and 's3' (the public R2 bucket) in production.
        $query=Media::where('model_type',(new \App\Models\Question)->getMorphClass())
            ->where('disk','!=','protected-media');
        foreach ($query->cursor() as $media) {
            $source=Storage::disk($media->disk); $path=$media->getPathRelativeToRoot();
            if (!str_starts_with($path,$media->id.'/') || str_contains($path,'..')) {
                $this->error('Unexpected media path for media #'.$media->id); $failed++; continue;
            }
            if (!$source->exists($path)) {
                $this->error('Missing original for media #'.$media->id.' on disk '.$media->disk); $failed++; continue;
            }
            $files=$source->allFiles($media->id.'/');
            $ok=true;
            foreach ($files as $file) {
                $bytes=$source->get($file);
                if ($target->exists($file) && hash('sha256',$target->get($file))!==hash('sha256',$bytes)) {
                    $this->error('Destination conflict for '.$file); $ok=false; break;
                }
                $target->put($file,$bytes);
                if (hash('sha256',$bytes)!==hash('sha256',$target->get($file))) {
                    $this->error('Copy verification failed for '.$file); $ok=false; break;
                }
            }
            if (!$ok) { $failed++; continue; }
            $sourceDisk=$media->disk;
            $media->disk='protected-media';
            if ($media->conversions_disk===$sourceDisk) $media->conversions_disk='protected-media';
            $media->saveQuietly();
            foreach ($files as $file) {
                if (!$source->delete($file)) $this->warn('Could not remove exposed copy: '.$file.' on '.$sourceDisk);
            }
            $count++;
        }
        $remaining=Media::where('model_type',(new \App\Models\Question)->getMorphClass())
            ->where('disk','!=','protected-media')->count();
        $this->info("Protected {$count} question media records; {$remaining} still on exposed disks.");
        if ($remaining>0) {
            $this->warn('New question uploads still land on the configured media disk ('.config('media-library.disk_name').'). '
                .'They are served through the status-checking controller, but the objects remain directly fetchable '
                .'until this command runs again or the bucket is made private.');
        }
        return $failed>0 ? self::FAILURE : self::SUCCESS;
    }
}

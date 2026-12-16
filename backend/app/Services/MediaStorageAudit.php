<?php
namespace App\Services;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
class MediaStorageAudit {
    public function scan(): array {
        $issues=[]; $knownPaths=[]; $references=[];
        foreach (Media::cursor() as $media) {
            $path=$media->getPathRelativeToRoot();
            // Exact referenced file only: an extra unused file inside
            // a valid media folder must still be reported. Generated
            // conversions/responsive images under the media folder are
            // known by sub-directory, since their names are derived.
            $knownPaths[$media->disk][$path]=true;
            $conversionDisk=$media->conversions_disk ?: $media->disk;
            $knownPaths[$conversionDisk][$path]=true;
            $knownPaths[$conversionDisk][explode('/',$path)[0].'/conversions/']=true;
            $knownPaths[$conversionDisk][explode('/',$path)[0].'/responsive-images/']=true;
            try {
                if (!Storage::disk($media->disk)->exists($path)) $issues[]=['type'=>'Missing file','disk'=>$media->disk,'path'=>$path,'record'=>'Media #'.$media->id];
                $owner=$media->model;
                if (!$owner) {
                    $class=\Illuminate\Database\Eloquent\Relations\Relation::getMorphedModel($media->model_type) ?? $media->model_type;
                    if (class_exists($class) && in_array(\Illuminate\Database\Eloquent\SoftDeletes::class,class_uses_recursive($class))) $owner=$class::withTrashed()->find($media->model_id);
                }
                if (!$owner) $issues[]=['type'=>'Missing owner','disk'=>$media->disk,'path'=>$path,'record'=>'Media #'.$media->id];
            } catch (\Throwable $e) { $issues[]=['type'=>'Storage or owner unavailable','disk'=>$media->disk,'path'=>$path,'record'=>'Media #'.$media->id]; }
        }
        foreach (\App\Models\PremiumPayment::whereNotNull('manual_screenshot_path')->cursor() as $record) {
            $references[$record->manual_screenshot_path]=true;
        }
        foreach (\App\Models\LearningContentImport::whereNotNull('file_path')->cursor() as $record) {
            $references[$record->file_path]=true;
            try { if (!Storage::disk('learning-content')->exists($record->file_path)) $issues[]=['type'=>'Missing file','disk'=>'learning-content','path'=>$record->file_path,'record'=>'Learning resource #'.$record->id]; }
            catch (\Throwable $e) { $issues[]=['type'=>'Storage unavailable','disk'=>'learning-content','path'=>$record->file_path,'record'=>'Learning resource #'.$record->id]; }
        }
        // Include the s3 media disk (production R2) so its orphans are
        // audited too; skip listing it when no bucket is configured.
        $disks=['public','protected-media','learning-content'];
        if (config('filesystems.disks.s3.bucket')) $disks[]='s3';
        foreach ($disks as $name) {
            try {
                foreach (Storage::disk($name)->allFiles() as $path) {
                    if (basename($path)==='.gitignore') continue;
                    if ($name==='learning-content' && (str_starts_with($path,'pdf-previews/') || str_starts_with($path,'translation-builds/') || str_starts_with($path,'backups/') || str_starts_with($path,'chat-evaluation/'))) continue;
                    if ($name==='learning-content' && str_starts_with($path,'protected-media/')) {
                        // protected-media is a prefix inside this same
                        // private bucket, so its files also appear in
                        // this listing; they are known when a media row
                        // on the protected-media disk references them
                        // (true orphans under the prefix still flag).
                        $known=$this->isKnownMediaPath($knownPaths,'protected-media',substr($path,strlen('protected-media/')));
                    } else {
                        $known=$name==='learning-content' ? isset($references[$path]) : $this->isKnownMediaPath($knownPaths,$name,$path);
                    }
                    if (!$known) $issues[]=['type'=>'Possibly unused upload','disk'=>$name,'path'=>$path,'record'=>'No matching database reference'];
                }
            } catch (\Throwable $e) { $issues[]=['type'=>'Storage unavailable','disk'=>$name,'path'=>'','record'=>'File listing failed']; }
        }
        return ['checked_at'=>now()->toIso8601String(),'issues'=>$issues];
    }
    private function isKnownMediaPath(array $knownPaths,string $disk,string $path): bool {
        if (isset($knownPaths[$disk][$path])) return true;
        foreach (['conversions','responsive-images'] as $subdir) {
            $prefix=explode('/',$path)[0].'/'.$subdir.'/';
            if (str_starts_with($path,$prefix) && isset($knownPaths[$disk][$prefix])) return true;
        }
        return false;
    }
}

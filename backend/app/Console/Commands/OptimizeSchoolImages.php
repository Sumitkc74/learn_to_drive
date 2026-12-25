<?php

namespace App\Console\Commands;

use App\Models\DrivingSchool;
use App\Support\SchoolMedia;
use Illuminate\Console\Command;
use Spatie\MediaLibrary\Conversions\ConversionCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

// Backfill WebP card/detail variants for school images uploaded
// before conversions existed. Dry-run by default; --run generates.
class OptimizeSchoolImages extends Command
{
    protected $signature = 'schools:optimize-images {--run : Generate missing variants (default is dry-run)}';
    protected $description = 'Generate responsive WebP variants for existing school logo/gallery images';

    public function handle(): int
    {
        $media = Media::query()
            ->where('model_type', DrivingSchool::class)
            ->whereIn('collection_name', [SchoolMedia::LOGO_COLLECTION, SchoolMedia::GALLERY_COLLECTION])
            ->where('mime_type', 'like', 'image/%')
            ->with('model')
            ->get()
            ->reject(fn (Media $m) => SchoolMedia::isVideo($m));

        $missing = $media->filter(fn (Media $m) => collect(array_keys(SchoolMedia::CONVERSIONS))
            ->contains(fn ($name) => ! $m->hasGeneratedConversion($name)));

        $this->info($media->count().' school images, '.$missing->count().' missing variants.');
        if (! $this->option('run')) {
            $this->info('Dry-run only. Re-run with --run to generate.');
            return self::SUCCESS;
        }
        foreach ($missing as $item) {
            if (! $item->model instanceof DrivingSchool) {
                continue;
            }
            $conversions = ConversionCollection::createForMedia($item)
                ->filter(fn ($c) => array_key_exists($c->getName(), SchoolMedia::CONVERSIONS));
            app(\Spatie\MediaLibrary\Conversions\FileManipulator::class)
                ->performConversions($conversions, $item, onlyMissing: true);
            $this->line('Optimized media '.$item->id.' ('.$item->file_name.')');
        }
        $this->info('Done.');
        return self::SUCCESS;
    }
}

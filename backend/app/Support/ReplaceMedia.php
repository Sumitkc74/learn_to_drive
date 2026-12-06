<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Spatie\MediaLibrary\HasMedia;

class ReplaceMedia
{
    public static function at(HasMedia $record, UploadedFile $file, int $position = 0): void
    {
        $previous = $record->getMedia()->get($position);
        $replacement = $record->addMedia($file)->toMediaCollection();
        $replacement->order_column = $previous?->order_column ?? $position + 1;
        $replacement->save();
        $previous?->delete();
        $record->unsetRelation('media');
    }

    /** Replace the first file in a named collection, new before old. */
    public static function inCollection(HasMedia $record, UploadedFile $file, string $collection): void
    {
        $previous = $record->getMedia($collection)->first();
        $replacement = $record->addMedia($file)->toMediaCollection($collection);
        $replacement->order_column = $previous?->order_column ?? 1;
        $replacement->save();
        if ($previous && $previous->id !== $replacement->id) {
            if ($collection === 'question-images') {
                // Practice attempts snapshot this media id; deleting it
                // 404s the image inside existing attempts. Retain it in
                // a superseded collection (same id/file, so snapshot
                // URLs keep working for the attempt owner only).
                $previous->collection_name = 'superseded-question-images';
                $previous->save();
            } else {
                $previous->delete();
            }
        }
        $record->unsetRelation('media');
    }
}

<?php
namespace App\Support;
class ProtectedMediaUrlGenerator extends \Spatie\MediaLibrary\Support\UrlGenerator\DefaultUrlGenerator {
    public function getUrl(): string {
        // Question images are served through the status-checking
        // controller whatever disk they live on: a direct public/R2 URL
        // would bypass publication status (finding 37).
        $owner = $this->media->model;
        if ($this->media->disk !== 'protected-media' && !$owner instanceof \App\Models\Question) {
            return parent::getUrl();
        }
        $published = $owner instanceof \App\Models\Question && $owner->status === 'Published' && !$owner->trashed();
        return route($published ? 'media.published' : 'media.review', $this->media->id);
    }
    public function getTemporaryUrl(\DateTimeInterface $expiration, array $options = []): string {
        $owner = $this->media->model;
        return ($this->media->disk === 'protected-media' || $owner instanceof \App\Models\Question)
            ? $this->getUrl() : parent::getTemporaryUrl($expiration, $options);
    }
}

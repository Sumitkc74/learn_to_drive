<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class TrafficSign extends Model implements HasMedia
{
    use HasFactory,InteractsWithMedia, TracksCreator;
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'nepaliSignName',
        'description',
        'image',
        'category',
    ];

    // Bilingual SEO text for the individual sign page: the title and
    // meta description are clear in both languages — English pages
    // use the English name, Nepali pages the Nepali name (the app's
    // language rule: an English page does not show the Nepali name),
    // each with a translated "traffic sign in Nepal" suffix. The
    // layout already emits canonical + Open Graph tags from the
    // title/description sections; these feed those sections.
    public function seoTitle(): string
    {
        $name = app()->getLocale() === 'ne' && trim((string) $this->nepaliSignName) !== ''
            ? trim((string) $this->nepaliSignName) : trim((string) $this->name);
        return ($name !== '' ? $name.' — ' : '').__('Traffic sign in Nepal');
    }

    public function seoDescription(): string
    {
        $name = app()->getLocale() === 'ne' && trim((string) $this->nepaliSignName) !== ''
            ? trim((string) $this->nepaliSignName) : trim((string) $this->name);
        $description = trim(preg_replace('/\s+/u', ' ', (string) $this->description));
        if (mb_strlen($description) > 140) $description = mb_substr($description, 0, 137).'…';
        return trim(($name !== '' ? $name.'. ' : '').$description.' '
            .__('Learn this traffic sign for Nepal’s driving licence written exam.'));
    }
}

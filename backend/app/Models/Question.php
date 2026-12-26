<?php

namespace App\Models;

use App\Models\Concerns\TracksCreator;
use App\Services\ContentReadiness;
use App\Support\QuestionReviewIndex;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Question extends Model implements HasMedia
{
    protected static function booted(): void
    {
        static::saving(function ($question) {
            if ($question->isDirty('question') || !$question->exists) {
                $question->language = preg_match('/\p{Devanagari}/u', $question->question ?? '') ? 'ne' : 'en';
            }
            $question->forceFill(QuestionReviewIndex::question($question->question ?? ''));
            if ($question->answer_review_hash && ! hash_equals($question->answer_review_hash, ContentReadiness::answerHash($question))) {
                $question->forceFill(['answer_verified_at' => null, 'answer_verified_by' => null, 'answer_review_hash' => null]);
            }
            // A material change to a live question unpublishes it to Draft
            // for re-verification instead of leaving changed, unverified
            // content visible to learners (finding 34). Category/difficulty
            // edits alone do not unpublish. An explicit move to Archived
            // in the same save is respected.
            if ($question->exists && $question->getOriginal('status') === 'Published'
                && $question->status === 'Published'
                && $question->isDirty(['question', 'option1', 'option2', 'option3', 'option4', 'correctOption', 'explanation'])) {
                $question->status = 'Draft';
                // Changed live content goes back through review, not
                // straight to approved (slice A approval workflow).
                $question->review_state = 'in_review';
            }
            // A live question is by definition approved; keep the
            // workflow state honest on legacy paths that set Published
            // directly (admin form, imports) instead of via
            // ContentApprovalWorkflow::publish().
            if ($question->status === 'Published' && $question->review_state !== 'approved') {
                $question->review_state = 'approved';
            }
        });
    }

    use HasFactory, InteractsWithMedia, SoftDeletes, TracksCreator;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'question',
        'option1',
        'option2',
        'option3',
        'option4',
        'correctOption',
        'category',
        'difficulty',
        'explanation',
        'status',
        'licence_category',
        'source',
        'source_number',
        'source_document',
        'source_page',
        'source_url',
    ];

    public function reviewEvents()
    {
        return $this->hasMany(ContentReviewEvent::class, 'content_id')
            ->where('content_type', 'question')->orderByDesc('id');
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('question-images')->useDisk('protected-media');
    }

    protected $appends = ['image_url'];

    public function getImageUrlAttribute(): ?string
    {
        return $this->getFirstMediaUrl('question-images') ?: null;
    }

    /**
     * Question text that cannot be answered without its diagram: it
     * points at a sign/picture ("this traffic sign", "shown in the
     * figure") or names a sign only by its code ("traffic sign A1",
     * "ट्राफिक चिन्ह A1"). Text-only Road Signs questions that describe
     * the sign in words ("a red-bordered triangular sign") do not
     * require an image and stay servable without one.
     */
    public static function textRequiresImage(?string $text): bool
    {
        $text = trim((string) $text);
        if ($text === '') {
            return false;
        }

        return (bool) preg_match(
            '/\b(?:this|following|above|below)\s+(?:traffic\s+)?(?:sign|picture|figure|diagram|image)\b'
            .'|\bsign\s+shown\b|\bshown\s+in\s+the\s+(?:picture|figure|diagram|image)\b'
            .'|\bin\s+the\s+(?:picture|figure|diagram)\b'
            .'|\btraffic\s+sign\s+[A-Z]\d+\b'
            .'|ट्राफिक\s+चिन्ह\s+[A-Z]\d+'
            .'|(?:यो|तलको|माथिको|देखाइएको)\s+(?:ट्राफिक\s+)?(?:चिन्ह|चित्र)'
            .'|चित्रमा\s+देखाइएको/iu',
            $text
        );
    }

    public function requiresImage(): bool
    {
        return self::textRequiresImage($this->question);
    }

    /**
     * Practice-safe rows: an image-dependent question (deictic text,
     * sign code, or a PDF import flagged needs_diagram) is served only
     * when its diagram is actually attached, even if an admin has
     * published it without one. The seeder already holds unmatched
     * official sign questions as Draft; this guards every other path
     * that can publish or lose the image afterwards.
     */
    public function scopeServableInPractice($query)
    {
        $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $phrases = [
            'this sign', 'this traffic sign', 'following sign', 'following traffic sign',
            'above sign', 'below sign', 'this picture', 'this figure', 'this diagram',
            'this image', 'sign shown', 'shown in the picture', 'shown in the figure',
            'shown in the diagram', 'shown in the image', 'in the picture',
            'in the figure', 'in the diagram',
            'यो चिन्ह', 'तलको चिन्ह', 'माथिको चिन्ह', 'देखाइएको चिन्ह',
            'यो चित्र', 'तलको चित्र', 'देखाइएको चित्र', 'चित्रमा देखाइएको',
        ];
        // Sign codes ("traffic sign A1" / "ट्राफिक चिन्ह A1"): LIKE has
        // no digit class and "_" would also match "traffic sign apply",
        // so enumerate letter+digit (Nepal sign codes run A-C; D spare).
        foreach (range('A', 'D') as $letter) {
            foreach (range(0, 9) as $digit) {
                $phrases[] = 'traffic sign '.$letter.$digit;
                $phrases[] = 'ट्राफिक चिन्ह '.$letter.$digit;
            }
        }

        return $query->where(function ($q) use ($like, $phrases) {
            $q->whereHas('media', fn ($m) => $m->where('collection_name', 'question-images'))
                ->orWhere(function ($inner) use ($like, $phrases) {
                    foreach ($phrases as $phrase) {
                        $inner->where('question', 'not '.$like, '%'.$phrase.'%');
                    }
                    if (\Illuminate\Support\Facades\Schema::hasTable('pdf_question_imports')) {
                        $inner->whereNotExists(fn ($sub) => $sub->selectRaw('1')
                            ->from('pdf_question_imports')
                            ->whereColumn('question_id', 'questions.id')
                            ->where('needs_diagram', true));
                    }
                });
        });
    }

    /**
     * Meaningful alt text for the question diagram. It repeats the
     * question (which names the sign/code being asked about) and never
     * uses the correct option, explanation or media file name, any of
     * which would give the answer away to a screen-reader user.
     */
    public function imageAltText(): string
    {
        return self::imageAltTextFor($this->question);
    }

    public static function imageAltTextFor(?string $questionText): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $questionText));
        if (mb_strlen($text) > 160) {
            $text = mb_substr($text, 0, 157).'…';
        }

        return $text === '' ? __('Question illustration') : __('Question illustration').': '.$text;
    }
}

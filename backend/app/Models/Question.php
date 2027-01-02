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
            // Stable source-based bank identifier for the bank audit
            // (derived, never hand-edited). Guarded so code deployed
            // before the migration cannot try to write a missing column.
            static $hasBankKey = null;
            $hasBankKey ??= \Illuminate\Support\Facades\Schema::hasColumn('questions', 'bank_key');
            if ($hasBankKey) {
                $question->forceFill(['bank_key' => \App\Services\QuestionBankAudit::stableKey([
                    'question' => $question->question, 'option1' => $question->option1,
                    'option2' => $question->option2, 'option3' => $question->option3,
                    'option4' => $question->option4, 'correctOption' => $question->correctOption,
                    'source' => $question->source, 'licence_category' => $question->licence_category,
                    'source_number' => $question->source_number,
                ])]);
            }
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

    // Collection-year label, derived from the existing source fields
    // (no migration, seeders unchanged): the official pool is seeded
    // with source 'dotm-2082-83' and source_document naming the
    // 2082-83 collection. App-written questions have no collection
    // year and return null — never guessed.
    //
    // Yearly replacement plan: when DoTM publishes a new collection
    // (e.g. 2083-84), seed it under a new source value
    // ('dotm-2083-84') alongside the old pool, verify counts/diagrams,
    // then switch practice serving to the new source and archive (do
    // not delete) the old pool so past attempts keep their source
    // label. Update question-source wording and this label's tests in
    // the same change.
    public function collectionYear(): ?string
    {
        foreach ([$this->source, $this->source_document] as $value) {
            if (preg_match('/(\d{4})\s*-\s*(\d{2})\b/', (string) $value, $m)) {
                return $m[1].'-'.$m[2];
            }
        }
        return null;
    }

    public function collectionYearLabel(): ?string
    {
        $year = $this->collectionYear();
        return $year ? __('Collection year :year (official pool)', ['year' => $year]) : null;
    }

    /**
     * Official-fidelity dispute: the published DoTM key is kept for
     * the exam even though reviewers judged it educationally wrong
     * or misleading; the explanation carries the reviewer note
     * teaching the correct point (seeded from REVIEWER_NOTES).
     * Derived from that explanation marker, so no second list can
     * drift. This is not formal verification and never changes the
     * key by itself — see docs/verification-reconciliation.md.
     */
    public function officialKeyDisputed(): bool
    {
        return str_contains((string) $this->explanation,
            'the official answer above is kept for the exam');
    }

    // Same derivation for a practice-attempt snapshot row, which
    // stores source but not source_document.
    public static function collectionYearForSource(?string $source): ?string
    {
        return preg_match('/(\d{4})\s*-\s*(\d{2})\b/', (string) $source, $m)
            ? $m[1].'-'.$m[2] : null;
    }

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
     * points at a sign/picture ("this traffic sign", "the sign
     * below", "shown in the image", "what is pictured?") or names a
     * sign only by its code ("traffic sign A1", "sign A-1",
     * "ट्राफिक चिन्ह A1"). Text-only Road Signs questions that describe
     * the sign in words ("a red-bordered triangular sign", "a sign
     * showing a pedestrian") do not require an image and stay
     * servable without one; "following actions", "documents shown to
     * police" and "figure-eight" are likewise not image references.
     * This is the single classifier: publishing, readiness,
     * validation and practice-serving all judge by it, so the four
     * can never drift apart (docs/diagram-classification-and-ak415.md).
     */
    public static function textRequiresImage(?string $text): bool
    {
        $text = trim((string) $text);
        if ($text === '') {
            return false;
        }

        $visual = '(?:sign|picture|figure|diagram|image|photo|photograph|illustration|symbol|marking)s?(?![-\p{L}])';

        return (bool) preg_match(
            '/\b(?:this|these|following|above|below)[\s-]+(?:traffic[\s-]+|road[\s-]+)?'.$visual.'\b'
            .'|\b(?:traffic\s+|road\s+)?'.$visual.'\s+(?:shown|pictured|illustrated|above|below)\b'
            .'|\b(?:shown|pictured|illustrated)\s+(?:in\s+the\s+(?:picture|figure|diagram|image|photo|photograph|illustration)(?![-\p{L}])|above|below|here)\b'
            .'|\bin\s+the\s+(?:picture|figure|diagram|image|photo|photograph|illustration)(?![-\p{L}])\b'
            .'|\bwhat(?:\'s|\s+is)\s+(?:pictured|illustrated|shown)\b'
            .'|\b(?:traffic|road)\s+sign\s+[A-Z][-\s]?\d+\b|\bsign\s+[A-Z]-?\d+\b'
            .'|(?:ट्राफिक\s+)?चिन्ह\s+[A-Z]-?\d+'
            .'|(?:यो|यी|तलको|माथिको|देखाइएको|दिइएको)\s+(?:ट्राफिक\s+)?(?:चिन्ह|चित्र|सङ्केत|संकेत)'
            .'|(?:तल|माथि)\s+देखाइएको|चित्रमा\s+(?:देखाइएको|के)/iu',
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
        // Judge by the exact textRequiresImage() classifier, not a
        // hand-copied LIKE phrase list: the list had drifted (it
        // missed "following picture", "माथिको चित्र", sign codes
        // past D, and any double-space/hyphen variant the regex
        // catches), so a legacy Published row could be blocked from
        // publishing yet still served in practice. The bank is
        // ~1.1k rows, so scanning id+question is cheap; readiness
        // and validation already scan the same way.
        $imageDependentIds = static::query()->select(['id', 'question'])->cursor()
            ->filter(fn (Question $question) => $question->requiresImage())
            ->map(fn (Question $question) => $question->id)
            ->values()
            ->all();

        return $query->where(function ($q) use ($imageDependentIds) {
            $q->whereHas('media', fn ($m) => $m->where('collection_name', 'question-images'))
                ->orWhere(function ($inner) use ($imageDependentIds) {
                    $inner->whereNotIn('id', $imageDependentIds);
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

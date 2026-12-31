<?php

namespace Database\Seeders;

use App\Models\AppSetting;
use App\Models\ExamInformation;
use App\Models\ExamPaper;
use App\Models\Question;
use App\Models\TrafficSign;
use App\Models\VisionTest;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;

/**
 * Real, production-safe learning content for the Nepal driving licence
 * exams. Every fact here traces to a source listed in
 * ~/workspace/learn-to-drive-content/SOURCES.md.
 *
 * Idempotent: every row is created with firstOrCreate on its natural
 * unique key, so running this seeder repeatedly never duplicates rows.
 * No demo markers, no demo accounts, no environment restriction.
 *
 * Version gate: the entrypoint runs this seeder on every boot, which used
 * to re-check every row (~200 queries) on each cold start. run() now
 * returns early when the stored real_content_version matches VERSION,
 * so boots skip it entirely. BUMP VERSION whenever the seeded content
 * below changes (1 = original 44 EN questions, tutorials, exam info;
 * 2 = Nepali translations; 3 = traffic signs; 4 = 4 schools as Pending
 * (removed Nov 18, 2026: real schools must register and be approved by
 * an admin, never be seeded as partners);
 * 5 = traffic-sign library records; 6 = tutorials and exam info no
 * longer seeded (Nov 29, 2026: admin panel only); 7 = correct-answer
 * positions shuffled deterministically (balanced A/B/C/D) in the
 * English and Nepali question sets; 8 = exam-information text/PDF refresh against DoTM 2082-83; 9 = official DoTM 2082-83 question pools (English, A/K + B);
 * 10 = sign diagrams attached to 141 official sign questions (published),
 * 29 without a confident diagram stay Draft; 11 = malformed official
 * rows (empty question, duplicate/empty options, bad answer letter)
 * held as Draft and unpublished if already live; 12 = PDF extraction
 * artifacts (page headers, previous options, stray question numbers)
 * cleaned from official question/option text);
 * 19 = fragment questions (extraction tails such as B204 "Category B
 * before the test is terminated?", mid-citation openings, option
 * bleed) and genuine duplicate/conflicting official rows held as
 * Draft, trailing "N Question" page artifacts cleaned);
 * 20 = the 20 held rows reviewed against the official DoTM 2082/83
 * English PDFs (giwmscdnone.gov.np/media/files/Category%20AK%202082-83
 * %20English%20(1)_jfsw4vq.pdf and Category%20B%202082-83%20English
 * %20(1)_4bgzjog.pdf, checked 2026-12-25): extraction had duplicated
 * the next question into the previous number (A/K 151/210/350,
 * B 136/172/189/191/193/194/212) and truncated fragments
 * (A/K 177, B 204/211/220/251); those rows now carry the PDF's own
 * wording/options/key for their number and publish. B336 is a
 * genuine repeat of B79 in the PDF, so it stays Draft as the later
 * exact duplicate;
 * 21 = ALL 1,000 rows re-checked against those PDFs (2026-12-25,
 * script extraction: tick-column answer key, option markers,
 * question wording per number): 210 answer keys corrected
 * (A/K 138, B 72 — extraction had shifted keys in ranges),
 * 43 questions and 36 options repaired from the PDF (wrong-topic
 * rows B138/154/166/379 duplicated a neighbour; paraphrases,
 * truncated options and trailing-number artifacts fixed).
 * A/K415's PDF options are Green/Red/Red/Black, so it holds
 * Draft as duplicate options;
 * 22 = source_page filled for all 1,000 official rows from
 * database/seeders/data/official-source-pages.json (physical PDF
 * page, 4-58 in both 59-page documents; printed footer page is
 * physical - 3), extracted and exactly-once-verified per question
 * number by scripts/extract-official-source-pages.py. Bumping is
 * required or new rows will never seed.
 * A deleted row is likewise not restored until the version is bumped.
 * (Publishing safeguards added after 22 — combined "Both (A) and
 * (B)" options no longer flagged as bleed, sign rows created as
 * Draft until their diagram is attached, normalized-duplicate /
 * bleed rows held as Draft — change no seeded content and existing
 * rows already satisfy them, so they need no version bump.)
 *
 * Media repair is NOT version-gated: seeded sign diagrams live on the
 * local disk, which Render's free tier wipes on every restart/redeploy,
 * so repairSeededMedia() runs on every boot and re-attaches any seeded
 * diagram whose file is gone. The same wipe orphans the admin-added
 * question-bank PDFs and vision-test plates, and the exam-information
 * PDFs, whose files are committed under database/seeders/data/ for the
 * same reason, so the repair also covers those three (matched by exact
 * bank name, by test number, and by exact entry name). It only touches
 * files for rows that still exist — a deleted row is never restored —
 * and it never duplicates a media record: a stale record (file missing
 * from disk) is deleted before the file is re-attached from the repo.
 * ExamPaper and ExamInformation media keep their language custom
 * property, matching replacePdf().
 *
 * Deliberately omitted: specific licence fees, written-exam pass marks
 * and question counts, and fine amounts. Published guides disagree on
 * those figures and they change by province and year, so the exam
 * information (admin panel) tells learners to check the current
 * DoTM notice and their province portal instead of stating a figure
 * that may be wrong. Traffic signs are seeded as library records with
 * their official diagrams attached, so the signs list, flashcards
 * and homepage sign count all show real content.
 */
class RealContentSeeder extends Seeder
{
    public const VERSION = 23;

    // Secondary human review (AI-assisted), 31 Dec 2026: the official
    // DoTM key is kept for exam fidelity even where the reviewer
    // disputed it; the note teaches the correct real-world point.
    private const REVIEWER_NOTES = [
        'A/K:269' => 'Blue exhaust smoke generally indicates burning oil; a healthy warmed engine normally has no visible smoke.',
        'A/K:286' => 'A controller regulates motor speed and torque, not battery charging.',
        'A/K:391' => 'Proceed only if the crossing is clear; never move immediately without checking.',
        'A/K:311' => 'Tyre and brake wear generate pollution.',
        'A/K:321' => 'Euro 5 applies to new two-wheelers under the 2082 standard; Euro 6 applies to standard four-wheelers.',
        'A/K:361' => 'A freeway has controlled access; a highway is a broader term.',
        'A/K:371' => 'Check for injury and traffic danger before lifting a fallen motorcycle.',
        'B:238' => 'An ammeter measures current, not power.',
        'B:260' => 'Key needs confirmation against the exact DoTM revision: an accessible official copy marks A (one), while two is typical for conventional four-wheel drive.',
        'B:296' => 'First gear increases wheel torque, not engine power.',
        'B:331' => 'ABS helps maintain steering control during hard braking, not speeding.',
        'B:386' => 'Engine oil lubricates the engine; driving at high speed is not its purpose.',
        'B:391' => 'Proceed only if the crossing is clear.',
    ];

    public function run(): void
    {
        if (AppSetting::read('real_content_version') === (string) self::VERSION) {
            // Version current: skip all seeding. Media repair only
            // matters when seeded files can vanish with the local
            // disk; on R2 (s3 driver) they persist, so skip its
            // per-row queries too and boot does one settings read.
            if (!$this->mediaOnObjectStorage()) {
                $this->repairSeededMedia();
            }
            return;
        }

        $this->repairSeededMedia();

        foreach ($this->balancedQuestions($this->questions()) as $row) {
            $this->seedBalancedQuestion($row);
        }

        // Nepali translations of the same 44 questions, in the same order
        // and with the same correct answers, categories and difficulties.
        // Question language is auto-detected from the question text
        // (Devanagari script means Nepali), so these seed as 'ne' and the
        // English set above seeds as 'en'. No new facts are introduced:
        // every Nepali row is a translation of an English row above.
        foreach ($this->balancedQuestions($this->nepaliQuestions()) as $row) {
            $this->seedBalancedQuestion($row);
        }

        // Traffic-sign questions: one per sign, with the official sign
        // diagram attached as question media. Diagrams are the Nepal
        // Department of Roads signs from the Traffic Signs Manual,
        // via Wikimedia Commons (public domain, PD-Nepal); the SVG files
        // live in database/seeders/data/traffic-signs/ so the seeder can
        // attach them on every boot. The media attach is idempotent:
        // a question that already has its diagram is left alone.
        foreach (array_merge($this->signQuestions(), $this->nepaliSignQuestions()) as [$question, $options, $correct, $category, $difficulty, $explanation, $svg]) {
            // Draft first, publish only once the diagram is attached
            // and the options pass the publishing safeguard: these
            // questions point at the sign, so a missing SVG file must
            // never leave a Published question without its diagram.
            $model = Question::firstOrCreate(['question' => $question], [
                'option1' => $options[0],
                'option2' => $options[1],
                'option3' => $options[2],
                'option4' => $options[3],
                'correctOption' => $correct,
                'category' => $category,
                'difficulty' => $difficulty,
                'explanation' => $explanation,
                'status' => 'Draft',
            ]);
            $path = database_path('seeders/data/traffic-signs/'.$svg);
            $attached = false;
            if ($model->getMedia('question-images')->isEmpty() && is_file($path)) {
                $model->addMedia($path)->preservingOriginal()->toMediaCollection('question-images');
                $attached = true;
            }
            // Only a row this seed created, or one whose diagram this
            // seed just attached, publishes: a Draft an admin chose
            // to unpublish stays Draft.
            if ($model->status === 'Draft' && ($model->wasRecentlyCreated || $attached)
                && app(\App\Services\ContentReadiness::class)->publishIssues($model) === []) {
                $model->forceFill(['status' => 'Published'])->saveQuietly();
            }
        }

        // Traffic-sign library records: one per sign, with the official
        // diagram attached as media, so the learner signs list, the
        // flashcards and the homepage sign count all have real content.
        // The SVGs are the same diagrams attached to the sign questions
        // above. The 'image' value follows the admin's own convention
        // (a placeholder string; the diagram is the media attachment),
        // and the media attach is idempotent.
        foreach ($this->trafficSigns() as [$name, $nepaliName, $description, $svg, $category]) {
            $sign = TrafficSign::firstOrCreate(['name' => $name], [
                'nepaliSignName' => $nepaliName,
                'description' => $description,
                'image' => 'demo',
                'category' => $category,
            ]);
            // Rows seeded before categories existed (or with a wrong
            // one) get the library category filled in on this pass.
            if ($sign->category !== $category) {
                $sign->forceFill(['category' => $category])->save();
            }
            $path = database_path('seeders/data/traffic-signs/'.$svg);
            if ($sign->getMedia()->isEmpty() && is_file($path)) {
                $sign->addMedia($path)->preservingOriginal()->toMediaCollection();
            }
        }

        $this->seedOfficialPools();

        $this->refreshExamInformation();

        // Tutorials and exam information are NOT seeded: they are added
        // from the admin panel only (Nov 29, 2026). Rows already live
        // stay put, and the every-boot repair below still re-attaches
        // their PDFs when a disk wipe orphans them.

        AppSetting::updateOrCreate(['key' => 'real_content_version'], ['value' => (string) self::VERSION]);
    }


    /**
     * Authored (non-official-pool) seeded questions as manifest rows
     * for QuestionBankAudit: English, Nepali, and sign questions in
     * both languages, before option-position balancing (the audit
     * compares option sets + correct text, so order does not matter).
     *
     * @return array<int, array{question:string,options:array,correct:string}>
     */
    public function authoredQuestionRows(): array
    {
        $rows = [];
        foreach (array_merge($this->questions(), $this->nepaliQuestions(),
            $this->signQuestions(), $this->nepaliSignQuestions()) as $row) {
            $rows[] = ['question' => $row[0], 'options' => $row[1], 'correct' => $row[2]];
        }
        return $rows;
    }

    /**
     * Official DoTM 2082-83 written-exam question pools (English),
     * parsed from the PDFs published on dotm.gov.np (Category A/K and
     * Category B, 500 questions each with the published answer key).
     * Rows are keyed by source + licence category + source number so
     * re-seeding never duplicates them, and identical question texts
     * across categories (or the repeated sign questions) stay distinct.
     * Sign-image questions ("What does this traffic sign indicate?")
     * need the sign diagram or they are unanswerable. All 170 are
     * matched to a diagram in official-sign-images.json (Nepal
     * Department of Roads diagrams via Wikimedia Commons, public
     * domain, plus custom illustrative ones) and seed Published with
     * the diagram attached; a future unmatched one would stay Draft
     * until an admin attaches an image. Fragment and genuine
     * duplicate/conflicting rows (below) also stay Draft.
     * Nepali pools are not seeded: DoTM publishes no 2082-83 Nepali
     * PDF, and the older Kalanki Nepali PDFs extract as garbled text.
     */
    private function seedOfficialPools(): void
    {
        $path = database_path('seeders/data/official-pools.json');
        if (!is_file($path)) {
            return;
        }
        $rows = json_decode(file_get_contents($path), true);
        if (!is_array($rows)) {
            return;
        }
        $signImages = $this->officialSignImages();
        $sourcePages = $this->officialSourcePages();
        // Clean every row up front so duplicate/conflict detection
        // compares the same text that will be seeded. Genuine
        // duplicates are identical question + option set within one
        // licence pool (the pools also repeat sign wording with
        // different distractors; those are distinct questions). An
        // exact duplicate keeps its first copy Published and holds
        // later copies as Draft. A conflicting duplicate (same
        // question and options, different correct answer) holds every
        // copy as Draft: the repo data cannot say which answer key
        // belongs to the question, and inventing one is not an option.
        foreach ($rows as &$cleanRow) {
            $cleanRow['question'] = self::cleanOfficialText((string) ($cleanRow['question'] ?? ''), (int) $cleanRow['number']);
            $cleanRow['options'] = array_map(fn ($o) => self::cleanOfficialText((string) $o, (int) $cleanRow['number']), $cleanRow['options'] ?? []);
        }
        unset($cleanRow);
        $duplicateHold = $this->officialDuplicateHolds($rows, $signImages);
        foreach ($rows as $row) {
            // Import validation: a row with an empty question, missing
            // or duplicate options, or an answer letter outside A-D is
            // malformed extraction output. Hold it as Draft (and
            // unpublish it if an earlier seed already served it) until
            // the source text is repaired; never serve it to learners.
            $options = array_map(fn ($o) => trim((string) $o), $row['options'] ?? []);
            $questionText = trim((string) ($row['question'] ?? ''));
            $allText = $questionText.' '.implode(' ', $options);
            $malformed = $questionText === ''
                || count($options) !== 4
                || in_array('', $options, true)
                || count(array_unique($options)) !== 4
                || !in_array($row['correct'] ?? null, ['A', 'B', 'C', 'D'], true)
                // Fragment tails and leftover PDF extraction artifacts
                // are not servable questions (shared with
                // questions:validate so both judge completeness the
                // same way).
                || \App\Support\QuestionCompleteness::fragmentReason($questionText, $options) !== null
                || (bool) preg_match('/Q\.?No?\.|Correct (?:Question|Answer)/', $allText)
                // Normalized duplicates ("Stop." / "stop") and option
                // bleed pass the exact-match checks above; the shared
                // publishing safeguard catches them. A legitimate
                // combined option ("Both (A) and (B)", 17 published
                // rows) is not flagged.
                || app(\App\Services\ContentReadiness::class)->optionIssues(new Question([
                    'question' => $questionText,
                    'option1' => $options[0] ?? null, 'option2' => $options[1] ?? null,
                    'option3' => $options[2] ?? null, 'option4' => $options[3] ?? null,
                    'correctOption' => $row['correct'] ?? null,
                ])) !== [];
            // Image-dependent questions publish only with a matched
            // diagram; without one they stay Draft (excluded). The
            // shared detector also covers sign codes ("traffic sign
            // A1") and Nepali deictic wording, not just the English
            // phrases this pool happens to use.
            $signImage = Question::textRequiresImage($questionText);
            $svg = $signImages[$row['licence_category'].':'.$row['number']] ?? null;
            $path = $svg ? database_path('seeders/data/traffic-signs/'.$svg) : null;
            $matched = $signImage && $path && is_file($path);
            $holdDraft = $malformed || ($signImage && !$matched)
                || isset($duplicateHold[$row['licence_category'].':'.$row['number']]);
            $explanation = 'From the Department of Transport Management 2082-83 question collection for Category '.$row['licence_category'].'.';
            $reviewerNote = self::REVIEWER_NOTES[$row['licence_category'].':'.$row['number']] ?? null;
            if ($reviewerNote !== null) {
                $explanation .= ' Reviewer note: the official answer above is kept for the exam. '.$reviewerNote;
            }
            $model = Question::firstOrCreate(
                ['source' => 'dotm-2082-83', 'licence_category' => $row['licence_category'], 'source_number' => $row['number']],
                [
                    'question' => $row['question'],
                    'option1' => $row['options'][0],
                    'option2' => $row['options'][1],
                    'option3' => $row['options'][2],
                    'option4' => $row['options'][3],
                    'correctOption' => $row['correct'],
                    'category' => $row['subject'],
                    'difficulty' => 'Medium',
                    'explanation' => $explanation,
                    // A sign question is created as Draft and only
                    // published below, after its diagram is attached,
                    // so it is never live without the image it needs.
                    'status' => ($holdDraft || $signImage) ? 'Draft' : 'Published',
                    'review_state' => $holdDraft ? 'draft' : 'approved',
                    'source_document' => 'DoTM 2082-83 question collection, Category '.$row['licence_category'],
                    // Physical PDF page from official-source-pages.json
                    // (extracted/verified by
                    // scripts/extract-official-source-pages.py); null
                    // only if that data file is missing an entry.
                    'source_page' => $sourcePages[$row['licence_category']][$row['number'] - 1] ?? null,
                ]
            );
            // Rows seeded before source pages existed (or with a
            // stale one) get the extracted page filled in.
            $sourcePage = $sourcePages[$row['licence_category']][$row['number'] - 1] ?? null;
            if ($sourcePage !== null && (int) $model->source_page !== $sourcePage) {
                $model->forceFill(['source_page' => $sourcePage])->saveQuietly();
            }
            // Existing rows keep their first-seeded text through
            // firstOrCreate; apply cleaned text to official rows only.
            $textChanged = !$model->wasRecentlyCreated && ($model->question !== $row['question']
                || $model->option1 !== $row['options'][0] || $model->option2 !== $row['options'][1]
                || $model->option3 !== $row['options'][2] || $model->option4 !== $row['options'][3]
                || $model->correctOption !== $row['correct']);
            if ($textChanged) {
                $model->forceFill([
                    'question' => $row['question'], 'option1' => $row['options'][0],
                    'option2' => $row['options'][1], 'option3' => $row['options'][2],
                    'option4' => $row['options'][3],
                    'correctOption' => $row['correct'],
                ])->saveQuietly();
            }
            if ($model->explanation !== $explanation) {
                $model->forceFill(['explanation' => $explanation])->saveQuietly();
            }
            // A repaired row held as Draft only for malformed text
            // publishes once its text is fixed in the source data.
            // Sign rows publish in the matched-diagram step below,
            // after the image is attached, never before it.
            if ($textChanged && !$holdDraft && !$signImage && $model->status === 'Draft') {
                $model->forceFill(['status' => 'Published'])->saveQuietly();
            }
            if ($holdDraft && $model->status !== 'Draft') {
                $model->forceFill(['status' => 'Draft', 'review_state' => 'draft'])->saveQuietly();
            }
            if (! $model->source_document) {
                $model->forceFill([
                    'source_document' => 'DoTM 2082-83 question collection, Category '.$row['licence_category'],
                    'review_state' => $model->status === 'Published' ? 'approved' : ($model->review_state ?: 'draft'),
                ])->saveQuietly();
            }
            if ($matched) {
                // Existing live rows seeded as Draft before the diagram
                // was matched: attach it and publish. Idempotent: a
                // question that already has its diagram is left alone.
                if ($model->getMedia('question-images')->isEmpty()) {
                    $model->addMedia($path)->preservingOriginal()->toMediaCollection('question-images');
                }
                if (!$holdDraft && $model->status === 'Draft') {
                    $model->forceFill(['status' => 'Published'])->saveQuietly();
                }
            }
        }
    }

    /**
     * Official rows to hold as Draft for duplication, keyed by
     * "licence_category:number": later copies of an exact duplicate,
     * and every copy of a conflicting duplicate (same question and
     * options, different correct answer text). Sign questions are
     * distinguished by their matched diagram, so repeated sign
     * wording with a different diagram or distractors never groups.
     *
     * @param  array<int, array<string, mixed>>  $rows  cleaned rows
     * @param  array<string, string>  $signImages
     * @return array<string, true>
     */
    private function officialDuplicateHolds(array $rows, array $signImages): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $options = array_map(
                fn ($o) => \App\Support\QuestionCompleteness::normalize((string) $o),
                $row['options'] ?? []
            );
            sort($options);
            $key = implode('|', [
                $row['licence_category'],
                \App\Support\QuestionCompleteness::normalize((string) ($row['question'] ?? '')),
                implode(',', $options),
                $signImages[$row['licence_category'].':'.$row['number']] ?? '',
            ]);
            $groups[$key][] = $row;
        }
        $hold = [];
        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }
            $answers = array_unique(array_map(function ($row) {
                $index = ['A' => 0, 'B' => 1, 'C' => 2, 'D' => 3][$row['correct'] ?? ''] ?? null;

                return $index === null ? '' : \App\Support\QuestionCompleteness::normalize((string) ($row['options'][$index] ?? ''));
            }, $group));
            foreach ($group as $index => $row) {
                if (count($answers) > 1 || $index > 0) {
                    $hold[$row['licence_category'].':'.$row['number']] = true;
                }
            }
        }

        return $hold;
    }

    /**
     * Remove PDF extraction artifacts from official pool text: page
     * headers ("36 Q.No. Correct Question Answer A B C D"), the previous
     * question's options bleeding into the next question, and stray
     * question numbers. Legitimate amounts (Rs. 500, 15 to 25) stay:
     * a trailing number is removed only when it matches this row's
     * number (or the next), which is how the artifacts appear.
     */
    // Public + static so QuestionBankAudit cleans manifest rows
    // exactly as seeding does (one cleaning implementation).
    public static function cleanOfficialText(string $text, int $number): string
    {
        $text = trim($text);
        // PDF extraction hyphen-space typos (reviewer-flagged):
        // "two- wheeler", "well- conditioned".
        $text = preg_replace('/(\w)- (\w)/', '$1-$2', $text);
        $text = preg_replace('/\s*\d+\s+Q\.?No?\.?\s+Correct (?:Question|Answer)(?:\s+Answer)?\s+A\s+B\s+C\s+D\s*/', ' ', $text);
        $text = preg_replace('/\s*\d*\s*(?:Q\.?No?\.?\s+)?Correct (?:Question|Answer)(?:\s+Answer)?\s+(?:Q\.?No?\.?\s+)?(?:Question\s+)?A\s+B\s+C\s+D\s*/', ' ', $text);
        $text = preg_replace('/^(?:.*?\b)?Correct (?:Question|Answer)(?:\s+Answer)?\s+A\s+B(?:\s+C\s+D)?\s+/', '', $text);
        $text = preg_replace('/\s+Correct Answer\s*$/', '', $text);
        // Page-footer bleed: "...? 16 Question", "3 months imprisonment 19 Question".
        $text = preg_replace('/\s+\d+\s+Question\s*$/', '', $text);
        $text = preg_replace('/^\([A-Da-d]\)\s.*?\([Dd]\)\s+[^?]*?\s(?=[A-Z][a-z])/', '', $text);
        foreach ([$number, $number + 1, $number - 1] as $artifact) {
            $text = preg_replace('/(?<!Rs\. )(?<!NPR )(?<!to )\s+'.preg_quote((string) $artifact, '/').'\.?$/', '', $text);
            $text = preg_replace('/\s+'.preg_quote((string) $artifact, '/').'\.\s+(?=[a-z])/', ' ', $text);
            $text = preg_replace('/\s+'.preg_quote((string) $artifact, '/').'\s+(?=[a-z]+\?)/', ' ', $text);
        }
        return trim(preg_replace('/\s+/', ' ', $text));
    }

    /**
     * licence_category:source_number => sign diagram SVG file for the
     * official sign questions with a confident diagram match.
     *
     * @return array<string, string>
     */
    /**
     * licence_category => physical PDF page per question number
     * (index 0 is question 1) in the official DoTM 2082-83 English
     * PDFs, from official-source-pages.json. Regenerate/verify with
     * scripts/extract-official-source-pages.py (--check); it fails
     * rather than guessing when a number is not located exactly once.
     *
     * @return array<string, array<int, int>>
     */
    private function officialSourcePages(): array
    {
        $path = database_path('seeders/data/official-source-pages.json');
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode(file_get_contents($path), true);

        return is_array($data['pages'] ?? null) ? $data['pages'] : [];
    }

    private function officialSignImages(): array
    {
        $path = database_path('seeders/data/official-sign-images.json');
        if (!is_file($path)) {
            return [];
        }
        $data = json_decode(file_get_contents($path), true);

        return is_array($data['images'] ?? null) ? $data['images'] : [];
    }

    private function refreshExamInformation(): void
    {
        $updates = [
            'Licence categories A and B' => 'Category A is for motorcycles and Category K for scooters/mopeds (minimum age 16). Category B is for cars, jeeps, vans and pickups (minimum age 18). Heavier vehicles use further categories; confirm the exact category with your transport office before applying.',
            'The written exam (Likhit)' => 'A computer-based multiple-choice exam in Nepali or English: 25 questions in 30 minutes, 4 marks each, with 60 of 100 needed to pass. Questions are drawn from the published 500-question DoTM collection for your licence category. Check your transport office notice before exam day.',
            'The trial (practical) test' => 'A marked practical course scored out of 100, with 70 needed to pass. Stations vary by licence category: motorcycle/scooter trials include stations such as the figure-8 and narrow plank, while car trials use a different course. You get three attempts on one written pass.',
            'Documents and steps to apply' => 'Apply through your province transport portal, then attend in person for biometrics and document checks. Bring your citizenship certificate and a passport photo, and be ready for blood-group and eye checks. Check the portal for current National ID and mobile-number requirements, and use your name exactly as on your citizenship.',
        ];
        foreach ($this->examInformationPdfs() as [$file, $name]) {
            $info = ExamInformation::where('name', $name)->first();
            if (!$info) continue;
            $info->forceFill(['description' => $updates[$name]])->saveQuietly();
            $path = database_path('seeders/data/exam-information/'.$file);
            if (is_file($path)) {
                foreach ($info->getMedia() as $media) $media->delete();
                $info->unsetRelation('media');
                $info->addMedia($path)->preservingOriginal()->withCustomProperties(['language' => $info->language])->toMediaCollection();
            }
        }
    }

    /**
     * Deterministically rebalance correct-answer positions.
     *
     * The authored sets put the correct answer at A for 39 of 44
     * questions, which learners can game. Each question keeps its exact
     * option texts and correct answer text; only the option order (and
     * therefore the correct letter) changes. Target positions are an
     * exactly balanced A/B/C/D list (11 each for 44) shuffled with a
     * fixed-seed LCG, so every seed run produces the same order, and
     * the English and Nepali sets (same order, same length) get the
     * same target position per index. Distractors are rotated by index
     * so the correct answer is not the only option that moved.
     *
     * @param  array<int, array{string, array<int, string>, string, string, string, string}>  $rows
     * @return array<int, array{string, array<int, string>, string, string, string, string}>
     */
    private function balancedQuestions(array $rows): array
    {
        $targets = [];
        foreach (range(0, count($rows) - 1) as $i) {
            $targets[] = $i % 4;
        }
        // Fisher-Yates with a fixed-seed LCG: deterministic across runs
        // and PHP versions (no reliance on mt_srand/shuffle internals).
        $state = 20261204;
        for ($i = count($targets) - 1; $i > 0; $i--) {
            $state = (1103515245 * $state + 12345) % 2147483648;
            $j = $state % ($i + 1);
            [$targets[$i], $targets[$j]] = [$targets[$j], $targets[$i]];
        }

        return array_map(function (array $row, int $index) use ($targets) {
            [$question, $options, $correct, $category, $difficulty, $explanation] = $row;
            $correctIndex = ord($correct) - 65;
            $correctText = $options[$correctIndex];
            $distractors = array_values(array_filter(
                $options,
                fn ($option, $i) => $i !== $correctIndex,
                ARRAY_FILTER_USE_BOTH
            ));
            $rotate = $index % count($distractors);
            $distractors = array_merge(array_slice($distractors, $rotate), array_slice($distractors, 0, $rotate));
            array_splice($distractors, $targets[$index], 0, [$correctText]);

            return [$question, $distractors, chr(65 + $targets[$index]), $category, $difficulty, $explanation];
        }, $rows, array_keys($rows));
    }

    /**
     * Seed one balanced question, updating the option order of an
     * existing seeded row in place so a VERSION bump reshuffles the
     * live bank. Only rows whose option texts still match the seeded
     * set are touched: an admin-edited question keeps its edits (and
     * its status) untouched. Existing practice attempts grade from
     * their own snapshots, so reshuffling never changes a past or
     * in-progress attempt. The update bypasses the Question saving
     * observer's unpublish-on-material-edit rule via saveQuietly():
     * this is the same verified content in a different order, not an
     * unverified edit, so Published rows stay Published.
     *
     * @param  array{string, array<int, string>, string, string, string, string}  $row
     */
    private function seedBalancedQuestion(array $row): void
    {
        [$question, $options, $correct, $category, $difficulty, $explanation] = $row;
        // Publishing safeguard for authored rows too: a future edit
        // that introduces duplicate/invalid options (or deictic
        // wording with no diagram) seeds as Draft instead of going
        // live. Road Signs rows here describe the sign in words, so
        // an illustration is optional and never blocks them.
        $publishable = app(\App\Services\ContentReadiness::class)->publishIssues(new Question([
            'question' => $question,
            'option1' => $options[0], 'option2' => $options[1],
            'option3' => $options[2], 'option4' => $options[3],
            'correctOption' => $correct, 'category' => $category,
        ]), false) === [];
        $model = Question::firstOrCreate(['question' => $question], [
            'option1' => $options[0],
            'option2' => $options[1],
            'option3' => $options[2],
            'option4' => $options[3],
            'correctOption' => $correct,
            'category' => $category,
            'difficulty' => $difficulty,
            'explanation' => $explanation,
            'status' => $publishable ? 'Published' : 'Draft',
        ]);
        if ($model->wasRecentlyCreated) {
            return;
        }
        $existing = [$model->option1, $model->option2, $model->option3, $model->option4];
        $sortedExisting = $existing;
        $sortedSeeded = $options;
        sort($sortedExisting);
        sort($sortedSeeded);
        if ($sortedExisting !== $sortedSeeded || $existing === $options && $model->correctOption === $correct) {
            return;
        }
        $model->forceFill([
            'option1' => $options[0],
            'option2' => $options[1],
            'option3' => $options[2],
            'option4' => $options[3],
            'correctOption' => $correct,
        ]);
        if ($model->answer_review_hash) {
            // Same verified content, new order: keep verification valid
            // by rehashing instead of letting it look like an edit.
            $model->forceFill(['answer_review_hash' => \App\Services\ContentReadiness::answerHash($model)]);
        }
        $model->saveQuietly();
    }

    /**
     * Re-attach seeded media whose files are gone from disk. Runs on
     * every boot (see run()): Render's free tier wipes the local disk
     * on restart/redeploy, which orphans the media records. Only rows
     * that still exist are repaired; a deleted row is never restored,
     * and a record whose file is still present is left alone.
     */
    private function mediaOnObjectStorage(): bool
    {
        $mediaDisk = config('media-library.disk_name', 'public');
        return config('filesystems.disks.protected-media.driver') === 's3'
            && config("filesystems.disks.{$mediaDisk}.driver") === 's3';
    }

    private function repairSeededMedia(): void
    {
        foreach ($this->officialSignImages() as $key => $svg) {
            [$category, $number] = explode(':', $key);
            $model = Question::where('source', 'dotm-2082-83')
                ->where('licence_category', $category)
                ->where('source_number', (int) $number)
                ->first();
            if ($model) {
                $this->repairMedia($model, 'question-images', database_path('seeders/data/traffic-signs/'.$svg));
            }
        }
        foreach (array_merge($this->signQuestions(), $this->nepaliSignQuestions()) as [$question, $options, $correct, $category, $difficulty, $explanation, $svg]) {
            $model = Question::where('question', $question)->first();
            if ($model) {
                $this->repairMedia($model, 'question-images', database_path('seeders/data/traffic-signs/'.$svg));
            }
        }
        // One query for all 99 signs: this repair runs on every boot.
        $signsByName = TrafficSign::whereIn('name', array_column($this->trafficSigns(), 0))
            ->get()->keyBy('name');
        foreach ($this->trafficSigns() as [$name, $nepaliName, $description, $svg, $category]) {
            $sign = $signsByName->get($name);
            if ($sign) {
                $this->repairMedia($sign, 'default', database_path('seeders/data/traffic-signs/'.$svg));
            }
        }
        foreach ([6, 8, 12, 29, 42, 74] as $testNumber) {
            $test = VisionTest::where('testNumber', $testNumber)->first();
            if ($test) {
                $this->repairMedia($test, 'default', database_path('seeders/data/vision-plates/vision-plate-'.$testNumber.'.png'));
            }
        }
        foreach ($this->questionBanks() as [$file, $name]) {
            $paper = ExamPaper::where('name', $name)->first();
            if ($paper) {
                $this->repairMedia($paper, 'default', database_path('seeders/data/question-banks/'.$file), ['language' => $paper->language]);
            }
        }
        foreach ($this->examInformationPdfs() as [$file, $name]) {
            $info = ExamInformation::where('name', $name)->first();
            if ($info) {
                $this->repairMedia($info, 'default', database_path('seeders/data/exam-information/'.$file), ['language' => $info->language]);
            }
        }
    }

    /**
     * Repo file => exact live ExamInformation name, from the public API
     * (GET /api/examInformation, 2026-11-21). The 4 entries only: the
     * live "Test Exam Info Admin" row is test data and is deliberately
     * not repaired.
     *
     * @return array<int, array{string, string}>
     */
    private function examInformationPdfs(): array
    {
        return [
            ['exam-info-licence-categories-a-and-b.pdf', 'Licence categories A and B'],
            ['exam-info-written-exam-likhit.pdf', 'The written exam (Likhit)'],
            ['exam-info-trial-practical-test.pdf', 'The trial (practical) test'],
            ['exam-info-documents-and-steps-to-apply.pdf', 'Documents and steps to apply'],
        ];
    }

    /**
     * Repo file => exact live ExamPaper name, from the public API
     * (GET /api/examPaper, 2026-11-20). The 12 banks only: the live
     * "Test Question Bank Admin" row is test data and is deliberately
     * not repaired.
     *
     * @return array<int, array{string, string}>
     */
    private function questionBanks(): array
    {
        return [
            ['question-bank-english.pdf', 'Nepal Driving Licence Exam — Question Bank (English)'],
            ['question-bank-nepali.pdf', 'नेपाल सवारी चालक अनुमतिपत्र परीक्षा — प्रश्न बैंक (नेपाली)'],
            ['question-bank-english-general.pdf', 'Nepal Driving Licence Exam — General Questions (English)'],
            ['question-bank-english-road-signs.pdf', 'Nepal Driving Licence Exam — Road Signs Questions (English)'],
            ['question-bank-english-traffic-rules.pdf', 'Nepal Driving Licence Exam — Traffic Rules Questions (English)'],
            ['question-bank-english-road-safety.pdf', 'Nepal Driving Licence Exam — Road Safety Questions (English)'],
            ['question-bank-english-vehicle-knowledge.pdf', 'Nepal Driving Licence Exam — Vehicle Knowledge Questions (English)'],
            ['question-bank-nepali-general.pdf', 'नेपाल सवारी चालक अनुमतिपत्र परीक्षा — सामान्य प्रश्नहरू (नेपाली)'],
            ['question-bank-nepali-road-signs.pdf', 'नेपाल सवारी चालक अनुमतिपत्र परीक्षा — सडक चिन्ह प्रश्नहरू (नेपाली)'],
            ['question-bank-nepali-traffic-rules.pdf', 'नेपाल सवारी चालक अनुमतिपत्र परीक्षा — ट्राफिक नियम प्रश्नहरू (नेपाली)'],
            ['question-bank-nepali-road-safety.pdf', 'नेपाल सवारी चालक अनुमतिपत्र परीक्षा — सडक सुरक्षा प्रश्नहरू (नेपाली)'],
            ['question-bank-nepali-vehicle-knowledge.pdf', 'नेपाल सवारी चालक अनुमतिपत्र परीक्षा — सवारी ज्ञान प्रश्नहरू (नेपाली)'],
        ];
    }

    private function repairMedia($model, string $collection, ?string $path, array $customProperties = []): void
    {
        if (!$path || !is_file($path)) {
            return;
        }
        $live = false;
        foreach ($model->getMedia($collection) as $media) {
            try {
                $exists = Storage::disk($media->disk)->exists($media->getPathRelativeToRoot());
            } catch (\Throwable) {
                // Storage unavailable: leave records alone rather than
                // deleting media that may still be there.
                return;
            }
            if ($exists) {
                $live = true;
            } else {
                $media->delete();
            }
        }
        if (!$live) {
            $model->unsetRelation('media');
            $fileAdder = $model->addMedia($path)->preservingOriginal();
            if ($customProperties !== []) {
                $fileAdder->withCustomProperties($customProperties);
            }
            $fileAdder->toMediaCollection($collection);
        }
    }

    /** @return array<int, array{string, array<int, string>, string, string, string, string}> */
    private function questions(): array
    {
        return [
            // General
            ['On which side of the road must you drive in Nepal?',
                ['The left-hand side', 'The right-hand side', 'The middle of the road', 'Either side, as you prefer'], 'A', 'General', 'Easy',
                'Nepal is a left-hand traffic country, so you keep left and normally overtake on the right.'],
            ['Which authority issues driving licences in Nepal?',
                ['The Department of Transport Management (DoTM)', 'Nepal Traffic Police', 'Your local municipality', 'The Department of Roads'], 'A', 'General', 'Easy',
                'DoTM handles licensing and registration; Traffic Police handle on-road enforcement.'],
            ['Which document proves you are licensed to drive a vehicle?',
                ['A valid driving licence for that vehicle category', 'A citizenship certificate alone', 'A vehicle bluebook alone', 'An insurance paper alone'], 'A', 'General', 'Easy',
                'Only a valid licence for the matching category authorises you to drive that vehicle.'],
            ['What is the minimum age for a Category A licence (motorcycle or scooter) in Nepal?',
                ['16 years', '18 years', '21 years', '15 years'], 'A', 'General', 'Easy',
                'Category A covers motorcycles and scooters and can be applied for at 16.'],
            ['What is the minimum age for a Category B licence (car, jeep or van) in Nepal?',
                ['16 years', '18 years', '21 years', '25 years'], 'B', 'General', 'Easy',
                'Category B covers cars, jeeps and vans and requires you to be 18.'],
            ['What form does the written licence exam (Likhit) take in Nepal?',
                ['Computer-based multiple-choice questions, in Nepali or English', 'A handwritten essay exam', 'An oral exam only', 'A practical driving test only'], 'A', 'General', 'Easy',
                'The written exam is computer-based, with four options per question, and you choose Nepali or English.'],
            ['After passing the written exam, what is the next step to get a licence?',
                ['Take the practical trial (driving) test', 'Pay the final fee and collect the card at once', 'Retake the written exam', 'Wait one year'], 'A', 'General', 'Easy',
                'The written pass qualifies you for the trial; the licence is issued only after you pass it.'],
            ['What score is needed to pass the practical trial test in Nepal?',
                ['50 out of 100', '60 out of 100', '70 out of 100', '80 out of 100'], 'C', 'General', 'Medium',
                'Under the point-based trial system, candidates start at 100 and must finish with 70 or more.'],
            ['How many trial attempts do you get on one written-exam pass?',
                ['One attempt', 'Two attempts', 'Three attempts', 'Five attempts'], 'C', 'General', 'Medium',
                'You get three trial attempts on one written pass; failing all three means starting the process again.'],
            ['What does your licence category control?',
                ['Which types of vehicle you are allowed to drive', 'How fast you may drive', 'Which roads you may use', 'How many passengers you may carry'], 'A', 'General', 'Easy',
                'A category authorises a vehicle class; driving another class without it is unlicensed driving.'],
            // Road Signs
            ['What does a red-bordered triangular road sign mean?',
                ['Warning: a hazard lies ahead', 'A rule you must obey', 'Information about a place', 'Parking is allowed here'], 'A', 'Road Signs', 'Easy',
                'Triangular signs with a red border warn of hazards ahead, such as a bend or a crossing.'],
            ['What does a red-bordered circular road sign mean?',
                ['Something is prohibited', 'Something is mandatory', 'A place to stop for rest', 'A warning of a hazard'], 'A', 'Road Signs', 'Easy',
                'A red-bordered circle gives a prohibition, for example no entry or no overtaking.'],
            ['What does a blue circular road sign mean?',
                ['An instruction you must follow', 'Something is prohibited', 'A warning of a hazard', 'A tourist attraction'], 'A', 'Road Signs', 'Medium',
                'Blue circles give mandatory instructions, such as keep left or turn in the shown direction.'],
            ['What must you do at a red octagonal STOP sign?',
                ['Come to a complete stop, then proceed only when it is safe', 'Slow down but keep rolling', 'Stop only if other traffic is coming', 'Sound your horn and proceed'], 'A', 'Road Signs', 'Easy',
                'STOP means a full stop at the line, not just slowing down, before you move off safely.'],
            ['What does an upside-down triangular sign (point at the bottom, red border) mean?',
                ['Give way to traffic on the road you are joining', 'Stop completely', 'No entry', 'Road works ahead'], 'A', 'Road Signs', 'Medium',
                'The inverted triangle is the give-way sign: yield to traffic that has priority.'],
            ['What does a sign showing a pedestrian on a striped crossing mean?',
                ['A pedestrian crossing is ahead', 'Pedestrians are prohibited here', 'A school is nearby', 'Parking for pedestrians'], 'A', 'Road Signs', 'Easy',
                'It warns you a zebra crossing is coming, so slow down and be ready to stop.'],
            ['What does a blue square sign with a white letter P mean?',
                ['Parking is allowed here', 'Petrol station ahead', 'Police checkpoint ahead', 'Pedestrians only'], 'A', 'Road Signs', 'Easy',
                'The P sign marks a place where parking is permitted.'],
            ['What does a sign showing a horn with a red line through it mean?',
                ['Do not sound your horn here', 'Sound your horn to warn others', 'Horn testing area', 'Horn repair ahead'], 'A', 'Road Signs', 'Medium',
                'The crossed-out horn is a no-horn zone, used near hospitals, schools and similar places.'],
            // Traffic Rules
            ['What does a red traffic light mean?',
                ['Stop and wait behind the stop line', 'Proceed with caution', 'Slow down and keep going', 'Turn left only'], 'A', 'Traffic Rules', 'Easy',
                'Red means stop. You must wait behind the stop line until the light changes.'],
            ['What does an amber (yellow) traffic light mean?',
                ['Speed up to beat the red light', 'Prepare to stop; do not enter unless it is unsafe to stop', 'Proceed freely', 'Only left turns are allowed'], 'B', 'Traffic Rules', 'Medium',
                'Amber warns the light is about to turn red, so you prepare to stop rather than rushing through.'],
            ['What does a green traffic light mean?',
                ['Proceed, but only if the way ahead is clear', 'Proceed at any speed', 'Stop and wait', 'Turn around'], 'A', 'Traffic Rules', 'Easy',
                'Green means you may go, but you must still check the way is clear before moving off.'],
            ['What must you do when a pedestrian is already crossing at a zebra crossing?',
                ['Stop and let them cross', 'Drive around them slowly', 'Sound your horn and proceed', 'Overtake them on the crossing'], 'A', 'Traffic Rules', 'Easy',
                'Pedestrians on a crossing have priority; you must stop and wait until they have crossed.'],
            ['On which side do you normally overtake another vehicle in Nepal?',
                ['On the left', 'On the right', 'On either side', 'On the shoulder'], 'B', 'Traffic Rules', 'Easy',
                'Because Nepal keeps left, overtaking is normally done on the right, when it is safe.'],
            ['When must you use your indicators?',
                ['Before turning or changing lanes', 'Only at night', 'Only on highways', 'Only when traffic police are present'], 'A', 'Traffic Rules', 'Easy',
                'Signal in good time before every turn and lane change so other road users know your intention.'],
            ['When must your headlights be on?',
                ['At night and in poor visibility, such as rain, fog or tunnels', 'Only on highways', 'Only when it is raining', 'Only after midnight'], 'A', 'Traffic Rules', 'Easy',
                'Headlights are for seeing and being seen whenever daylight is not enough.'],
            ['What must you do when an emergency vehicle with sirens approaches?',
                ['Pull to the side safely and let it pass', 'Speed up to stay ahead of it', 'Follow closely behind it', 'Stop in the middle of the road'], 'A', 'Traffic Rules', 'Easy',
                'Emergency vehicles on call have priority; move aside safely and do not block them.'],
            ['When turning right across oncoming traffic, what must you do?',
                ['Give way to oncoming traffic and turn only when it is safe', 'Turn immediately; oncoming traffic must stop', 'Sound your horn and turn', 'Turn from the left lane'], 'A', 'Traffic Rules', 'Medium',
                'A right turn across traffic never has priority over vehicles coming towards you.'],
            ['What is the rule about driving after drinking alcohol?',
                ['Never drive after drinking', 'One drink is always safe', 'It is fine for short distances', 'It is fine if you drive slowly'], 'A', 'Traffic Rules', 'Easy',
                'Drink driving is one of the most seriously treated offences and a major cause of crashes.'],
            ['What is the rule about using a hand-held mobile phone while driving?',
                ['Do not use one; it distracts you from the road', 'It is fine in slow traffic', 'It is fine if you hold it low', 'It is fine on a straight road'], 'A', 'Traffic Rules', 'Easy',
                'A hand-held phone takes your eyes, hands and attention off driving and is not permitted.'],
            ['Who must wear a seatbelt in a car?',
                ['The driver and the front-seat passengers', 'Only the driver', 'Only passengers', 'Nobody, it is optional'], 'A', 'Traffic Rules', 'Easy',
                'Seatbelts are mandatory for the driver and front-seat passengers on every trip.'],
            // Road Safety
            ['Why must a motorcycle rider wear a helmet?',
                ['It protects the head in a crash, the most serious injury risk', 'It keeps the wind out of your eyes only', 'It is needed only on highways', 'It is needed only at night'], 'A', 'Road Safety', 'Easy',
                'A helmet is the single most effective protection a rider has in a crash.'],
            ['What is a safe following distance?',
                ['A gap large enough to stop safely, made larger in rain or poor grip', 'One car length at any speed', 'Half a car length in traffic', 'No gap is needed if you brake quickly'], 'A', 'Road Safety', 'Medium',
                'The faster you go, and the worse the grip, the longer your stopping distance becomes.'],
            ['Why should you slow down in rain?',
                ['Wet roads reduce grip and lengthen stopping distances', 'Rain damages the engine', 'Wipers use too much fuel', 'Other drivers slow down anyway'], 'A', 'Road Safety', 'Easy',
                'Water between tyre and road cuts grip, so braking takes longer and skidding is more likely.'],
            ['What should you do first if your brakes fail?',
                ['Pump the brake pedal, change to a lower gear, and steer to a safe place to stop', 'Switch the engine off at speed', 'Pull the handbrake hard at once', 'Keep accelerating to reach a workshop'], 'A', 'Road Safety', 'Hard',
                'Pumping may restore pressure, engine braking slows you, and a hard handbrake pull can lock the wheels.'],
            ['What should you do if a tyre bursts while driving?',
                ['Hold the steering firmly, ease off the accelerator, and slow down gradually', 'Brake hard immediately', 'Steer sharply to the roadside', 'Accelerate to keep control'], 'A', 'Road Safety', 'Hard',
                'Sudden braking or steering after a burst can throw the vehicle out of control.'],
            ['What should you check before a long journey?',
                ['Tyres, brakes, lights, fluid levels and fuel', 'Only the fuel gauge', 'Only the mirrors', 'Nothing, if the vehicle started fine'], 'A', 'Road Safety', 'Easy',
                'A short pre-journey check catches the faults that cause most breakdowns and crashes.'],
            ['What should you do if you feel drowsy while driving?',
                ['Stop somewhere safe and rest before continuing', 'Open a window and keep driving', 'Drive faster to arrive sooner', 'Drink tea and keep going at speed'], 'A', 'Road Safety', 'Easy',
                'Drowsiness slows reactions as much as drink does; fresh air does not replace rest.'],
            ['What should you do if oncoming headlights dazzle you at night?',
                ['Look towards the left edge of the road and slow down', 'Stare at the lights', 'Switch on your full beam', 'Close your eyes briefly'], 'A', 'Road Safety', 'Medium',
                'Looking at the road edge keeps you in lane while your eyes recover from the glare.'],
            // Vehicle Knowledge
            ['What does a red oil-pressure warning light mean?',
                ['Stop safely as soon as you can and check the oil; do not keep driving', 'Top up the oil at the next fuel station, whenever that is', 'The oil needs changing next month', 'The warning is only for diesel vehicles'], 'A', 'Vehicle Knowledge', 'Medium',
                'Loss of oil pressure can seize the engine within minutes, so stop promptly and safely.'],
            ['What does an engine temperature warning light mean?',
                ['The engine is overheating; stop safely and let it cool', 'The heater is on', 'The coolant needs topping up next week', 'The fan belt is loose only'], 'A', 'Vehicle Knowledge', 'Medium',
                'Driving on with an overheating engine causes serious, expensive damage.'],
            ['Why does correct tyre pressure matter?',
                ['Under-inflated tyres harm handling, wear out faster and use more fuel', 'It only affects ride comfort', 'It only matters for long journeys', 'Pressure has no effect on safety'], 'A', 'Vehicle Knowledge', 'Medium',
                'Wrong pressure changes grip and braking and can lead to a blowout.'],
            ['What is engine braking?',
                ['Using a lower gear to slow the vehicle, especially useful downhill', 'Braking with the engine switched off', 'Using the handbrake at speed', 'Braking only with the front brakes'], 'A', 'Vehicle Knowledge', 'Hard',
                'A lower gear holds speed down on descents without overheating the brakes.'],
            ['Why must you check mirrors and the blind spot before changing lanes?',
                ['A vehicle beside you may be hidden from the mirrors alone', 'It is only a courtesy to other drivers', 'Mirrors are legally optional', 'Blind spots only exist in large vehicles'], 'A', 'Vehicle Knowledge', 'Easy',
                'Every vehicle has a blind spot beside it that mirrors do not cover.'],
            ['What is the handbrake (parking brake) for?',
                ['Holding the vehicle stationary, especially on a slope', 'Stopping quickly at speed', 'Replacing the foot brake', 'Locking the steering'], 'A', 'Vehicle Knowledge', 'Easy',
                'The handbrake holds the parked vehicle; it is not a substitute for the foot brake at speed.'],
        ];
    }

    /** @return array<int, array{string, array<int, string>, string, string, string, string}> */
    private function nepaliQuestions(): array
    {
        return [
            // General
            ['नेपालमा सडकको कुन तर्फ गाडी चलाउनुपर्छ?',
                ['बायाँतर्फ', 'दायाँतर्फ', 'सडकको बीचमा', 'आफ्नो रोजाइ अनुसार जुनसुकै तर्फ'], 'A', 'General', 'Easy',
                'नेपालमा बायाँतर्फ गाडी चलाइन्छ, त्यसैले बायाँ बस्नुहोस् र सामान्यतया दायाँबाट ओभरटेक गर्नुहोस्।'],
            ['नेपालमा सवारी चालक अनुमतिपत्र (लाइसेन्स) कुन निकायले जारी गर्छ?',
                ['यातायात व्यवस्था विभाग (DoTM)', 'नेपाल ट्राफिक प्रहरी', 'आफ्नो स्थानीय नगरपालिका', 'सडक विभाग'], 'A', 'General', 'Easy',
                'लाइसेन्स र दर्ता DoTM ले हेर्छ; सडकमा नियम पालना गराउने काम ट्राफिक प्रहरीको हो।'],
            ['तपाईंसँग गाडी चलाउने अनुमति छ भन्ने कुन कागजातले प्रमाणित गर्छ?',
                ['उक्त सवारीको श्रेणीको मान्य लाइसेन्स', 'नागरिकता प्रमाणपत्र मात्र', 'सवारीको ब्लुबुक मात्र', 'बीमाको कागज मात्र'], 'A', 'General', 'Easy',
                'मिल्दो श्रेणीको मान्य लाइसेन्सले मात्र उक्त सवारी चलाउन अनुमति दिन्छ।'],
            ['नेपालमा श्रेणी ए (मोटरसाइकल वा स्कुटर) को लाइसेन्सका लागि न्यूनतम उमेर कति हो?',
                ['16 वर्ष', '18 वर्ष', '21 वर्ष', '15 वर्ष'], 'A', 'General', 'Easy',
                'श्रेणी ए मोटरसाइकल र स्कुटरका लागि हो र 16 वर्षमा आवेदन दिन सकिन्छ।'],
            ['नेपालमा श्रेणी बी (कार, जीप वा भ्यान) को लाइसेन्सका लागि न्यूनतम उमेर कति हो?',
                ['16 वर्ष', '18 वर्ष', '21 वर्ष', '25 वर्ष'], 'B', 'General', 'Easy',
                'श्रेणी बी कार, जीप र भ्यानका लागि हो र यसका लागि 18 वर्ष पुगेको हुनुपर्छ।'],
            ['नेपालमा लिखित लाइसेन्स परीक्षा (लिखित) कस्तो हुन्छ?',
                ['कम्प्युटरमा आधारित बहुविकल्पीय प्रश्नहरू, नेपाली वा अङ्ग्रेजीमा', 'हस्तलिखित निबन्ध परीक्षा', 'मौखिक परीक्षा मात्र', 'प्रयोगात्मक परीक्षा मात्र'], 'A', 'General', 'Easy',
                'लिखित परीक्षा कम्प्युटरमा हुन्छ, प्रत्येक प्रश्नमा चार विकल्प हुन्छन्, र तपाईं नेपाली वा अङ्ग्रेजी रोज्न सक्नुहुन्छ।'],
            ['लिखित परीक्षा पास गरेपछि लाइसेन्स पाउन अर्को चरण के हो?',
                ['प्रयोगात्मक (ट्रायल) परीक्षा दिने', 'अन्तिम शुल्क तिरेर तुरुन्तै कार्ड लिने', 'लिखित परीक्षा फेरि दिने', 'एक वर्ष पर्खने'], 'A', 'General', 'Easy',
                'लिखित पास भएपछि ट्रायल दिन पाइन्छ; लाइसेन्स ट्रायल पास गरेपछि मात्र दिइन्छ।'],
            ['नेपालमा प्रयोगात्मक (ट्रायल) परीक्षा पास गर्न कति अङ्क चाहिन्छ?',
                ['100 मा 50', '100 मा 60', '100 मा 70', '100 मा 80'], 'C', 'General', 'Medium',
                'अङ्कमा आधारित ट्रायल प्रणालीमा तपाईं 100 अङ्कबाट सुरु गर्नुहुन्छ र पास हुन 70 वा सोभन्दा बढी अङ्क ल्याउनुपर्छ।'],
            ['एउटा लिखित पासमा कतिवटा ट्रायल प्रयास पाइन्छ?',
                ['एक प्रयास', 'दुई प्रयास', 'तीन प्रयास', 'पाँच प्रयास'], 'C', 'General', 'Medium',
                'एउटा लिखित पासमा तीन ट्रायल प्रयास पाइन्छ; तीनै प्रयासमा असफल भएमा प्रक्रिया फेरि सुरु गर्नुपर्छ।'],
            ['तपाईंको लाइसेन्सको श्रेणीले के निर्धारण गर्छ?',
                ['कुन प्रकारका सवारी चलाउन पाइन्छ', 'कति छिटो चलाउन पाइन्छ', 'कुन सडक प्रयोग गर्न पाइन्छ', 'कतिजना यात्रु बोक्न पाइन्छ'], 'A', 'General', 'Easy',
                'श्रेणीले सवारीको वर्ग निर्धारण गर्छ; त्यसबाहेकको वर्गको सवारी चलाउनु बिना लाइसेन्स गाडी चलाउनु हो।'],
            // Road Signs
            ['रातो किनारा भएको त्रिकोणाकार सडक चिन्हको अर्थ के हो?',
                ['चेतावनी: अगाडि खतरा छ', 'पालना गर्नुपर्ने नियम', 'स्थानबारे जानकारी', 'यहाँ पार्किङ गर्न पाइन्छ'], 'A', 'Road Signs', 'Easy',
                'रातो किनारा भएको त्रिकोणाकार चिन्हले अगाडि मोड वा क्रसिङजस्ता खतराबारे चेतावनी दिन्छ।'],
            ['रातो किनारा भएको गोलाकार सडक चिन्हको अर्थ के हो?',
                ['केही निषेध गरिएको छ', 'केही अनिवार्य छ', 'विश्राम गर्ने ठाउँ', 'खतराको चेतावनी'], 'A', 'Road Signs', 'Easy',
                'रातो किनारा भएको गोलो चिन्हले निषेध जनाउँछ, जस्तै प्रवेश निषेध वा ओभरटेक निषेध।'],
            ['नीलो गोलाकार सडक चिन्हको अर्थ के हो?',
                ['पालना गर्नुपर्ने निर्देशन', 'केही निषेध गरिएको छ', 'खतराको चेतावनी', 'पर्यटकीय स्थल'], 'A', 'Road Signs', 'Medium',
                'नीला गोलाकार चिन्हले अनिवार्य निर्देशन दिन्छ, जस्तै बायाँ जानुहोस् वा देखाइएको दिशामा मोड्नुहोस्।'],
            ['रातो अष्टभुजाकार STOP चिन्हमा के गर्नुपर्छ?',
                ['पूर्ण रूपमा रोकिनुहोस्, त्यसपछि सुरक्षित भएपछि मात्र अघि बढ्नुहोस्', 'गति घटाएर निरन्तर जानुहोस्', 'अरू सवारी आएको बेला मात्र रोकिनुहोस्', 'हर्न बजाएर अघि बढ्नुहोस्'], 'A', 'Road Signs', 'Easy',
                'STOP भनेको लाइनमा पूर्ण रूपमा रोकिनु हो, न कि गति घटाउनु मात्र; सुरक्षित भएपछि मात्र अघि बढ्नुहोस्।'],
            ['उल्टो त्रिकोणाकार चिन्ह (टुप्पो तल, रातो किनारा) को अर्थ के हो?',
                ['तपाईं जोडिने सडकको सवारीलाई बाटो दिनुहोस्', 'पूर्ण रूपमा रोकिनुहोस्', 'प्रवेश निषेध', 'अगाडि सडक निर्माण हुँदैछ'], 'A', 'Road Signs', 'Medium',
                'उल्टो त्रिकोण गिभ वे (बाटो दिने) चिन्ह हो: प्राथमिकता भएको सवारीलाई बाटो दिनुहोस्।'],
            ['धर्से भएको क्रसिङमा हिँडिरहेको पैदलयात्री देखाउने चिन्हको अर्थ के हो?',
                ['अगाडि पैदलयात्री क्रसिङ छ', 'यहाँ पैदलयात्री निषेध छ', 'नजिकै विद्यालय छ', 'पैदलयात्रीका लागि पार्किङ'], 'A', 'Road Signs', 'Easy',
                'यसले अगाडि जेब्रा क्रसिङ छ भनेर चेतावनी दिन्छ, त्यसैले गति घटाउनुहोस् र रोकिन तयार रहनुहोस्।'],
            ['सेतो P अक्षर भएको नीलो वर्गाकार चिन्हको अर्थ के हो?',
                ['यहाँ पार्किङ गर्न पाइन्छ', 'अगाडि पेट्रोल पम्प छ', 'अगाडि प्रहरी चेकपोस्ट छ', 'पैदलयात्री मात्र'], 'A', 'Road Signs', 'Easy',
                'P चिन्हले पार्किङ गर्न पाइने ठाउँ जनाउँछ।'],
            ['रातो रेखाले काटिएको हर्न देखाउने चिन्हको अर्थ के हो?',
                ['यहाँ हर्न नबजाउनुहोस्', 'अरूलाई चेतावनी दिन हर्न बजाउनुहोस्', 'हर्न परीक्षण क्षेत्र', 'अगाडि हर्न मर्मत केन्द्र'], 'A', 'Road Signs', 'Medium',
                'काटिएको हर्नले नो-हर्न क्षेत्र जनाउँछ, जुन अस्पताल, विद्यालय र यस्तै ठाउँ नजिक प्रयोग हुन्छ।'],
            // Traffic Rules
            ['रातो ट्राफिक बत्तीको अर्थ के हो?',
                ['स्टप लाइन पछाडि रोकिनुहोस् र पर्खनुहोस्', 'सावधानीपूर्वक अघि बढ्नुहोस्', 'गति घटाएर निरन्तर जानुहोस्', 'बायाँ मात्र मोड्नुहोस्'], 'A', 'Traffic Rules', 'Easy',
                'रातो भनेको रोकिनुहोस्। बत्ती नबदलिएसम्म स्टप लाइन पछाडि पर्खनुपर्छ।'],
            ['पहेँलो (एम्बर) ट्राफिक बत्तीको अर्थ के हो?',
                ['रातो हुनुअघि छिटो जानुहोस्', 'रोकिन तयार रहनुहोस्; रोकिन असुरक्षित भएमा बाहेक भित्र नपस्नुहोस्', 'स्वतन्त्र रूपमा अघि बढ्नुहोस्', 'बायाँ मोड मात्र पाइन्छ'], 'B', 'Traffic Rules', 'Medium',
                'पहेँलोले बत्ती रातो हुन लागेको चेतावनी दिन्छ, त्यसैले हतार गरेर जानुको सट्टा रोकिन तयार रहनुहोस्।'],
            ['हरियो ट्राफिक बत्तीको अर्थ के हो?',
                ['अघि बढ्नुहोस्, तर बाटो खाली छ भने मात्र', 'जुनसुकै गतिमा अघि बढ्नुहोस्', 'रोकिनुहोस् र पर्खनुहोस्', 'फर्कनुहोस्'], 'A', 'Traffic Rules', 'Easy',
                'हरियो भनेको जान पाइन्छ, तर अघि बढ्नुअघि बाटो खाली छ कि छैन जाँच गर्नुपर्छ।'],
            ['जेब्रा क्रसिङमा पैदलयात्री क्रस गरिरहेको बेला के गर्नुपर्छ?',
                ['रोकिनुहोस् र उनीहरूलाई क्रस गर्न दिनुहोस्', 'बिस्तारै उनीहरू वरपरबाट जानुहोस्', 'हर्न बजाएर अघि बढ्नुहोस्', 'क्रसिङमा उनीहरूलाई ओभरटेक गर्नुहोस्'], 'A', 'Traffic Rules', 'Easy',
                'क्रसिङमा रहेका पैदलयात्रीलाई प्राथमिकता हुन्छ; उनीहरू क्रस नगरेसम्म रोकिएर पर्खनुपर्छ।'],
            ['नेपालमा सामान्यतया अर्को सवारीलाई कुन तर्फबाट ओभरटेक गरिन्छ?',
                ['बायाँबाट', 'दायाँबाट', 'जुनसुकै तर्फबाट', 'सडकको छेउ (सोल्डर) बाट'], 'B', 'Traffic Rules', 'Easy',
                'नेपालमा बायाँतर्फ चलाइने भएकाले सुरक्षित भएमा सामान्यतया दायाँबाट ओभरटेक गरिन्छ।'],
            ['इन्डिकेटर कहिले प्रयोग गर्नुपर्छ?',
                ['मोड्नु वा लेन बदल्नुअघि', 'राति मात्र', 'राजमार्गमा मात्र', 'ट्राफिक प्रहरी उपस्थित भएमा मात्र'], 'A', 'Traffic Rules', 'Easy',
                'हरेक मोड र लेन परिवर्तनअघि समयमै सिग्नल दिनुहोस्, ताकि अन्य सडक प्रयोगकर्ताले तपाईंको मनसाय थाहा पाउनन्।'],
            ['हेडलाइट कहिले बाल्नुपर्छ?',
                ['राति र कम दृश्यतामा, जस्तै वर्षा, कुहिरो वा सुरुङमा', 'राजमार्गमा मात्र', 'वर्षा हुँदा मात्र', 'मध्यरातपछि मात्र'], 'A', 'Traffic Rules', 'Easy',
                'हेडलाइट देख्न र देखिनका लागि हो, जब दिनको उज्यालो पर्याप्त हुँदैन।'],
            ['साइरन बजाउँदै आएको आपतकालीन सवारी आउँदा के गर्नुपर्छ?',
                ['सुरक्षित रूपमा छेउमा लागेर जान दिनुहोस्', 'अगाडि रहन गति बढाउनुहोस्', 'त्यसको पछाडि नजिकै पछ्याउनुहोस्', 'सडकको बीचमा रोकिनुहोस्'], 'A', 'Traffic Rules', 'Easy',
                'बोलाइएका आपतकालीन सवारीलाई प्राथमिकता हुन्छ; सुरक्षित रूपमा छेउ लाग्नुहोस् र बाटो नछेक्नुहोस्।'],
            ['आउँदै गरेको सवारीको बाटो काटेर दायाँ मोड्दा के गर्नुपर्छ?',
                ['आउँदै गरेको सवारीलाई बाटो दिनुहोस् र सुरक्षित भएपछि मात्र मोड्नुहोस्', 'तुरुन्तै मोड्नुहोस्; आउँदै गरेको सवारी रोकिनुपर्छ', 'हर्न बजाएर मोड्नुहोस्', 'बायाँ लेनबाट मोड्नुहोस्'], 'A', 'Traffic Rules', 'Medium',
                'आउँदै गरेको सवारीको बाटो काटेर दायाँ मोड्दा तपाईंलाई कहिल्यै प्राथमिकता हुँदैन।'],
            ['रक्सी खाएर गाडी चलाउने नियम के हो?',
                ['रक्सी खाएपछि कहिल्यै गाडी नचलाउनुहोस्', 'एउटा पेय सधैं सुरक्षित हुन्छ', 'छोटो दूरीका लागि ठीक छ', 'बिस्तारै चलाएमा ठीक छ'], 'A', 'Traffic Rules', 'Easy',
                'रक्सी खाएर गाडी चलाउनु सबैभन्दा गम्भीर रूपमा लिइने कसुरमध्ये एक हो र दुर्घटनाको प्रमुख कारण हो।'],
            ['गाडी चलाउँदा हातमा मोबाइल फोन प्रयोग गर्ने नियम के हो?',
                ['प्रयोग नगर्नुहोस्; यसले सडकबाट तपाईंको ध्यान हटाउँछ', 'बिस्तारै चलिरहेको ट्राफिकमा ठीक छ', 'फोन तल समातेर राखेमा ठीक छ', 'सीधा सडकमा ठीक छ'], 'A', 'Traffic Rules', 'Easy',
                'हातमा समातेको फोनले तपाईंका आँखा, हात र ध्यान गाडी चलाउनेबाट हटाउँछ र यो अनुमति छैन।'],
            ['कारमा कसले सिटबेल्ट लगाउनुपर्छ?',
                ['चालक र अगाडिको सिटका यात्रुहरूले', 'चालकले मात्र', 'यात्रुहरूले मात्र', 'कसैले पनि, यो ऐच्छिक छ'], 'A', 'Traffic Rules', 'Easy',
                'हरेक यात्रामा चालक र अगाडिको सिटका यात्रुहरूका लागि सिटबेल्ट अनिवार्य छ।'],
            // Road Safety
            ['मोटरसाइकल चालकले हेलमेट किन लगाउनुपर्छ?',
                ['यसले दुर्घटनामा टाउकोलाई जोगाउँछ, जुन सबैभन्दा गम्भीर चोटको जोखिम हो', 'यसले हावा आँखामा पस्नबाट मात्र रोक्छ', 'राजमार्गमा मात्र चाहिन्छ', 'राति मात्र चाहिन्छ'], 'A', 'Road Safety', 'Easy',
                'दुर्घटनामा चालकका लागि हेलमेट सबैभन्दा प्रभावकारी सुरक्षा हो।'],
            ['सुरक्षित पछ्याउने दूरी के हो?',
                ['सुरक्षित रूपमा रोकिन पर्याप्त खाली ठाउँ, वर्षा वा कम ग्रिपमा अझ ठूलो', 'जुनसुकै गतिमा एक गाडीको लम्बाइ', 'ट्राफिकमा आधा गाडीको लम्बाइ', 'छिटो ब्रेक लगाउन सकेमा खाली ठाउँ चाहिँदैन'], 'A', 'Road Safety', 'Medium',
                'गति जति बढी हुन्छ र ग्रिप जति कम हुन्छ, रोकिने दूरी त्यति लामो हुन्छ।'],
            ['वर्षामा किन गति घटाउनुपर्छ?',
                ['भिजेको सडकले ग्रिप घटाउँछ र रोकिने दूरी लम्ब्याउँछ', 'वर्षाले इन्जिन बिगार्छ', 'वाइपरले धेरै इन्धन खर्च गर्छ', 'अन्य चालकहरूले जे भए पनि गति घटाउँछन्'], 'A', 'Road Safety', 'Easy',
                'टायर र सडकबीच पानी पस्दा ग्रिप घट्छ, त्यसैले ब्रेक लगाउन लामो समय लाग्छ र चिप्लिने सम्भावना बढ्छ।'],
            ['ब्रेक फेल भएमा सबैभन्दा पहिले के गर्नुपर्छ?',
                ['ब्रेक पेडल पम्प गर्नुहोस्, तल्लो गियरमा जानुहोस् र रोकिन सुरक्षित ठाउँतिर स्टेरिङ गर्नुहोस्', 'गतिमै इन्जिन बन्द गर्नुहोस्', 'ह्यान्डब्रेक एकैचोटि कडा तान्नुहोस्', 'कार्यशालासम्म पुग्न गति बढाइरहनुहोस्'], 'A', 'Road Safety', 'Hard',
                'पम्प गर्दा प्रेसर फर्कन सक्छ, इन्जिन ब्रेकिङले गति घटाउँछ, र ह्यान्डब्रेक कडा तान्दा पाङ्ग्रा लक हुन सक्छन्।'],
            ['गाडी चलाउँदा टायर पड्किएमा के गर्नुपर्छ?',
                ['स्टेरिङ बलियोसँग समात्नुहोस्, एक्सिलेटरबाट खुट्टा हटाउनुहोस् र बिस्तारै गति घटाउनुहोस्', 'तुरुन्तै कडा ब्रेक लगाउनुहोस्', 'सडक छेउतिर तीव्र रूपमा स्टेरिङ गर्नुहोस्', 'नियन्त्रण कायम राख्न गति बढाउनुहोस्'], 'A', 'Road Safety', 'Hard',
                'टायर पड्किएपछि अचानक ब्रेक लगाउँदा वा स्टेरिङ गर्दा सवारी नियन्त्रणबाहिर जान सक्छ।'],
            ['लामो यात्रा अघि के जाँच गर्नुपर्छ?',
                ['टायर, ब्रेक, बत्ती, तरल पदार्थको स्तर र इन्धन', 'इन्धन गेज मात्र', 'ऐना मात्र', 'गाडी सुरु भयो भने केही पनि होइन'], 'A', 'Road Safety', 'Easy',
                'यात्राअघिको छोटो जाँचले धेरैजसो बिग्रने र दुर्घटना गराउने खराबी पत्ता लगाउँछ।'],
            ['गाडी चलाउँदा निद्रा लागेमा के गर्नुपर्छ?',
                ['सुरक्षित ठाउँमा रोकिनुहोस् र अघि बढ्नुअघि आराम गर्नुहोस्', 'झ्याल खोलेर गाडी चलाइरहनुहोस्', 'चाँडो पुग्न छिटो चलाउनुहोस्', 'चिया पिएर गतिमै चलाइरहनुहोस्'], 'A', 'Road Safety', 'Easy',
                'निद्राले रक्सीजस्तै प्रतिक्रिया ढिलो बनाउँछ; ताजा हावाले आरामको ठाउँ लिन सक्दैन।'],
            ['राति आउँदै गरेको गाडीको हेडलाइटले आँखा तिरमिराएमा के गर्नुपर्छ?',
                ['सडकको बायाँ किनारातिर हेर्नुहोस् र गति घटाउनुहोस्', 'बत्तीतिर हेरिरहनुहोस्', 'आफ्नो फुल बिम बाल्नुहोस्', 'केही क्षण आँखा चिम्लनुहोस्'], 'A', 'Road Safety', 'Medium',
                'सडकको किनारातिर हेर्दा आँखा तिरमिराएपछि पनि तपाईं लेनमै रहनुहुन्छ।'],
            // Vehicle Knowledge
            ['रातो आयल-प्रेसर चेतावनी बत्तीको अर्थ के हो?',
                ['सकेसम्म चाँडो सुरक्षित रूपमा रोकिनुहोस् र आयल जाँच गर्नुहोस्; गाडी चलाइरहनुहोस्', 'अर्को पेट्रोल पम्पमा पुग्दा आयल थप्नुहोस्, जुनसुकै बेला', 'अर्को महिना आयल बदल्नुपर्छ', 'यो चेतावनी डिजेल सवारीका लागि मात्र हो'], 'A', 'Vehicle Knowledge', 'Medium',
                'आयलको प्रेसर हराउँदा केही मिनेटमै इन्जिन जाम हुन सक्छ, त्यसैले तुरुन्तै सुरक्षित रूपमा रोकिनुहोस्।'],
            ['इन्जिन तापक्रम चेतावनी बत्तीको अर्थ के हो?',
                ['इन्जिन धेरै तातो भएको छ; सुरक्षित रूपमा रोकिनुहोस् र चिसिन दिनुहोस्', 'हिटर अन छ', 'अर्को हप्ता कुल्यान्ट थप्नुपर्छ', 'फ्यान बेल्ट खुकुलो भएको मात्र हो'], 'A', 'Vehicle Knowledge', 'Medium',
                'इन्जिन तातो अवस्थामा चलाइरहँदा गम्भीर र महँगो क्षति हुन्छ।'],
            ['सही टायर प्रेसर किन महत्त्वपूर्ण छ?',
                ['कम हावा भएका टायरले ह्यान्डलिङ बिगार्छ, छिटो बिग्रन्छ र बढी इन्धन खर्च गर्छ', 'यसले आराममा मात्र असर गर्छ', 'यो लामो यात्रामा मात्र महत्त्वपूर्ण छ', 'प्रेसरको सुरक्षामा कुनै असर हुँदैन'], 'A', 'Vehicle Knowledge', 'Medium',
                'गलत प्रेसरले ग्रिप र ब्रेकिङ बदल्छ र टायर पड्किन सक्छ।'],
            ['इन्जिन ब्रेकिङ भनेको के हो?',
                ['सवारीको गति घटाउन तल्लो गियर प्रयोग गर्नु, विशेष गरी ओरालोमा उपयोगी', 'इन्जिन बन्द गरेर ब्रेक लगाउनु', 'गतिमै ह्यान्डब्रेक प्रयोग गर्नु', 'अगाडिका ब्रेकले मात्र ब्रेक लगाउनु'], 'A', 'Vehicle Knowledge', 'Hard',
                'तल्लो गियरले ओरालोमा ब्रेक धेरै तातिन नदिई गति नियन्त्रण गर्छ।'],
            ['लेन बदल्नुअघि ऐना र ब्लाइन्ड स्पट किन जाँच गर्नुपर्छ?',
                ['छेउमा रहेको सवारी ऐनाबाट मात्र नदेखिन सक्छ', 'यो अन्य चालकहरूप्रति शिष्टाचार मात्र हो', 'ऐना कानुनी रूपमा ऐच्छिक छन्', 'ब्लाइन्ड स्पट ठूला सवारीमा मात्र हुन्छ'], 'A', 'Vehicle Knowledge', 'Easy',
                'हरेक सवारीको छेउमा ऐनाले नदेखाउने ब्लाइन्ड स्पट हुन्छ।'],
            ['ह्यान्डब्रेक (पार्किङ ब्रेक) केका लागि हो?',
                ['सवारीलाई स्थिर राख्न, विशेष गरी ढलानमा', 'गतिमै छिटो रोकिन', 'खुट्टाको ब्रेकको ठाउँमा', 'स्टेरिङ लक गर्न'], 'A', 'Vehicle Knowledge', 'Easy',
                'ह्यान्डब्रेकले पार्क गरेको सवारीलाई अड्याउँछ; गतिमै खुट्टाको ब्रेकको ठाउँमा यो प्रयोग हुँदैन।'],
        ];
    }

    /** @return array<int, array{string, array<int, string>, string, string, string, string, string}> */
    private function signQuestions(): array
    {
        return [
            ['What does traffic sign A1 mean?',
                ['Slow down and keep going if the road looks clear', 'Stop completely and give way to traffic on the main road', 'Stop only when a traffic police officer signals you', 'Give way to pedestrians only'], 'B', 'Road Signs', 'Easy',
                'The stop-and-give-way sign means a full stop at the line, then proceed only when the main road is clear.', 'Nepal_road_sign_A1.svg'],
            ['What does traffic sign A2 mean?',
                ['Stop completely, even when the main road is empty', 'You have priority over the main road', 'Give way to traffic on the main road, stopping if necessary', 'Turn back; the road ahead is closed'], 'C', 'Road Signs', 'Easy',
                'Give way means the main road has priority; slow down and stop if traffic is coming.', 'Nepal_road_sign_A2.svg'],
            ['What does traffic sign A3 mean?',
                ['Vehicles must not enter from this direction', 'No vehicles may leave in this direction', 'Entry is allowed for small vehicles only', 'This road is closed to pedestrians'], 'A', 'Road Signs', 'Easy',
                'No entry means do not drive into this road from the direction you are facing.', 'Nepal_road_sign_A3.svg'],
            ['What does traffic sign A14 mean?',
                ['Parking is allowed for up to 30 minutes', 'Only motorcycles may park here', 'Parking is allowed at night only', 'Parking is not allowed here'], 'D', 'Road Signs', 'Easy',
                'The no-parking sign means you must not leave your vehicle parked here.', 'Nepal_road_sign_A14.svg'],
            ['What does traffic sign A15 mean?',
                ['You may stop briefly to drop someone off, but not park', 'You must not stop here at all, not even briefly', 'Stopping is allowed for up to 5 minutes', 'Only buses may stop here'], 'B', 'Road Signs', 'Medium',
                'No stopping is stricter than no parking: not even a brief stop to drop off or pick up is allowed.', 'Nepal_road_sign_A15.svg'],
            ['What does traffic sign A16 mean?',
                ['Overtaking is not allowed here', 'Overtaking is allowed only for motorcycles', 'You must overtake the vehicle ahead', 'The road ahead is one-way'], 'A', 'Road Signs', 'Easy',
                'The no-overtaking sign means stay behind the vehicle ahead until past the restriction.', 'Nepal_road_sign_A16.svg'],
            ['What does traffic sign A21 mean?',
                ['Sound your horn to warn others', 'Horn use is allowed at night only', 'Do not sound your horn here', 'Your horn is being tested ahead'], 'C', 'Road Signs', 'Easy',
                'This sign marks a no-horn zone, used near hospitals, schools and similar places.', 'Nepal_road_sign_A21.svg'],
            ['What does traffic sign A27 mean?',
                ['You may turn left or right', 'You must go straight ahead; turning is not allowed', 'The road ahead is closed', 'Turn around and go back'], 'B', 'Road Signs', 'Medium',
                'The straight-ahead-only sign requires you to continue straight through the junction.', 'Nepal_road_sign_A27.svg'],
            ['What does traffic sign A31 mean?',
                ['Go straight through the roundabout without slowing', 'Turn left before the roundabout', 'The roundabout is closed', 'Go around the mini-roundabout in the direction of the arrows, giving way to traffic from the right'], 'D', 'Road Signs', 'Medium',
                'At a mini-roundabout, circulate in the arrow direction and give way to traffic already on it, from the right.', 'Nepal_road_sign_A31.svg'],
            ['What does traffic sign A33 mean?',
                ['Traffic may only travel in the direction shown; this is a one-way street', 'Traffic may travel in both directions', 'U-turns are allowed here', 'The road is closed to all traffic'], 'A', 'Road Signs', 'Easy',
                'A one-way sign means all traffic on this road travels the same way, in the direction shown.', 'Nepal_road_sign_A33.svg'],
            ['What does traffic sign B23 mean?',
                ['Pedestrians are not allowed here', 'A footpath starts here', 'A pedestrian crossing is ahead; slow down and be ready to stop', 'Children are playing here'], 'C', 'Road Signs', 'Medium',
                'This warning sign tells you a zebra crossing is ahead, so slow down and be ready to stop for pedestrians.', 'Nepal_road_sign_B23.svg'],
            ['What does traffic sign B25 mean?',
                ['A school parking area is ahead', 'Children may be on or crossing the road ahead; slow down', 'Children must not cross here', 'A playground is closed ahead'], 'B', 'Road Signs', 'Medium',
                'The children-ahead sign warns of a school or play area nearby; slow down and watch for children.', 'Nepal_road_sign_B25.svg'],
            ['What does traffic sign B38 mean?',
                ['Roadworks are ahead; slow down and be prepared to stop or follow directions', 'The road ahead is newly paved and smooth', 'A detour ends here', 'Roadworks have finished'], 'A', 'Road Signs', 'Medium',
                'The roadworks sign warns of workers and machinery ahead; slow down and follow any temporary signs.', 'Nepal_road_sign_B38.svg'],
            ['What does traffic sign C3 mean?',
                ['Parking is not allowed here', 'This is a bus stop', 'Stopping is not allowed here', 'Parking is allowed here'], 'D', 'Road Signs', 'Easy',
                'The blue P sign marks a place where parking is allowed.', 'Nepal_road_sign_C3.svg'],
            ['What does traffic sign C5 mean?',
                ['A car repair workshop is ahead', 'A petrol filling station is nearby', 'Diesel is not sold here', 'A parking area is ahead'], 'B', 'Road Signs', 'Easy',
                'This information sign tells you a filling station is nearby.', 'Nepal_road_sign_C5.svg'],
        ];
    }

    /** @return array<int, array{string, array<int, string>, string, string, string, string, string}> */
    private function nepaliSignQuestions(): array
    {
        return [
            ['ट्राफिक चिन्ह A1 को अर्थ के हो?',
                ['गति घटाएर सडक खाली देखिए निरन्तर जानुहोस्', 'पूर्ण रूपमा रोक्नुहोस् र मुख्य सडकको यातायातलाई बाटो दिनुहोस्', 'ट्राफिक प्रहरीले सङ्केत गरेमा मात्र रोक्नुहोस्', 'पैदलयात्रीलाई मात्र बाटो दिनुहोस्'], 'B', 'Road Signs', 'Easy',
                'रोक्नुहोस् र बाटो दिनुहोस् चिन्हको अर्थ लाइनमा पूर्ण रूपमा रोकिनु हो, त्यसपछि मुख्य सडक खाली भएपछि मात्र अघि बढ्नु हो।', 'Nepal_road_sign_A1.svg'],
            ['ट्राफिक चिन्ह A2 को अर्थ के हो?',
                ['मुख्य सडक खाली भए पनि पूर्ण रूपमा रोक्नुहोस्', 'मुख्य सडकको तुलनामा तपाईंलाई प्राथमिकता छ', 'मुख्य सडकको यातायातलाई बाटो दिनुहोस्, आवश्यक भए रोक्नुहोस्', 'फर्कनुहोस्; अगाडिको सडक बन्द छ'], 'C', 'Road Signs', 'Easy',
                'बाटो दिनुहोस् भन्नाले मुख्य सडकलाई प्राथमिकता छ; यातायात आइरहेको छ भने गति घटाउनुहोस् र रोक्नुहोस्।', 'Nepal_road_sign_A2.svg'],
            ['ट्राफिक चिन्ह A3 को अर्थ के हो?',
                ['यस दिशाबाट सवारी प्रवेश गर्न पाइँदैन', 'यस दिशामा कुनै सवारी बाहिर जान पाइँदैन', 'साना सवारीलाई मात्र प्रवेश गर्न पाइन्छ', 'यो सडक पैदलयात्रीका लागि बन्द छ'], 'A', 'Road Signs', 'Easy',
                'प्रवेश निषेध भन्नाले तपाईंले सामना गरिरहेको दिशाबाट यस सडकमा सवारी नचलाउनुहोस्।', 'Nepal_road_sign_A3.svg'],
            ['ट्राफिक चिन्ह A14 को अर्थ के हो?',
                ['यहाँ ३० मिनेटसम्म पार्किङ गर्न पाइन्छ', 'यहाँ मोटरसाइकल मात्र पार्किङ गर्न पाइन्छ', 'यहाँ राति मात्र पार्किङ गर्न पाइन्छ', 'यहाँ पार्किङ गर्न पाइँदैन'], 'D', 'Road Signs', 'Easy',
                'पार्किङ निषेध चिन्हको अर्थ यहाँ आफ्नो सवारी पार्क गरेर छोड्न पाइँदैन।', 'Nepal_road_sign_A14.svg'],
            ['ट्राफिक चिन्ह A15 को अर्थ के हो?',
                ['कसैलाई झार्न छोटो समय रोकिन पाइन्छ, तर पार्किङ गर्न पाइँदैन', 'यहाँ कुनै पनि हालतमा रोकिन पाइँदैन, छोटो समय पनि होइन', '५ मिनेटसम्म रोकिन पाइन्छ', 'यहाँ बस मात्र रोकिन पाइन्छ'], 'B', 'Road Signs', 'Medium',
                'रोक्न निषेध पार्किङ निषेधभन्दा कडा हुन्छ: कसैलाई झार्न छोटो समय रोकिन पनि पाइँदैन।', 'Nepal_road_sign_A15.svg'],
            ['ट्राफिक चिन्ह A16 को अर्थ के हो?',
                ['यहाँ ओभरटेक गर्न पाइँदैन', 'यहाँ मोटरसाइकललाई मात्र ओभरटेक गर्न पाइन्छ', 'तपाईंले अगाडिको सवारीलाई ओभरटेक गर्नुपर्छ', 'अगाडिको सडक एकतर्फी छ'], 'A', 'Road Signs', 'Easy',
                'ओभरटेक निषेध चिन्हको अर्थ प्रतिबन्ध सकिएसम्म अगाडिको सवारीको पछाडि रहनु हो।', 'Nepal_road_sign_A16.svg'],
            ['ट्राफिक चिन्ह A21 को अर्थ के हो?',
                ['अरूलाई चेतावनी दिन हर्न बजाउनुहोस्', 'राति मात्र हर्न बजाउन पाइन्छ', 'यहाँ हर्न नबजाउनुहोस्', 'अगाडि तपाईंको हर्न परीक्षण गरिँदैछ'], 'C', 'Road Signs', 'Easy',
                'यो चिन्हले हर्न नबजाउने क्षेत्र जनाउँछ, जुन अस्पताल, विद्यालय र यस्तै ठाउँ नजिक प्रयोग हुन्छ।', 'Nepal_road_sign_A21.svg'],
            ['ट्राफिक चिन्ह A27 को अर्थ के हो?',
                ['बायाँ वा दायाँ मोड्न पाइन्छ', 'सीधा मात्र जानुपर्छ; मोड्न पाइँदैन', 'अगाडिको सडक बन्द छ', 'फर्केर पछाडि जानुहोस्'], 'B', 'Road Signs', 'Medium',
                'सीधा मात्र जाने चिन्हले जङ्क्सन पार गर्दा सीधा जानुपर्छ भन्ने जनाउँछ।', 'Nepal_road_sign_A27.svg'],
            ['ट्राफिक चिन्ह A31 को अर्थ के हो?',
                ['नरोकिई गोलचक्करबाट सीधा जानुहोस्', 'गोलचक्करअघि बायाँ मोड्नुहोस्', 'गोलचक्कर बन्द छ', 'तीरको दिशामा सानो गोलचक्कर घुम्नुहोस् र दायाँबाट आउने यातायातलाई बाटो दिनुहोस्'], 'D', 'Road Signs', 'Medium',
                'सानो गोलचक्करमा तीरको दिशामा घुम्नुहोस् र दायाँबाट आइरहेको यातायातलाई बाटो दिनुहोस्।', 'Nepal_road_sign_A31.svg'],
            ['ट्राफिक चिन्ह A33 को अर्थ के हो?',
                ['यातायात देखाइएको दिशामा मात्र जान पाइन्छ; यो एकतर्फी सडक हो', 'यातायात दुवै दिशामा जान पाइन्छ', 'यहाँ यु-टर्न गर्न पाइन्छ', 'सडक सबै यातायातका लागि बन्द छ'], 'A', 'Road Signs', 'Easy',
                'एकतर्फी चिन्हको अर्थ यस सडकमा सबै यातायात देखाइएको दिशामा मात्र जान्छ।', 'Nepal_road_sign_A33.svg'],
            ['ट्राफिक चिन्ह B23 को अर्थ के हो?',
                ['यहाँ पैदलयात्रीलाई हिँड्न पाइँदैन', 'यहाँबाट पैदल बाटो सुरु हुन्छ', 'अगाडि पैदलयात्री क्रसिङ छ; गति घटाउनुहोस् र रोकिन तयार रहनुहोस्', 'यहाँ बच्चाहरू खेलिरहेका छन्'], 'C', 'Road Signs', 'Medium',
                'यो चेतावनी चिन्हले अगाडि जेब्रा क्रसिङ छ भनेर जनाउँछ, त्यसैले गति घटाउनुहोस् र पैदलयात्रीका लागि रोकिन तयार रहनुहोस्।', 'Nepal_road_sign_B23.svg'],
            ['ट्राफिक चिन्ह B25 को अर्थ के हो?',
                ['अगाडि विद्यालयको पार्किङ क्षेत्र छ', 'अगाडि सडकमा बच्चाहरू हुन वा क्रस गरिरहेका हुन सक्छन्; गति घटाउनुहोस्', 'बच्चाहरूले यहाँ क्रस गर्नु हुँदैन', 'अगाडि खेल मैदान बन्द छ'], 'B', 'Road Signs', 'Medium',
                'बच्चाहरू अगाडि छन् भन्ने चिन्हले नजिकै विद्यालय वा खेल्ने ठाउँ छ भनेर चेतावनी दिन्छ; गति घटाउनुहोस् र बच्चाहरूलाई हेर्नुहोस्।', 'Nepal_road_sign_B25.svg'],
            ['ट्राफिक चिन्ह B38 को अर्थ के हो?',
                ['अगाडि सडक निर्माण हुँदैछ; गति घटाउनुहोस् र रोकिन वा निर्देशन पालना गर्न तयार रहनुहोस्', 'अगाडिको सडक नयाँ र चिल्लो छ', 'यहाँ बाइपास सकिन्छ', 'सडक निर्माण सकिएको छ'], 'A', 'Road Signs', 'Medium',
                'सडक निर्माण चिन्हले अगाडि कामदार र मेसिन छन् भनेर चेतावनी दिन्छ; गति घटाउनुहोस् र अस्थायी चिन्हहरू पालना गर्नुहोस्।', 'Nepal_road_sign_B38.svg'],
            ['ट्राफिक चिन्ह C3 को अर्थ के हो?',
                ['यहाँ पार्किङ गर्न पाइँदैन', 'यो बस स्टप हो', 'यहाँ रोकिन पाइँदैन', 'यहाँ पार्किङ गर्न पाइन्छ'], 'D', 'Road Signs', 'Easy',
                'नीलो P चिन्हले पार्किङ गर्न पाइने ठाउँ जनाउँछ।', 'Nepal_road_sign_C3.svg'],
            ['ट्राफिक चिन्ह C5 को अर्थ के हो?',
                ['अगाडि गाडी मर्मत कार्यशाला छ', 'नजिकै पेट्रोल पम्प छ', 'यहाँ डिजेल बेचिँदैन', 'अगाडि पार्किङ क्षेत्र छ'], 'B', 'Road Signs', 'Easy',
                'यो सूचना चिन्हले नजिकै पेट्रोल पम्प छ भनेर जनाउँछ।', 'Nepal_road_sign_C5.svg'],
        ];
    }

    /** @return array<int, array{string, string, string, float, float}> */
    /** @return array<int, array{string, string, string, string}> */
    private function trafficSigns(): array
    {
        // [English name, Nepali name, description, SVG diagram file, category].
        // All 99 diagrams in the set are library records now (was 15):
        // each added sign's meaning is the correct answer of the
        // official DoTM pool question that uses that diagram
        // (official-sign-images.json), and Custom_sign_* entries are
        // the illustrative diagrams drawn for Learn to Drive.
        // Names and descriptions reuse the wordings already used for the
        // sign questions above; the Nepali names come from the Nepali
        // question texts and explanations, so no new vocabulary is
        // introduced. Diagrams are the official Nepal Department of
        // Roads signs (public domain, PD-Nepal).
        return [
            ['Stop and give way', 'रोक्नुहोस् र बाटो दिनुहोस्',
                'The stop-and-give-way sign means a full stop at the line, then proceed only when the main road is clear.', 'Nepal_road_sign_A1.svg', 'Prohibitory'],
            ['Give way', 'बाटो दिनुहोस्',
                'Give way means the main road has priority; slow down and stop if traffic is coming.', 'Nepal_road_sign_A2.svg', 'Prohibitory'],
            ['No entry', 'प्रवेश निषेध',
                'No entry means do not drive into this road from the direction you are facing.', 'Nepal_road_sign_A3.svg', 'Prohibitory'],
            ['No parking', 'पार्किङ निषेध',
                'The no-parking sign means you must not leave your vehicle parked here.', 'Nepal_road_sign_A14.svg', 'Prohibitory'],
            ['No stopping', 'रोक्न निषेध',
                'No stopping is stricter than no parking: not even a brief stop to drop off or pick up is allowed.', 'Nepal_road_sign_A15.svg', 'Prohibitory'],
            ['No overtaking', 'ओभरटेक निषेध',
                'The no-overtaking sign means stay behind the vehicle ahead until past the restriction.', 'Nepal_road_sign_A16.svg', 'Prohibitory'],
            ['No horn', 'हर्न निषेध',
                'This sign marks a no-horn zone, used near hospitals, schools and similar places.', 'Nepal_road_sign_A21.svg', 'Prohibitory'],
            ['Straight ahead only', 'सीधा मात्र',
                'The straight-ahead-only sign requires you to continue straight through the junction.', 'Nepal_road_sign_A27.svg', 'Mandatory'],
            ['Mini-roundabout', 'सानो गोलचक्कर',
                'At a mini-roundabout, circulate in the arrow direction and give way to traffic already on it, from the right.', 'Nepal_road_sign_A31.svg', 'Mandatory'],
            ['One-way street', 'एकतर्फी सडक',
                'A one-way sign means all traffic on this road travels the same way, in the direction shown.', 'Nepal_road_sign_A33.svg', 'Mandatory'],
            ['Pedestrian crossing ahead', 'पैदलयात्री क्रसिङ अगाडि',
                'This warning sign tells you a zebra crossing is ahead, so slow down and be ready to stop for pedestrians.', 'Nepal_road_sign_B23.svg', 'Warning'],
            ['Children ahead', 'बच्चाहरू अगाडि',
                'The children-ahead sign warns of a school or play area nearby; slow down and watch for children.', 'Nepal_road_sign_B25.svg', 'Warning'],
            ['Roadworks ahead', 'सडक निर्माण हुँदैछ',
                'The roadworks sign warns of workers and machinery ahead; slow down and follow any temporary signs.', 'Nepal_road_sign_B38.svg', 'Warning'],
            ['Parking', 'पार्किङ',
                'The blue P sign marks a place where parking is allowed.', 'Nepal_road_sign_C3.svg', 'Information'],
            ['Filling station', 'पेट्रोल पम्प',
                'This information sign tells you a filling station is nearby.', 'Nepal_road_sign_C5.svg', 'Information'],
            ['Vehicles prohibited', 'सवारी साधन निषेध',
                'No vehicles may enter this road.', 'Nepal_road_sign_A4.svg', 'Prohibitory'],
            ['No trucks', 'ट्रक निषेध',
                'Trucks are not allowed on this road.', 'Nepal_road_sign_A5.svg', 'Prohibitory'],
            ['Animal-drawn carts prohibited', 'पशुले तान्ने गाडा निषेध',
                'Animal-drawn carts are not allowed here.', 'Nepal_road_sign_A7.svg', 'Prohibitory'],
            ['Vehicle length limit', 'सवारी लम्बाइ सीमा',
                'Vehicles longer than the limit shown must not use this road.', 'Nepal_road_sign_A9.svg', 'Prohibitory'],
            ['Vehicle height limit', 'सवारी उचाइ सीमा',
                'Vehicles taller than the limit shown must not use this road.', 'Nepal_road_sign_A10.svg', 'Prohibitory'],
            ['Vehicle width limit', 'सवारी चौडाइ सीमा',
                'Vehicles wider than the limit shown must not use this road.', 'Nepal_road_sign_A11.svg', 'Prohibitory'],
            ['Vehicle weight limit', 'सवारी तौल सीमा',
                'Vehicles heavier than the limit shown must not use this road.', 'Nepal_road_sign_A12.svg', 'Prohibitory'],
            ['Axle weight limit', 'एक्सल तौल सीमा',
                'The weight on any one axle must not pass the limit shown.', 'Nepal_road_sign_A13.svg', 'Prohibitory'],
            ['No right turn', 'दायाँ मोड निषेध',
                'You must not turn right here.', 'Nepal_road_sign_A18.svg', 'Prohibitory'],
            ['No left turn', 'बायाँ मोड निषेध',
                'You must not turn left here.', 'Nepal_road_sign_A19.svg', 'Prohibitory'],
            ['No U-turn', 'यू-टर्न निषेध',
                'You must not turn around here.', 'Nepal_road_sign_A20.svg', 'Prohibitory'],
            ['Maximum speed limit', 'अधिकतम गति सीमा',
                'Do not drive faster than the speed shown.', 'Nepal_road_sign_A22-40.svg', 'Prohibitory'],
            ['End of speed limit', 'गति सीमा समाप्त',
                'The speed limit shown before no longer applies.', 'Nepal_road_sign_A23-40.svg', 'Information'],
            ['Stop and go', 'रोक्नुहोस् र जानुहोस्',
                'Stop, check the road is clear, then go.', 'Nepal_road_sign_A24.svg', 'Mandatory'],
            ['Turn left', 'बायाँ मोड्नुहोस्',
                'You must turn left here.', 'Nepal_road_sign_A28-L.svg', 'Mandatory'],
            ['Turn right', 'दायाँ मोड्नुहोस्',
                'You must turn right here.', 'Nepal_road_sign_A28-R.svg', 'Mandatory'],
            ['Keep left', 'बायाँ राख्नुहोस्',
                'Pass on the left side of the obstruction.', 'Nepal_road_sign_A29-L.svg', 'Mandatory'],
            ['Turn left ahead', 'अगाडि बायाँ मोड्नुहोस्',
                'Go ahead, then turn left.', 'Nepal_road_sign_A30-L.svg', 'Mandatory'],
            ['Crossroad ahead', 'अगाडि चौरस्ता',
                'Roads cross in all directions ahead. Slow down and look both ways.', 'Nepal_road_sign_B1.svg', 'Warning'],
            ['Main road ahead', 'अगाडि मुख्य सडक',
                'A main road joins ahead. Be ready to give way.', 'Nepal_road_sign_B2.svg', 'Warning'],
            ['Right branch road', 'दायाँ शाखा सडक',
                'A branch road joins from the right ahead.', 'Nepal_road_sign_B3-R.svg', 'Warning'],
            ['T-junction ahead', 'अगाडि टी-जङ्सन',
                'The road ends at a T-junction ahead; turn left or right.', 'Nepal_road_sign_B5.svg', 'Warning'],
            ['Y-junction ahead', 'अगाडि वाई-जङ्सन',
                'The road splits into two ahead.', 'Nepal_road_sign_B6.svg', 'Warning'],
            ['Vehicles may come from the left', 'बायाँबाट सवारी आउन सक्छ',
                'Watch for vehicles joining from the left.', 'Nepal_road_sign_B7.svg', 'Warning'],
            ['Roundabout ahead', 'अगाडि गोलचक्कर',
                'A roundabout is ahead. Give way to traffic already on it.', 'Nepal_road_sign_B9.svg', 'Warning'],
            ['Left curve ahead', 'अगाडि बायाँ घुम्ती',
                'The road curves left ahead. Slow down.', 'Nepal_road_sign_B10-L.svg', 'Warning'],
            ['Double bend ahead', 'अगाडि दोहोरो घुम्ती',
                'A double bend, first to the left, is ahead.', 'Nepal_road_sign_B12-L.svg', 'Warning'],
            ['Sharp left turn ahead', 'अगाडि तीखो बायाँ मोड',
                'A sharp left turn is ahead. Slow right down.', 'Nepal_road_sign_B13-L1.svg', 'Warning'],
            ['Sharp right turn ahead', 'अगाडि तीखो दायाँ मोड',
                'A sharp right turn is ahead. Slow right down.', 'Nepal_road_sign_B13-R1.svg', 'Warning'],
            ['Road narrows ahead', 'अगाडि सडक साँघुरो',
                'The road narrows from both sides ahead.', 'Nepal_road_sign_B14.svg', 'Warning'],
            ['Road narrows from the right', 'दायाँबाट सडक साँघुरो',
                'The road narrows from the right side ahead.', 'Nepal_road_sign_B15-R.svg', 'Warning'],
            ['Traffic light ahead', 'अगाडि ट्राफिक बत्ती',
                'Traffic lights are ahead. Be ready to stop.', 'Nepal_road_sign_B17.svg', 'Warning'],
            ['Steep descent ahead', 'अगाडि ठाडो ओरालो',
                'A steep downhill stretch is ahead. Use a low gear.', 'Nepal_road_sign_B18.svg', 'Warning'],
            ['Steep ascent ahead', 'अगाडि ठाडो उकालो',
                'A steep uphill stretch is ahead.', 'Nepal_road_sign_B19.svg', 'Warning'],
            ['Height limit ahead', 'अगाडि उचाइ सीमा',
                'A height limit applies ahead. Tall vehicles should check the limit.', 'Nepal_road_sign_B20.svg', 'Warning'],
            ['Two-way traffic ahead', 'अगाडि दुईतर्फी ट्राफिक',
                'Traffic travels both ways ahead. Keep left.', 'Nepal_road_sign_B21.svg', 'Warning'],
            ['Oncoming traffic possible', 'विपरीत ट्राफिक आउन सक्छ',
                'Oncoming vehicles may use your side of the road ahead.', 'Nepal_road_sign_B22.svg', 'Warning'],
            ['Pedestrians ahead', 'अगाडि पैदलयात्री',
                'Pedestrians may be on or crossing the road ahead.', 'Nepal_road_sign_B24.svg', 'Warning'],
            ['Domestic animals ahead', 'अगाडि घरपालुवा जनावर',
                'Domestic animals may be on the road ahead.', 'Nepal_road_sign_B26.svg', 'Warning'],
            ['Wild animals ahead', 'अगाडि जङ्गली जनावर',
                'Wild animals may cross near forest or wildlife areas ahead.', 'Nepal_road_sign_B27.svg', 'Warning'],
            ['River bank ahead', 'अगाडि नदी किनार',
                'The road runs beside a river bank ahead.', 'Nepal_road_sign_B28.svg', 'Warning'],
            ['Raised road ahead', 'अगाडि उठेको सडक',
                'A raised stretch of road is ahead. Slow down.', 'Nepal_road_sign_B31.svg', 'Warning'],
            ['Low-flying aircraft ahead', 'अगाडि होचो उड्ने विमान',
                'Aircraft may fly low over the road ahead.', 'Nepal_road_sign_B32.svg', 'Warning'],
            ['Landslide area ahead', 'अगाडि पहिरो क्षेत्र',
                'Landslides may block or damage the road ahead.', 'Nepal_road_sign_B33-L.svg', 'Warning'],
            ['Sunken road ahead', 'अगाडि भासिएको सडक',
                'A sunken or dipped stretch of road is ahead.', 'Nepal_road_sign_B34.svg', 'Warning'],
            ['Narrow bridge ahead', 'अगाडि साँघुरो पुल',
                'A narrow bridge is ahead. Give way if needed.', 'Nepal_road_sign_B35.svg', 'Warning'],
            ['Danger ahead', 'अगाडि खतरा',
                'General danger ahead. Slow down and take extra care.', 'Nepal_road_sign_B36.svg', 'Warning'],
            ['Check post ahead', 'अगाडि चेक पोस्ट',
                'A check post is ahead. Be ready to stop.', 'Nepal_road_sign_B37.svg', 'Warning'],
            ['Unguarded railway crossing ahead', 'अगाडि गेट नभएको रेल क्रसिङ',
                'A railway crossing without a gate is ahead. Stop, look and listen.', 'Nepal_road_sign_B40.svg', 'Warning'],
            ['Road ends', 'सडक समाप्त',
                'The road ends ahead.', 'Nepal_road_sign_C1.svg', 'Information'],
            ['Zebra crossing', 'जेब्रा क्रसिङ',
                'Pedestrians cross the road here. Give way to them.', 'Nepal_road_sign_C2.svg', 'Information'],
            ['Overtaking zone', 'ओभरटेक क्षेत्र',
                'Overtaking is allowed in this zone when it is safe.', 'Nepal_road_sign_C4.svg', 'Information'],
            ['Workshop nearby', 'नजिकै वर्कसप',
                'A vehicle workshop is nearby.', 'Nepal_road_sign_C6.svg', 'Information'],
            ['Telephone nearby', 'नजिकै टेलिफोन',
                'A telephone is available nearby.', 'Nepal_road_sign_C7.svg', 'Information'],
            ['Lodging nearby', 'नजिकै बासस्थान',
                'Lodging is available nearby.', 'Nepal_road_sign_C8.svg', 'Information'],
            ['First aid nearby', 'नजिकै प्राथमिक उपचार',
                'First aid is available nearby.', 'Nepal_road_sign_C9.svg', 'Information'],
            ['Hospital nearby', 'नजिकै अस्पताल',
                'A hospital is nearby. Drive quietly and carefully.', 'Nepal_road_sign_C10.svg', 'Information'],
            ['Refreshments nearby', 'नजिकै खाजा-पानी',
                'Tea and refreshments are available nearby.', 'Nepal_road_sign_C11.svg', 'Information'],
            ['Picnic area', 'पिकनिक क्षेत्र',
                'A picnic area is nearby.', 'Nepal_road_sign_C13.svg', 'Information'],
            ['Pedestrian and bicycle path', 'पैदलयात्री र साइकल बाटो',
                'This path is for pedestrians and bicycles.', 'Nepal_road_sign_C14-L.svg', 'Information'],
            ['Pedestrian path', 'पैदलयात्री बाटो',
                'This path is for pedestrians only.', 'Nepal_road_sign_C15-L.svg', 'Information'],
            ['Bicycle path', 'साइकल बाटो',
                'This path is for bicycles only.', 'Nepal_road_sign_C16-L.svg', 'Information'],
            ['Bus stop', 'बस बिसौनी',
                'Buses stop here. Watch for passengers crossing.', 'Nepal_road_sign_C17.svg', 'Information'],
            ['One-way road', 'एकतर्फी सडक (जानकारी)',
                'Traffic on this road travels one way only.', 'Nepal_road_sign_C19-L.svg', 'Information'],
            ['All directions allowed', 'सबै दिशा जान पाइन्छ',
                'You may turn left, turn right or go straight.', 'Custom_sign_all_directions.svg', 'Mandatory'],
            ['Branch road ahead', 'अगाडि शाखा सडक',
                'A branch road joins ahead of the intersection.', 'Custom_sign_branch_road.svg', 'Warning'],
            ['Road centre lines', 'सडक बीचका रेखा',
                'These lines mark the centre of the road.', 'Custom_sign_center_lines.svg', 'Information'],
            ['Dense forest ahead', 'अगाडि बाक्लो जङ्गल',
                'Dense forest is ahead; watch for animals and low light.', 'Custom_sign_dense_forest.svg', 'Warning'],
            ['Destination sign', 'गन्तव्य चिन्ह',
                'This sign shows the way to a destination.', 'Custom_sign_destination.svg', 'Information'],
            ['Emergency use only', 'आपतकालीन प्रयोग मात्र',
                'Use this only in an emergency, when absolutely necessary.', 'Custom_sign_emergency_only.svg', 'Prohibitory'],
            ['Internet available', 'इन्टरनेट उपलब्ध',
                'Internet access is available nearby.', 'Custom_sign_internet.svg', 'Information'],
            ['No bicycles', 'साइकल निषेध',
                'Bicycles are not allowed here.', 'Custom_sign_no_bicycles.svg', 'Prohibitory'],
            ['Police nearby', 'नजिकै प्रहरी',
                'A police post or station is nearby.', 'Custom_sign_police.svg', 'Information'],
            ['Rest area', 'विश्राम क्षेत्र',
                'A place to stop and rest is nearby.', 'Custom_sign_rest_area.svg', 'Information'],
            ['Road cleaning ahead', 'अगाडि सडक सफाइ',
                'Road cleaning is going on ahead. Slow down.', 'Custom_sign_road_cleaning.svg', 'Warning'],
            ['Road edge lines', 'सडक किनारका रेखा',
                'These lines mark the edge of the road.', 'Custom_sign_road_edge_lines.svg', 'Information'],
            ['Safe area', 'सुरक्षित क्षेत्र',
                'This marks a safe area to stop in.', 'Custom_sign_safe_area.svg', 'Information'],
            ['Series of Y-junctions', 'वाई-जङ्सनहरूको शृङ्खला',
                'Several Y-junctions follow one after another.', 'Custom_sign_series_y.svg', 'Warning'],
            ['Stopping area', 'रोक्ने क्षेत्र',
                'This marks an area where stopping is allowed.', 'Custom_sign_stopping_area.svg', 'Information'],
            ['Turn sign', 'मोड चिन्ह',
                'This sign marks a turn in the road.', 'Custom_sign_turn.svg', 'Warning'],
            ['Turn around point', 'फर्कने ठाउँ',
                'This marks a place where you may turn around.', 'Custom_sign_turn_around.svg', 'Information'],
            ['Two-way road ends', 'दुईतर्फी सडक समाप्त',
                'The two-way road ends ahead.', 'Custom_sign_twoway_ends.svg', 'Warning'],
            ['Unpaved road ahead', 'अगाडि कच्ची सडक',
                'The paved road ends and an unpaved road begins ahead.', 'Custom_sign_unpaved_road.svg', 'Warning'],
            ['Vehicles may come from the right', 'दायाँबाट सवारी आउन सक्छ',
                'Watch for vehicles joining from the right.', 'Custom_sign_vehicle_from_right.svg', 'Warning'],
        ];
    }

}

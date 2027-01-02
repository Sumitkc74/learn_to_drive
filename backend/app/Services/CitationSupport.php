<?php
namespace App\Services;

/**
 * Deterministic claim-level citation validation for learner chat.
 *
 * Stronger than whole-record term overlap in three ways:
 *  1. The answer is split into claim sentences, and a record supports
 *     a claim only when ONE coherent fragment of the record (a single
 *     field sentence, or question + correct option) covers a good
 *     share of the claim's distinctive terms — terms scattered across
 *     unrelated options/fields no longer add up to "support".
 *  2. Numbers are exact: a claim stating a fee/age/count is supported
 *     only by a fragment containing that same number.
 *  3. Antonym conflicts (claim says "go", fragment says "stop";
 *     "left" vs "right"; "allowed" vs "prohibited"...) veto support
 *     even when the remaining terms overlap.
 *  4. Negation is preserved, never a stop word: a claim that negates
 *     a predicate the fragment affirms ("helmet is not required" vs
 *     "helmet required", "हेल्मेट लगाउनु पर्दैन", "helmet lagaunu
 *     pardaina") — or affirms one the fragment negates ("entry is
 *     allowed" vs "no entry") — is contradictory and vetoed. The
 *     negation is scoped to the first content term it governs, so a
 *     correct paraphrase ("do not go at a red light" vs "stop")
 *     is not vetoed for negating a different predicate.
 *  5. Two shared terms support a claim only when they cover at
 *     least half of it (three or more: a third), and Romanized /
 *     Devanagari equivalents of the generic driving vocabulary
 *     (bato, sabari, chinha, parcha, सवारी, चालक...) are generic
 *     too — sharing only those with an unrelated record (the
 *     roman-sign-1 give-way answer citing a permit question) is
 *     not support.
 *
 * This is still a lexical check, not entailment: a paraphrase with
 * few shared terms can be flagged unsupported, so callers strip only
 * *specific* unsupported claims (numbers, absolute modals, antonym
 * conflicts on a retrieved topic) and merely flag the rest.
 */
class CitationSupport
{
    private const GENERIC = ['driving', 'driver', 'licence', 'license', 'question', 'questions', 'test', 'tests',
        'road', 'vehicle', 'vehicles', 'nepal', 'traffic', 'sign', 'signs', 'study', 'material',
        'materials', 'learn', 'lesson', 'lessons', 'school', 'schools', 'answer', 'correct',
        'option', 'options', 'bank', 'platform', 'premium', 'practice', 'library', 'account',
        'must', 'should', 'will', 'would', 'can', 'could', 'please', 'also', 'always',
        'only', 'every', 'each', 'make', 'sure', 'remember', 'need', 'needs', 'get', 'gets',
        'mean', 'means', 'let', 'other',
        // Romanized Nepali equivalents of the generic vocabulary
        // above (road/vehicle/driver/sign/rule/must/do/give/wear...).
        // Negation words (pardaina, hudaina, mildaina, chaina,
        // sakdina) are deliberately NOT here: they carry meaning.
        'parcha', 'huncha', 'garnu', 'garnus', 'garne', 'dinu', 'dinus', 'bhaneko',
        'artha', 'chinha', 'sabari', 'chalak', 'bato', 'sadak', 'niyam', 'tapai',
        'malai', 'kina', 'kasari', 'gadi', 'lagaunu', 'lagaune', 'sahayog', 'maddat', 'lai',
        // Devanagari equivalents (matched by stem, so inflections
        // like चालकले / गर्नुहोस् fold onto these).
        'चिन्ह', 'सवारी', 'चालक', 'बाटो', 'सडक', 'नियम', 'गर्नुपर्छ', 'दिनुपर्छ',
        'अर्थ', 'हुन्छ', 'पर्छ', 'तपाईं', 'लगाउनु', 'सहायता', 'मद्दत', 'सहयोग'];

    private const ANTONYMS = [
        ['stop', 'go'], ['left', 'right'], ['allowed', 'prohibited'], ['allowed', 'forbidden'],
        ['before', 'after'], ['increase', 'decrease'], ['mandatory', 'optional'],
        ['pass', 'fail'], ['inside', 'outside'], ['above', 'below'], ['maximum', 'minimum'],
        ['compulsory', 'optional'], ['required', 'optional'],
    ];

    /**
     * @param  iterable<array>  $records  retrieved records (LearnerChat shape)
     * @return array{supported:array<int,string>,unsupported:array<int,string>,
     *   specific_unsupported:array<int,string>,contradictory:array<int,string>,
     *   cited_indexes:array<int,int>,
     *   claims:array<int,array{text:string,supported:bool,specific:bool,record:?int,negation_conflict:bool}>}
     */
    public function analyze(string $answer, iterable $records): array
    {
        $records = array_values(is_array($records) ? $records : iterator_to_array($records));
        $fragments = array_map(fn ($record) => $this->fragments($record), $records);
        $supported = $unsupported = $specificUnsupported = $claims = [];
        $contradictory = [];
        $cited = [];

        foreach ($this->claimSentences($answer) as $sentence) {
            $terms = $this->distinctiveTerms($sentence);
            if (count($terms) < 2) continue; // greeting/filler, not a claim
            $numbers = $this->numbers($sentence);
            $claimNegated = $this->negatedTerms($sentence);
            $claimAffirmed = array_diff($this->contentTerms($terms), $claimNegated);
            $bestRecord = null;
            $conflict = false;
            $negationConflict = false;
            $topicOverlap = false;
            foreach ($fragments as $index => $recordFragments) {
                foreach ($recordFragments as $fragment) {
                    $fragmentTerms = $this->distinctiveTerms($fragment);
                    // Shared negation markers ("not" in both) are not
                    // topic evidence; only content terms count.
                    $shared = array_intersect($this->contentTerms($terms),
                        $this->contentTerms($fragmentTerms));
                    if (count($shared) >= 2) $topicOverlap = true;
                    $fragmentNegated = $this->negatedTerms($fragment);
                    $fragmentAffirmed = array_diff(
                        $this->contentTerms($fragmentTerms), $fragmentNegated);
                    if (array_intersect($claimNegated, $fragmentAffirmed)
                        || array_intersect($fragmentNegated, $claimAffirmed)) {
                        // The claim flips the fragment's polarity on
                        // the same predicate: contradictory, however
                        // much else overlaps.
                        $conflict = true;
                        $negationConflict = true;
                        $topicOverlap = true;
                        continue;
                    }
                    if ($this->hasAntonymConflict($terms, $fragmentTerms,
                        $claimNegated, $fragmentNegated)) {
                        if (count($shared) >= 2) $conflict = true;
                        continue;
                    }
                    $ratio = count($shared) / max(1, count($terms));
                    $numbersOk = $numbers === [] || array_diff($numbers, $this->numbers($fragment)) === [];
                    // Two shared terms must cover half the claim;
                    // three or more, a third. A 2-of-5 overlap with
                    // an unrelated record is not support.
                    if ($numbersOk && ((count($shared) >= 3 && $ratio >= 0.34)
                        || (count($shared) === 2 && $ratio >= 0.5))) {
                        $bestRecord = $index;
                        break 2;
                    }
                    // One long distinctive term covering most of a short
                    // claim (e.g. a named school) also supports it.
                    if ($numbersOk && count($shared) === 1 && $ratio >= 0.5
                        && mb_strlen(reset($shared)) >= 7) {
                        $bestRecord = $index;
                        break 2;
                    }
                }
            }
            $specific = $numbers !== [] || $conflict
                || (bool) preg_match('/\b(must|never|always|only|required|mandatory|prohibited|forbidden|fine|fee|price|cost|age|years old)\b/iu', $sentence);
            // A specific claim only counts against the answer when it is
            // about a retrieved topic; platform facts (Premium price,
            // account help) are not in the retrieved records by design.
            $specific = $specific && ($topicOverlap || $conflict);
            $isSupported = $bestRecord !== null;
            $claims[] = ['text' => $sentence, 'supported' => $isSupported,
                'specific' => $specific, 'record' => $bestRecord,
                'negation_conflict' => $negationConflict && !$isSupported];
            if ($isSupported) {
                $supported[] = $sentence;
                $cited[$bestRecord] = true;
            } else {
                $unsupported[] = $sentence;
                if ($specific) $specificUnsupported[] = $sentence;
                if ($negationConflict) $contradictory[] = $sentence;
            }
        }

        return ['supported' => $supported, 'unsupported' => $unsupported,
            'specific_unsupported' => $specificUnsupported,
            'contradictory' => $contradictory,
            'cited_indexes' => array_keys($cited), 'claims' => $claims];
    }

    /** Sentences that can carry a claim (bullets count as sentences). */
    public function claimSentences(string $answer): array
    {
        $parts = preg_split('/(?<=[.!?।])\s+|\n+/u', trim($answer)) ?: [];
        $sentences = [];
        foreach ($parts as $part) {
            $part = trim(preg_replace('/^[-*•\d.)\s]+/u', '', trim($part)));
            if ($part === '' || str_ends_with($part, '?')) continue;
            if (preg_match('/^(hello|hi|hey|namaste|welcome|good (morning|afternoon|evening))\b/iu', $part)
                && count($this->distinctiveTerms($part)) < 3) continue;
            $sentences[] = $part;
        }
        return $sentences;
    }

    /** Coherent text fragments of one retrieved record. */
    private function fragments(array $record): array
    {
        $fragments = [];
        $add = function (?string $text, bool $split = true) use (&$fragments) {
            $parts = $split
                ? (preg_split('/(?<=[.!?।])\s+|\n+/u', trim((string) $text)) ?: [])
                : [trim((string) $text)];
            foreach ($parts as $part) {
                if (trim($part) !== '') $fragments[] = trim($part);
            }
        };
        if (($record['type'] ?? null) === 'question' && !empty($record['correctOption'])) {
            $correct = $record['option'.array_search($record['correctOption'], ['A', 'B', 'C', 'D'], true) + 1] ?? null;
            // Question + correct option is one coherent statement of
            // what the record teaches; wrong options never support.
            $add(trim(($record['question'] ?? '').' '.(string) $correct), false);
            $add($record['explanation'] ?? null);
            $add($record['category'] ?? null);
            return $fragments;
        }
        if (($record['type'] ?? null) === 'driving-lesson') {
            $add(trim(($record['school'] ?? '').' '.($record['transmission'] ?? '')
                .' '.($record['meeting_point'] ?? '').' Rs '.($record['price_npr'] ?? '')), false);
            return $fragments;
        }
        if (($record['type'] ?? null) === 'driving-school') {
            $add(trim(($record['name'] ?? '').' '.($record['address'] ?? '')
                .' enrollment fee Rs '.($record['enrollment_fee_npr'] ?? '')), false);
            return $fragments;
        }
        foreach ($record as $key => $value) {
            if (in_array($key, ['id', 'type', 'retrieval_score', '_search'], true)) continue;
            if (is_string($value) || is_numeric($value)) $add((string) $value);
        }
        return $fragments;
    }

    private function hasAntonymConflict(array $claimTerms, array $fragmentTerms,
        array $claimNegated = [], array $fragmentNegated = []): bool
    {
        foreach (self::ANTONYMS as [$a, $b]) {
            // A negated antonym agrees with its opposite: "do not
            // go at a red light" does not conflict with "stop".
            $claimA = in_array($this->stem($a), $claimTerms, true)
                && !in_array($this->stem($a), $claimNegated, true);
            $claimB = in_array($this->stem($b), $claimTerms, true)
                && !in_array($this->stem($b), $claimNegated, true);
            $fragA = in_array($this->stem($a), $fragmentTerms, true)
                && !in_array($this->stem($a), $fragmentNegated, true);
            $fragB = in_array($this->stem($b), $fragmentTerms, true)
                && !in_array($this->stem($b), $fragmentNegated, true);
            if (($claimA && $fragB && !$fragA) || ($claimB && $fragA && !$fragB)) return true;
        }
        return false;
    }

    /** Negation markers that precede the term they negate (English). */
    private const PRE_NEGATION = ['not', 'no', 'never', 'none', 'without'];
    /** Negation markers that follow the term they negate
     *  (Romanized and Devanagari Nepali verb-final negation). */
    private const POST_NEGATION = ['pardaina', 'hudaina', 'mildaina', 'chaina',
        'sakdina', 'sakdaina', 'छैन', 'हुँदैन', 'पर्दैन', 'मिल्दैन', 'सक्दिन', 'होइन'];

    /** Raw lowercased word tokens, contractions expanded so the
     *  negation in "don't"/"cannot" survives tokenization. */
    private function words(string $text): array
    {
        $text = str_replace(['cannot', "n't", 'n’t'], ['can not', ' not', ' not'],
            mb_strtolower($text));
        return preg_split('/[^\p{L}\p{M}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private function isNegation(string $word): bool
    {
        if (in_array($word, self::PRE_NEGATION, true)
            || in_array($word, self::POST_NEGATION, true)) return true;
        // Devanagari inflections: छैनन्, पर्दैनथ्यो share the marker.
        foreach (self::POST_NEGATION as $marker) {
            if (preg_match('/\p{Devanagari}/u', $marker)
                && str_starts_with($word, $marker)) return true;
        }
        return false;
    }

    /** Distinctive stemmed terms (generic/stop words removed).
     *  Negation (not/no/never, pardaina, पर्दैन...) is preserved:
     *  removing it made "helmet is not required" indistinguishable
     *  from "helmet is required". */
    public function distinctiveTerms(string $text): array
    {
        $stop = ['a', 'an', 'and', 'are', 'about', 'be', 'do', 'for', 'how', 'i', 'in', 'is', 'it',
            'me', 'my', 'of', 'on', 'or', 'the', 'to', 'what', 'when', 'why', 'with', 'you', 'your',
            'at', 'by', 'from', 'that', 'this', 'then', 'than', 'if', 'as', 'so', 'but',
            'के', 'का', 'को', 'मा', 'र', 'कि', 'छ', 'हो', 'पनि', 'गरी', 'भने', 'लाई', 'ले'];
        // Generic matched by stem too, so drivers/चालकले fold onto
        // driver/चालक instead of counting as distinctive.
        $genericStems = array_map(fn ($w) => $this->stem($w), self::GENERIC);
        $terms = [];
        foreach ($this->words($text) as $word) {
            // 'go'/'no' are short but carry antonym/negation meaning.
            if ((mb_strlen($word) <= 2 && !in_array($word, ['go', 'no'], true))
                || in_array($word, $stop, true)
                || (!$this->isNegation($word)
                    && (in_array($word, self::GENERIC, true)
                        || in_array($this->stem($word), $genericStems, true)))) continue;
            $terms[] = $this->stem($word);
        }
        return array_values(array_unique($terms));
    }

    /** Distinctive terms minus negation markers (topic evidence). */
    private function contentTerms(array $terms): array
    {
        $markers = array_map(fn ($w) => $this->stem($w),
            [...self::PRE_NEGATION, ...self::POST_NEGATION]);
        return array_values(array_diff($terms, $markers));
    }

    /**
     * Content terms this text negates, scoped to the first content
     * term each marker governs: English markers govern the next
     * content term ("do not need a helmet" -> helmet, need being
     * generic), Nepali markers the previous one ("helmet lagaunu
     * pardaina" / "हेल्मेट लगाउनु पर्दैन" -> helmet, lagaunu/लगाउनु
     * being generic). Scoping wider would veto correct paraphrases
     * that negate a different predicate than the fragment affirms.
     */
    public function negatedTerms(string $text): array
    {
        $sequence = []; // ['neg-pre'|'neg-post'|stemmed term]
        foreach ($this->words($text) as $word) {
            if ($this->isNegation($word)) {
                $sequence[] = in_array($word, self::PRE_NEGATION, true)
                    ? 'neg-pre' : 'neg-post';
                continue;
            }
            $terms = $this->distinctiveTerms($word);
            if ($terms) $sequence[] = $terms[0];
        }
        $negated = [];
        foreach ($sequence as $i => $entry) {
            if ($entry === 'neg-pre' && isset($sequence[$i + 1])
                && !str_starts_with($sequence[$i + 1], 'neg-')) {
                $negated[] = $sequence[$i + 1];
            }
            if ($entry === 'neg-post' && $i > 0
                && !str_starts_with($sequence[$i - 1], 'neg-')) {
                $negated[] = $sequence[$i - 1];
            }
        }
        return array_values(array_unique($negated));
    }

    /**
     * Light stemming so inflections match: English suffixes, and a
     * 4-character prefix for Devanagari (रोकिनुपर्छ / रोकिएर share रोकि;
     * बत्तीमा / बत्ती share बत्त). Numbers pass through untouched.
     */
    private function stem(string $word): string
    {
        if (preg_match('/^\d+$/', $word)) return $word;
        if (preg_match('/\p{Devanagari}/u', $word)) {
            return mb_strlen($word) > 4 ? mb_substr($word, 0, 4) : $word;
        }
        foreach (['ingly', 'edly', 'ing', 'edly', 'ed', 'ies', 'es', 'ly', 's'] as $suffix) {
            if (str_ends_with($word, $suffix) && mb_strlen($word) - strlen($suffix) >= 3) {
                $word = substr($word, 0, -strlen($suffix));
                if ($suffix === 'ies') $word .= 'y';
                break;
            }
        }
        // stopping -> stopp -> stop
        if (preg_match('/(.)\1$/', $word) && !preg_match('/[aeiou]$/', $word)) {
            $word = substr($word, 0, -1);
        }
        return $word;
    }

    /** Numbers in the text, Devanagari digits normalized to Latin. */
    public function numbers(string $text): array
    {
        $text = strtr($text, ['०' => '0', '१' => '1', '२' => '2', '३' => '3', '४' => '4',
            '५' => '5', '६' => '6', '७' => '7', '८' => '8', '९' => '9']);
        preg_match_all('/\d[\d,]*(?:\.\d+)?/', $text, $matches);
        return array_values(array_unique(array_map(
            fn ($n) => rtrim(rtrim(str_replace(',', '', $n), '0'), '.') ?: '0',
            $matches[0] ?? []
        )));
    }
}

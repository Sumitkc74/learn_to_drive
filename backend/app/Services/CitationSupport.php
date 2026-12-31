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
        'must', 'should', 'will', 'would', 'can', 'could', 'please', 'also', 'always', 'never',
        'only', 'every', 'each', 'make', 'sure', 'remember', 'need', 'needs', 'get', 'gets'];

    private const ANTONYMS = [
        ['stop', 'go'], ['left', 'right'], ['allowed', 'prohibited'], ['allowed', 'forbidden'],
        ['before', 'after'], ['increase', 'decrease'], ['mandatory', 'optional'],
        ['pass', 'fail'], ['inside', 'outside'], ['above', 'below'], ['maximum', 'minimum'],
        ['compulsory', 'optional'], ['required', 'optional'],
    ];

    /**
     * @param  iterable<array>  $records  retrieved records (LearnerChat shape)
     * @return array{supported:array<int,string>,unsupported:array<int,string>,
     *   specific_unsupported:array<int,string>,cited_indexes:array<int,int>,
     *   claims:array<int,array{text:string,supported:bool,specific:bool,record:?int}>}
     */
    public function analyze(string $answer, iterable $records): array
    {
        $records = array_values(is_array($records) ? $records : iterator_to_array($records));
        $fragments = array_map(fn ($record) => $this->fragments($record), $records);
        $supported = $unsupported = $specificUnsupported = $claims = [];
        $cited = [];

        foreach ($this->claimSentences($answer) as $sentence) {
            $terms = $this->distinctiveTerms($sentence);
            if (count($terms) < 2) continue; // greeting/filler, not a claim
            $numbers = $this->numbers($sentence);
            $bestRecord = null;
            $conflict = false;
            $topicOverlap = false;
            foreach ($fragments as $index => $recordFragments) {
                foreach ($recordFragments as $fragment) {
                    $fragmentTerms = $this->distinctiveTerms($fragment);
                    $shared = array_intersect($terms, $fragmentTerms);
                    if (count($shared) >= 2) $topicOverlap = true;
                    if ($this->hasAntonymConflict($terms, $fragmentTerms)) {
                        if (count($shared) >= 2) $conflict = true;
                        continue;
                    }
                    $ratio = count($shared) / max(1, count($terms));
                    $numbersOk = $numbers === [] || array_diff($numbers, $this->numbers($fragment)) === [];
                    if ($numbersOk && count($shared) >= 2 && $ratio >= 0.34) {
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
                'specific' => $specific, 'record' => $bestRecord];
            if ($isSupported) {
                $supported[] = $sentence;
                $cited[$bestRecord] = true;
            } else {
                $unsupported[] = $sentence;
                if ($specific) $specificUnsupported[] = $sentence;
            }
        }

        return ['supported' => $supported, 'unsupported' => $unsupported,
            'specific_unsupported' => $specificUnsupported,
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

    private function hasAntonymConflict(array $claimTerms, array $fragmentTerms): bool
    {
        foreach (self::ANTONYMS as [$a, $b]) {
            $claimA = in_array($this->stem($a), $claimTerms, true);
            $claimB = in_array($this->stem($b), $claimTerms, true);
            $fragA = in_array($this->stem($a), $fragmentTerms, true);
            $fragB = in_array($this->stem($b), $fragmentTerms, true);
            if (($claimA && $fragB && !$fragA) || ($claimB && $fragA && !$fragB)) return true;
        }
        return false;
    }

    /** Distinctive stemmed terms (generic/stop words removed). */
    public function distinctiveTerms(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{M}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $stop = ['a', 'an', 'and', 'are', 'about', 'be', 'do', 'for', 'how', 'i', 'in', 'is', 'it',
            'me', 'my', 'of', 'on', 'or', 'the', 'to', 'what', 'when', 'why', 'with', 'you', 'your',
            'at', 'by', 'from', 'that', 'this', 'then', 'than', 'if', 'as', 'so', 'but', 'not', 'no',
            'के', 'का', 'को', 'मा', 'र', 'कि', 'छ', 'हो', 'पनि', 'गरी', 'भने'];
        $terms = [];
        foreach ($words as $word) {
            // 'go'/'no' are short but carry antonym/negation meaning.
            if ((mb_strlen($word) <= 2 && !in_array($word, ['go', 'no'], true))
                || in_array($word, $stop, true)
                || in_array($word, self::GENERIC, true)) continue;
            $terms[] = $this->stem($word);
        }
        return array_values(array_unique($terms));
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

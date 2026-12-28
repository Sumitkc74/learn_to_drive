<?php

namespace App\Support;

/**
 * Shared fragment/completeness checks for question text, used by the
 * official-pool seeder (hold fragments as Draft) and questions:validate
 * (report them). The checks are deliberately conservative: they catch
 * PDF-extraction tails such as "Category B before the test is
 * terminated?" (no interrogative at all), "2049 B.S., what is meant
 * by ..." (the opening clause was lost), option-marker bleed such as
 * "(B) If the marked line is touched (C) Both", and leftover page
 * artifacts in options, without flagging complete questions that
 * merely lack a question mark or use a fill-in colon.
 */
class QuestionCompleteness
{
    /**
     * Why this question/options look like an incomplete fragment, or
     * null when they look complete. Nepali (Devanagari) text only gets
     * the script-neutral checks: the interrogative heuristics are
     * English grammar and must not flag Nepali questions.
     *
     * @param  array<int, string|null>  $options
     */
    public static function fragmentReason(?string $question, array $options = []): ?string
    {
        $text = trim((string) $question);
        if ($text === '') {
            return 'question text is empty';
        }
        if (mb_strlen($text) < 15) {
            return 'question text is under 15 characters';
        }
        foreach ($options as $option) {
            $reason = self::optionArtifactReason((string) $option);
            if ($reason !== null) {
                return $reason;
            }
        }
        if (preg_match('/\p{Devanagari}/u', $text)) {
            return null;
        }
        if (preg_match('/^[a-z]/u', $text)) {
            return 'question starts lowercase, like the tail of a longer question';
        }
        if (preg_match('/^\(\s*[A-Da-d]\s*\)/u', $text)) {
            return 'question starts with an option marker, like extraction bleed';
        }
        if (preg_match('/^\d{3,4}\s+(?:Act\b|and\b|B\.S\.)/u', $text)
            || preg_match('/^\d{4}\s*,/u', $text)) {
            return 'question starts mid-citation (a year/Act fragment), its opening clause is missing';
        }
        if (str_contains($text, '??')) {
            return 'question contains a doubled question mark, an extraction artifact';
        }
        if (preg_match('/\b\d+\s+Question$/u', $text)
            || preg_match('/Q\.?No?\.|Correct (?:Question|Answer)/u', $text)) {
            return 'question contains a leftover page-header artifact';
        }
        // A complete English question carries an interrogative word
        // somewhere, or opens with an auxiliary (yes/no question) or
        // an imperative (Choose/Name/...). A fragment tail such as
        // "Category B before the test is terminated?" has none of
        // these. Fill-in prompts ending in a colon are complete.
        if (! str_ends_with($text, ':')) {
            $lower = mb_strtolower($text);
            $hasInterrogative = (bool) preg_match('/\b(?:what|which|who|whom|whose|when|where|why|how|whether)\b/u', $lower);
            $opensComplete = (bool) preg_match('/^(?:is|are|was|were|do|does|did|can|could|should|shall|will|would|may|must|has|have|had|choose|select|name|state|identify|list|give|mention|define|describe|explain)\b/u', $lower);
            if (! $hasInterrogative && ! $opensComplete) {
                return 'question has no interrogative word or auxiliary opening, like the tail of a longer question';
            }
        }

        return null;
    }

    /**
     * A legitimate combined option that refers to other options by
     * letter: "Both (A) and (B)", "Both (a) and (b)", "All of (A),
     * (B) and (C)". The official DoTM pools use this convention in 17
     * published rows; it is not extraction bleed. The references must
     * be at least two distinct letters, none of them this option's own
     * letter ("Both (A) and (C)" sitting in option C refers to
     * itself), and the option must contain nothing but the references
     * and their connectors.
     */
    public static function isCombinedOptionReference(string $option, ?string $ownLetter = null): bool
    {
        $text = trim($option);
        if (! preg_match('/^(?:both|all(?:\s+of)?|either)\b/iu', $text)
            && ! preg_match('/^\(\s*[A-Da-d]\s*\)\s*(?:and|,)/u', $text)) {
            return false;
        }
        preg_match_all('/\(\s*([A-Da-d])\s*\)/u', $text, $matches);
        $letters = array_map('strtoupper', $matches[1]);
        if (count($letters) < 2 || count(array_unique($letters)) !== count($letters)) {
            return false;
        }
        if ($ownLetter !== null && in_array(strtoupper($ownLetter), $letters, true)) {
            return false;
        }
        // Nothing left once the references and connectors are removed.
        $rest = preg_replace('/\(\s*[A-Da-d]\s*\)/u', ' ', $text);
        $rest = preg_replace('/\b(?:both|all|of|either|and|or|are|is|correct|above|options?)\b/iu', ' ', $rest);

        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $rest)) === '';
    }

    /**
     * Why this option looks like the next option bled into it during
     * extraction ("Turn left (D) None of the above"), or null when it
     * does not. A combined reference ("Both (A) and (B)") is a real
     * option, never bleed.
     */
    public static function optionBleedReason(string $option, ?string $ownLetter = null): ?string
    {
        $text = trim($option);
        if (self::isCombinedOptionReference($text, $ownLetter)) {
            return null;
        }
        if (preg_match('/^(?:both|all(?:\s+of)?|either)\b/iu', $text)
            && preg_match_all('/\(\s*([A-Da-d])\s*\)/u', $text, $matches) > 0) {
            $letters = array_map('strtoupper', $matches[1]);
            if ($ownLetter !== null && in_array(strtoupper($ownLetter), $letters, true)) {
                return 'refers to itself as one of the combined options';
            }
            if (count(array_unique($letters)) !== count($letters)) {
                return 'refers to the same option more than once';
            }
        }
        if (preg_match('/\S\s*\(\s*[A-Da-d]\s*\)\s+\S/u', $text)) {
            return 'contains another option marker inside it, like extraction bleed';
        }

        return null;
    }

    public static function optionArtifactReason(string $option): ?string
    {
        $option = trim($option);
        if (preg_match('/\b\d+\s+Question$/u', $option)) {
            return 'an option ends with a leftover page artifact ("N Question")';
        }
        if (preg_match('/\(\s*[A-Da-d]\s*\)\s*None of the above/iu', $option)
            && ! preg_match('/^none of the above/iu', $option)) {
            return 'an option contains the next option bleeding into it ("(C) None of the above")';
        }
        if (preg_match('/\s\d{2,3}\.$/u', $option)) {
            return 'an option ends with a stray question number';
        }
        return null;
    }

    /** Normalized text for duplicate identity comparisons. */
    public static function normalize(?string $text): string
    {
        $text = mb_strtolower(trim((string) $text));

        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $text));
    }
}

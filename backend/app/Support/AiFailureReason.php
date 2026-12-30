<?php

namespace App\Support;

/**
 * Plain-English reason for an AI failure, safe to store and to show
 * on admin pages (including the read-only demo admin).
 *
 * Provider errors can embed emails, API keys, tokens and other raw
 * detail, so new failures store only the category sentence produced
 * here — never the raw provider message. Historical rows that still
 * hold a raw message are reclassified at display time by display(),
 * and rows recorded before reasons were kept get an honest
 * "no reason was recorded" line instead of a guessed cause.
 */
class AiFailureReason
{
    public const OLDER_FAILURE = 'No reason was recorded for this older failure.';

    /** Sentences this class (or the daily-cap check) already produced. */
    private const KNOWN_PREFIXES = [
        'AI quota or rate limit reached',
        'The AI request timed out',
        'The AI provider was unavailable',
        'The AI provider returned an invalid response',
        'The AI service is not configured',
        'The AI request failed for an unknown reason',
        'Daily AI limit reached',
        'You have reached today’s AI limit',
        self::OLDER_FAILURE,
    ];

    /** Category sentence for a raw provider/exception message. */
    public static function fromMessage(?string $raw): string
    {
        $result = self::categorize($raw);
        // Keep the retry note: it is the one diagnostic detail in the
        // raw message that is safe and useful on the admin page.
        if (preg_match('/after (\d+) retr/i', (string) $raw, $m)
            && ! str_contains($result, 'after '.$m[1].' retr')) {
            $note = ' (after '.$m[1].' '.((int) $m[1] === 1 ? 'retry' : 'retries').')';
            $pos = strpos($result, '. ');
            $result = $pos === false
                ? rtrim($result, '.').$note.'.'
                : substr($result, 0, $pos).$note.substr($result, $pos);
        }

        return $result;
    }

    private static function categorize(?string $raw): string
    {
        $message = trim((string) $raw);
        if ($message === '') {
            return 'The AI request failed for an unknown reason.';
        }
        foreach (self::KNOWN_PREFIXES as $prefix) {
            if (str_starts_with($message, $prefix)) {
                return $message;
            }
        }

        $lower = mb_strtolower($message);
        $http = preg_match('/\bhttp[\s:=]*(\d{3})\b/i', $message, $m) ? (int) $m[1] : null;
        $suffix = $http ? " (HTTP $http)" : '';

        if (str_contains($lower, 'daily ai limit') || str_contains($lower, 'reached today')) {
            return 'Daily AI limit reached for this feature. Try again tomorrow (Nepal time).';
        }
        if ($http === 429
            || str_contains($lower, 'quota')
            || str_contains($lower, 'rate limit')
            || str_contains($lower, 'resource_exhausted')
            || str_contains($lower, 'too many requests')) {
            return "AI quota or rate limit reached$suffix. Try again later.";
        }
        if ($http === 504
            || str_contains($lower, 'timed out')
            || str_contains($lower, 'timeout')
            || str_contains($lower, 'deadline exceeded')
            || str_contains($lower, 'curl error 28')) {
            return "The AI request timed out$suffix. Try again.";
        }
        if (str_contains($lower, 'not configured')
            || str_contains($lower, 'no gemini api key')
            || str_contains($lower, 'api key is not set')) {
            return 'The AI service is not configured on this server.';
        }
        // A 5xx is provider-unavailable even though the raw message
        // also mentions finish/block reasons; a non-STOP finish on a
        // 200 is an invalid response, so that check comes before the
        // generic "unavailable" wording below.
        if ($http !== null && $http >= 500) {
            return "The AI provider was unavailable$suffix. Try again later.";
        }
        if (str_contains($lower, 'empty response')
            || str_contains($lower, 'invalid response')
            || str_contains($lower, 'invalid json')
            || str_contains($lower, 'malformed')
            || str_contains($lower, 'unexpected response')
            || str_contains($lower, 'no candidates')
            || preg_match('/finishreason[\s:=]*(max_tokens|safety|recitation|other|blocklist|prohibited_content)/i', $message)
            || preg_match('/blockreason[\s:=]*(safety|other|blocklist|prohibited_content)/i', $message)) {
            return "The AI provider returned an invalid response$suffix. Try again.";
        }
        if (str_contains($lower, 'unavailable')
            || str_contains($lower, 'provider down')
            || str_contains($lower, 'connection refused')
            || str_contains($lower, 'could not connect')
            || str_contains($lower, 'could not resolve')
            || str_contains($lower, 'curl error 6')
            || str_contains($lower, 'curl error 7')) {
            return "The AI provider was unavailable$suffix. Try again later.";
        }

        return "The AI request failed for an unknown reason$suffix.";
    }

    /**
     * What an admin page shows for a stored failure reason: the
     * category sentence, reclassifying any historical raw provider
     * message, or the older-failure line when nothing was recorded.
     */
    public static function display(?string $stored): string
    {
        if ($stored === null || trim($stored) === '') {
            return self::OLDER_FAILURE;
        }

        return self::fromMessage($stored);
    }

    /**
     * Scrub secrets and personal data out of a diagnostic string that
     * is kept for admins (monitoring logs, job-failure detail):
     * emails, phone-like numbers, bearer/API keys and tokens, and
     * URL query strings (which can carry keys).
     */
    public static function scrub(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return $text;
        }
        $text = self::scrubSecrets($text);
        $text = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[hidden email]', $text);
        $text = preg_replace('/(?:\+?977[\s\-]?)?\b9[678]\d{8}\b/', '[hidden phone]', $text);
        $text = preg_replace('/\b\d{10,}\b/', '[hidden phone]', $text);
        // Query strings can carry keys; keep the bare URL only.
        $text = preg_replace('#(https?://[^\s?]+)\?[^\s]*#', '$1', $text);

        return $text;
    }

    /** Key/token scrubbing only, for text already masked elsewhere. */
    public static function scrubSecrets(string $text): string
    {
        $patterns = [
            '/\bBearer\s+[A-Za-z0-9._\-]+/i' => 'Bearer [hidden]',
            '/\bAIza[0-9A-Za-z_\-]{10,}/' => '[hidden key]',
            '/\bsk-[A-Za-z0-9_\-]{10,}/' => '[hidden key]',
            '/\bghp_[A-Za-z0-9]{10,}/' => '[hidden key]',
            '/\beyJ[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+\.[A-Za-z0-9_\-]+/' => '[hidden token]',
            '/\b(api[_-]?key|access[_-]?token|refresh[_-]?token|token|secret|password|authorization)\b(\s*[:=]\s*)([^\s,;]+)/i' => '$1$2[hidden]',
            '/\b[A-Fa-f0-9]{32,}\b/' => '[hidden token]',
        ];
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text);
        }

        return $text;
    }
}

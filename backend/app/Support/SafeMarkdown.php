<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Render model/user markdown as HTML without trusting it.
 *
 * Raw HTML is stripped (not escaped-and-shown, not passed through),
 * unsafe link schemes (javascript:, data:, …) lose their href, and
 * images are removed entirely so an answer cannot make the admin's
 * browser load a third-party tracking pixel. Only the markdown
 * structure (headings, lists, emphasis, code, safe links) survives.
 */
class SafeMarkdown
{
    public static function render(?string $markdown): string
    {
        if ($markdown === null || trim($markdown) === '') {
            return '';
        }
        $html = Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        // CommonMark renders ![alt](url) as <img>; drop the tag (the
        // alt text goes with it — answers are text, not media).
        $html = preg_replace('/<img\b[^>]*>/i', '', $html) ?? $html;

        return trim($html);
    }
}

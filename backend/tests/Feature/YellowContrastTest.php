<?php
namespace Tests\Feature;
use Tests\TestCase;
// Guards the rule: black text inside anything yellow. A yellow background
// with white or missing text fails, because in dark mode the inherited ink
// (--ink) is near-white. Rules are checked by their own declarations; a
// `color:var(--ink)` passes only when a dark-theme rule pins the same
// element dark, since var(--ink) alone flips light in dark mode.
class YellowContrastTest extends TestCase {
    private const DARK = ['#292929', '#2a2a2a', '#171717', '#756200', '#734d00'];
    private const YELLOW = '/#(?:ffde17|facc15|fff4ad|e6c400)|var\(--accent\)/i';
    // Yellow-background rules with no text of their own, and why they are safe.
    private const ALLOWLIST = [
        '.brand-logo' => 'an img, no text',
        '.widget-question' => 'inside the study-chat panel, which is always light with dark text',
        '.language-options button[aria-pressed=true]' => 'inside the language panel, which is always light with dark text',
        '.practice-history-bar>span' => 'an empty progress fill, no text',
        '.school-marker span' => 'a map marker dot, no text',
    ];
    private function rules(string $css): array {
        $css = preg_replace('/\/\*.*?\*\//s', '', $css);
        $out = [];
        foreach (explode('}', $css) as $block) {
            if (!str_contains($block, '{')) continue;
            [$selector, $decl] = explode('{', $block, 2);
            $out[] = [preg_replace('/\s+/', ' ', trim($selector)), $decl];
        }
        return $out;
    }
    private function background(string $decl): ?string {
        if (!preg_match('/background(?:-color)?\s*:\s*([^;]+)/', $decl, $m)) return null;
        return trim($m[1]);
    }
    private function color(string $decl): ?string {
        if (!preg_match('/(?<![a-z-])color\s*:\s*([^;]+)/', $decl, $m)) return null;
        return strtolower(trim($m[1]));
    }
    private function firstClass(string $selector): ?string {
        if (!preg_match('/\.[a-z][a-z0-9_-]*/i', $selector, $m)) return null;
        return $m[0];
    }
    public function test_every_yellow_background_has_dark_text(): void {
        $css = file_get_contents(public_path('css/learner.css'));
        $blade = file_get_contents(resource_path('views/learner/schools.blade.php'));
        preg_match('/<style>(.*?)<\/style>/s', $blade, $m);
        $sources = [$css, $m[1] ?? ''];
        $darkRules = [];
        foreach ($sources as $source) foreach ($this->rules($source) as [$selector, $decl]) {
            if (str_contains($selector, 'html[data-theme=dark]') && ($c = $this->color($decl)) && in_array($c, self::DARK, true)) $darkRules[] = $selector;
        }
        $violations = [];
        $checked = 0;
        foreach ($sources as $source) foreach ($this->rules($source) as [$selector, $decl]) {
            $bg = $this->background($decl);
            if ($bg === null || !preg_match(self::YELLOW, $bg)) continue;
            $checked++;
            $color = $this->color($decl);
            if ($color !== null && in_array($color, self::DARK, true)) continue;
            if ($color === 'var(--ink)') {
                $class = $this->firstClass($selector);
                foreach ($darkRules as $dark) {
                    if ($class !== null && str_contains($dark, $class)) continue 2;
                }
                $violations[] = $selector . ' (var(--ink) with no dark-theme override pinning it dark)';
                continue;
            }
            if ($color === null) {
                $class = $this->firstClass($selector);
                foreach ($darkRules as $dark) {
                    if ($class !== null && str_contains($dark, $class)) continue 2;
                }
                if (isset(self::ALLOWLIST[$selector])) continue;
                $violations[] = $selector . ' (yellow background, no color set — inherits near-white ink in dark mode)';
                continue;
            }
            $violations[] = $selector . ' (yellow background with text color ' . $color . ')';
        }
        $this->assertGreaterThan(10, $checked, 'The audit found almost no yellow backgrounds — the parser is probably broken.');
        $this->assertSame([], $violations, 'Yellow backgrounds with light or missing text: ' . implode('; ', $violations));
    }
}

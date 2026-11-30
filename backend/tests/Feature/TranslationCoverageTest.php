<?php
namespace Tests\Feature;

use Tests\TestCase;

/**
 * Learner-facing strings must have a Nepali entry in lang/ne.json.
 *
 * The learner UI is translated through __() lookups against that dictionary;
 * a key with no entry silently renders in English, so this test scans the
 * learner views and learner controllers for literal __() keys and fails
 * with the missing list. Admin pages stay in English by design and are
 * not scanned. Dynamic keys (__( $variable )) cannot be resolved
 * statically, so the closed set of values they can carry is listed in
 * DYNAMIC_VALUES and checked the same way.
 */
class TranslationCoverageTest extends TestCase
{
    /** Keys that intentionally stay in English (proper nouns). */
    private const ALLOWLIST = ['Wikimedia Commons'];

    /** Values that reach __() through a variable (statuses, etc.). */
    private const DYNAMIC_VALUES = [
        'Pending', 'Paid', 'Confirmed', 'Cancelled', 'Declined', 'Approved',
        'Completed', 'Rejected', 'Active', 'Failed', 'Refunded', 'Suspended',
        'Manual', 'Automatic',
    ];

    public function test_learner_strings_have_nepali_translations(): void
    {
        $root = base_path();
        $covered = [];
        foreach (array_keys(json_decode(file_get_contents($root.'/lang/ne.json'), true)) as $key) {
            $covered[$key] = true;
        }
        foreach (glob($root.'/lang/ne/*.php') as $file) {
            $this->flatten(basename($file, '.php'), require $file, $covered);
        }

        $missing = [];
        foreach ($this->learnerFiles($root) as $file) {
            $this->scanFile($file, $covered, $missing);
        }
        foreach (self::ALLOWLIST as $key) {
            unset($missing[$key]);
        }
        ksort($missing);
        $lines = [];
        foreach ($missing as $key => $places) {
            $lines[] = $key.'  <- '.implode(', ', array_slice(array_unique($places), 0, 3));
        }
        $this->assertSame([], $lines, 'Learner strings missing from lang/ne.json ('.count($lines).'):'.($lines ? "\n".implode("\n", $lines) : ''));

        $missingDynamic = array_values(array_filter(
            self::DYNAMIC_VALUES,
            fn ($value) => !isset($covered[$value]),
        ));
        $this->assertSame([], $missingDynamic, 'Dynamic learner values missing from lang/ne.json: '.implode(', ', $missingDynamic));
    }

    /** Learner-facing source files; admin views stay in English and are excluded. */
    private function learnerFiles(string $root): array
    {
        $files = glob($root.'/resources/views/learner/**/*.blade.php') ?: [];
        $files = array_merge($files, glob($root.'/resources/views/learner/*.blade.php') ?: []);
        $files[] = $root.'/resources/views/home.blade.php';
        $files[] = $root.'/resources/views/welcome.blade.php';
        $files[] = $root.'/resources/views/components/upload-field.blade.php';
        $files = array_merge($files, glob($root.'/app/Http/Controllers/Learner/*.php') ?: []);
        $files = array_values(array_unique(array_filter($files, 'is_file')));
        sort($files);
        return $files;
    }

    private function flatten(string $prefix, array $data, array &$covered): void
    {
        foreach ($data as $key => $value) {
            $full = $prefix.'.'.$key;
            if (is_array($value)) {
                $this->flatten($full, $value, $covered);
            } else {
                $covered[$full] = true;
            }
        }
    }

    /**
     * Find __() calls in $file and record every literal key in each call's
     * first argument (both branches of a ternary count). A call whose first
     * argument concatenates strings or holds no literal is dynamic and is
     * skipped here; DYNAMIC_VALUES covers the closed value sets instead.
     */
    private function scanFile(string $file, array $covered, array &$missing): void
    {
        $text = file_get_contents($file);
        $short = str_replace(base_path().'/', '', $file);
        $offset = 0;
        while (($pos = strpos($text, '__(', $offset)) !== false) {
            $offset = $pos + 3;
            $arg = $this->firstArgument($text, $pos + 2);
            if ($arg === null) {
                continue;
            }
            [$literals, $dynamic] = $this->keysFromFirstArgument($arg);
            if ($dynamic || $literals === []) {
                continue;
            }
            $line = substr_count(substr($text, 0, $pos), "\n") + 1;
            foreach ($literals as $key) {
                if (!isset($covered[$key])) {
                    $missing[$key][] = $short.':'.$line;
                }
            }
        }
    }

    /** Text of the first argument of the call whose '(' sits at $open. */
    private function firstArgument(string $text, int $open): ?string
    {
        $len = strlen($text);
        $depth = 0;
        $quote = null;
        $start = $open + 1;
        for ($i = $open; $i < $len; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                    continue;
                }
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
                continue;
            }
            if ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($text, $start, $i - $start);
                }
                continue;
            }
            if ($c === ',' && $depth === 1) {
                return substr($text, $start, $i - $start);
            }
        }
        return null;
    }

    /**
     * Literal keys in a first-argument text: a lone literal, or the branch
     * literals of a top-level ternary / null-coalescing expression.
     * Anything else (variable, call, array access, concatenation) is
     * dynamic and returns no keys.
     */
    private function keysFromFirstArgument(string $arg): array
    {
        $arg = trim($arg);
        if ($arg === '') {
            return [[], false];
        }
        if ($arg[0] === "'" || $arg[0] === '"') {
            [$literal, $rest] = $this->readString($arg, 0);
            if ($literal === null) {
                return [[], true];
            }
            if (str_starts_with(trim($rest), '.')) {
                return [[], true];
            }
            return [[$literal], false];
        }
        $op = $this->topLevelOperator($arg);
        if ($op === null) {
            return [[], true];
        }
        [$operator, $at] = $op;
        $after = substr($arg, $at + strlen($operator));
        if ($operator === '??') {
            return [$this->branchLiterals($after), false];
        }
        $colon = $this->topLevelColon($after);
        if ($colon === null) {
            return [[], true];
        }
        return [array_merge(
            $this->branchLiterals(substr($after, 0, $colon)),
            $this->branchLiterals(substr($after, $colon + 1)),
        ), false];
    }

    /** [operator, offset] of the first top-level '??' or '?' (not '?->'). */
    private function topLevelOperator(string $text): ?array
    {
        $len = strlen($text);
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                    continue;
                }
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
                continue;
            }
            if ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                continue;
            }
            if ($depth === 0 && $c === '?') {
                if (substr($text, $i, 2) === '??') {
                    return ['??', $i];
                }
                if (substr($text, $i, 3) !== '?->') {
                    return ['?', $i];
                }
            }
        }
        return null;
    }

    /** Offset of the first top-level ':' (skipping '::'). */
    private function topLevelColon(string $text): ?int
    {
        $len = strlen($text);
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                if ($c === '\\') {
                    $i++;
                    continue;
                }
                if ($c === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
                continue;
            }
            if ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                continue;
            }
            if ($depth === 0 && $c === ':') {
                if (substr($text, $i, 2) === '::') {
                    $i++;
                    continue;
                }
                return $i;
            }
        }
        return null;
    }

    /** String literals at depth 0 of $text (calls' arguments are excluded). */
    private function branchLiterals(string $text): array
    {
        $literals = [];
        $len = strlen($text);
        $depth = 0;
        $quote = null;
        $current = '';
        for ($i = 0; $i < $len; $i++) {
            $c = $text[$i];
            if ($quote !== null) {
                if ($c === '\\' && $i + 1 < $len) {
                    $current .= $text[++$i];
                    continue;
                }
                if ($c === $quote) {
                    if ($depth === 0) {
                        $literals[] = $current;
                    }
                    $current = '';
                    $quote = null;
                } else {
                    $current .= $c;
                }
                continue;
            }
            if ($c === "'" || $c === '"') {
                $quote = $c;
                $current = '';
                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
                continue;
            }
            if ($c === ')' || $c === ']' || $c === '}') {
                $depth--;
                continue;
            }
        }
        return $literals;
    }

    /** [unescaped string, rest] reading a quoted literal at $at; null when absent. */
    private function readString(string $text, int $at): array
    {
        $quote = $text[$at] ?? null;
        if ($quote !== "'" && $quote !== '"') {
            return [null, ''];
        }
        $len = strlen($text);
        $value = '';
        for ($i = $at + 1; $i < $len; $i++) {
            $c = $text[$i];
            if ($c === '\\' && $i + 1 < $len) {
                $value .= $text[++$i];
                continue;
            }
            if ($c === $quote) {
                return [$value, substr($text, $i + 1)];
            }
            $value .= $c;
        }
        return [null, ''];
    }
}

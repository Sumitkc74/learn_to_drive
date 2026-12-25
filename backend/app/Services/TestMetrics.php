<?php

namespace App\Services;

/**
 * Published test count / coverage for the demo page (Slice A, item 14).
 *
 * Source of truth is a generated JSON file (config/test-metrics.json)
 * written by CI from the PHPUnit JUnit + Clover reports via
 * scripts/write-test-metrics.php and committed back on master, so the
 * next deploy publishes the new numbers with no code change.
 *
 * If that file is missing or invalid, a dated snapshot is used and
 * labelled as a fallback — numbers are never presented as current
 * when they are not.
 */
class TestMetrics
{
    /** Dated snapshot: coverage measured in CI Dec 23, 2026 (run #16);
     *  test count listed locally Dec 25, 2026 (phpunit --list-tests). */
    public const FALLBACK = [
        'generated_at' => '2026-12-25',
        'source' => 'dated snapshot',
        'tests' => ['total' => 1246, 'passed' => null, 'failed' => null, 'skipped' => null],
        'coverage' => ['line_percent' => 89.34, 'lines_covered' => 8628, 'lines_total' => 9658],
    ];

    public function path(): string
    {
        return (string) config('quality.test_metrics_path', config_path('test-metrics.json'));
    }

    /**
     * @return array{generated_at:?string,source:string,is_fallback:bool,
     *               tests:array,coverage:array}
     */
    public function current(): array
    {
        $decoded = $this->readGenerated();
        if ($decoded === null) {
            return self::FALLBACK + ['is_fallback' => true];
        }

        // The committed snapshot file is labelled as such until CI
        // overwrites it with source "CI".
        return $decoded + ['is_fallback' => $decoded['source'] === 'dated snapshot'];
    }

    private function readGenerated(): ?array
    {
        $path = $this->path();
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data)) {
            return null;
        }
        $total = $data['tests']['total'] ?? null;
        $percent = $data['coverage']['line_percent'] ?? null;
        $generatedAt = $data['generated_at'] ?? null;
        if (! is_int($total) || $total <= 0
            || ! is_numeric($percent) || $percent < 0 || $percent > 100
            || ! is_string($generatedAt) || strtotime($generatedAt) === false) {
            return null;
        }

        return [
            'generated_at' => date('Y-m-d', strtotime($generatedAt)),
            'source' => is_string($data['source'] ?? null) && $data['source'] !== ''
                ? $data['source'] : 'CI',
            'tests' => [
                'total' => $total,
                'passed' => is_int($data['tests']['passed'] ?? null) ? $data['tests']['passed'] : null,
                'failed' => is_int($data['tests']['failed'] ?? null) ? $data['tests']['failed'] : null,
                'skipped' => is_int($data['tests']['skipped'] ?? null) ? $data['tests']['skipped'] : null,
            ],
            'coverage' => [
                'line_percent' => round((float) $percent, 2),
                'lines_covered' => is_int($data['coverage']['lines_covered'] ?? null) ? $data['coverage']['lines_covered'] : null,
                'lines_total' => is_int($data['coverage']['lines_total'] ?? null) ? $data['coverage']['lines_total'] : null,
            ],
        ];
    }
}

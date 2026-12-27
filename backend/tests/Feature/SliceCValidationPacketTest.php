<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Slice C (Dec 25 2026): educational validation packet, Gemini
 * rescore sheet, Flutter/PWA emulation + screen-reader audit fixes.
 * Static/source pins only — no human review, device, or screen
 * reader is claimed. See docs/educational-validation-packet.md,
 * docs/gemini-scoring-packet.md, docs/flutter-pwa-emulation-audit.md,
 * docs/screen-reader-a11y-audit.md.
 */
class SliceCValidationPacketTest extends TestCase
{
    private function repo(string $path): string
    {
        return file_get_contents(base_path('../'.$path));
    }

    public function test_question_packet_is_stratified_sample_plus_anomaly(): void
    {
        $rows = array_map('str_getcsv', file(base_path('../docs/educational-validation-questions.csv')));
        $header = array_shift($rows);
        $this->assertContains('reviewer_verdict_key', $header);
        // 100 stratified (every 10th of 1,000) + 1 forced anomaly.
        $this->assertCount(101, $rows);
        $anomalies = array_filter($rows, fn ($r) => str_contains($r[10], 'ANOMALY'));
        $this->assertCount(1, $anomalies);
        $anomaly = array_values($anomalies)[0];
        $this->assertSame(['A/K', '415'], [$anomaly[0], $anomaly[1]]);
        // Both categories sampled.
        $this->assertSame(['A/K', 'B'], array_values(array_unique(array_column($rows, 0))));
    }

    public function test_translation_packet_sample_and_nepali_mechanical_health(): void
    {
        $rows = array_map('str_getcsv', file(base_path('../docs/educational-validation-translations.csv')));
        array_shift($rows);
        $this->assertCount(60, $rows);

        $ne = json_decode($this->repo('backend/lang/ne.json'), true);
        foreach ($ne as $source => $value) {
            preg_match_all('/:[a-z_]+/', $source, $a);
            preg_match_all('/:[a-z_]+/', $value, $b);
            sort($a[0]);
            sort($b[0]);
            $this->assertSame($a[0], $b[0], "Placeholder mismatch for: $source");
        }
        $identical = array_keys(array_filter($ne, fn ($v, $k) => $v === $k, ARRAY_FILTER_USE_BOTH));
        sort($identical);
        // 'GitHub repository ↗' stays English per Sumit's 27 Dec 2026
        // translation review ("no translation needed").
        $this->assertSame(['GitHub repository ↗', 'PREMIUM', 'PostgreSQL'], $identical);
    }

    public function test_gemini_rescore_sheet_matches_recorded_37_of_40(): void
    {
        $rows = array_map('str_getcsv', file(base_path('../docs/gemini-rescore-sheet.csv')));
        array_shift($rows);
        $this->assertCount(40, $rows);
        $failed = array_column(array_filter($rows, fn ($r) => str_starts_with($r[4], 'fail')), 0);
        sort($failed);
        $this->assertSame(['bank-16', 'platform-2', 'platform-4'], $failed);
        // Docs must not contradict the recorded real result.
        $this->assertStringContainsString('37/40', $this->repo('docs/quality.md'));
        $this->assertStringNotContainsString('no real-model result yet', $this->repo('docs/limitations.md'));
    }

    public function test_gateway_selects_and_bell_and_theme_are_labelled(): void
    {
        $bookings = $this->repo('backend/resources/views/learner/lessons/bookings.blade.php');
        $receipt = $this->repo('backend/resources/views/learner/lessons/receipt.blade.php');
        $this->assertSame(1, substr_count($bookings, '<select name="gateway" aria-label='));
        $this->assertSame(2, substr_count($receipt, '<select name="gateway" aria-label='));
        $this->assertStringNotContainsString('<select name="gateway">', $bookings.$receipt);

        $bell = $this->repo('backend/resources/views/learner/notifications-bell.blade.php');
        $this->assertStringContainsString('unread notification', $bell);

        $layout = $this->repo('backend/resources/views/learner/layout.blade.php');
        $this->assertStringContainsString('data-theme-toggle aria-pressed="false"', $layout);
    }

    public function test_every_flutter_icon_button_has_a_tooltip_label(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('../mobile/lib')));
        $checked = 0;
        foreach ($files as $file) {
            if ($file->getExtension() !== 'dart') {
                continue;
            }
            $lines = file($file->getPathname());
            foreach ($lines as $i => $line) {
                if (str_contains($line, 'IconButton(')) {
                    $checked++;
                    $window = implode('', array_slice($lines, $i, 7));
                    $this->assertStringContainsString('tooltip', $window,
                        "Unlabeled IconButton in {$file->getFilename()}:".($i + 1));
                }
            }
        }
        $this->assertGreaterThanOrEqual(17, $checked);
    }
}

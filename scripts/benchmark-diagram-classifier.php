<?php
// Benchmark the practice diagram classifier without booting Laravel
// or touching a database: Question::textRequiresImage() is the exact
// regex scopeServableInPractice() runs over every question row
// (id + question) on each practice query, so this measures the CPU
// part of that scan. The one `SELECT id, question` cursor query and
// the media EXISTS check are database work and are NOT included.
//
// Usage: php scripts/benchmark-diagram-classifier.php [sizes...]
// Default sizes: 1118 (seeded bank), 1200, 5000, 10000.
// Texts come from the real official pools (1,000 rows); larger sizes
// cycle through them, so per-question cost is representative but the
// required-diagram share repeats. Each size: 3 warmup scans, then 30
// timed scans; median / p95 / min of full-scan time are reported.

$root = dirname(__DIR__);
require $root.'/backend/vendor/autoload.php';

use App\Models\Question;

$rows = json_decode(file_get_contents($root.'/backend/database/seeders/data/official-pools.json'), true);
$texts = array_map(fn ($row) => (string) $row['question'], $rows);
if ($texts === []) {
    fwrite(STDERR, "No question texts found in official-pools.json\n");
    exit(1);
}

$sizes = array_map('intval', array_slice($argv, 1)) ?: [1118, 1200, 5000, 10000];
$iterations = 30;

printf("Classifier: Question::textRequiresImage (PHP %s)\n", PHP_VERSION);
printf("Source texts: %d official-pool questions, cycled to size\n", count($texts));
printf("%-8s %-10s %-12s %-12s %-12s %s\n", 'rows', 'required', 'median ms', 'p95 ms', 'min ms', 'us/question (median)');

foreach ($sizes as $size) {
    $sample = [];
    for ($i = 0; $i < $size; $i++) {
        $sample[] = $texts[$i % count($texts)];
    }
    $required = 0;
    foreach ($sample as $text) {
        $required += Question::textRequiresImage($text) ? 1 : 0;
    }
    for ($warm = 0; $warm < 3; $warm++) {
        foreach ($sample as $text) {
            Question::textRequiresImage($text);
        }
    }
    $times = [];
    for ($run = 0; $run < $iterations; $run++) {
        $start = hrtime(true);
        foreach ($sample as $text) {
            Question::textRequiresImage($text);
        }
        $times[] = (hrtime(true) - $start) / 1e6;
    }
    sort($times);
    $median = $times[intdiv($iterations, 2)];
    $p95 = $times[(int) ceil(0.95 * $iterations) - 1];
    printf("%-8d %-10d %-12.3f %-12.3f %-12.3f %.2f\n",
        $size, $required, $median, $p95, $times[0], $median * 1000 / $size);
}

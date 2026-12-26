<?php
// Build the educational validation packet (Slice C, Dec 25 2026)
// without booting Laravel: a deterministic stratified sample of the
// official question pools plus a deterministic sample of the Nepali
// interface strings, each as a CSV with blank reviewer columns.
//
// Sampling is systematic (every Nth row inside each stratum, sorted),
// not random, so anyone can rebuild the identical packet and check
// that no row was cherry-picked. Re-running overwrites the CSVs, so
// copy a filled-in sheet under a new name before regenerating.
//
// Usage: php scripts/build-educational-validation-packet.php
$root = dirname(__DIR__);
$pools = json_decode(file_get_contents($root.'/backend/database/seeders/data/official-pools.json'), true);
$ne = json_decode(file_get_contents($root.'/backend/lang/ne.json'), true);
if (!is_array($pools) || !is_array($ne)) { fwrite(STDERR, "Source JSON unreadable\n"); exit(1); }

// --- Questions: every 10th inside each category+subject stratum ---
$strata = [];
foreach ($pools as $q) $strata[$q['licence_category'].'|'.$q['subject']][] = $q;
ksort($strata);
$sample = [];
foreach ($strata as $rows) {
    usort($rows, fn($a, $b) => $a['number'] <=> $b['number']);
    foreach ($rows as $i => $q) if ($i % 10 === 0) $sample[] = $q + ['sample_reason' => 'stratified every-10th'];
}
// Forced anomaly row: duplicate options make two choices identical, so
// the item cannot be answered as written regardless of the key. It is
// included even if the systematic sample missed it, and labelled.
foreach ($pools as $q) {
    if (count(array_unique($q['options'])) < count($q['options'])
        && !array_filter($sample, fn($s) => $s['licence_category'] === $q['licence_category'] && $s['number'] === $q['number'])) {
        $sample[] = $q + ['sample_reason' => 'ANOMALY duplicate options (forced include)'];
    }
}
$fh = fopen($root.'/docs/educational-validation-questions.csv', 'w');
fputcsv($fh, ['category','number','subject','question','option_a','option_b','option_c','option_d','key','key_answer_text','sample_reason','reviewer_verdict_key','reviewer_verdict_wording','reviewer_notes']);
foreach ($sample as $q) {
    $idx = ord($q['correct']) - 65;
    fputcsv($fh, [$q['licence_category'], $q['number'], $q['subject'], $q['question'],
        $q['options'][0] ?? '', $q['options'][1] ?? '', $q['options'][2] ?? '', $q['options'][3] ?? '',
        $q['correct'], $q['options'][$idx] ?? '', $q['sample_reason'], '', '', '']);
}
fclose($fh);

// --- Translations: every 33rd key in sorted order (~60 of 1,975) ---
ksort($ne);
$keys = array_keys($ne);
$picked = [];
foreach ($keys as $i => $k) if ($i % 33 === 0) $picked[] = $k;
$fh = fopen($root.'/docs/educational-validation-translations.csv', 'w');
fputcsv($fh, ['english_source','nepali_current','reviewer_verdict','reviewer_correction','reviewer_notes']);
foreach ($picked as $k) fputcsv($fh, [$k, $ne[$k], '', '', '']);
fclose($fh);

printf("questions: %d sampled of %d pool rows across %d strata\n", count($sample), count($pools), count($strata));
printf("translations: %d sampled of %d Nepali keys\n", count($picked), count($ne));

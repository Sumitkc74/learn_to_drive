<?php
// Audit the official question pools without booting Laravel.
// Usage: php scripts/audit-questions.php [--strict]
// Reports fragments, PDF artifacts, duplicate options, exact duplicate
// questions (sign questions excluded: same text, different diagram),
// and image-dependent questions without a matched diagram.
$root = dirname(__DIR__);
$rows = json_decode(file_get_contents($root.'/backend/database/seeders/data/official-pools.json'), true);
$images = json_decode(file_get_contents($root.'/backend/database/seeders/data/official-sign-images.json'), true)['images'] ?? [];
$problems = [];
$seen = [];
foreach ($rows as $row) {
    $id = $row['licence_category'].':'.$row['number'];
    $q = trim((string) $row['question']);
    $all = $q.' '.implode(' ', $row['options']);
    if ($q === '' || preg_match('/^[a-z]/u', $q) || mb_strlen($q) < 15) {
        $problems[] = "$id fragment/empty question: $q";
    }
    if (preg_match('/Q\.?No?\.|Correct (?:Question|Answer)/', $all)) {
        $problems[] = "$id PDF artifact remains";
    }
    if (count($row['options']) !== 4 || count(array_unique($row['options'])) !== 4) {
        $problems[] = "$id options not 4 distinct";
    }
    if (!in_array($row['correct'], ['A', 'B', 'C', 'D'], true)) {
        $problems[] = "$id bad answer letter";
    }
    $dependent = (bool) preg_match('/this (?:traffic )?sign|following sign|sign shown/i', $q);
    if ($dependent && !isset($images[$id])) {
        $problems[] = "$id image-dependent without diagram (held Draft)";
    }
    if (!$dependent) {
        $key = $row['licence_category'].'|'.preg_replace('/\W+/u', ' ', mb_strtolower($q));
        if (isset($seen[$key])) {
            $problems[] = "$id duplicate of {$seen[$key]}";
        }
        $seen[$key] = $id;
    }
}
echo count($rows)." questions audited, ".count($problems)." findings\n";
foreach ($problems as $problem) {
    echo "- $problem\n";
}
exit(in_array('--strict', $argv, true) && $problems ? 1 : 0);

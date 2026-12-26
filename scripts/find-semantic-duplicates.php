<?php
// Near-duplicate candidates in the official question pools, by TF-IDF
// cosine similarity over question + options (lexical signal, not an
// embedding model and not proof of duplication — a human judges).
// Usage: php scripts/find-semantic-duplicates.php [--threshold=0.72] [--json] [--write-report]
// Cross-pool pairs (A/K vs B) are labelled: the pools legitimately
// overlap, so same-pool pairs are the actionable ones. Image-dependent
// sign questions are excluded: identical wording with different
// diagrams is a different question.
$root = dirname(__DIR__);
require $root.'/backend/app/Services/SemanticDuplicateFinder.php';

$threshold = 0.72;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--threshold=')) {
        $threshold = (float) substr($arg, 12);
    }
}
$rows = json_decode(file_get_contents($root.'/backend/database/seeders/data/official-pools.json'), true);
$input = [];
$excluded = 0;
foreach ($rows as $row) {
    if (preg_match('/this (?:traffic )?sign|following sign|sign shown/i', $row['question'])) {
        $excluded++;
        continue;
    }
    $input[] = [
        'id' => $row['licence_category'].':'.$row['number'],
        'group' => $row['licence_category'],
        'text' => $row['question'].' '.implode(' ', $row['options']),
    ];
}
$pairs = (new App\Services\SemanticDuplicateFinder)->pairs($input, $threshold);
$samePool = array_values(array_filter($pairs, fn ($p) => $p['group_a'] === $p['group_b']));
$crossPool = array_values(array_filter($pairs, fn ($p) => $p['group_a'] !== $p['group_b']));

if (in_array('--json', $argv, true)) {
    echo json_encode(['threshold' => $threshold, 'checked' => count($input),
        'excluded_image_dependent' => $excluded,
        'same_pool_pairs' => $samePool, 'cross_pool_pairs' => $crossPool],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n";
    exit(0);
}

$lines = [];
$lines[] = '# Semantic (near-duplicate) question report';
$lines[] = '';
$lines[] = 'Generated '.(new DateTimeImmutable('now', new DateTimeZone('Asia/Kathmandu')))->format('Y-m-d').' by `php scripts/find-semantic-duplicates.php --threshold='.$threshold.' --write-report`.';
$lines[] = 'Method: TF-IDF cosine similarity over normalized question + option tokens';
$lines[] = '(`backend/app/Services/SemanticDuplicateFinder.php`). This is a lexical';
$lines[] = 'similarity signal, not an embedding model and not proof two questions are';
$lines[] = 'duplicates — each pair needs a human decision. Exact duplicates are already';
$lines[] = 'held as Draft by the seeder and reported by `questions:validate`; this finds';
$lines[] = 'reworded pairs those checks miss.';
$lines[] = '';
$lines[] = count($input).' questions checked, '.$excluded.' image-dependent sign questions excluded';
$lines[] = '(same wording, different diagram = different question).';
$lines[] = '';
$lines[] = '## Same-pool pairs (actionable): '.count($samePool);
$lines[] = '';
foreach ($samePool as $pair) {
    $lines[] = '- **'.$pair['a'].' ~ '.$pair['b'].'** similarity '.$pair['similarity']
        .' — shared: '.implode(', ', $pair['shared_terms']);
    $lines[] = '  - A: '.$pair['text_a'];
    $lines[] = '  - B: '.$pair['text_b'];
}
$lines[] = '';
$lines[] = '## Cross-pool pairs (A/K vs B overlap, usually legitimate): '.count($crossPool);
$lines[] = '';
foreach (array_slice($crossPool, 0, 50) as $pair) {
    $lines[] = '- '.$pair['a'].' ~ '.$pair['b'].' similarity '.$pair['similarity'];
}
if (count($crossPool) > 50) {
    $lines[] = '- … and '.(count($crossPool) - 50).' more (use --json for all)';
}
$report = implode("\n", $lines)."\n";
if (in_array('--write-report', $argv, true)) {
    file_put_contents($root.'/docs/semantic-duplicate-report.md', $report);
    echo "Wrote docs/semantic-duplicate-report.md\n";
}
echo count($input)." checked, ".count($samePool)." same-pool pairs, "
    .count($crossPool)." cross-pool pairs at threshold $threshold\n";
foreach (array_slice($samePool, 0, 20) as $pair) {
    echo "- {$pair['a']} ~ {$pair['b']} {$pair['similarity']}\n";
}

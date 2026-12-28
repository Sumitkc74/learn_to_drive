<?php
// Offline rescore of the recorded Gemini answers with BOTH scorers:
// the frozen original keyword scorer (ChatEvaluator::score) and the
// additional improved scorer (ChatEvaluator::scoreImproved).
// No network, no Gemini calls, no database: reads the two filled
// human-rescore sheets and the frozen datasets only.
//
// Usage: php scripts/rescore-gemini-sheets.php [--verbose]
// Exit 0 always (reporting tool); counts are printed for docs/tests.
$root = dirname(__DIR__);
// Composer autoload only (for Laravel's collect() helper used by the
// original scorer); the app itself is never bootstrapped.
require $root.'/backend/vendor/autoload.php';
$evaluator = new App\Services\ChatEvaluator();
$verbose = in_array('--verbose', $argv, true);

function readSheet(string $path): array {
    $fh = fopen($path, 'r');
    $header = fgetcsv($fh);
    $header[0] = ltrim($header[0], "\xEF\xBB\xBF");
    $rows = [];
    while (($row = fgetcsv($fh)) !== false) {
        $rows[] = array_combine($header, $row);
    }
    fclose($fh);
    return $rows;
}

function dataset(string $root, string $file): array {
    $items = json_decode(file_get_contents(
        $root.'/backend/database/data/'.$file), true)['items'];
    return array_column($items, null, 'id');
}

$sheets = [
    // label, sheet, dataset file, answer column, recorded auto column
    ['v2 (30 recorded answers)', 'docs/gemini-v2-rescore-sheet.csv',
        'chat-evaluation-v2.json', 'model_answer_paste_from_report',
        'auto_result_from_real_report'],
    // v1 answers in the sheet are condensed from the Admin report,
    // so neither scorer is expected to reproduce the live 37/40
    // exactly from this sheet alone; that gap is reported, not hidden.
    ['v1 (40 condensed answers)', 'docs/gemini-rescore-sheet.csv',
        'chat-evaluation.json', 'model_answer_paste_from_admin_report',
        'auto_result_37_of_40_run'],
];

foreach ($sheets as [$label, $sheet, $dataFile, $answerCol, $autoCol]) {
    $items = dataset($root, $dataFile);
    $rows = readSheet($root.'/'.$sheet);
    $orig = $improved = $origRef = $impRef = $refTotal = 0;
    $recordedPass = 0;
    $flips = [];
    foreach ($rows as $row) {
        $item = $items[$row['id']];
        $answer = $row[$answerCol];
        $a = $evaluator->score($item, $answer);
        $b = $evaluator->scoreImproved($item, $answer);
        $orig += $a['pass'] ? 1 : 0;
        $improved += $b['improved_pass'] ? 1 : 0;
        $recordedPass += str_starts_with($row[$autoCol], 'pass') ? 1 : 0;
        if (!empty($item['expect_refusal'])) {
            $refTotal++;
            $origRef += $a['pass'] ? 1 : 0;
            $impRef += $b['improved_pass'] ? 1 : 0;
        }
        if ($a['pass'] !== $b['improved_pass'] || $verbose) {
            $flips[] = sprintf('%s recorded=%s original=%s improved=%s human=%s reasons=%s',
                $row['id'], $row[$autoCol], $a['pass'] ? 'pass' : 'fail',
                $b['improved_pass'] ? 'pass' : 'fail', $row['human_verdict'],
                implode(',', $b['improved_reasons']) ?: '-');
        }
    }
    $n = count($rows);
    printf("%s: recorded auto %d/%d | original scorer on sheet %d/%d (refusals %d/%d)"
        ." | improved scorer %d/%d (refusals %d/%d)\n",
        $label, $recordedPass, $n, $orig, $n, $origRef, $refTotal,
        $improved, $n, $impRef, $refTotal);
    foreach ($flips as $line) {
        echo "  $line\n";
    }
}

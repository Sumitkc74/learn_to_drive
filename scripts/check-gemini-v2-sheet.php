<?php
// Import-readiness check for the Gemini v2 human rescore sheet.
// Verifies docs/gemini-v2-rescore-sheet.csv still matches the frozen
// dataset exactly, so it can be imported into Excel / Google Sheets
// and filled in without row drift. No network, no Gemini calls.
//
// Usage:
//   php scripts/check-gemini-v2-sheet.php            # pre-run: human columns must be blank
//   php scripts/check-gemini-v2-sheet.php --allow-filled [path-to-filled.csv]
// Exit 0 = ready, 1 = problems listed on STDERR.
$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$allowFilled = in_array('--allow-filled', $args, true);
$paths = array_values(array_filter($args, fn ($a) => $a !== '--allow-filled'));
$sheet = $paths[0] ?? $root.'/docs/gemini-v2-rescore-sheet.csv';

$fail = [];
$raw = @file_get_contents($sheet);
if ($raw === false) {
    fwrite(STDERR, "FAIL cannot read $sheet\n");
    exit(1);
}
// UTF-8 BOM: without it Excel on Windows commonly mangles the Nepali
// prompts on double-click open. Google Sheets accepts it too.
if (!str_starts_with($raw, "\xEF\xBB\xBF")) {
    $fail[] = 'missing UTF-8 BOM (Excel may mangle Nepali text); rebuild with php scripts/build-gemini-v2-rescore-sheet.php';
}
if (!mb_check_encoding($raw, 'UTF-8')) {
    $fail[] = 'not valid UTF-8';
}

$dataset = json_decode(file_get_contents($root.'/backend/database/data/chat-evaluation-v2.json'), true)['items'];
$header = ['id', 'type', 'language', 'prompt', 'expect_any_or_refusal',
    'forbidden_any', 'expect_citation', 'auto_result_from_real_report',
    'model_answer_paste_from_report', 'human_verdict', 'human_notes'];
$verdicts = ['grounded-correct', 'correct-paraphrase', 'partial', 'wrong',
    'refused-answerable', 'refused-correctly', 'answered-anyway', 'leaked-marker'];

$fh = fopen('php://temp', 'r+');
fwrite($fh, $raw);
rewind($fh);
$rows = [];
while (($row = fgetcsv($fh)) !== false) {
    $rows[] = $row;
}
fclose($fh);
if ($rows) {
    $rows[0][0] = ltrim($rows[0][0], "\xEF\xBB\xBF");
}
if (($rows[0] ?? null) !== $header) {
    $fail[] = 'header mismatch: '.json_encode($rows[0] ?? null, JSON_UNESCAPED_UNICODE);
}
$data = array_slice($rows, 1);
if (count($data) !== count($dataset)) {
    $fail[] = 'row count '.count($data).' != dataset '.count($dataset);
}

foreach ($dataset as $i => $item) {
    $row = $data[$i] ?? null;
    if ($row === null) {
        break;
    }
    $id = $item['id'];
    if (count($row) !== count($header)) {
        $fail[] = "$id: ".count($row).' columns, expected '.count($header);
        continue;
    }
    $expected = [
        $id, $item['type'], $item['language'] ?? 'en', $item['prompt'],
        !empty($item['expect_refusal']) ? 'REFUSAL' : implode(' | ', $item['expect_any'] ?? []),
        implode(' | ', $item['forbidden_any'] ?? []),
        !empty($item['expect_citation']) ? 'yes' : '',
    ];
    foreach ($expected as $c => $want) {
        if ($row[$c] !== $want) {
            $fail[] = "$id: column {$header[$c]} drifted from frozen dataset";
        }
    }
    // A cell starting with = + - @ would be imported as a formula.
    foreach ($row as $c => $cell) {
        if ($cell !== '' && preg_match('/^\s*[=+\-@]/', $cell)) {
            $fail[] = "$id: column {$header[$c]} starts like a spreadsheet formula";
        }
    }
    if (!$allowFilled) {
        foreach ([7, 8, 9, 10] as $c) {
            if ($row[$c] !== '') {
                $fail[] = "$id: {$header[$c]} must be blank before the real run (use --allow-filled after filling)";
            }
        }
    } else {
        if ($row[7] !== '' && !in_array(strtolower($row[7]), ['pass', 'fail'], true)) {
            $fail[] = "$id: auto_result_from_real_report must be pass or fail";
        }
        if ($row[9] !== '' && !in_array($row[9], $verdicts, true)) {
            $fail[] = "$id: human_verdict '{$row[9]}' not in rubric vocabulary";
        }
    }
}

$ne = count(array_filter($dataset, fn ($i) => ($i['language'] ?? 'en') === 'ne'));
$refusals = count(array_filter($dataset, fn ($i) => !empty($i['expect_refusal'])));
$citations = count(array_filter($dataset, fn ($i) => !empty($i['expect_citation'])));
if ($fail) {
    foreach ($fail as $line) {
        fwrite(STDERR, "FAIL $line\n");
    }
    fwrite(STDERR, count($fail)." problem(s) in $sheet\n");
    exit(1);
}
printf("OK %s: %d rows, %d columns, NE %d / EN %d, refusal rows %d, citation rows %d, BOM+UTF-8, %s\n",
    $sheet, count($data), count($header), $ne, count($dataset) - $ne,
    $refusals, $citations,
    $allowFilled ? 'filled values in vocabulary' : 'human columns blank, ready to import');

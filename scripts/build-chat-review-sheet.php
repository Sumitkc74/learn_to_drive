<?php
// Build a blind reviewer sheet (CSV) from an exported chat
// evaluation report, for independent human review of fresh answers.
//
// Fresh V2/V3 answers live only in the live Admin -> Chat
// Evaluation report (private disk), not in this repo, so there is
// nothing local to review until a report is exported. Export the
// finished report JSON from the live admin (or copy
// chat-evaluation/report-v2.json / report-v3.json from the private
// learning-content disk), then:
//
//   php scripts/build-chat-review-sheet.php <report.json> <sheet.csv>
//
// The sheet is blind: id/type/language/prompt/answer plus blank
// reviewer_verdict / language_ok / citation_ok / reviewer_notes
// columns. No automatic scores or expected keywords are included.
// Stub reports are refused (stub answers are harness text, not
// model output); --allow-stub exists only to test this builder.
// No network, no Gemini calls, no database.
$root = dirname(__DIR__);
require $root.'/backend/vendor/autoload.php';
// Load the evaluator from this tree directly, like the rescore
// script's offline use: only reviewerSheetCsv() is called, which
// needs no Laravel bootstrap.
require $root.'/backend/app/Services/ChatEvaluator.php';

$args = array_values(array_filter($argv, fn ($a) => $a !== '--allow-stub'));
$allowStub = in_array('--allow-stub', $argv, true);
if (count($args) !== 3) {
    fwrite(STDERR, "Usage: php scripts/build-chat-review-sheet.php <report.json> <sheet.csv> [--allow-stub]\n");
    exit(2);
}
[, $reportPath, $sheetPath] = $args;
$report = json_decode((string) @file_get_contents($reportPath), true);
if (!is_array($report)) {
    fwrite(STDERR, "Could not read a report JSON from $reportPath. Export a finished report from Admin -> Chat Evaluation first; fresh answers are not in this repo.\n");
    exit(1);
}
try {
    $csv = (new App\Services\ChatEvaluator())->reviewerSheetCsv($report, $allowStub);
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(1);
}
if (file_put_contents($sheetPath, $csv) === false) {
    fwrite(STDERR, "Could not write $sheetPath\n");
    exit(1);
}
echo 'Wrote '.count($report['rows'])." blind review rows to $sheetPath\n";

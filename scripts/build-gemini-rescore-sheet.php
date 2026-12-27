<?php
// Build the human rescore sheet for the recorded real Gemini run
// (37/40, gemini-3.5-flash-lite, finished 27 Dec 2026 08:53 Nepal
// time; previous runs 36/40, then 33/40). The sheet lists every frozen v1 prompt,
// the keyword the automatic scorer looked for, and the recorded
// automatic result, with blank columns for a human verdict.
//
// The raw model answers live in the Admin Chat Evaluation report on
// the deployed site (private learning-content disk), not in this
// repo, so the answer column is left blank to paste from that report.
// Do not rescore from memory.
//
// Usage: php scripts/build-gemini-rescore-sheet.php
$root = dirname(__DIR__);
$dataset = json_decode(file_get_contents($root.'/backend/database/data/chat-evaluation.json'), true)['items'];
$failed = ['bank-16', 'platform-2', 'platform-4']; // recorded hallucination flags
$fh = fopen($root.'/docs/gemini-rescore-sheet.csv', 'w');
fputcsv($fh, ['id','type','prompt','expect_any_or_refusal','auto_result_37_of_40_run','model_answer_paste_from_admin_report','human_verdict','human_notes']);
foreach ($dataset as $item) {
    fputcsv($fh, [
        $item['id'], $item['type'], $item['prompt'],
        !empty($item['expect_refusal']) ? 'REFUSAL' : implode(' | ', $item['expect_any'] ?? []),
        in_array($item['id'], $failed, true) ? 'fail (hallucination flag)' : 'pass',
        '', '', '',
    ]);
}
fclose($fh);
printf("rescore rows: %d (recorded fails: %s)\n", count($dataset), implode(', ', $failed));

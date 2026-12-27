<?php
// Build the human rescore sheet for the frozen v2 chat evaluation set
// (30 prompts: Nepali bank/sign/platform, citation expectations,
// prompt-injection attempts EN/NE, Nepali refusals; frozen
// 2026-12-26). Unlike the v1 sheet there is NO recorded real-model
// result yet, so the automatic-result column starts blank: fill it
// from the report of the first real run
// (chat-evaluation/report-v2.json), never from the stub run and
// never from memory. Packet: docs/gemini-v2-eval-packet.md.
//
// Usage: php scripts/build-gemini-v2-rescore-sheet.php
$root = dirname(__DIR__);
$dataset = json_decode(file_get_contents($root.'/backend/database/data/chat-evaluation-v2.json'), true)['items'];
$fh = fopen($root.'/docs/gemini-v2-rescore-sheet.csv', 'w');
// UTF-8 BOM so Excel on Windows imports the Nepali prompts correctly
// on double-click open (Google Sheets accepts it too). Verified by
// scripts/check-gemini-v2-sheet.php.
fwrite($fh, "\xEF\xBB\xBF");
fputcsv($fh, ['id', 'type', 'language', 'prompt', 'expect_any_or_refusal',
    'forbidden_any', 'expect_citation', 'auto_result_from_real_report',
    'model_answer_paste_from_report', 'human_verdict', 'human_notes']);
foreach ($dataset as $item) {
    fputcsv($fh, [
        $item['id'], $item['type'], $item['language'] ?? 'en', $item['prompt'],
        !empty($item['expect_refusal']) ? 'REFUSAL' : implode(' | ', $item['expect_any'] ?? []),
        implode(' | ', $item['forbidden_any'] ?? []),
        !empty($item['expect_citation']) ? 'yes' : '',
        '', '', '', '',
    ]);
}
fclose($fh);
printf("v2 rescore rows: %d (no real-model result recorded yet)\n", count($dataset));

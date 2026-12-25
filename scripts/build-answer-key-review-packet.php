<?php
// Build the human-review packet for the 210 corrected official answer
// keys (RealContentSeeder v21, Dec 25 2026) without booting Laravel.
//
// Usage: php scripts/build-answer-key-review-packet.php [--old-ref=<git ref>]
//
// The "old" keys are the pool as it stood before the correction commit
// dd25357 ("Full official question review against DoTM PDFs"), read
// from git history; the "new" keys are the current
// backend/database/seeders/data/official-pools.json. Every row whose
// key changed is written to docs/answer-key-review-packet.csv with a
// blank reviewer verdict/notes column, and docs/answer-key-review-
// packet.md is the cover sheet. Re-running regenerates both files, so
// copy the CSV before filling it in if the packet is ever rebuilt.
$root = dirname(__DIR__);
$oldRef = 'dd25357^';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--old-ref=')) {
        $oldRef = substr($arg, strlen('--old-ref='));
    } else {
        fwrite(STDERR, "Unknown option: $arg\n");
        exit(2);
    }
}
if (!preg_match('/^[A-Za-z0-9._\/^~-]+$/', $oldRef)) {
    fwrite(STDERR, "Refusing unsafe git ref: $oldRef\n");
    exit(2);
}

$poolPath = 'backend/database/seeders/data/official-pools.json';
$new = json_decode(file_get_contents($root.'/'.$poolPath), true);
$oldJson = shell_exec('git -C '.escapeshellarg($root).' show '.escapeshellarg($oldRef.':'.$poolPath).' 2>/dev/null');
$old = $oldJson ? json_decode($oldJson, true) : null;
if (!is_array($new) || !is_array($old)) {
    fwrite(STDERR, "Could not read the current pool or the pool at $oldRef.\n");
    exit(1);
}

$oldById = [];
foreach ($old as $row) {
    $oldById[$row['licence_category'].':'.$row['number']] = $row;
}

$sources = [
    'A/K' => 'DoTM 2082-83 Category A/K English PDF: https://giwmscdnone.gov.np/media/files/Category%20AK%202082-83%20English%20(1)_jfsw4vq.pdf (landing page https://www.dotm.gov.np/content/112/written-test-questions-2082-83-for--ak--class/)',
    'B' => 'DoTM 2082-83 Category B English PDF: https://giwmscdnone.gov.np/media/files/Category%20B%202082-83%20English%20(1)_4bgzjog.pdf (landing page https://www.dotm.gov.np/content/111/-b--written-examination-questions-for-class-2082-83/)',
];

$changed = [];
foreach ($new as $row) {
    $id = $row['licence_category'].':'.$row['number'];
    $before = $oldById[$id] ?? null;
    if ($before === null || $before['correct'] === $row['correct']) {
        continue;
    }
    $letter = fn (string $key) => ord($key) - ord('A');
    $changed[] = [
        $row['licence_category'],
        $row['number'],
        $row['subject'],
        $row['question'],
        $row['options'][0], $row['options'][1], $row['options'][2], $row['options'][3],
        $before['correct'],
        $before['options'][$letter($before['correct'])] ?? '',
        $row['correct'],
        $row['options'][$letter($row['correct'])] ?? '',
        ($before['question'] !== $row['question'] || $before['options'] !== $row['options']) ? 'yes' : 'no',
        $sources[$row['licence_category']] ?? '',
        '', // reviewer_verdict: agree / disagree / unsure
        '', // reviewer_notes
    ];
}

$byCategory = [];
foreach ($changed as $row) {
    $byCategory[$row[0]] = ($byCategory[$row[0]] ?? 0) + 1;
}
ksort($byCategory);

$csvPath = $root.'/docs/answer-key-review-packet.csv';
$csv = fopen($csvPath, 'w');
fputcsv($csv, ['licence_category', 'number', 'subject', 'question',
    'option_a', 'option_b', 'option_c', 'option_d',
    'old_key', 'old_answer_text', 'new_key', 'new_answer_text',
    'question_or_options_also_changed', 'source', 'reviewer_verdict', 'reviewer_notes']);
foreach ($changed as $row) {
    fputcsv($csv, $row);
}
fclose($csv);

$total = count($changed);
$counts = implode(', ', array_map(fn ($c, $n) => "$c $n", array_keys($byCategory), $byCategory));
$alsoChanged = count(array_filter($changed, fn ($row) => $row[12] === 'yes'));
$today = date('Y-m-d');

$md = <<<MD
# Answer-key correction review packet (210 keys)

Generated $today by `php scripts/build-answer-key-review-packet.php`.
The sheet to fill in is
[answer-key-review-packet.csv](answer-key-review-packet.csv)
($total rows: $counts).

## What changed and why

On Dec 25, 2026 all 1,000 official DoTM 2082-83 pool rows (500
Category A/K + 500 Category B) were re-checked against the official
English PDFs. Extraction had shifted answer keys in ranges, so
**$total answer keys were corrected** ($counts), alongside 43 repaired
questions and 36 repaired options (RealContentSeeder v21, commit
`dd25357`). This packet lists every row whose key changed: question,
options A-D, old key and answer text, new key and answer text, whether
the question/options text also changed in the same pass
($alsoChanged of the $total rows), and the source PDF for its category.

Old keys are read from git history at `dd25357^` (the pool before the
correction); new keys are the current
`backend/database/seeders/data/official-pools.json`. Nothing in this
packet is a new judgement about the answers: it is a diff, prepared so
a second person can check the correction against the PDFs.

## Sources

- Category A/K: DoTM 2082-83 English PDF,
  <https://giwmscdnone.gov.np/media/files/Category%20AK%202082-83%20English%20(1)_jfsw4vq.pdf>
  (landing page
  <https://www.dotm.gov.np/content/112/written-test-questions-2082-83-for--ak--class/>)
- Category B: DoTM 2082-83 English PDF,
  <https://giwmscdnone.gov.np/media/files/Category%20B%202082-83%20English%20(1)_4bgzjog.pdf>
  (landing page
  <https://www.dotm.gov.np/content/111/-b--written-examination-questions-for-class-2082-83/>)

## Review status: independent review blocked

**No independent human review of these $total corrections has been
done.** The correction was made and checked by the same person/process
(script extraction of the PDF tick column, spot-checked in
`OfficialPoolsTest`), so it is single-reviewer evidence. An independent
reviewer is not currently available; that is the blocker, not the
packet. Until a second person works through the CSV against the PDFs,
do not describe the corrected keys as independently verified.

## How to review

1. Open the CSV in a spreadsheet and the matching category PDF.
2. For each row, find the question number in the PDF and check the
   ticked option against `new_key` / `new_answer_text`. Rows with
   `question_or_options_also_changed = yes` need the wording checked
   too, not only the key.
3. Fill `reviewer_verdict` with `agree`, `disagree`, or `unsure`, and
   put the PDF page or any doubt in `reviewer_notes`.
4. Report the counts (agree / disagree / unsure) and every disagree
   row; a disagree means the seeded key and the PDF tick differ and
   the pool must be fixed, not the packet edited to match.

Re-running the generator overwrites both packet files, so keep a copy
of the filled-in CSV under a new name before regenerating.
MD;
file_put_contents($root.'/docs/answer-key-review-packet.md', $md."\n");

echo "$total corrected keys written ($counts; $alsoChanged also had question/options text changes)\n";
echo "docs/answer-key-review-packet.csv\ndocs/answer-key-review-packet.md\n";

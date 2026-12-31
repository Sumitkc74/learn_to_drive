<?php
namespace App\Services;

use App\Support\QuestionCompleteness;
use Database\Seeders\RealContentSeeder;

/**
 * Question-bank audit: which live rows are the seeded bank, which
 * are live-only (the ~60 rows present live but not in the seeders),
 * which seeded rows drifted (outdated), and which are duplicates.
 *
 * Identity is the stable bank key:
 *  - source-keyed rows (official pool): "src:{source}:{licence}:{number}"
 *    — stable across text edits, so an edited official row is
 *    detected as outdated rather than live-only;
 *  - everything else: "content:{sha256}" over the normalized
 *    question, the sorted normalized options and the normalized
 *    correct-option TEXT (not the letter, because the seeder shuffles
 *    option positions). Identical content therefore shares a key,
 *    which is exactly how duplicates surface.
 *
 * Read-only: the audit never edits, merges or deletes rows. The
 * live database is not reachable from tests/CI, so the comparison
 * core takes plain row arrays and is fixture-tested; the artisan
 * command feeds it the real tables when run on the deployment.
 */
class QuestionBankAudit
{
    /** Stable source-based identifier for one question row array. */
    public static function stableKey(array $row): string
    {
        $source = trim((string) ($row['source'] ?? ''));
        $number = $row['source_number'] ?? null;
        if ($source !== '' && $number !== null && $number !== '') {
            $licence = trim((string) ($row['licence_category'] ?? ''));
            return 'src:'.$source.($licence !== '' ? ':'.$licence : '').':'.(int) $number;
        }
        return 'content:'.self::contentHash($row);
    }

    /** Content fingerprint: question + option set + correct text. */
    public static function contentHash(array $row): string
    {
        $options = array_map(
            fn ($option) => QuestionCompleteness::normalize((string) $option),
            self::options($row)
        );
        sort($options);
        return hash('sha256', implode('|', [
            QuestionCompleteness::normalize((string) ($row['question'] ?? '')),
            implode(',', $options),
            QuestionCompleteness::normalize(self::correctText($row)),
        ]));
    }

    /**
     * @param  array<int,array>  $liveRows  DB rows (id, question, option1-4,
     *   correctOption, status, source, licence_category, source_number, bank_key)
     * @param  array<int,array>  $seededRows  manifest rows (question, options,
     *   correct, source, licence_category, source_number)
     */
    public function audit(array $liveRows, array $seededRows): array
    {
        $seededByKey = [];
        $seededByContent = [];
        foreach ($seededRows as $row) {
            $seededByKey[self::stableKey($row)] = $row;
            $seededByContent[self::contentHash($row)] = $row;
        }

        $liveOnly = $outdated = $matched = $staleKeys = [];
        $missingKeys = 0;
        $byKey = $byContent = [];
        $liveKeys = $liveContents = [];
        foreach ($liveRows as $row) {
            $key = self::stableKey($row);
            $content = self::contentHash($row);
            $liveKeys[$key] = true;
            $liveContents[$content] = true;
            $byKey[$key][] = $row['id'] ?? null;
            $byContent[$content][] = $row['id'] ?? null;
            if (array_key_exists('bank_key', $row)) {
                if (empty($row['bank_key'])) $missingKeys++;
                elseif ($row['bank_key'] !== $key) {
                    $staleKeys[] = ['id' => $row['id'] ?? null, 'stored' => $row['bank_key'], 'computed' => $key];
                }
            }
            $seeded = $seededByKey[$key] ?? null;
            if ($seeded !== null) {
                if (self::contentHash($seeded) === $content) {
                    $matched[] = $row['id'] ?? null;
                } else {
                    $outdated[] = ['id' => $row['id'] ?? null, 'bank_key' => $key,
                        'status' => $row['status'] ?? null,
                        'fields' => $this->differingFields($row, $seeded),
                        'question' => mb_substr(trim((string) ($row['question'] ?? '')), 0, 120)];
                }
            } elseif (isset($seededByContent[$content])) {
                // Same content as a seeded row under a different/no
                // source key: it is the seeded question, just not
                // source-keyed (e.g. authored rows).
                $matched[] = $row['id'] ?? null;
            } else {
                $liveOnly[] = ['id' => $row['id'] ?? null, 'bank_key' => $key,
                    'status' => $row['status'] ?? null, 'source' => $row['source'] ?? null,
                    'question' => mb_substr(trim((string) ($row['question'] ?? '')), 0, 120)];
            }
        }

        $seededMissing = [];
        foreach ($seededRows as $row) {
            if (!isset($liveKeys[self::stableKey($row)])
                && !isset($liveContents[self::contentHash($row)])) {
                $seededMissing[] = ['bank_key' => self::stableKey($row),
                    'question' => mb_substr(trim((string) ($row['question'] ?? '')), 0, 120)];
            }
        }

        $duplicates = fn (array $groups) => collect($groups)
            ->filter(fn ($ids) => count($ids) > 1)
            ->map(fn ($ids, $key) => ['key' => $key, 'ids' => array_values($ids), 'count' => count($ids)])
            ->values()->all();

        return [
            'counts' => [
                'live' => count($liveRows),
                'seeded' => count($seededRows),
                'matched' => count($matched),
                'live_only' => count($liveOnly),
                'outdated' => count($outdated),
                'seeded_missing' => count($seededMissing),
                'duplicate_key_groups' => count($duplicates($byKey)),
                'duplicate_content_groups' => count($duplicates($byContent)),
                'missing_bank_key' => $missingKeys,
                'stale_bank_key' => count($staleKeys),
            ],
            'live_only' => $liveOnly,
            'outdated' => $outdated,
            'seeded_missing' => $seededMissing,
            'duplicate_keys' => $duplicates($byKey),
            'duplicate_content' => $duplicates($byContent),
            'stale_bank_keys' => $staleKeys,
        ];
    }

    /**
     * The seeded bank as manifest rows: the 1,000 official-pool rows
     * (cleaned exactly as the seeder cleans them) plus the authored
     * English/Nepali/sign rows from RealContentSeeder.
     */
    public function seededManifest(): array
    {
        $rows = [];
        $path = database_path('seeders/data/official-pools.json');
        $official = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
        foreach (is_array($official) ? $official : [] as $row) {
            $number = (int) ($row['number'] ?? 0);
            $rows[] = [
                'question' => RealContentSeeder::cleanOfficialText((string) ($row['question'] ?? ''), $number),
                'options' => array_map(
                    fn ($option) => RealContentSeeder::cleanOfficialText((string) $option, $number),
                    $row['options'] ?? []
                ),
                'correct' => $row['correct'] ?? null,
                'source' => 'dotm-2082-83',
                'licence_category' => $row['licence_category'] ?? null,
                'source_number' => $number,
            ];
        }
        foreach ((new RealContentSeeder)->authoredQuestionRows() as $row) {
            $rows[] = $row + ['source' => null, 'licence_category' => null, 'source_number' => null];
        }
        return $rows;
    }

    private function differingFields(array $live, array $seeded): array
    {
        $fields = [];
        if (QuestionCompleteness::normalize($live['question'] ?? '')
            !== QuestionCompleteness::normalize($seeded['question'] ?? '')) {
            $fields[] = 'question';
        }
        $liveOptions = array_map(fn ($o) => QuestionCompleteness::normalize((string) $o), self::options($live));
        $seededOptions = array_map(fn ($o) => QuestionCompleteness::normalize((string) $o), self::options($seeded));
        sort($liveOptions);
        sort($seededOptions);
        if ($liveOptions !== $seededOptions) $fields[] = 'options';
        if (QuestionCompleteness::normalize(self::correctText($live))
            !== QuestionCompleteness::normalize(self::correctText($seeded))) {
            $fields[] = 'correct_answer';
        }
        return $fields;
    }

    private static function options(array $row): array
    {
        if (isset($row['options']) && is_array($row['options'])) {
            return array_values($row['options']);
        }
        return [$row['option1'] ?? '', $row['option2'] ?? '', $row['option3'] ?? '', $row['option4'] ?? ''];
    }

    private static function correctText(array $row): string
    {
        $letter = strtoupper((string) ($row['correctOption'] ?? $row['correct'] ?? ''));
        $index = array_search($letter, ['A', 'B', 'C', 'D'], true);
        return $index === false ? '' : (string) (self::options($row)[$index] ?? '');
    }
}

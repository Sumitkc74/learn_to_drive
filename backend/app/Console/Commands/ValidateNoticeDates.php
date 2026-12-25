<?php

namespace App\Console\Commands;

use App\Models\Notice;
use Illuminate\Console\Command;

/**
 * Read-only notice date validation. Nothing is written and no date
 * is ever invented or backfilled: a missing original publication
 * date stays missing until a human records the real one from the
 * source. The exit code is the contract (0 = no errors, 1 = errors
 * found, or warnings too under --strict), mirroring
 * questions:validate.
 *
 * Errors are dates that cannot be true: an original publication or
 * import-fetch date in the future, an original date after the day
 * it was fetched, an expiry at or before publication, an imported
 * notice whose import row is gone, or a row created in the future.
 * Warnings need a human look but can be legitimate: a published
 * notice with no publish date (visible immediately, date unknown),
 * a future publish date (scheduled, not yet visible), an expired
 * published notice, an imported notice with no recorded original
 * date, or a publish date earlier than the original date.
 *
 * A one-day grace covers date-only source dates recorded at
 * midnight in another timezone. Soft-deleted notices are skipped:
 * learners cannot see them.
 */
class ValidateNoticeDates extends Command
{
    protected $signature = 'notices:validate-dates
        {--json : Output the full report as JSON}
        {--strict : Fail on warnings as well as errors}
        {--limit=20 : Maximum rows listed per section in text output (0 = all)}';

    protected $description = 'Read-only validation of notice dates: future, missing or inconsistent publish/original/import/expiry dates (never writes or invents dates)';

    public function handle(): int
    {
        $now = now();
        $notices = Notice::with('governmentImport')->orderBy('id')->get();

        $issues = [];
        $add = function (string $severity, string $type, Notice $notice, string $detail) use (&$issues) {
            $issues[] = [
                'severity' => $severity, 'type' => $type, 'id' => $notice->id,
                'status' => $notice->status, 'detail' => $detail,
                'title' => mb_substr(trim((string) $notice->title), 0, 120),
            ];
        };

        foreach ($notices as $notice) {
            if ($notice->created_at?->gt($now->copy()->addDay())) {
                $add('error', 'future_created_date', $notice,
                    'created_at '.$notice->created_at->toIso8601String().' is in the future');
            }

            if ($notice->status === 'Published' && ! $notice->publish_at) {
                $add('warning', 'missing_publish_date', $notice,
                    'published with no publish_at: visible immediately and its date is unknown; record the real date, do not guess one');
            }
            if ($notice->publish_at?->gt($now)) {
                $add('warning', 'future_publish_date', $notice,
                    'publish_at '.$notice->publish_at->toIso8601String().' is in the future (scheduled, not yet visible to learners)');
            }
            if ($notice->expires_at && $notice->publish_at && $notice->expires_at->lte($notice->publish_at)) {
                $add('error', 'expiry_not_after_publish', $notice,
                    'expires_at '.$notice->expires_at->toIso8601String().' is not after publish_at '.$notice->publish_at->toIso8601String());
            } elseif ($notice->status === 'Published' && $notice->expires_at?->lte($now)) {
                $add('warning', 'expired_published', $notice,
                    'published but expires_at '.$notice->expires_at->toIso8601String().' has passed, so learners no longer see it');
            }

            if ($notice->government_notice_import_id !== null) {
                $import = $notice->governmentImport;
                if (! $import) {
                    $add('error', 'missing_import_record', $notice,
                        'government_notice_import_id '.$notice->government_notice_import_id.' has no import row, so its original/import dates cannot be shown');
                } else {
                    if (! $import->source_published_at) {
                        $add('warning', 'missing_original_date', $notice,
                            'imported notice has no recorded original publication date; record it from the source, do not guess one');
                    } elseif ($import->source_published_at->gt($now->copy()->addDay())) {
                        $add('error', 'future_original_date', $notice,
                            'original publication date '.$import->source_published_at->toIso8601String().' is in the future');
                    }
                    if ($import->fetched_at?->gt($now->copy()->addDay())) {
                        $add('error', 'future_import_date', $notice,
                            'import fetched_at '.$import->fetched_at->toIso8601String().' is in the future');
                    }
                    if ($import->source_published_at && $import->fetched_at
                        && $import->source_published_at->gt($import->fetched_at->copy()->addDay())) {
                        $add('error', 'original_after_import', $notice,
                            'original publication date '.$import->source_published_at->toIso8601String()
                            .' is after it was fetched on '.$import->fetched_at->toIso8601String());
                    }
                    if ($import->source_published_at && $notice->publish_at
                        && $notice->publish_at->lt($import->source_published_at->copy()->subDay())) {
                        $add('warning', 'publish_before_original', $notice,
                            'publish_at '.$notice->publish_at->toIso8601String()
                            .' is earlier than the original publication date '.$import->source_published_at->toIso8601String());
                    }
                }
            }
        }

        $errors = array_values(array_filter($issues, fn ($i) => $i['severity'] === 'error'));
        $warnings = array_values(array_filter($issues, fn ($i) => $i['severity'] === 'warning'));
        $failed = $errors !== [] || ($this->option('strict') && $warnings !== []);

        if ($this->option('json')) {
            $this->line(json_encode([
                'checked' => $notices->count(),
                'errors' => $errors, 'warnings' => $warnings,
                'ok' => ! $failed,
            ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        } else {
            $limit = (int) $this->option('limit');
            foreach (['error' => $errors, 'warning' => $warnings] as $level => $rows) {
                $byType = [];
                foreach ($rows as $row) {
                    $byType[$row['type']] = ($byType[$row['type']] ?? 0) + 1;
                }
                $summary = collect($byType)->map(fn ($n, $type) => "{$type}: {$n}")->implode(', ');
                $this->line(strtoupper($level).'S: '.count($rows).($summary ? " ({$summary})" : ''));
                foreach ($limit > 0 ? array_slice($rows, 0, $limit) : $rows as $row) {
                    $this->line("  [{$row['type']}] #{$row['id']} ({$row['status']}) {$row['detail']} — {$row['title']}");
                }
                if ($limit > 0 && count($rows) > $limit) {
                    $this->line('  … and '.(count($rows) - $limit).' more (use --limit=0 or --json for all)');
                }
            }
            $this->line('Checked '.$notices->count().' notices. No dates were changed or invented.');
            $this->line($failed ? 'Notice date validation FAILED.' : 'Notice date validation passed.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}

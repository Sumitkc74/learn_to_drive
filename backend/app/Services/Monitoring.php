<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Structured monitoring logs (Slice A, item 17).
 *
 * Three dedicated JSON log channels, separate from the general
 * laravel.log so each can be tailed/alerted on its own:
 * - `errors`   — unhandled/reported exceptions (see Exceptions\Handler)
 * - `jobs`     — queue job failures (see AppServiceProvider JobFailed)
 * - `external` — failures talking to outside services (payment
 *                gateways, Gemini, mail, storage, source sites)
 *
 * Context is sanitized before writing: credential-shaped keys are
 * dropped, messages are truncated, and no request payloads, headers,
 * or secrets are ever logged. The admin health page reads these files
 * back; it shows booleans for configuration, never values.
 */
class Monitoring
{
    /** @var array<string, array> per-request memo (health reads channels twice) */
    private array $recentCache = [];

    private const SECRET_KEY_PATTERN = '/pass(word)?|token|secret|api[_-]?key|authorization|cookie|credential|private[_-]?key/i';

    public function error(Throwable $e, array $context = []): void
    {
        $this->write('errors', 'error', 'exception', $context + [
            'exception' => $e::class,
            'message' => $e->getMessage(),
            'file' => basename($e->getFile()).':'.$e->getLine(),
        ]);
    }

    public function jobFailed(string $job, ?string $connection, ?string $queue, Throwable $e): void
    {
        $this->write('jobs', 'error', 'job_failed', [
            'job' => $job,
            'connection' => $connection,
            'queue' => $queue,
            'exception' => $e::class,
            'message' => $e->getMessage(),
        ]);
    }

    /**
     * @param  string  $service  e.g. khalti, esewa, gemini, mail, storage
     * @param  string  $operation  e.g. checkout, verify, chat
     */
    public function externalFailure(string $service, string $operation, Throwable|string $failure, array $context = []): void
    {
        $this->write('external', 'error', 'external_failure', $context + [
            'service' => $service,
            'operation' => $operation,
            'exception' => $failure instanceof Throwable ? $failure::class : null,
            'message' => $failure instanceof Throwable ? $failure->getMessage() : $failure,
        ]);
    }

    private function write(string $channel, string $level, string $event, array $context): void
    {
        try {
            Log::channel($channel)->log($level, $event, $this->sanitize($context));
        } catch (Throwable) {
            // Monitoring must never break the request it observes.
        }
    }

    public function sanitize(array $context): array
    {
        $clean = [];
        foreach ($context as $key => $value) {
            if (preg_match(self::SECRET_KEY_PATTERN, (string) $key)) {
                continue;
            }
            if (is_array($value)) {
                $clean[$key] = $this->sanitize($value);
            } elseif (is_string($value)) {
                // Messages can embed emails/keys/tokens; scrub before
                // they reach the log file or the admin health page.
                $clean[$key] = mb_substr((string) \App\Support\AiFailureReason::scrub($value), 0, 500);
            } elseif (is_scalar($value) || $value === null) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    /**
     * Last $limit JSON entries from a monitoring channel file, newest
     * first. Non-JSON lines are skipped; a missing file reads as empty.
     *
     * @return list<array{datetime:?string,level:?string,message:?string,context:array}>
     */
    public function recent(string $channel, int $limit = 20): array
    {
        return $this->recentCache["$channel:$limit"] ??= $this->readRecent($channel, $limit);
    }

    private function readRecent(string $channel, int $limit = 20): array
    {
        $path = config("logging.channels.{$channel}.path");
        if (! is_string($path) || ! is_file($path) || ! is_readable($path)) {
            return [];
        }
        // Daily channels write to name-YYYY-MM-DD.log next to the base
        // path; read today's and yesterday's so the page is not empty
        // just after midnight.
        $files = [$path];
        if ((config("logging.channels.{$channel}.driver")) === 'daily') {
            $base = preg_replace('/\.log$/', '', $path);
            $files = [$base.'-'.now()->format('Y-m-d').'.log', $base.'-'.now()->subDay()->format('Y-m-d').'.log', $path];
        }
        $entries = [];
        foreach ($files as $file) {
            if (! is_file($file) || ! is_readable($file)) {
                continue;
            }
            foreach (self::tailLines($file, 200) as $line) {
                $decoded = json_decode($line, true);
                if (! is_array($decoded) || ! isset($decoded['message'])) {
                    continue;
                }
                $entries[] = [
                    'datetime' => $decoded['datetime'] ?? null,
                    'level' => $decoded['level_name'] ?? ($decoded['level'] ?? null),
                    'message' => is_string($decoded['message']) ? mb_substr($decoded['message'], 0, 200) : null,
                    'context' => $this->sanitize(is_array($decoded['context'] ?? null) ? $decoded['context'] : []),
                ];
            }
        }
        usort($entries, fn ($a, $b) => strcmp((string) $b['datetime'], (string) $a['datetime']));

        return array_slice($entries, 0, $limit);
    }
    /** Last $max lines without loading the whole log into memory. */
    private static function tailLines(string $file, int $max): array
    {
        $handle = @fopen($file, 'rb');
        if ($handle === false) return [];
        $size = filesize($file) ?: 0;
        $chunk = 65536;
        $data = '';
        $pos = $size;
        while ($pos > 0 && substr_count($data, "\n") <= $max) {
            $read = min($chunk, $pos);
            $pos -= $read;
            fseek($handle, $pos);
            $data = fread($handle, $read).$data;
        }
        fclose($handle);
        $lines = array_values(array_filter(explode("\n", $data), fn ($l) => trim($l) !== ''));

        return array_slice($lines, -$max);
    }
}

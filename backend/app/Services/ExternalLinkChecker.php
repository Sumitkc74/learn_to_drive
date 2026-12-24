<?php

namespace App\Services;

use App\Models\Notice;
use App\Models\Tutorial;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Checks the external links learners can click: tutorial videos and
 * notice source links. Three outcomes per link:
 *
 * - ok: the target answered 2xx/3xx (or YouTube's oEmbed answered 200).
 * - dead: the target answered 4xx/5xx, or YouTube says the video is
 *   unavailable (oEmbed 401/403/404). These are flagged for the admin.
 * - unknown: the site could not be reached at all (timeout, DNS, TLS).
 *   Not flagged as dead — a flaky network must not condemn a link —
 *   but listed separately so the next run can confirm it.
 *
 * No API key is needed: YouTube's oEmbed endpoint answers 200 for a
 * playable video and 401/404 for a private or deleted one.
 */
class ExternalLinkChecker
{
    public const USER_AGENT = 'LearnToDrive-LinkCheck/1.0';

    /**
     * @return array{checked_at: string, checked: int, dead: array<int, array{type: string, id: int, title: string, url: string, status: string, detail: string}>, unknown: array<int, array{type: string, id: int, title: string, url: string, status: string, detail: string}>}
     */
    public function checkAll(): array
    {
        $dead = [];
        $unknown = [];
        $checked = 0;

        foreach (Tutorial::whereNotNull('videoLink')->where('videoLink', '!=', '')->orderBy('id')->get() as $tutorial) {
            $checked++;
            $this->collect($this->checkTutorial($tutorial), $dead, $unknown);
        }

        foreach (Notice::visibleToLearners()
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereNotNull('link')->where('link', '!=', ''))
                ->orWhere(fn ($w) => $w->whereNotNull('source_url')->where('source_url', '!=', '')))
            ->orderBy('id')->get() as $notice) {
            $checked++;
            $result = $this->checkNotice($notice);
            // Mark the notice itself, not just the admin report, so
            // the learner page can warn about a dead source link.
            // 'unknown' (unreachable) never marks a link broken.
            if (\Illuminate\Support\Facades\Schema::hasColumn('notices', 'link_status')) {
                $notice->forceFill([
                    'link_status' => $result['status'],
                    'link_checked_at' => now(),
                ])->saveQuietly();
            }
            $this->collect($result, $dead, $unknown);
        }

        return [
            'checked_at' => now()->toIso8601String(),
            'checked' => $checked,
            'dead' => $dead,
            'unknown' => $unknown,
        ];
    }

    /** @return array{type: string, id: int, title: string, url: string, status: string, detail: string} */
    public function checkTutorial(Tutorial $tutorial): array
    {
        $url = (string) $tutorial->videoLink;
        $base = ['type' => 'tutorial', 'id' => $tutorial->id, 'title' => $tutorial->title, 'url' => $url];

        if (Tutorial::youTubeVideoId($url) !== null) {
            try {
                $response = Http::connectTimeout(10)->timeout(15)
                    ->withHeaders(['User-Agent' => self::USER_AGENT])
                    ->get('https://www.youtube.com/oembed', ['url' => $url, 'format' => 'json']);
            } catch (ConnectionException) {
                return $base + ['status' => 'unknown', 'detail' => 'Could not reach YouTube.'];
            }

            if ($response->ok()) {
                return $base + ['status' => 'ok', 'detail' => 'HTTP 200'];
            }

            if (in_array($response->status(), [401, 403, 404], true)) {
                return $base + ['status' => 'dead', 'detail' => 'YouTube says this video is unavailable (HTTP '.$response->status().').'];
            }

            return $base + ['status' => 'unknown', 'detail' => 'YouTube answered HTTP '.$response->status().'.'];
        }

        return $this->checkUrl($base, $url);
    }

    /** @return array{type: string, id: int, title: string, url: string, status: string, detail: string} */
    public function checkNotice(Notice $notice): array
    {
        // The link learners actually click: 'link' first, then the
        // imported source_url (same order as the notice page).
        $url = (string) ($notice->link ?: $notice->source_url);

        return $this->checkUrl(
            ['type' => 'notice', 'id' => $notice->id, 'title' => $notice->title, 'url' => $url],
            $url
        );
    }

    /** @return array{type: string, id: int, title: string, url: string, status: string, detail: string} */
    private function checkUrl(array $base, string $url): array
    {
        try {
            $response = Http::connectTimeout(10)->timeout(15)
                ->withHeaders(['User-Agent' => self::USER_AGENT])
                ->head($url);

            // Some servers refuse HEAD: retry with a light GET.
            if (in_array($response->status(), [405, 501], true)) {
                $response = Http::connectTimeout(10)->timeout(15)
                    ->withHeaders(['User-Agent' => self::USER_AGENT])
                    ->get($url);
            }
        } catch (ConnectionException) {
            return $base + ['status' => 'unknown', 'detail' => 'Could not reach the site.'];
        }

        $status = $response->status();

        if ($status >= 200 && $status < 400) {
            return $base + ['status' => 'ok', 'detail' => 'HTTP '.$status];
        }

        if ($status >= 400) {
            return $base + ['status' => 'dead', 'detail' => 'HTTP '.$status];
        }

        return $base + ['status' => 'unknown', 'detail' => 'HTTP '.$status];
    }

    /** @param array<int, array{type: string, id: int, title: string, url: string, status: string, detail: string}> $dead @param array<int, array{type: string, id: int, title: string, url: string, status: string, detail: string}> $unknown */
    private function collect(array $result, array &$dead, array &$unknown): void
    {
        if ($result['status'] === 'dead') {
            $dead[] = $result;
        } elseif ($result['status'] === 'unknown') {
            $unknown[] = $result;
        }
    }
}

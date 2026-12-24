<?php

namespace App\Services;

use App\Models\GovernmentNoticeImport;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class DotmNoticeImporter
{
    private const SOURCE_NAME = 'Department of Transport Management, Nepal';
    private const ALLOWED_HOSTS = ['dotm.gov.np', 'www.dotm.gov.np'];
    private const INCLUDE = ['चालक', 'अनुमतिपत्र', 'अनुमति पत्र', 'लाइसेन्स', 'लाईसेन्स', 'लिखित परीक्षा', 'प्रयोगात्मक', 'trial', 'driving license'];
    private const EXCLUDE = ['नामावली', 'नतिजा', 'परीक्षाफल'];

    public function fetch(): array
    {
        if (!app(ScrapingSourceSettings::class)->enabled('government-notices')) return ['found'=>0,'created'=>0,'duplicates'=>0];
        return app(ContentSourceHistory::class)->run('government-notices', fn()=> $this->collect());
    }

    /**
     * Homepage first, then each configured listing page (paginated).
     * Every source is attempted even if an earlier one failed, so one
     * dead listing cannot block the rest; failures are collected and
     * thrown at the end so the run is recorded as Failed with the real
     * error instead of silently skipping the page.
     */
    private function collect(): array
    {
        $failures = [];
        $totals = ['found' => 0, 'created' => 0, 'duplicates' => 0];

        $this->addTotals($totals, $this->collectFromPages(config('services.dotm.notices_url', 'https://dotm.gov.np/'), 1, $failures));
        foreach ($this->listingUrls() as $listingUrl) {
            $this->addTotals($totals, $this->collectFromPages($listingUrl, $this->listingMaxPages(), $failures));
        }

        if ($failures !== []) {
            throw new RuntimeException('Official notice check failed for: '.implode('; ', $failures));
        }

        return $totals;
    }

    /**
     * Fetch one source: page 1, then ?page=2, ?page=3, ... up to
     * $maxPages. Every page is fetched even when the previous one
     * yielded nothing new — a notice that rotated off the homepage
     * sits on a later page of its listing while the first page is
     * already fully known, so stopping at "nothing new" would miss
     * exactly the notices this exists to find. A 404 on a follow-up
     * page just means the listing has no more pages.
     */
    private function collectFromPages(string $sourceUrl, int $maxPages, array &$failures): array
    {
        $totals = ['found' => 0, 'created' => 0, 'duplicates' => 0];

        try {
            $this->validateSourceUrl($sourceUrl);
        } catch (\Throwable $exception) {
            $failures[] = $sourceUrl.' ('.$exception->getMessage().')';

            return $totals;
        }

        for ($page = 1; $page <= $maxPages; $page++) {
            $pageUrl = $page === 1 ? $sourceUrl : $this->pageUrl($sourceUrl, $page);
            try {
                $html = $this->fetchHtml($pageUrl);
            } catch (RequestException $exception) {
                if ($page > 1 && $exception->response && $exception->response->status() === 404) {
                    break;
                }
                $failures[] = $pageUrl.' ('.$exception->getMessage().')';
                break;
            } catch (\Throwable $exception) {
                $failures[] = $pageUrl.' ('.$exception->getMessage().')';
                break;
            }
            $this->addTotals($totals, $this->storeLinks($this->extractLinks($html, $pageUrl)));
        }

        return $totals;
    }

    private function validateSourceUrl(string $sourceUrl): void
    {
        $host = strtolower((string) parse_url($sourceUrl, PHP_URL_HOST));
        if (parse_url($sourceUrl, PHP_URL_USER)!==null || parse_url($sourceUrl, PHP_URL_PASS)!==null || !in_array(parse_url($sourceUrl, PHP_URL_PORT),[null,443],true) || parse_url($sourceUrl, PHP_URL_SCHEME) !== 'https' || !in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new RuntimeException('The configured DoTM source is not on the official allowlist.');
        }
    }

    private function fetchHtml(string $sourceUrl): string
    {
        $response = app(RedirectFollowingRequest::class)->get(
            $sourceUrl,
            fn ($url) => $this->allowedRedirect($url),
            fn ($url) => Http::withOptions([
                'allow_redirects' => false, 'stream' => true,
                'verify' => config('official-content.ca_bundle') ?: true,
            ])->timeout(20)->retry(2, 1000)->withHeaders([
                'User-Agent' => 'LearnToDrive-OfficialNoticeChecker/1.0 (public notice check)',
                'Accept' => 'text/html,application/xhtml+xml',
            ])->get($url)
        )->throw();

        $stream=$response->toPsrResponse()->getBody();
        $html='';
        try {
            if(!$response->successful())throw new RuntimeException('Official source returned HTTP '.$response->status().' without a usable redirect.');
            while(!$stream->eof()){
                $html.=$stream->read(65536);
                if(strlen($html)>2*1024*1024)throw new RuntimeException('Official source exceeds the 2 MB limit.');
            }
        } finally { $stream->close(); }

        return $html;
    }

    private function storeLinks(array $links): array
    {
        $created = 0;
        foreach ($links as $link) {
            $hash = hash('sha256', $link['url'].'|'.$link['title']);
            $existing = GovernmentNoticeImport::where('source_url', $link['url'])->orWhere('content_hash', $hash)->first();
            if ($existing) {
                // Backfill: a known import that predates date capture
                // gains its original publication date, and so does its
                // notice when publish_at was never set from source.
                if (! $existing->source_published_at && ! empty($link['published_at'])) {
                    $existing->forceFill(['source_published_at' => $link['published_at']])->save();
                    $existing->notice()->whereNull('publish_at')
                        ->update(['publish_at' => $link['published_at']]);
                }
                continue;
            }
            GovernmentNoticeImport::create(['source_name' => self::SOURCE_NAME, 'source_url' => $link['url'], 'source_domain' => parse_url($link['url'], PHP_URL_HOST), 'title' => $link['title'], 'content_hash' => $hash, 'status' => 'Pending', 'fetched_at' => now(), 'source_published_at' => $link['published_at'] ?? null]);
            $created++;
        }

        return ['found' => count($links), 'created' => $created, 'duplicates' => count($links) - $created];
    }

    private function pageUrl(string $sourceUrl, int $page): string
    {
        return $sourceUrl.(str_contains($sourceUrl, '?') ? '&' : '?').'page='.$page;
    }

    private function listingUrls(): array
    {
        $urls = config('services.dotm.listing_urls', []);

        return is_array($urls) ? array_values(array_filter(array_map('trim', $urls))) : [];
    }

    private function listingMaxPages(): int
    {
        return max(1, (int) config('services.dotm.listing_max_pages', 3));
    }

    private function addTotals(array &$totals, array $pageTotals): void
    {
        $totals['found'] += $pageTotals['found'];
        $totals['created'] += $pageTotals['created'];
        $totals['duplicates'] += $pageTotals['duplicates'];
    }

    /** Same host/scheme/port checks as the initial source validation, applied to every redirect hop. */
    private function allowedRedirect(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https'
            && in_array(strtolower((string) ($parts['host'] ?? '')), self::ALLOWED_HOSTS, true)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && (! isset($parts['port']) || $parts['port'] === 443);
    }

    public function extractLinks(string $html, string $baseUrl): array
    {
        $document = new DOMDocument();
        $previousErrorMode = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previousErrorMode);
        $xpath = new DOMXPath($document);
        $results = [];

        foreach ($xpath->query('//a[@href]') as $anchor) {
            $title = trim(preg_replace('/\s+/u', ' ', $anchor->textContent));
            if (!$this->isRelevant($title)) continue;
            $url = $this->absoluteUrl($anchor->getAttribute('href'), $baseUrl);
            if (!$url || !$this->isAllowedUrl($url)) continue;
            $results[$url] = ['title' => mb_substr($title, 0, 500), 'url' => $url,
                'published_at' => $this->nearbyDate($anchor, $xpath)];
        }

        return array_values($results);
    }

    private function isRelevant(string $title): bool
    {
        $lower = mb_strtolower($title);
        if ($title === '' || collect(self::EXCLUDE)->contains(fn ($word) => str_contains($lower, mb_strtolower($word)))) return false;
        return collect(self::INCLUDE)->contains(fn ($word) => str_contains($lower, mb_strtolower($word)));
    }

    private function absoluteUrl(string $href, string $baseUrl): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'javascript:')) return null;
        if (str_starts_with($href, '//')) return 'https:'.$href;
        if (filter_var($href, FILTER_VALIDATE_URL)) return $href;
        $parts = parse_url($baseUrl);
        if (!isset($parts['scheme'], $parts['host'])) return null;
        return $parts['scheme'].'://'.$parts['host'].'/'.ltrim($href, '/');
    }

    private function isAllowedUrl(string $url): bool
    {
        return parse_url($url, PHP_URL_SCHEME) === 'https' && in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), self::ALLOWED_HOSTS, true);
    }

    /** Original publication date shown beside a listing link, if any. */
    private function nearbyDate(\DOMNode $anchor, DOMXPath $xpath): ?\Carbon\Carbon
    {
        $node = $anchor;
        for ($depth = 0; $depth < 4 && $node; $depth++) {
            foreach ($xpath->query('.//time[@datetime]', $node) ?: [] as $time) {
                $date = $this->parseSourceDate($time->getAttribute('datetime'));
                if ($date) return $date;
            }
            $date = $this->parseSourceDate($node->textContent ?? '');
            if ($date) return $date;
            $node = $node->parentNode;
        }
        return null;
    }

    /**
     * Parse a source date: ISO/Gregorian formats and Nepali BS dates
     * (Devanagari digits, e.g. २०८२-०९-०८) converted to AD. Returns
     * null when nothing date-like is present; never guesses.
     */
    public function parseSourceDate(string $text): ?\Carbon\Carbon
    {
        $text = strtr($text, ['०'=>'0','१'=>'1','२'=>'2','३'=>'3','४'=>'4','५'=>'5','६'=>'6','७'=>'7','८'=>'8','९'=>'9']);
        if (preg_match('/\b(20\d\d)-(\d{1,2})-(\d{1,2})\b/', $text, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            if ($y >= 2070) return $this->bsToAd($y, $mo, $d); // BS year
            return $this->safeDate($y, $mo, $d);
        }
        if (preg_match('/\b(\d{1,2})[\/.](\d{1,2})[\/.](20\d\d)\b/', $text, $m)) {
            return (int) $m[3] >= 2070
                ? $this->bsToAd((int) $m[3], (int) $m[2], (int) $m[1])
                : $this->safeDate((int) $m[3], (int) $m[2], (int) $m[1]);
        }
        if (preg_match('/\b(\d{1,2})\s+(Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]*\s+(20\d\d)\b/i', $text, $m)) {
            $months = ['jan'=>1,'feb'=>2,'mar'=>3,'apr'=>4,'may'=>5,'jun'=>6,'jul'=>7,'aug'=>8,'sep'=>9,'oct'=>10,'nov'=>11,'dec'=>12];
            return $this->safeDate((int) $m[3], $months[strtolower($m[2])], (int) $m[1]);
        }
        return null;
    }

    private function safeDate(int $y, int $mo, int $d): ?\Carbon\Carbon
    {
        if ($mo < 1 || $mo > 12 || $d < 1 || $d > 31) return null;
        try {
            return \Carbon\Carbon::create($y, $mo, $d, 0, 0, 0, 'Asia/Kathmandu')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /** BS to AD using 1 Baisakh anchors and standard month lengths. */
    private function bsToAd(int $y, int $mo, int $d): ?\Carbon\Carbon
    {
        $anchors = [2080 => '2023-04-14', 2081 => '2024-04-13', 2082 => '2025-04-14',
            2083 => '2026-04-14', 2084 => '2027-04-14', 2085 => '2028-04-13'];
        if (! isset($anchors[$y]) || $mo < 1 || $mo > 12 || $d < 1 || $d > 32) return null;
        $lengths = [31, 31, 32, 32, 31, 30, 30, 29, 30, 29, 30, 30];
        $days = array_sum(array_slice($lengths, 0, $mo - 1)) + $d - 1;
        return \Carbon\Carbon::parse($anchors[$y], 'Asia/Kathmandu')->addDays($days)->utc();
    }
}

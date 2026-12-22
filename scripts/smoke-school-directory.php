<?php
/**
 * Post-deploy smoke test for the public school directory.
 *
 * Usage: php scripts/smoke-school-directory.php [base-url] [--no-wait]
 * Default base URL: https://learn-to-drive.sumitkc74.com.np
 *
 * Before the checks, polls the base URL for up to ~2 minutes (backoff)
 * until the app responds, so the brief restart window during a
 * Northflank deploy does not report a false failure. Pass --no-wait to skip
 * the poll and check immediately.
 *
 * Checks (no secrets, read-only GETs):
 *   1. /learn/schools returns HTTP 200 with school names.
 *   2. ?sort=asc is A-Z and ?sort=desc is the opposite order
 *      (catches a template error and a cache key ignoring sort).
 *   3. Search with a match returns that school.
 *   4. Search with no match returns 200 with the empty state.
 * Exits non-zero with a clear message on the first failure.
 */

$args = array_slice($argv, 1);
$noWait = in_array('--no-wait', $args, true);
$positional = array_values(array_filter($args, fn ($a) => ! str_starts_with($a, '--')));
$base = rtrim($positional[0] ?? 'https://learn-to-drive.sumitkc74.com.np', '/');
$failures = [];

function fetchPage(string $url, int $timeout = 30): array
{
    if (function_exists('curl_init')) {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_USERAGENT => 'learn-to-drive-smoke-test',
            CURLOPT_HTTPHEADER => ['Accept: text/html'],
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        curl_close($curl);
        return [$status, $body === false ? '' : $body];
    }
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'timeout' => $timeout,
        'ignore_errors' => true,
        'header' => "User-Agent: learn-to-drive-smoke-test\r\nAccept: text/html\r\n",
    ]]);
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('#^HTTP/\S+ (\d{3})#', $header, $m)) {
            $status = (int) $m[1];
        }
    }
    return [$status, $body === false ? '' : $body];
}

function schoolNames(string $html): array
{
    preg_match_all('#<h2[^>]*\bdata-school-name\b[^>]*>(.*?)</h2>#s', $html, $matches);
    return array_map(
        fn ($name) => trim(html_entity_decode(strip_tags($name), ENT_QUOTES, 'UTF-8')),
        $matches[1]
    );
}

function check(bool $ok, string $label, string $detail = ''): void
{
    global $failures;
    echo ($ok ? 'PASS' : 'FAIL').": {$label}".($detail !== '' ? " — {$detail}" : '').PHP_EOL;
    if (! $ok) {
        $failures[] = $label.($detail !== '' ? " ({$detail})" : '');
    }
}

/**
 * Poll until the app responds, up to ~2 minutes with backoff.
 * No response or 502/503/504 means still waking or unreachable, so keep
 * waiting; any other status (including a real 500) means the app is up,
 * so proceed and let the checks judge it. Returns true once it responds.
 */
function waitForApp(string $base, int $deadlineSeconds = 120): bool
{
    $started = time();
    $delay = 2;
    while (true) {
        [$status] = fetchPage($base.'/', 15);
        if ($status > 0 && ! in_array($status, [502, 503, 504], true)) {
            $waited = time() - $started;
            echo "App responded (HTTP {$status})".($waited > 0 ? " after {$waited}s" : '').'.'.PHP_EOL;
            return true;
        }
        $elapsed = time() - $started;
        if ($elapsed >= $deadlineSeconds) {
            echo "App did not respond within {$deadlineSeconds}s (last status {$status}); running checks anyway.".PHP_EOL;
            return false;
        }
        echo "Waiting for app to respond (status {$status}, {$elapsed}s elapsed)...".PHP_EOL;
        sleep(min($delay, $deadlineSeconds - $elapsed));
        $delay = min($delay * 2, 15);
    }
}

echo "Smoke test: {$base}/learn/schools".PHP_EOL;
if (! $noWait) {
    waitForApp($base);
}

// 1. Default page loads with schools.
[$status, $html] = fetchPage("{$base}/learn/schools");
$defaultNames = schoolNames($html);
check($status === 200, 'default page returns HTTP 200', "got {$status}");
check(count($defaultNames) >= 2, 'default page lists at least 2 schools',
    count($defaultNames).' found: '.implode(', ', $defaultNames));

// 2. Sort directions are opposite orders.
[$ascStatus, $ascHtml] = fetchPage("{$base}/learn/schools?sort=asc");
[$descStatus, $descHtml] = fetchPage("{$base}/learn/schools?sort=desc");
$asc = schoolNames($ascHtml);
$desc = schoolNames($descHtml);
check($ascStatus === 200 && $descStatus === 200, 'sort pages return HTTP 200',
    "asc {$ascStatus}, desc {$descStatus}");

$sortedAsc = $asc;
sort($sortedAsc, SORT_STRING | SORT_FLAG_CASE);
check(count($asc) >= 2 && $asc === $sortedAsc, 'sort=asc is A-Z', implode(', ', $asc));

$sortedDesc = $desc;
rsort($sortedDesc, SORT_STRING | SORT_FLAG_CASE);
check(count($desc) >= 2 && $desc === $sortedDesc, 'sort=desc is Z-A', implode(', ', $desc));

// Exact reversal only holds when everything fits on one page
// (24 per page); otherwise first entries must still differ.
if (count($asc) < 24 && count($asc) === count($desc)) {
    check(count($asc) >= 2 && $desc === array_reverse($asc), 'sort=desc reverses sort=asc');
} else {
    check(($asc[0] ?? null) !== ($desc[0] ?? null),
        'sort=desc starts differently from sort=asc (paginated)',
        'asc first: '.($asc[0] ?? 'none').', desc first: '.($desc[0] ?? 'none'));
}

// 3. Search with a match (first word of the first A-Z school).
$term = strtok($asc[0] ?? '', ' ');
if ($term) {
    [$searchStatus, $searchHtml] = fetchPage(
        "{$base}/learn/schools?q=".urlencode($term));
    $found = schoolNames($searchHtml);
    check($searchStatus === 200, 'search match returns HTTP 200', "got {$searchStatus}");
    check(in_array($asc[0], $found, true), "search '{$term}' returns {$asc[0]}",
        count($found).' found: '.implode(', ', $found));
}

// 4. Search with no match shows the empty state, still HTTP 200.
[$emptyStatus, $emptyHtml] = fetchPage(
    "{$base}/learn/schools?q=".urlencode('zz-no-such-school-zz'));
check($emptyStatus === 200, 'empty search returns HTTP 200', "got {$emptyStatus}");
check(schoolNames($emptyHtml) === [], 'empty search lists no schools');
check(str_contains($emptyHtml, 'No approved schools match'),
    'empty search shows the empty state');

if ($failures) {
    echo PHP_EOL.'SMOKE TEST FAILED: '.implode('; ', $failures).PHP_EOL;
    exit(1);
}
echo PHP_EOL.'SMOKE TEST PASSED'.PHP_EOL;
exit(0);

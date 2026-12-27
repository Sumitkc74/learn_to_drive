<?php
// CI: publish test count + line coverage to config/test-metrics.json
// from the PHPUnit reports already produced by the test step.
// Usage: php scripts/write-test-metrics.php [junit.xml] [coverage.xml] [output.json]
// Exits non-zero (and writes nothing) when a report is missing/invalid
// or the suite had failures/errors, so a broken or red run can never
// publish numbers. CI also gates both steps on success(); this is the
// second lock, in case the workflow gate is ever edited away.
[$junitPath, $cloverPath, $outputPath] = [
    $argv[1] ?? __DIR__.'/../junit.xml',
    $argv[2] ?? __DIR__.'/../coverage.xml',
    $argv[3] ?? __DIR__.'/../config/test-metrics.json',
];
$fail = function (string $message): never { fwrite(STDERR, $message."\n"); exit(1); };

$junit = @simplexml_load_file($junitPath) ?: $fail("JUnit report not readable: {$junitPath}");
$top = $junit->getName() === 'testsuite' ? $junit : ($junit->testsuite[0] ?? $fail('JUnit report has no testsuite'));
$tests = (int) $top['tests'];
$failed = (int) $top['failures'] + (int) $top['errors'];
$skipped = (int) $top['skipped'];
if ($tests <= 0) $fail('JUnit report lists no tests');
if ($failed > 0) $fail("Refusing to publish metrics from a red run ({$failed} failures/errors)");

$clover = @simplexml_load_file($cloverPath) ?: $fail("Clover report not readable: {$cloverPath}");
$metrics = $clover->project->metrics ?? $fail('Clover report has no project metrics');
$linesTotal = (int) $metrics['statements'];
$linesCovered = (int) $metrics['coveredstatements'];
if ($linesTotal <= 0 || $linesCovered < 0 || $linesCovered > $linesTotal) $fail('Clover line counts are invalid');

$payload = [
    'generated_at' => gmdate('Y-m-d'),
    'source' => 'CI',
    'tests' => ['total' => $tests, 'passed' => $tests - $failed - $skipped, 'failed' => $failed, 'skipped' => $skipped],
    'coverage' => ['line_percent' => round($linesCovered / $linesTotal * 100, 2), 'lines_covered' => $linesCovered, 'lines_total' => $linesTotal],
];
$json = json_encode($payload, JSON_PRETTY_PRINT)."\n";
if (@file_put_contents($outputPath, $json) === false) $fail("Could not write {$outputPath}");
echo "Wrote {$outputPath}: {$tests} tests, {$payload['coverage']['line_percent']}% line coverage\n";

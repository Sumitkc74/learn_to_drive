<?php
// Sanity-check the 29 seeded driving schools without booting Laravel.
// Usage: php scripts/validate-schools.php [--strict] [--list]
//
// Source of truth checked here is the seed data in
// backend/database/seeders/DemoScenarioSeeder.php: the 22 regional
// schools (name, address, phone, coordinates, source listing per row)
// plus the 7 original Kathmandu schools (source listing in
// ensureOriginalSchoolSources(), area-centre coordinates in
// ensureSchoolLocations()). The live database can differ where an
// admin has edited a school; this script cannot see it.
//
// Errors (fail --strict): missing/empty name, address, phone or
// source; missing, zero or swapped coordinates; coordinates outside
// Nepal's bounding box (lat 26.35-30.45, lng 80.05-88.20, a sanity
// box, not the border); duplicate names, phones or exact coordinates.
// Warnings (never fail): coordinates rounded to 2 decimals or fewer
// (area centre, not a surveyed point), two schools under 500 m apart,
// and a phone that is not a Nepali mobile/landline shape. Every
// seeded school now carries a source URL matched to a genuine public
// listing (all 29 checked Dec 25 2026), so a missing or
// non-http(s) source URL is an error, not a warning.
$root = dirname(__DIR__);
$seeder = file_get_contents($root.'/backend/database/seeders/DemoScenarioSeeder.php');
$strict = in_array('--strict', $argv, true);
$list = in_array('--list', $argv, true);

$schools = [];

// Regional rows: ['Name', 'Address', 'phone', lat, lng, 'Instructor',
// 'slug', 'Car', 'REG', 'Manual', 'image.jpg', 'Source listing', 'https://source-url']
$regional = substr($seeder, strpos($seeder, 'private function ensureRegionalSchools'));
$regional = substr($regional, 0, strpos($regional, 'private function ensureOriginalSchoolSources'));
preg_match_all(
    "/\\['((?:[^']|\\\\')+)', '((?:[^']|\\\\')+)', '((?:[^']|\\\\')+)', ([0-9.]+), ([0-9.]+), '(?:[^']|\\\\')+', '(?:[^']|\\\\')+', '(?:[^']|\\\\')+', '(?:[^']|\\\\')+', '(?:[^']|\\\\')+', '(?:[^']|\\\\')+', '((?:[^']|\\\\')+)', '((?:[^']|\\\\')+)'\\]/",
    $regional,
    $matches,
    PREG_SET_ORDER
);
foreach ($matches as $m) {
    $schools[] = ['name' => $m[1], 'address' => $m[2], 'phone' => $m[3],
        'lat' => $m[4], 'lng' => $m[5], 'source' => $m[6], 'source_url' => $m[7] ?? '',
        'group' => 'regional'];
}

// Kathmandu rows: 'Name' => ['Address', 'phone', 'Source', $urlOrLiteral]
$ktmSources = substr($seeder, strpos($seeder, 'private function ensureOriginalSchoolSources'));
$ktmSources = substr($ktmSources, 0, strpos($ktmSources, 'private function ensureSchoolStaff'));
preg_match_all(
    "/'((?:[^']|\\\\')+)' => \\['((?:[^']|\\\\')+)', '((?:[^']|\\\\')+)', '((?:[^']|\\\\')+)', (\\\$automobileHive|'((?:[^']|\\\\')+)')\\]/",
    $ktmSources,
    $ktmMatches,
    PREG_SET_ORDER
);
// Area-centre coordinates: 'Name' => [lat, lng] in ensureSchoolLocations.
$locations = substr($seeder, strpos($seeder, 'private function ensureSchoolLocations'));
$locations = substr($locations, 0, strpos($locations, 'private function ensureSchoolGallery'));
preg_match_all("/'((?:[^']|\\\\')+)' => \\[([0-9.]+), ([0-9.]+)\\]/", $locations, $locMatches, PREG_SET_ORDER);
$coordsByName = [];
foreach ($locMatches as $m) {
    $coordsByName[$m[1]] = [$m[2], $m[3]];
}
foreach ($ktmMatches as $m) {
    $coords = $coordsByName[$m[1]] ?? [null, null];
    $schools[] = ['name' => $m[1], 'address' => $m[2], 'phone' => $m[3],
        'lat' => $coords[0], 'lng' => $coords[1], 'source' => $m[4],
        'source_url' => $m[5] === '$automobileHive'
            ? 'https://automobilehive.com/cars/driving-training-centre-in-kathmandu/'
            : ($m[6] ?? ''),
        'group' => 'kathmandu'];
}

$errors = [];
$warnings = [];
$seenNames = [];
$seenPhones = [];
$seenCoords = [];
foreach ($schools as $school) {
    $name = trim($school['name']);
    foreach (['name', 'address', 'phone', 'source'] as $field) {
        if (trim((string) $school[$field]) === '') {
            $errors[] = "$name: missing $field";
        }
    }
    $nameKey = mb_strtolower(preg_replace('/\s+/', ' ', $name));
    if (isset($seenNames[$nameKey])) {
        $errors[] = "$name: duplicate school name";
    }
    $seenNames[$nameKey] = true;
    $phoneKey = preg_replace('/\D/', '', $school['phone']);
    if (isset($seenPhones[$phoneKey])) {
        $errors[] = "$name: duplicate phone {$school['phone']} (also {$seenPhones[$phoneKey]})";
    }
    $seenPhones[$phoneKey] = $name;
    if (!preg_match('/^(98|97)\d{8}$|^01-\d{7}$|^0\d{2}-\d{6}$/', trim($school['phone']))) {
        $warnings[] = "$name: phone {$school['phone']} is not a usual Nepali mobile/landline shape";
    }
    $sourceUrl = trim((string) $school['source_url']);
    if ($sourceUrl === '') {
        $errors[] = "$name: source recorded without a URL ({$school['source']})";
    } elseif (!in_array(strtolower(parse_url($sourceUrl, PHP_URL_SCHEME) ?? ''), ['http', 'https'], true)
        || !parse_url($sourceUrl, PHP_URL_HOST)) {
        $errors[] = "$name: source URL is not a valid http(s) URL ($sourceUrl)";
    }

    if ($school['lat'] === null || $school['lng'] === null) {
        $errors[] = "$name: missing coordinates";
        continue;
    }
    $lat = (float) $school['lat'];
    $lng = (float) $school['lng'];
    if ($lat === 0.0 || $lng === 0.0) {
        $errors[] = "$name: zero coordinate ($lat, $lng)";
    }
    if ($lat >= 80.05 && $lat <= 88.20 && $lng >= 26.35 && $lng <= 30.45) {
        $errors[] = "$name: latitude/longitude look swapped ($lat, $lng)";
    } elseif ($lat < 26.35 || $lat > 30.45 || $lng < 80.05 || $lng > 88.20) {
        $errors[] = "$name: coordinates outside Nepal bounding box ($lat, $lng)";
    }
    $coordKey = $lat.','.$lng;
    if (isset($seenCoords[$coordKey])) {
        $errors[] = "$name: exact duplicate coordinates with {$seenCoords[$coordKey]}";
    }
    $seenCoords[$coordKey] = $name;
    // Significant decimals: 27.6800 is a 2-decimal area centre with
    // padding zeros, not a 4-decimal surveyed point.
    $decimals = fn (string $v) => strlen(rtrim(substr(strrchr($v, '.') ?: '.', 1), '0'));
    if ($decimals($school['lat']) <= 2 || $decimals($school['lng']) <= 2) {
        $warnings[] = "$name: rounded coordinates ({$school['lat']}, {$school['lng']}) - area centre, not a precise point";
    }
}

// Near-duplicate points: distinct schools should not sit on top of
// each other unless they genuinely share a building.
$haversine = function (array $a, array $b): float {
    $earth = 6371000;
    $dLat = deg2rad((float) $b['lat'] - (float) $a['lat']);
    $dLng = deg2rad((float) $b['lng'] - (float) $a['lng']);
    $h = sin($dLat / 2) ** 2 + cos(deg2rad((float) $a['lat'])) * cos(deg2rad((float) $b['lat'])) * sin($dLng / 2) ** 2;
    return 2 * $earth * asin(min(1, sqrt($h)));
};
for ($i = 0; $i < count($schools); $i++) {
    for ($j = $i + 1; $j < count($schools); $j++) {
        if ($schools[$i]['lat'] === null || $schools[$j]['lat'] === null) {
            continue;
        }
        $distance = $haversine($schools[$i], $schools[$j]);
        if ($distance > 0 && $distance < 500) {
            $warnings[] = sprintf('%s and %s are only %d m apart', $schools[$i]['name'], $schools[$j]['name'], round($distance));
        }
    }
}

$byGroup = array_count_values(array_column($schools, 'group'));
printf("%d seeded schools checked (%d regional, %d Kathmandu): %d errors, %d warnings\n",
    count($schools), $byGroup['regional'] ?? 0, $byGroup['kathmandu'] ?? 0, count($errors), count($warnings));
if ($list) {
    foreach ($schools as $school) {
        printf("- [%s] %s | %s | %s | %s, %s | source: %s%s\n",
            $school['group'], $school['name'], $school['address'], $school['phone'],
            $school['lat'] ?? 'missing', $school['lng'] ?? 'missing', $school['source'],
            $school['source_url'] ? ' <'.$school['source_url'].'>' : ' (no URL recorded)');
    }
}
foreach ($errors as $error) {
    echo "ERROR: $error\n";
}
foreach ($warnings as $warning) {
    echo "warning: $warning\n";
}
exit($strict && $errors ? 1 : 0);

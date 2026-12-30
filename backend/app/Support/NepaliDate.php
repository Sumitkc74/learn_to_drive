<?php

namespace App\Support;

use Carbon\Carbon;
use DateTimeInterface;

/**
 * Bikram Sambat (BS) <-> Gregorian (AD) conversion for learner-facing dates.
 *
 * BS month lengths (29-32 days) are set year by year in the published
 * Nepali calendar, so conversion needs a table, not a formula. Each row
 * below is anchored to that year's 1 Baisakh in AD plus its twelve month
 * lengths (Baisakh..Chaitra); rows are independent so an error in one
 * year cannot accumulate into the next. 2078-2083 are published calendar
 * years; 2084-2085 follow the provisional lengths the notice importer
 * already assumed (their 1 Baisakh anchors match DotmNoticeImporter's
 * original table) and should be re-checked when those calendars are
 * gazetted. Dates outside the table return null rather than a guess.
 *
 * Known pairs pinned by tests: 1 Baisakh 2083 = 14 Apr 2026,
 * 1 Jestha 2083 = 15 May 2026, 8 Poush 2082 = 23 Dec 2025,
 * 15 Poush 2083 = 30 Dec 2026.
 */
class NepaliDate
{
    /** BS year => [1 Baisakh in AD (Y-m-d), month lengths Baisakh..Chaitra] */
    private const YEARS = [
        2078 => ['2021-04-14', [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30]],
        2079 => ['2022-04-14', [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30]],
        2080 => ['2023-04-14', [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30]],
        2081 => ['2024-04-13', [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31]],
        2082 => ['2025-04-14', [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30]],
        2083 => ['2026-04-14', [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30]],
        2084 => ['2027-04-14', [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30]],
        2085 => ['2028-04-13', [31, 32, 31, 32, 30, 31, 30, 30, 29, 30, 30, 30]],
    ];

    private const MONTHS_EN = ['Baisakh', 'Jestha', 'Asar', 'Shrawan', 'Bhadra', 'Ashwin',
        'Kartik', 'Mangsir', 'Poush', 'Magh', 'Falgun', 'Chaitra'];

    private const MONTHS_NE = ['बैशाख', 'जेठ', 'असार', 'साउन', 'भदौ', 'असोज',
        'कात्तिक', 'मंसिर', 'पुस', 'माघ', 'फागुन', 'चैत'];

    /**
     * AD date (taken in Asia/Kathmandu, where the BS day turns over)
     * to BS parts, or null when outside the table.
     *
     * @return array{year:int, month:int, day:int}|null
     */
    public static function fromAd(DateTimeInterface $date): ?array
    {
        $ad = Carbon::createFromInterface($date)->timezone('Asia/Kathmandu')->startOfDay();

        foreach (self::YEARS as $year => [$anchor, $lengths]) {
            $start = Carbon::parse($anchor, 'Asia/Kathmandu')->startOfDay();
            $offset = (int) $start->diffInDays($ad, false);
            if ($offset < 0 || $offset >= array_sum($lengths)) {
                continue;
            }
            foreach ($lengths as $index => $length) {
                if ($offset < $length) {
                    return ['year' => $year, 'month' => $index + 1, 'day' => $offset + 1];
                }
                $offset -= $length;
            }
        }

        return null;
    }

    /** BS date to AD (midnight Asia/Kathmandu, returned in UTC), or null if invalid/outside the table. */
    public static function toAd(int $year, int $month, int $day): ?Carbon
    {
        $row = self::YEARS[$year] ?? null;
        if ($row === null || $month < 1 || $month > 12 || $day < 1 || $day > $row[1][$month - 1]) {
            return null;
        }
        $days = array_sum(array_slice($row[1], 0, $month - 1)) + $day - 1;

        return Carbon::parse($row[0], 'Asia/Kathmandu')->addDays($days)->utc();
    }

    /**
     * BS date alone, e.g. "15 Jestha 2083 BS" or, in Nepali,
     * "१५ जेठ २०८३ वि.सं.". Null when outside the table.
     */
    public static function formatBs(DateTimeInterface $date, ?string $locale = null): ?string
    {
        $bs = self::fromAd($date);
        if ($bs === null) {
            return null;
        }
        if (($locale ?? app()->getLocale()) === 'ne') {
            return self::devanagari($bs['day']).' '.self::MONTHS_NE[$bs['month'] - 1]
                .' '.self::devanagari($bs['year']).' वि.सं.';
        }

        return $bs['day'].' '.self::MONTHS_EN[$bs['month'] - 1].' '.$bs['year'].' BS';
    }

    /**
     * AD date with the BS date alongside, e.g. "15 May 2026 · 15 Jestha
     * 2083 BS". Falls back to the AD date alone outside the table.
     */
    public static function formatBoth(DateTimeInterface $date, ?string $locale = null): string
    {
        $ad = Carbon::createFromInterface($date)->timezone('Asia/Kathmandu')->format('j M Y');
        $bs = self::formatBs($date, $locale);

        return $bs === null ? $ad : $ad.' · '.$bs;
    }

    private static function devanagari(int $number): string
    {
        return strtr((string) $number, ['0' => '०', '1' => '१', '2' => '२', '3' => '३', '4' => '४',
            '5' => '५', '6' => '६', '7' => '७', '8' => '८', '9' => '९']);
    }
}

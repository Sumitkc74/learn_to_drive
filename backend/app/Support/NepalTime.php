<?php
namespace App\Support;
use Carbon\CarbonInterface;
class NepalTime {
    public const TIMEZONE = 'Asia/Kathmandu';
    public const LABEL = 'Nepal time (GMT+5:45)';
    // Format a stored (UTC) timestamp for the admin panel in Nepal time.
    // Returns null when there is no date, so Blade `??` fallbacks keep working.
    public static function format($date, string $format): ?string {
        if ($date === null) return null;
        $carbon = $date instanceof CarbonInterface ? $date->copy() : \Carbon\Carbon::parse($date);
        return $carbon->setTimezone(self::TIMEZONE)->format($format);
    }
    public static function translated($date, string $format, ?string $locale = null): ?string {
        if ($date === null) return null;
        $carbon = $date instanceof CarbonInterface ? $date->copy() : \Carbon\Carbon::parse($date);
        return $carbon->setTimezone(self::TIMEZONE)->locale($locale ?? app()->getLocale())->translatedFormat($format);
    }
}

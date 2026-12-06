<?php

namespace App\Services;

use Carbon\Carbon;

/*
    Snow reports' settings: map.snow in config/map.php with its defaults, and whether today is in
    the winter season. The rest of the app asks here whether snow reports are on.
*/
class SnowSettings
{
    /**
     * The settings with their defaults, plus today's season (open, season_start, opens).
     * Null when snow reports are switched off: no map.snow, or in season its layer is missing.
     * The layer is an ordinary marker layer: not editable, without types.
     */
    public static function get(): ?array
    {
        $snow = config('map.snow');
        if (! is_array($snow) or ! isset($snow['layer'])) {
            return null;
        }
        $snow = array_merge([
            // the window the map opens with: 24h, 3d, 7d or season
            'window' => '3d',
            // the winter months reports are taken in, month-day; a season over New Year has from after to
            'season' => ['from' => '11-15', 'to' => '03-31'],
            // older photos are refused, a report is about the path as it is now
            'max_photo_age_hours' => 48,
            // reports one visitor may send per hour
            'rate_limit' => 10,
            // the longer side of a stored photo, in pixels
            'photo_size' => 1600,
            // the map's local time: photos whose EXIF time has no offset, and the season's days
            'timezone' => 'Europe/Bratislava',
            // the path layer drawn in /snow's map picker, so that riders can put the pin on the path
            'paths' => config('map.navigation.layer'),
            // more addresses of /snow, each shown in its language, e.g. ['sneh' => 'sk'] for /sneh in Slovak
            'urls' => [],
        ], $snow);
        $season = self::season($snow['season'], $snow['timezone']);
        // off season the layer is taken out of the map (SnowSeason middleware), but the module stays known
        if ($season['open'] and ! isset(config('map.layers')[$snow['layer']])) {
            return null;
        }

        return array_merge($snow, $season);
    }

    /**
     * Whether winter reporting is on today, the day this season began and the day the next one opens.
     *
     * @param  array{from: string, to: string}  $season  month-day, e.g. ['from' => '11-15', 'to' => '03-31']
     * @return array{open: bool, season_start: Carbon, opens: Carbon}
     */
    public static function season(array $season, string $timezone, ?Carbon $now = null): array
    {
        $today = ($now ?? Carbon::now())->copy()->setTimezone($timezone)->startOfDay();
        $from = self::dayThisYear($season['from'], $today);
        $to = self::dayThisYear($season['to'], $today);
        if ($from->lessThanOrEqualTo($to)) {
            $open = $today->between($from, $to);
            $start = $from;
            $opens = $today->lessThanOrEqualTo($from) ? $from : $from->copy()->addYear();
        } else {
            // over New Year: from `from` to the end of the year, and from New Year to `to`
            $open = $today->greaterThanOrEqualTo($from) || $today->lessThanOrEqualTo($to);
            $start = $today->greaterThanOrEqualTo($from) ? $from : $from->copy()->subYear();
            $opens = $from;
        }

        return ['open' => $open, 'season_start' => $start, 'opens' => $opens];
    }

    // a month-day in $today's year, kept within its month: 02-29 is the 28th in other years, not 1 March
    private static function dayThisYear(string $month_day, Carbon $today): Carbon
    {
        [$month, $day] = array_map('intval', explode('-', $month_day));
        $first = Carbon::create($today->year, $month, 1, 0, 0, 0, $today->timezone);

        return $first->day(min($day, $first->daysInMonth));
    }
}

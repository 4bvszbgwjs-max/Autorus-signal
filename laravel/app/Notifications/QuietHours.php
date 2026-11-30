<?php

namespace App\Notifications;

use Carbon\CarbonImmutable;
use DateTimeInterface;

final class QuietHours
{
    public static function nextAllowed(?string $settings, DateTimeInterface|string $at): ?CarbonImmutable
    {
        if ($settings === null) {
            return null;
        }

        $rules = json_decode($settings, true, flags: JSON_THROW_ON_ERROR);
        $local = CarbonImmutable::parse($at)->setTimezone($rules['timezone']);
        $clock = $local->format('H:i');
        $start = $rules['start'];
        $end = $rules['end'];
        $wraps = $start > $end;
        if ($wraps ? ($clock < $start && $clock >= $end) : ($clock < $start || $clock >= $end)) {
            return null;
        }

        $endDate = $wraps && $clock >= $start ? $local->addDay() : $local;
        $allowed = CarbonImmutable::parse($endDate->toDateString().' '.$end, $local->timezone);

        // In the repeated hour after a DST change the first occurrence may already be past.
        if ($allowed->greaterThan($local)) {
            return $allowed;
        }

        return CarbonImmutable::parse($endDate->toDateString().' '.$end, $local->format('P'))->setTimezone($local->timezone);
    }
}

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
        $zone = $local->timezone;
        $clock = $local->format('H:i');
        $start = $rules['start'];
        $end = $rules['end'];
        if (! self::isQuiet($clock, $start, $end)) {
            return null;
        }

        $transitions = $zone->getTransitions($local->timestamp, $local->addDays(3)->timestamp) ?: [];
        // Check the end at the current offset, then reevaluate at each clock change.
        foreach (array_slice($transitions, 1) as $transition) {
            $endAt = self::endAtCurrentOffset($local, $start, $end);
            if ($endAt->timestamp < $transition['ts']) {
                return $endAt->setTimezone($zone);
            }
            $local = CarbonImmutable::createFromTimestamp($transition['ts'], $zone);
            if (! self::isQuiet($local->format('H:i'), $start, $end)) {
                return $local;
            }
        }

        return self::endAtCurrentOffset($local, $start, $end)->setTimezone($zone);
    }

    private static function isQuiet(string $clock, string $start, string $end): bool
    {
        return $start > $end ? $clock >= $start || $clock < $end : $clock >= $start && $clock < $end;
    }

    private static function endAtCurrentOffset(CarbonImmutable $local, string $start, string $end): CarbonImmutable
    {
        $offset = $local->format('P');
        $date = $local->setTimezone($offset);
        if ($start > $end && $date->format('H:i') >= $start) {
            $date = $date->addDay();
        }

        return CarbonImmutable::parse($date->toDateString().' '.$end, $offset);
    }
}

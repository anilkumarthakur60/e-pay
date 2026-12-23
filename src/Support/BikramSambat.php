<?php

namespace Anil\EPay\Support;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Bikram Sambat dates. Month lengths follow no formula, so they come from a table. It holds only the years on
 * which five published converters agree; the official calendar for later years can still change.
 */
final class BikramSambat
{
    private const FIRST_DAY = '2013-04-14'; // 1 Baisakh 2070

    private const MONTHS = [
        2070 => [31, 31, 31, 32, 31, 31, 29, 30, 30, 29, 30, 30],
        2071 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2072 => [31, 32, 31, 32, 31, 30, 30, 29, 30, 29, 30, 30],
        2073 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 31],
        2074 => [31, 31, 31, 32, 31, 31, 30, 29, 30, 29, 30, 30],
        2075 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2076 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
        2077 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31],
        2078 => [31, 31, 31, 32, 31, 31, 30, 29, 30, 29, 30, 30],
        2079 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2080 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 29, 30, 30],
        2081 => [31, 32, 31, 32, 31, 30, 30, 30, 29, 30, 29, 31],
        2082 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2083 => [31, 31, 32, 31, 31, 31, 30, 29, 30, 29, 30, 30],
        2084 => [31, 31, 32, 31, 31, 30, 30, 30, 29, 30, 30, 30],
        2085 => [31, 32, 31, 32, 30, 31, 30, 30, 29, 30, 30, 30],
        2086 => [30, 32, 31, 32, 31, 30, 30, 30, 29, 30, 30, 30],
    ];

    /** "2082-01-01" for "2025-04-14", or null outside the supported years. */
    public static function fromGregorian(string $date): ?string
    {
        $days = (int) (new DateTimeImmutable(self::FIRST_DAY.' UTC'))->diff(new DateTimeImmutable($date.' UTC'))->format('%r%a');
        if ($days < 0) {
            return null;
        }
        foreach (self::MONTHS as $year => $months) {
            foreach ($months as $month => $length) {
                if ($days < $length) {
                    return sprintf('%04d-%02d-%02d', $year, $month + 1, $days + 1);
                }
                $days -= $length;
            }
        }

        return null;
    }

    public static function toGregorian(string $date): string
    {
        [$year, $month, $day] = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) ? [(int) $m[1], (int) $m[2], (int) $m[3]] : [0, 0, 0];
        $length = self::MONTHS[$year][$month - 1] ?? 0;
        if ($day < 1 || $day > $length) {
            throw new InvalidArgumentException("[{$date}] is not a Bikram Sambat date between 2070-01-01 and 2086-12-30.");
        }
        $days = $day - 1;
        foreach (self::MONTHS as $y => $months) {
            if ($y === $year) {
                $days += array_sum(array_slice($months, 0, $month - 1));
                break;
            }
            $days += array_sum($months);
        }

        return (new DateTimeImmutable(self::FIRST_DAY.' UTC'))->modify("+{$days} days")->format('Y-m-d');
    }
}

<?php

namespace Anil\EPay\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/** Calendar days in Nepal, for reports and files. Payments themselves are stored in the application's timezone. */
final class LocalDate
{
    public static function timezone(): string
    {
        return config('epay.timezone', 'Asia/Kathmandu');
    }

    public static function toLocal(CarbonInterface $time): CarbonImmutable
    {
        return $time->toImmutable()->setTimezone(self::timezone());
    }

    /** Parse strictly: a day or month that does not exist is refused instead of rolling over. */
    public static function parse(string $value, string $format = 'Y-m-d'): CarbonImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!'.$format, $value, new \DateTimeZone(self::timezone()));
        $errors = \DateTimeImmutable::getLastErrors();
        if (! $date || ($errors && $errors['warning_count'] + $errors['error_count'] > 0)) {
            throw new InvalidArgumentException("[{$value}] is not a date in the format {$format}.");
        }

        return CarbonImmutable::instance($date)->setTimezone(config('app.timezone', 'UTC'));
    }

    /**
     * The moments when the first day starts and the last day ends (exclusive), in the application's timezone.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public static function range(?string $from, ?string $to, bool $bikramSambat = false): array
    {
        $start = $from === null ? null : self::parse($bikramSambat ? BikramSambat::toGregorian($from) : $from);
        $end = $to === null ? null : self::toLocal(self::parse($bikramSambat ? BikramSambat::toGregorian($to) : $to))->addDay()->setTimezone(config('app.timezone', 'UTC'));
        if ($start && $end && $start >= $end) {
            throw new InvalidArgumentException('The first day must not be after the last day.');
        }

        return [$start, $end];
    }
}

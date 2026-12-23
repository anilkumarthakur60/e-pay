<?php

use Anil\EPay\Support\BikramSambat;

// First day of each year, on which five published converters agree.
it('converts dates both ways', function (string $gregorian, string $bikram) {
    expect(BikramSambat::fromGregorian($gregorian))->toBe($bikram)->and(BikramSambat::toGregorian($bikram))->toBe($gregorian);
})->with([
    ['2013-04-14', '2070-01-01'], ['2020-04-13', '2077-01-01'], ['2023-04-14', '2080-01-01'], ['2024-04-13', '2081-01-01'],
    ['2025-04-14', '2082-01-01'], ['2025-04-13', '2081-12-31'],
]);

it('converts every supported day back to itself', function () {
    $day = new DateTimeImmutable('2013-04-14');
    $previous = '';
    while (($bikram = BikramSambat::fromGregorian($day->format('Y-m-d'))) !== null) {
        if ($bikram <= $previous || BikramSambat::toGregorian($bikram) !== $day->format('Y-m-d')) {
            throw new Exception("Wrong conversion for {$day->format('Y-m-d')}: {$bikram}");
        }
        $previous = $bikram;
        $day = $day->modify('+1 day');
    }
    expect($previous)->toBe('2086-12-30');
});

it('does not guess outside the years the converters agree on', function () {
    expect(BikramSambat::fromGregorian('2013-04-13'))->toBeNull()->and(BikramSambat::fromGregorian('2031-01-01'))->toBeNull();
});

it('refuses a date that does not exist', function (string $date) {
    BikramSambat::toGregorian($date);
})->with(['2082-13-01', '2082-01-33', '2060-01-01', '2087-01-01', 'today'])->throws(InvalidArgumentException::class);

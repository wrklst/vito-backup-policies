<?php

use App\Vito\Plugins\Wrklst\VitoBackupPolicies\Retention;
use Carbon\CarbonImmutable;

/**
 * One backup a day at 02:00 for the given number of days up to and including the given day, IDs counting up.
 *
 * @return array<int, CarbonImmutable>
 */
function dailyBackups(string $until, int $days): array
{
    $taken = [];

    for ($i = 0; $i < $days; $i++) {
        $taken[$i + 1] = CarbonImmutable::parse($until.' 02:00:00')->subDays($days - 1 - $i);
    }

    return $taken;
}

test('seven daily, four weekly, twelve monthly and one of every year are kept', function () {
    // Three years of daily backups, the newest on Saturday 12 December 2026.
    $taken = dailyBackups('2026-12-12', 3 * 365);
    $kept = collect(Retention::keep($taken, 7, 4, 12, null))->map(fn (int $id) => $taken[$id]->toDateString())->sort()->values();

    $daily = collect(range(6, 12))->map(fn (int $day) => sprintf('2026-12-%02d', $day));
    // The newest of each of the last four weeks: this week's is the newest daily, then the Sundays before.
    $weekly = collect(['2026-12-12', '2026-12-06', '2026-11-29', '2026-11-22']);
    // The newest of each of the last twelve months: this month's is the newest daily, then every last of the month.
    $monthly = collect(['2026-12-12', '2026-11-30', '2026-10-31', '2026-09-30', '2026-08-31', '2026-07-31', '2026-06-30', '2026-05-31', '2026-04-30', '2026-03-31', '2026-02-28', '2026-01-31']);
    $yearly = collect(['2026-12-12', '2025-12-31', '2024-12-31', '2023-12-31']);

    expect($kept->all())->toBe($daily->merge($weekly)->merge($monthly)->merge($yearly)->unique()->sort()->values()->all())
        ->and($kept)->toHaveCount(7 + 2 + 11 + 3);
});

test('a number of years limits the yearly backups, and zero keeps none of a kind', function () {
    $taken = dailyBackups('2026-12-12', 3 * 365);
    $dates = fn (array $ids) => collect($ids)->map(fn (int $id) => $taken[$id]->toDateString())->sort()->values()->all();

    expect($dates(Retention::keep($taken, 1, 0, 0, 2)))->toBe(['2025-12-31', '2026-12-12'])
        ->and($dates(Retention::keep($taken, 2, 0, 0, 0)))->toBe(['2026-12-11', '2026-12-12']);
});

test('days without a backup do not count as days', function () {
    // Nothing was backed up for two weeks; the seven newest days that have a backup stay.
    $taken = dailyBackups('2026-11-20', 10);
    $taken[99] = CarbonImmutable::parse('2026-12-12 02:00:00');

    $kept = collect(Retention::keep($taken, 7, 0, 0, 0))->map(fn (int $id) => $taken[$id]->toDateString())->sort()->values();

    expect($kept->all())->toBe(['2026-11-15', '2026-11-16', '2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20', '2026-12-12']);
});

test('of several backups on one day the newest stands for the day', function () {
    $taken = [1 => CarbonImmutable::parse('2026-12-12 02:00'), 2 => CarbonImmutable::parse('2026-12-12 14:00'), 3 => CarbonImmutable::parse('2026-12-11 02:00'), 4 => CarbonImmutable::parse('2026-12-12 14:00')];

    expect(collect(Retention::keep($taken, 2, 0, 0, 0))->sort()->values()->all())->toBe([3, 4]);
});

test('the newest backup is never given up and nothing is kept of nothing', function () {
    expect(Retention::keep([5 => CarbonImmutable::parse('2026-12-12')], 0, 0, 0, 0))->toBe([5])
        ->and(Retention::keep([], 7, 4, 12, null))->toBe([]);
});

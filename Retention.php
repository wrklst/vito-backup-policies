<?php

namespace App\Vito\Plugins\Wrklst\VitoBackupPolicies;

use Carbon\CarbonInterface;

/**
 * Decides which backups of one schedule stay: the newest of each of the last days, weeks, months and years.
 *
 * A backup can stand for several periods at once, so the number that stays is at most the sum of the four and
 * usually less. Periods without a backup do not count: after a week without backups the seven newest days that have
 * one are kept, not nothing.
 */
final class Retention
{
    /** What is kept unless somebody sets other numbers: a year back, and no yearly backups beyond that. */
    public const array STANDARD = ['daily' => 7, 'weekly' => 4, 'monthly' => 12, 'yearly' => 0];

    /**
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            'daily' => ['nullable', 'integer', 'min:1', 'max:366'],
            'weekly' => ['nullable', 'integer', 'min:0', 'max:520'],
            'monthly' => ['nullable', 'integer', 'min:0', 'max:1200'],
            'yearly' => ['nullable', 'integer', 'min:0', 'max:100'],
        ];
    }

    /**
     * Such as "7 daily, 4 weekly, 12 monthly". What is not kept is not mentioned.
     */
    public static function describe(int $daily, int $weekly, int $monthly, ?int $yearly): string
    {
        $parts = array_filter([$daily > 0 ? "{$daily} daily" : null, $weekly > 0 ? "{$weekly} weekly" : null, $monthly > 0 ? "{$monthly} monthly" : null,
            $yearly === null ? 'one of every year' : ($yearly > 0 ? "{$yearly} yearly" : null)]);

        return $parts === [] ? 'the newest one' : implode(', ', $parts);
    }

    /**
     * @param  array<int, CarbonInterface>  $taken  When each backup was taken, by its ID.
     * @param  ?int  $yearly  How many years to keep one backup of; null keeps one of every year.
     * @return list<int> The IDs to keep.
     */
    public static function keep(array $taken, int $daily, int $weekly, int $monthly, ?int $yearly): array
    {
        // Newest first; among backups of the same moment the higher ID is the newer one.
        uksort($taken, fn (int $a, int $b): int => [$taken[$b]->getTimestamp(), $b] <=> [$taken[$a]->getTimestamp(), $a]);

        $keep = [];

        foreach ([['Y-m-d', $daily], ['o-\WW', $weekly], ['Y-m', $monthly], ['Y', $yearly]] as [$format, $limit]) {
            $periods = [];

            foreach ($taken as $id => $moment) {
                $period = $moment->format($format);

                if (isset($periods[$period])) {
                    continue;
                }

                if ($limit !== null && count($periods) >= $limit) {
                    break;
                }

                $periods[$period] = true;
                $keep[$id] = true;
            }
        }

        // Whatever the numbers say, the newest backup is never given up.
        if ($taken !== []) {
            $keep[array_key_first($taken)] = true;
        }

        return array_keys($keep);
    }
}

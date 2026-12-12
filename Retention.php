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

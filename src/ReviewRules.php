<?php

/**
 * The fixed rules behind "Items to review". They report recorded facts and recommend nothing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalAssistant;

use DateTimeImmutable;

final class ReviewRules
{
    /** Task statuses that need nothing more. */
    public const TASK_DONE = ['completed', 'cancelled', 'rejected', 'failed', 'entered-in-error'];

    /** @return list<ReviewItem> most important first */
    public static function items(Chart $chart, Period $period, DateTimeImmutable $now, int $referralDays): array
    {
        [$critical, $flagged] = self::labs($chart, $period);

        return [...$critical, ...$flagged, ...self::referrals($chart, $now, $referralDays), ...self::tasks($chart, $now), ...self::missing($chart)];
    }

    /**
     * What a rule could not judge, which must not pass for "nothing raised".
     *
     * @return list<string>
     */
    public static function unchecked(Chart $chart): array
    {
        $notes = [];
        $labs = array_filter(self::readings($chart), static fn(Reading $reading): bool => $reading->isFlagged() && $reading->time === null);
        if ($labs !== []) {
            $notes[] = count($labs) . ' flagged lab result(s) have no date, so R1 and R2 can\'t tell if they are in the period. See Results.';
        }
        $referrals = array_filter(Entry::all($chart, 'referrals'), static fn(Entry $entry): bool => $entry->status === 'active' && $entry->time === null);
        if ($referrals !== []) {
            $notes[] = count($referrals) . ' open referral(s) have no date, so R3 can\'t tell how old they are.';
        }

        return $notes;
    }

    /** @return list<Reading> every lab value */
    public static function readings(Chart $chart): array
    {
        $readings = [];
        foreach (($chart->sections['labs'] ?? null)->records ?? [] as $record) {
            array_push($readings, ...Reading::fromObservation($record));
        }

        return $readings;
    }

    /** @return array{list<ReviewItem>, list<ReviewItem>} R1 and R2 */
    private static function labs(Chart $chart, Period $period): array
    {
        $items = [[], []];
        $readings = array_filter(
            self::readings($chart),
            static fn(Reading $reading): bool => $reading->isFlagged() && $reading->time !== null && $reading->time >= $period->start
        );
        usort($readings, static fn(Reading $a, Reading $b): int => $b->time <=> $a->time);
        foreach ($readings as $reading) {
            $critical = $reading->isCritical();
            $items[$critical ? 0 : 1][] = new ReviewItem(
                $critical ? 'High' : 'Medium',
                $critical ? 'R1: lab result flagged HH or LL' : 'R2: lab result flagged',
                "{$reading->name} {$reading->shown()}, flagged {$reading->flag}"
                    . ($reading->status === 'final' ? '' : ' (' . Fhir::first($reading->status, 'status not sent') . ')'),
                $reading->date,
                $reading->recordId
            );
        }

        return $items;
    }

    /** @return list<ReviewItem> R3 */
    private static function referrals(Chart $chart, DateTimeImmutable $now, int $days): array
    {
        $limit = $now->setTime(0, 0)->modify("-{$days} days")->getTimestamp();
        $items = [];
        foreach (Entry::all($chart, 'referrals') as $referral) {
            if ($referral->status === 'active' && $referral->time !== null && $referral->time < $limit) {
                $items[] = new ReviewItem(
                    'Medium',
                    "R3: referral open more than {$days} days",
                    $referral->name . ($referral->detail === '' ? '' : " ({$referral->detail})") . '. No reply or completion is recorded in OpenEMR.',
                    $referral->date,
                    $referral->recordId
                );
            }
        }

        return $items;
    }

    /** @return list<ReviewItem> R4. A task is not late on the day it is due. */
    private static function tasks(Chart $chart, DateTimeImmutable $now): array
    {
        $today = $now->setTime(0, 0)->getTimestamp();
        $items = [];
        foreach (($chart->sections['tasks'] ?? null)->records ?? [] as $task) {
            [$due, $date] = Entry::due($task);
            if ($due !== null && $due < $today && !in_array(Fhir::text($task, 'status'), self::TASK_DONE, true)) {
                $name = Fhir::first(Fhir::text($task, 'description'), Fhir::concept($task['code'] ?? null), 'Unnamed task');
                $items[] = new ReviewItem('Medium', 'R4: open task past its due date', "{$name}, due {$date}", $date, Fhir::text($task, 'id'));
            }
        }

        return $items;
    }

    /** @return list<ReviewItem> R5 */
    private static function missing(Chart $chart): array
    {
        $items = [];
        foreach (Source::all() as $key => $source) {
            $section = $chart->sections[$key] ?? new Section(LoadStatus::Failed);
            if (!$section->isComplete()) {
                $items[] = new ReviewItem(
                    'Info',
                    'R5: records missing from this page',
                    trim("{$source->label}: {$section->status->label()}. " . implode(' ', $section->problems))
                );
            }
        }

        return $items;
    }
}

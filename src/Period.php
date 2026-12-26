<?php

/**
 * The period the Briefing covers.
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

final class Period
{
    public const CHOICES = ['encounter' => 'Since last encounter', '30' => '30 days', '90' => '90 days', '365' => '1 year'];
    /** Used when there is no last encounter to start from. */
    private const FALLBACK_DAYS = 90;

    /**
     * @param string $note why the period isn't the one asked for, or ''
     * @param Entry|null $lastEncounter whichever period was chosen
     */
    private function __construct(
        public readonly string $choice,
        public readonly int $start,
        public readonly string $note,
        public readonly ?Entry $lastEncounter,
    ) {
    }

    /**
     * @param string $choice a key of CHOICES, or 'custom' with a date
     * @param string|null $launchEncounter the encounter open in the chart at launch, which isn't the "last" one
     */
    public static function choose(string $choice, string $from, Chart $chart, ?string $launchEncounter, DateTimeImmutable $now): self
    {
        $today = $now->setTime(0, 0);
        $last = self::lastEncounter($chart, $launchEncounter, $today->getTimestamp());
        $days = static fn(int $days): int => $today->modify("-{$days} days")->getTimestamp();
        $note = '';
        if ($choice === 'custom') {
            $start = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) === 1 ? DateTimeImmutable::createFromFormat('!Y-m-d', $from, $now->getTimezone()) : false;
            if ($start !== false && $start->format('Y-m-d') === $from && $start <= $now) {
                return new self('custom', $start->getTimestamp(), '', $last);
            }
            $note = 'That start date can\'t be used. ';
        } elseif ($choice !== 'encounter' && isset(self::CHOICES[$choice])) {
            return new self($choice, $days((int)$choice), '', $last);
        }
        if ($last !== null && $last->time !== null) {
            return new self('encounter', $last->time, $note === '' ? '' : $note . 'Showing since the last encounter.', $last);
        }
        $encounters = $chart->sections['encounters'] ?? new Section(LoadStatus::Failed);
        $why = $encounters->isComplete() ? 'No earlier encounter is recorded.' : 'The last encounter can\'t be told, because encounters did not fully load.';

        return new self((string)self::FALLBACK_DAYS, $days(self::FALLBACK_DAYS), "{$note}{$why} Showing the last " . self::FALLBACK_DAYS . ' days.', null);
    }

    /** The most recent encounter before the one open at launch, or before today when none was open. */
    private static function lastEncounter(Chart $chart, ?string $launchEncounter, int $today): ?Entry
    {
        $encounters = Entry::all($chart, 'encounters');
        $before = $today;
        foreach ($encounters as $encounter) {
            if ($encounter->recordId === $launchEncounter && $encounter->time !== null) {
                $before = $encounter->time;
            }
        }
        foreach ($encounters as $encounter) {
            if ($encounter->time !== null && $encounter->time < $before && $encounter->recordId !== $launchEncounter) {
                return $encounter;
            }
        }

        return null;
    }
}

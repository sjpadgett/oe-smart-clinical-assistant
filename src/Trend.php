<?php

/**
 * The readings of one test in one unit.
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

/**
 * Values are compared only when their LOINC code and unit are both known and the same. Nothing is
 * converted, and a change is a number and a direction, never better or worse.
 */
final class Trend
{
    /** @param non-empty-list<Reading> $readings newest first, undated last */
    private function __construct(public readonly array $readings)
    {
    }

    /**
     * @param list<array<mixed>> $observations
     * @param bool $mergeRepeats list a value once when the server sends it twice. OpenEMR sends one
     *     oxygen saturation as two Observations; two equal lab results are two results.
     * @return list<self> by name
     */
    public static function all(array $observations, bool $mergeRepeats = false): array
    {
        $groups = [];
        $seen = [];
        foreach ($observations as $observation) {
            foreach (Reading::fromObservation($observation) as $reading) {
                $repeat = implode('|', [$reading->code, $reading->unit, $reading->time, $reading->value, $reading->flag, $reading->status]);
                if ($mergeRepeats && $reading->time !== null && isset($seen[$repeat])) {
                    continue;
                }
                $seen[$repeat] = true;
                $groups[($reading->code ?? 'name:' . $reading->name) . '|' . $reading->unit][] = $reading;
            }
        }
        $trends = [];
        foreach ($groups as $readings) {
            usort($readings, static fn(Reading $a, Reading $b): int => ($b->time ?? PHP_INT_MIN) <=> ($a->time ?? PHP_INT_MIN));
            $trends[] = new self($readings);
        }
        usort($trends, static fn(self $a, self $b): int => [strtolower($a->latest()->name), $a->latest()->unit]
            <=> [strtolower($b->latest()->name), $b->latest()->unit]);

        return $trends;
    }

    /** The newest reading that wasn't voided, or the newest when all were. */
    public function latest(): Reading
    {
        foreach ($this->readings as $reading) {
            if (!$reading->isVoid()) {
                return $reading;
            }
        }

        return $this->readings[0];
    }

    /** @return list<Reading> what can be compared and charted, oldest first */
    public function points(): array
    {
        if ($this->readings[0]->code === null || $this->readings[0]->unit === '') {
            return [];
        }

        return array_reverse(array_values(array_filter(
            $this->readings,
            static fn(Reading $reading): bool => $reading->number !== null && $reading->time !== null && !$reading->isVoid()
        )));
    }

    /** Why numbers are listed but not compared, or null when they are or there is nothing to compare. */
    public function notCompared(): ?string
    {
        $numbers = array_filter($this->readings, static fn(Reading $reading): bool => $reading->number !== null);
        if (count($numbers) < 2) {
            return null;
        }

        return match (true) {
            $this->readings[0]->code === null => 'Not compared: these results have no LOINC code.',
            $this->readings[0]->unit === '' => 'Not compared: no unit was sent.',
            default => null,
        };
    }

    /** The newest value against the one before it, or null when they can't be compared or ordered. */
    public function change(): ?string
    {
        $points = $this->points();
        $last = array_pop($points);
        $before = array_pop($points);
        // A newer text result or an undated one would make "latest" mean something else.
        if ($last === null || $before === null || $last !== $this->latest() || $last->time === $before->time) {
            return null;
        }
        $difference = round((float)$last->number - (float)$before->number, 6);
        if ($difference === 0.0) {
            return "No change since {$before->date}";
        }

        return ($difference > 0 ? 'Up ' : 'Down ') . Reading::number(abs($difference)) . " from {$before->value} on {$before->date}";
    }

    public function flagged(): int
    {
        return count(array_filter($this->readings, static fn(Reading $reading): bool => $reading->isFlagged()));
    }
}

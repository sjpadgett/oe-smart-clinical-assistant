<?php

/**
 * One value from an Observation, as recorded.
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
 * Nothing here is worked out from the value: the flag, status and range are what the server sent.
 */
final class Reading
{
    private const LOINC = 'http://loinc.org';

    /**
     * @param string|null $code the LOINC code, or null when there is none
     * @param float|null $number null when the value isn't a plain number
     * @param int|null $time null when the record has no usable date
     * @param string $date the date to show, or '' when there is none
     */
    private function __construct(
        public readonly string $recordId,
        public readonly ?string $code,
        public readonly string $name,
        public readonly string $unit,
        public readonly ?float $number,
        public readonly string $value,
        public readonly ?int $time,
        public readonly string $date,
        public readonly string $flag,
        public readonly string $status,
        public readonly string $range,
    ) {
    }

    /**
     * An Observation's own value and its components' values (blood pressure is sent as components).
     * An Observation with neither gives one reading without a value, unless it only groups others.
     *
     * @param array<mixed> $observation
     * @return list<self>
     */
    public static function fromObservation(array $observation): array
    {
        $readings = [];
        if (self::value($observation) !== null) {
            $readings[] = self::read($observation, $observation);
        }
        foreach (Fhir::items($observation, 'component') as $component) {
            if (self::value($component) !== null) {
                $readings[] = self::read($component, $observation);
            }
        }
        if ($readings === [] && Fhir::items($observation, 'hasMember') === []) {
            $readings[] = self::read($observation, $observation);
        }

        return $readings;
    }

    /** Entered in error or cancelled: listed, but never compared or charted. */
    public function isVoid(): bool
    {
        return in_array($this->status, ['entered-in-error', 'cancelled'], true);
    }

    public function isFlagged(): bool
    {
        return !$this->isVoid() && $this->flag !== '' && $this->flag !== 'N';
    }

    /** Flagged beyond the lab's panic limits. */
    public function isCritical(): bool
    {
        return !$this->isVoid() && array_intersect(explode(', ', $this->flag), ['HH', 'LL']) !== [];
    }

    /** The value with its unit. */
    public function shown(): string
    {
        return $this->value === '' ? 'No value sent' : trim($this->value . ' ' . $this->unit);
    }

    /**
     * @param array<mixed> $part the Observation, or one of its components
     * @param array<mixed> $observation
     */
    private static function read(array $part, array $observation): self
    {
        $concept = is_array($part['code'] ?? null) ? $part['code'] : [];
        $code = null;
        $name = '';
        foreach (Fhir::items($concept, 'coding') as $coding) {
            if ($code === null && ($coding['system'] ?? null) === self::LOINC && Fhir::text($coding, 'code') !== '') {
                $code = Fhir::text($coding, 'code');
                $name = Fhir::text($coding, 'display');
            }
        }
        $name = Fhir::first($name, Fhir::concept($concept));
        [$value, $unit, $number] = self::value($part) ?? ['', '', null];
        $period = $observation['effectivePeriod'] ?? null;
        [$time, $date] = Fhir::when(Fhir::first(Fhir::text($observation, 'effectiveDateTime'), Fhir::text($period, 'end'), Fhir::text($period, 'start')));

        return new self(
            Fhir::text($observation, 'id'),
            $code,
            $name !== '' ? $name : ($code ?? 'Unnamed result'),
            $unit,
            $number,
            $value,
            $time,
            $date,
            self::flag($part),
            Fhir::text($observation, 'status'),
            self::range($part),
        );
    }

    /**
     * @param array<mixed> $part
     * @return array{string, string, float|null}|null the value, its unit and its number, or null when there is none
     */
    private static function value(array $part): ?array
    {
        $quantity = $part['valueQuantity'] ?? null;
        if (is_array($quantity) && is_numeric($quantity['value'] ?? null)) {
            $comparator = Fhir::text($quantity, 'comparator');
            $unit = Fhir::text($quantity, 'unit');

            return [
                $comparator . self::number((float)$quantity['value']),
                $unit !== '' ? $unit : Fhir::text($quantity, 'code'),
                $comparator === '' ? (float)$quantity['value'] : null,
            ];
        }
        $text = Fhir::text($part, 'valueString');
        if ($text === '' && is_array($part['valueCodeableConcept'] ?? null)) {
            $text = Fhir::concept($part['valueCodeableConcept']);
        }

        return $text === '' ? null : [$text, '', null];
    }

    /** Without the noise of binary fractions. */
    public static function number(float $number): string
    {
        return (string)round($number, 6);
    }

    /** @param array<mixed> $part */
    private static function flag(array $part): string
    {
        $flags = [];
        foreach (Fhir::items($part, 'interpretation') as $interpretation) {
            $coding = Fhir::items($interpretation, 'coding')[0] ?? [];
            $flags[] = Fhir::first(Fhir::text($coding, 'code'), Fhir::concept($interpretation));
        }

        return implode(', ', array_filter($flags, static fn(string $flag): bool => $flag !== ''));
    }

    /** @param array<mixed> $part */
    private static function range(array $part): string
    {
        $range = Fhir::items($part, 'referenceRange')[0] ?? [];
        if (Fhir::text($range, 'text') !== '') {
            return Fhir::text($range, 'text');
        }
        $limit = static fn(string $end): ?string => is_array($range[$end] ?? null) && is_numeric($range[$end]['value'] ?? null)
            ? self::number((float)$range[$end]['value']) : null;
        [$low, $high] = [$limit('low'), $limit('high')];

        return match (true) {
            $low !== null && $high !== null => "{$low} to {$high}",
            $low !== null => "{$low} or more",
            $high !== null => "{$high} or less",
            default => '',
        };
    }
}

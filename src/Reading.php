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

use DateTimeImmutable;
use DateTimeZone;
use Exception;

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
        foreach (self::items($observation['component'] ?? null) as $component) {
            if (self::value($component) !== null) {
                $readings[] = self::read($component, $observation);
            }
        }
        if ($readings === [] && self::items($observation['hasMember'] ?? null) === []) {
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
        foreach (self::items($concept['coding'] ?? null) as $coding) {
            if ($code === null && ($coding['system'] ?? null) === self::LOINC && self::text($coding, 'code') !== '') {
                $code = self::text($coding, 'code');
                $name = self::text($coding, 'display');
            }
        }
        $name = $name !== '' ? $name : self::text($concept, 'text');
        [$value, $unit, $number] = self::value($part) ?? ['', '', null];
        [$time, $date] = self::when($observation);

        return new self(
            self::text($observation, 'id'),
            $code,
            $name !== '' ? $name : ($code ?? 'Unnamed result'),
            $unit,
            $number,
            $value,
            $time,
            $date,
            self::flag($part),
            self::text($observation, 'status'),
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
            $comparator = self::text($quantity, 'comparator');
            $unit = self::text($quantity, 'unit');

            return [
                $comparator . self::number((float)$quantity['value']),
                $unit !== '' ? $unit : self::text($quantity, 'code'),
                $comparator === '' ? (float)$quantity['value'] : null,
            ];
        }
        $text = self::text($part, 'valueString');
        if ($text === '' && is_array($part['valueCodeableConcept'] ?? null)) {
            $text = self::concept($part['valueCodeableConcept']);
        }

        return $text === '' ? null : [$text, '', null];
    }

    /** Without the noise of binary fractions. */
    public static function number(float $number): string
    {
        return (string)round($number, 6);
    }

    /**
     * @param array<mixed> $observation
     * @return array{int|null, string}
     */
    private static function when(array $observation): array
    {
        $period = is_array($observation['effectivePeriod'] ?? null) ? $observation['effectivePeriod'] : [];
        $sent = self::text($observation, 'effectiveDateTime');
        $sent = self::first($sent, self::text($period, 'end'), self::text($period, 'start'));
        $zone = new DateTimeZone(Config::timezone());
        $dateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $sent) === 1;
        if (!$dateOnly && preg_match('/^\d{4}-\d{2}-\d{2}T/', $sent) !== 1) {
            return [null, $sent];
        }
        try {
            $time = (new DateTimeImmutable($sent, $zone))->setTimezone($zone);
        } catch (Exception) {
            return [null, $sent];
        }

        return [$time->getTimestamp(), $time->format($dateOnly ? 'Y-m-d' : 'Y-m-d H:i')];
    }

    /** @param array<mixed> $part */
    private static function flag(array $part): string
    {
        $flags = [];
        foreach (self::items($part['interpretation'] ?? null) as $interpretation) {
            $coding = self::items($interpretation['coding'] ?? null)[0] ?? [];
            $flags[] = self::first(self::text($coding, 'code'), self::concept($interpretation));
        }

        return implode(', ', array_filter($flags, static fn(string $flag): bool => $flag !== ''));
    }

    /** @param array<mixed> $part */
    private static function range(array $part): string
    {
        $range = self::items($part['referenceRange'] ?? null)[0] ?? [];
        if (self::text($range, 'text') !== '') {
            return self::text($range, 'text');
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

    /** @param array<mixed> $concept */
    private static function concept(array $concept): string
    {
        $coding = self::items($concept['coding'] ?? null)[0] ?? [];

        return self::first(self::text($concept, 'text'), self::text($coding, 'display'), self::text($coding, 'code'));
    }

    /** The first that isn't empty. */
    private static function first(string ...$texts): string
    {
        foreach ($texts as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /** @param array<mixed> $data */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? trim($data[$key]) : '';
    }

    /** @return list<array<mixed>> */
    private static function items(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, is_array(...))) : [];
    }
}

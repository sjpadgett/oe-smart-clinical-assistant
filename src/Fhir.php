<?php

/**
 * Reads values out of decoded FHIR, where anything may be missing or the wrong type.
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

final class Fhir
{
    /** Codings that say a value is unknown. They aren't names for anything. */
    private const UNKNOWN = [
        'http://terminology.hl7.org/CodeSystem/data-absent-reason',
        'http://terminology.hl7.org/CodeSystem/v3-NullFlavor',
    ];

    public static function text(mixed $data, string $key): string
    {
        return is_array($data) && is_string($data[$key] ?? null) ? trim($data[$key]) : '';
    }

    /** @return array<mixed> */
    public static function map(mixed $data, string $key): array
    {
        return is_array($data) && is_array($data[$key] ?? null) ? $data[$key] : [];
    }

    /** @return list<array<mixed>> the elements of a list that are objects */
    public static function items(mixed $data, string $key): array
    {
        return array_values(array_filter(self::map($data, $key), is_array(...)));
    }

    /** The first that isn't empty. */
    public static function first(string ...$texts): string
    {
        foreach ($texts as $text) {
            if ($text !== '') {
                return $text;
            }
        }

        return '';
    }

    /** A CodeableConcept in words, or '' when it is missing or says the value is unknown. */
    public static function concept(mixed $concept): string
    {
        $words = self::text($concept, 'text');
        foreach (self::items($concept, 'coding') as $coding) {
            if (!in_array(self::text($coding, 'system'), self::UNKNOWN, true)) {
                $words = self::first($words, self::text($coding, 'display'), self::text($coding, 'code'));
            }
        }

        return $words;
    }

    /** The code of a CodeableConcept's first coding. */
    public static function code(mixed $concept): string
    {
        return self::text(self::items($concept, 'coding')[0] ?? null, 'code');
    }

    /**
     * OpenEMR writes a stored local time with the offset in force today, not on that date, so a summer time
     * read in winter is an hour out, and a winter date read in summer falls on the day before. When a time
     * has today's offset but its own date had another, the clock time is what was stored.
     *
     * @param int|null $now for tests
     * @return array{int|null, string} when it was and how to show it. The time is null unless the whole
     *     date was sent; whatever was sent is still shown.
     */
    public static function when(string $sent, ?int $now = null): array
    {
        static $zone = null;
        $zone = $zone instanceof DateTimeZone ? $zone : new DateTimeZone(Config::timezone());
        $dateOnly = preg_match('/^\d{4}-\d{2}-\d{2}$/D', $sent) === 1;
        if (!$dateOnly && preg_match('/^\d{4}-\d{2}-\d{2}T/', $sent) !== 1) {
            return [null, $sent];
        }
        try {
            $time = new DateTimeImmutable($sent, $zone);
            $offset = $time->getOffset();
            if ($offset === $zone->getOffset(new DateTimeImmutable('@' . ($now ?? time()))) && $offset !== $zone->getOffset($time)) {
                $time = new DateTimeImmutable($time->format('Y-m-d H:i:s'), $zone);
            }
            $time = $time->setTimezone($zone);
        } catch (Exception) {
            return [null, $sent];
        }

        // OpenEMR sends a date it keeps without a time as midnight.
        return [$time->getTimestamp(), $time->format($dateOnly || $time->format('H:i:s') === '00:00:00' ? 'Y-m-d' : 'Y-m-d H:i')];
    }
}

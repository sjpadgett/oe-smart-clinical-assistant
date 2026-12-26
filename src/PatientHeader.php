<?php

/**
 * The patient's identity for the page header.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalAssistant;

use DateTimeImmutable;

final class PatientHeader
{
    private const UNKNOWN = 'not recorded';

    private function __construct(
        public readonly string $name,
        public readonly string $birthDate,
        public readonly string $age,
        public readonly string $sex,
        public readonly string $recordNumber,
    ) {
    }

    /** @param array<mixed> $patient */
    public static function from(array $patient, DateTimeImmutable $today): self
    {
        $birthDate = is_string($patient['birthDate'] ?? null) ? $patient['birthDate'] : '';

        return new self(
            self::name($patient) ?? 'Name ' . self::UNKNOWN,
            $birthDate !== '' ? $birthDate : self::UNKNOWN,
            self::age($birthDate, $patient, $today),
            is_string($patient['gender'] ?? null) ? ucfirst($patient['gender']) : self::UNKNOWN,
            self::recordNumber($patient) ?? self::UNKNOWN,
        );
    }

    /** @param array<mixed> $patient */
    private static function name(array $patient): ?string
    {
        $names = array_values(array_filter(is_array($patient['name'] ?? null) ? $patient['name'] : [], is_array(...)));
        $official = array_values(array_filter($names, static fn(array $name): bool => ($name['use'] ?? null) === 'official'));
        $name = $official[0] ?? $names[0] ?? [];
        $given = array_filter(is_array($name['given'] ?? null) ? $name['given'] : [], is_string(...));
        $family = is_string($name['family'] ?? null) ? [$name['family']] : [];
        $full = trim(implode(' ', [...$given, ...$family]));
        if ($full === '' && is_string($name['text'] ?? null)) {
            $full = trim($name['text']);
        }

        return $full !== '' ? $full : null;
    }

    /** @param array<mixed> $patient */
    private static function age(string $birthDate, array $patient, DateTimeImmutable $today): string
    {
        if (is_string($patient['deceasedDateTime'] ?? null) || ($patient['deceasedBoolean'] ?? null) === true) {
            return 'deceased';
        }
        $born = DateTimeImmutable::createFromFormat('!Y-m-d', $birthDate);
        if ($born === false || $born > $today) {
            return 'age unknown';
        }
        $age = $born->diff($today);

        return match (true) {
            $age->y >= 2 => "{$age->y} years",
            $age->y * 12 + $age->m >= 1 => ($age->y * 12 + $age->m) . ' months',
            default => "{$age->d} days",
        };
    }

    /**
     * OpenEMR sends the patient's external ID with type PT. Never falls back to another
     * identifier, which could be a Social Security number.
     *
     * @param array<mixed> $patient
     */
    private static function recordNumber(array $patient): ?string
    {
        foreach (['MR', 'PT'] as $wanted) {
            foreach (is_array($patient['identifier'] ?? null) ? $patient['identifier'] : [] as $identifier) {
                $type = is_array($identifier) && is_array($identifier['type'] ?? null) ? $identifier['type'] : [];
                $codes = array_column(array_filter(is_array($type['coding'] ?? null) ? $type['coding'] : [], is_array(...)), 'code');
                if (is_array($identifier) && in_array($wanted, $codes, true) && is_scalar($identifier['value'] ?? null)) {
                    return (string)$identifier['value'];
                }
            }
        }

        return null;
    }
}

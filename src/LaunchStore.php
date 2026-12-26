<?php

/**
 * Launches kept in the PHP session, each under its own id.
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

/**
 * Keyed by launch, so two patients open in two windows never share a token, a patient or records.
 */
final class LaunchStore
{
    private const LAUNCHES = 'launches';
    private const STATES = 'states';
    private const MAX_LAUNCHES = 8;
    /** How long a sign-in may take. */
    private const SIGN_IN_SECONDS = 900;

    /** @param array<string, mixed> $record */
    public static function create(array $record, string $state): string
    {
        self::prune();
        $id = Smart::randomToken(18);
        $launches = [$id => ['expires_at' => time() + self::SIGN_IN_SECONDS, 'csrf' => Smart::randomToken()] + $record] + self::launches();
        $_SESSION[self::LAUNCHES] = array_slice($launches, 0, self::MAX_LAUNCHES, true);
        $_SESSION[self::STATES] = [$state => $id] + self::states();

        return $id;
    }

    /** @return array<mixed>|null the launch, unless it is unknown or has expired */
    public static function get(string $id): ?array
    {
        self::prune();

        return self::launches()[$id] ?? null;
    }

    /** @param array<string, mixed> $values */
    public static function update(string $id, array $values): void
    {
        $launches = self::launches();
        if (isset($launches[$id])) {
            $launches[$id] = $values + $launches[$id];
            $_SESSION[self::LAUNCHES] = $launches;
        }
    }

    public static function forget(string $id): void
    {
        $launches = self::launches();
        unset($launches[$id]);
        $_SESSION[self::LAUNCHES] = $launches;
    }

    /** A sign-in's state value works once. */
    public static function consumeState(string $state): ?string
    {
        $states = self::states();
        $id = $states[$state] ?? null;
        unset($states[$state]);
        $_SESSION[self::STATES] = $states;

        return $id;
    }

    /** Drops expired launches, with their tokens and records. */
    private static function prune(): void
    {
        $live = array_filter(self::launches(), static fn(array $launch): bool => ($launch['expires_at'] ?? 0) > time());
        $_SESSION[self::LAUNCHES] = $live;
        $_SESSION[self::STATES] = array_filter(self::states(), static fn(string $id): bool => isset($live[$id]));
    }

    /** @return array<string, array<mixed>> */
    private static function launches(): array
    {
        $launches = [];
        $stored = $_SESSION[self::LAUNCHES] ?? null;
        foreach (is_array($stored) ? $stored : [] as $id => $launch) {
            if (is_array($launch)) {
                $launches[(string)$id] = $launch;
            }
        }

        return $launches;
    }

    /** @return array<string, string> */
    private static function states(): array
    {
        $states = [];
        $stored = $_SESSION[self::STATES] ?? null;
        foreach (is_array($stored) ? $stored : [] as $state => $id) {
            if (is_string($id)) {
                $states[(string)$state] = $id;
            }
        }

        return $states;
    }
}

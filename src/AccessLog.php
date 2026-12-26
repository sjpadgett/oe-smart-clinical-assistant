<?php

/**
 * The access log: who loaded which kinds of records, and how it went.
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

/** Never holds names, clinical values, tokens or search queries. */
final class AccessLog
{
    /** @param array<string, mixed> $details */
    public static function write(string $event, string $launchId, string $user, array $details = []): void
    {
        $line = json_encode([
            'time' => gmdate('c'),
            'event' => $event,
            // The launch id opens the launch in its own browser session, so only its hash is kept.
            'launch' => substr(hash('sha256', $launchId), 0, 12),
            'user' => $user,
        ] + $details, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if (file_put_contents(Config::dataDir() . '/access.log', $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('Clinical Assistant: the access log could not be written.');
        }
    }

    /** @return array<string, string> source key => status, for the log */
    public static function outcomes(Chart $chart): array
    {
        return array_map(static fn(Section $section): string => $section->status->value, $chart->sections);
    }
}

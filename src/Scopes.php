<?php

/**
 * The scopes the app asks for, and what the granted ones allow.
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

final class Scopes
{
    /** @return list<string> read-only scopes for the patient and every source */
    private static function reads(): array
    {
        $types = array_column(Source::all(), 'type');

        return array_values(array_unique(array_map(static fn(string $type): string => "user/{$type}.rs", ['Patient', ...$types])));
    }

    /** @return list<string> everything registered: chart launch and standalone launch */
    public static function registration(): array
    {
        return ['openid', 'fhirUser', 'launch', 'launch/patient', ...self::reads()];
    }

    /** What one launch asks for, limited to what the client was registered with. */
    public static function forLaunch(string $registered, bool $fromChart): string
    {
        $wanted = ['openid', 'fhirUser', $fromChart ? 'launch' : 'launch/patient', ...self::reads()];

        return implode(' ', array_intersect($wanted, explode(' ', $registered)));
    }

    /**
     * How much of a source the granted scopes allow. A scope with a filter (?category=...) covers
     * a source whole only when it names the category the source searches.
     */
    public static function access(string $granted, Source $source): Access
    {
        $access = Access::None;
        foreach (explode(' ', $granted) as $scope) {
            if (preg_match('~^user/(\*|[A-Za-z]+)\.([a-z]+|\*)(?:\?(.+))?$~', $scope, $match) !== 1) {
                continue;
            }
            $searches = in_array($match[2], ['read', '*'], true) || preg_match('~^c?r?u?d?s$~', $match[2]) === 1;
            if (!$searches || ($match[1] !== '*' && $match[1] !== $source->type)) {
                continue;
            }
            $filter = $match[3] ?? '';
            if ($filter === '' || ($source->category !== null && str_starts_with($filter, 'category=') && str_ends_with($filter, '|' . $source->category))) {
                return Access::Full;
            }
            $access = Access::Limited;
        }

        return $access;
    }
}

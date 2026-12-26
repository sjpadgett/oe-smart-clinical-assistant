<?php

/**
 * One loaded record, exactly as OpenEMR sent it.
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

final class SourceTab
{
    /** Looks only in the records already loaded and checked for this launch's patient. */
    public static function render(Chart $chart, string $id): string
    {
        foreach (Source::all() as $key => $source) {
            foreach (($chart->sections[$key] ?? null)->records ?? [] as $record) {
                if (($record['id'] ?? null) === $id) {
                    return '<h1>Source record</h1><p>' . h($source->label) . ': ' . h($source->type . '/' . $id) . '</p><pre>'
                        . h((string)json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre>';
                }
            }
        }

        return '<h1>Source record</h1><p class="notice" role="alert">That record is not in the data loaded for this patient.</p>';
    }
}

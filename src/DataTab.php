<?php

/**
 * The Data tab: what was asked for, what came back, and what is missing.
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

final class DataTab
{
    public static function render(Chart $chart): string
    {
        $html = '<h1>Data</h1>' . ($chart->isComplete()
            ? '<p>Every kind of record loaded.</p>'
            : '<p class="notice" role="alert">Some records are missing from this page. Check the chart for anything not marked Loaded.</p>')
            . '<table><thead><tr><th scope="col">Records</th><th scope="col">Status</th><th scope="col">Found</th>'
            . '<th scope="col">Period</th><th scope="col">Details</th></tr></thead><tbody>';
        foreach (Source::all() as $key => $source) {
            $section = $chart->sections[$key] ?? new Section(LoadStatus::Failed);
            $count = count($section->records);
            $answered = in_array($section->status, [LoadStatus::Loaded, LoadStatus::Partial], true);
            $found = $answered ? $section->emptyText() : 'Unknown';
            $period = $section->since === null ? 'All dates' : 'Since ' . $section->since;
            $html .= '<tr class="' . $section->status->value . '"><th scope="row">' . h($source->label)
                . ' <span class="type">' . h($source->type) . '</span></th>'
                . '<td>' . h($section->status->label()) . '</td>'
                . '<td>' . h($count > 0 ? (string)$count : $found) . '</td>'
                . '<td>' . h($answered ? $period : '') . '</td>'
                . '<td>' . h(implode(' ', $section->problems)) . '</td></tr>';
        }

        $dated = array_filter($chart->sections, static fn(Section $section): bool => $section->since !== null);

        return $html . '</tbody></table>' . ($dated === [] ? ''
            : '<p>Where a period starts with "Since", records without a date are not included. Load all dates from Results to include them.</p>');
    }
}

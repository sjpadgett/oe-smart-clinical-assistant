<?php

/**
 * The Timeline tab: dated records of several kinds in one list, newest first.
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

final class TimelineTab
{
    /** What each kind's date means. The kinds are source keys, in the order of the filter. */
    private const DATES = [
        'encounters' => 'visit',
        'reports' => 'reported',
        'medications' => 'added',
        'conditions' => 'recorded',
        'referrals' => 'referred',
        'questionnaires' => 'answered',
    ];

    /** @param string $type a kind to show alone; anything else shows them all */
    public static function render(Chart $chart, Launch $launch, string $type): string
    {
        $type = isset(self::DATES[$type]) ? $type : '';
        $sources = Source::all();
        $links = self::choice($launch, '', 'All', $type);
        $warnings = '';
        $since = null;
        $entries = [];
        $complete = true;
        foreach (array_keys(self::DATES) as $key) {
            $section = $chart->sections[$key] ?? new Section(LoadStatus::Failed);
            $links .= self::choice($launch, $key, $sources[$key]->label . ' (' . count($section->records) . ($section->isComplete() ? '' : ', incomplete') . ')', $type);
            if ($type !== '' && $type !== $key) {
                continue;
            }
            if (!$section->isComplete()) {
                $complete = false;
                $warnings .= '<p class="notice" role="alert">' . h(implode(' ', ["{$sources[$key]->label}: {$section->status->label()}.", ...$section->problems])) . '</p>';
            }
            if ($section->since !== null) {
                $since = $section->since;
                $warnings .= '<p class="notice">' . h("{$sources[$key]->label} are loaded only from {$since}, and those without a date are not included.") . '</p>';
            }
            array_push($entries, ...Entry::all($chart, $key));
        }

        $dated = '';
        $undated = '';
        $year = '';
        foreach (Entry::sorted($entries) as $entry) {
            if ($entry->time === null) {
                $undated .= self::row($entry, $sources[$entry->source]->label, $launch, $entry->date !== '' ? "{$entry->date} (incomplete date)" : 'Date not recorded');
                continue;
            }
            if (substr($entry->date, 0, 4) !== $year) {
                $year = substr($entry->date, 0, 4);
                $dated .= '<tr class="year"><th scope="rowgroup" colspan="5">' . h($year) . '</th></tr>';
            }
            $dated .= self::row($entry, $sources[$entry->source]->label, $launch, $entry->date);
        }
        $headings = ['Date', 'Type', 'Record', 'Status', 'Source'];
        $empty = match (true) {
            !$complete => 'Nothing to list, but some records did not load',
            $undated !== '' => 'None dated',
            $since !== null => ($type === '' ? 'None recorded, and no report dated since ' : 'None dated since ') . $since,
            default => 'None recorded',
        };

        return '<h1>Timeline</h1><nav class="choices" aria-label="Type">' . $links . '</nav>' . $warnings
            . ($dated === '' ? '<p>' . h($empty) . '</p>' : View::table($headings, $dated))
            . ($undated === '' ? '' : '<h2>Without a full date</h2>' . View::table($headings, $undated));
    }

    private static function choice(Launch $launch, string $key, string $label, string $current): string
    {
        return '<a href="index.php?' . h(http_build_query(['lid' => $launch->id, 'tab' => 'timeline'] + ($key === '' ? [] : ['type' => $key]))) . '"'
            . ($key === $current ? ' aria-current="true"' : '') . '>' . h($label) . '</a>';
    }

    private static function row(Entry $entry, string $kind, Launch $launch, string $date): string
    {
        $status = $entry->source === 'encounters' ? '' : Fhir::first($entry->status, 'not sent');

        return '<tr' . ($entry->isVoid() ? ' class="void"' : '') . '><td>' . h($date) . '<span class="type">' . h(self::DATES[$entry->source] ?? '') . '</span></td>'
            . '<td>' . h($kind) . '</td><td>' . h($entry->name) . ($entry->detail === '' ? '' : '<span class="type">' . h($entry->detail) . '</span>') . '</td>'
            . '<td>' . h($status) . '</td><td>' . View::sourceLink($launch, $entry->recordId) . '</td></tr>';
    }
}

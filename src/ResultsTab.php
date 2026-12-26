<?php

/**
 * The Results tab: lab results and vital signs, by test and unit.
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

final class ResultsTab
{
    /** Tables longer than this start folded. */
    private const OPEN_ROWS = 5;

    public static function render(Chart $chart, Launch $launch): string
    {
        $labs = $chart->sections['labs'] ?? new Section(LoadStatus::Failed);
        $vitals = $chart->sections['vitals'] ?? new Section(LoadStatus::Failed);
        $since = $labs->since ?? $vitals->since;

        return '<h1>Results</h1>' . ($since === null ? '' : '<div class="period"><p>Showing results dated since ' . h($since)
            . '. Older results, and results without a date, are not shown.</p>'
            . View::action($launch, 'refresh.php', 'Load all dates', ['all' => '1', 'tab' => 'results']) . '</div>')
            . self::section('Lab results', $labs, Trend::all($labs->records), $launch, true)
            . self::section('Vital signs', $vitals, Trend::all($vitals->records, true), $launch, false);
    }

    /** @param list<Trend> $trends */
    private static function section(string $title, Section $section, array $trends, Launch $launch, bool $lab): string
    {
        $html = '<h2>' . h($title) . '</h2>';
        if (!$section->isComplete()) {
            $html .= '<p class="notice" role="alert">' . h(implode(' ', [$section->status->label() . '.', ...$section->problems])) . '</p>';
        }
        // OpenEMR sends every vital sign it has a field for, filled in or not.
        $blank = $lab ? [] : array_filter($trends, static fn(Trend $trend): bool => $trend->latest()->value === '');
        $trends = array_values(array_udiff($trends, $blank, static fn(Trend $a, Trend $b): int => spl_object_id($a) <=> spl_object_id($b)));
        if ($trends === []) {
            return $html . '<p>' . h($blank === [] ? $section->emptyText() : 'No values recorded in the vital signs that loaded.') . '</p>';
        }
        foreach ($trends as $trend) {
            $html .= self::trend($trend, $launch, $lab);
        }

        return $html;
    }

    private static function trend(Trend $trend, Launch $launch, bool $lab): string
    {
        $latest = $trend->latest();
        $count = count($trend->readings);
        $note = $trend->change() ?? $trend->notCompared();
        $rows = '';
        foreach ($trend->readings as $reading) {
            $rows .= '<tr' . ($reading->isVoid() ? ' class="void"' : '') . '><td>' . h($reading->date !== '' ? $reading->date : 'Date not recorded') . '</td>'
                . '<td>' . h($reading->shown()) . '</td>'
                . '<td>' . self::flag($reading) . '</td>'
                . ($lab ? '<td>' . h($reading->range !== '' ? $reading->range : 'Not supplied by the API') . '</td>' : '')
                . '<td>' . h($reading->status !== '' ? $reading->status : 'not sent') . '</td>'
                . '<td><a href="index.php?' . h(http_build_query(['lid' => $launch->id, 'tab' => 'source', 'id' => $reading->recordId])) . '">Source</a></td></tr>';
        }
        $table = '<table><thead><tr><th scope="col">' . ($lab ? 'Reported' : 'Date') . '</th><th scope="col">Value</th><th scope="col">Flag</th>'
            . ($lab ? '<th scope="col">Range</th>' : '') . '<th scope="col">Status</th><th scope="col">Record</th></tr></thead><tbody>' . $rows . '</tbody></table>';
        $flagged = $trend->flagged();

        return '<section class="trend"><h3>' . h($latest->name) . ' <span class="type">' . h($latest->code === null ? 'No LOINC code' : 'LOINC ' . $latest->code) . '</span></h3>'
            . '<p><strong>' . h($latest->shown()) . '</strong> ' . self::flag($latest) . ' <span class="when">' . h($latest->date !== '' ? $latest->date : 'Date not recorded')
            . ($latest->isVoid() ? ', ' . h($latest->status) : '') . '</span>' . ($note === null ? '' : '<br>' . h($note)) . '</p>'
            . TrendChart::render($trend)
            . ($count <= self::OPEN_ROWS ? $table : "<details><summary>All {$count} results" . ($flagged > 0 ? ", {$flagged} flagged" : '') . "</summary>{$table}</details>")
            . '</section>';
    }

    private static function flag(Reading $reading): string
    {
        return $reading->flag === '' ? '' : '<span' . ($reading->isFlagged() ? ' class="flagged"' : '') . '>' . h($reading->flag) . '</span>';
    }
}

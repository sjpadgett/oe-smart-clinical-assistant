<?php

/**
 * A small line chart, drawn as SVG on the server so the page needs no chart script.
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

final class TrendChart
{
    private const WIDTH = 640;
    private const HEIGHT = 150;
    private const LEFT = 60;
    private const RIGHT = 30;
    private const TOP = 24;
    private const BOTTOM = 28;

    /** The chart, or '' when there are fewer than two dates to join. */
    public static function render(Trend $trend): string
    {
        $points = $trend->points();
        $times = array_map(static fn(Reading $reading): int => (int)$reading->time, $points);
        $values = array_map(static fn(Reading $reading): float => (float)$reading->number, $points);
        if ($times === [] || $values === [] || count(array_unique($times)) < 2) {
            return '';
        }
        [$first, $last, $low, $high] = [min($times), max($times), min($values), max($values)];
        [$bottom, $right] = [self::HEIGHT - self::BOTTOM, self::WIDTH - self::RIGHT];
        $x = static fn(int $time): float => round(self::LEFT + ($time - $first) / ($last - $first) * ($right - self::LEFT), 1);
        $y = static fn(float $value): float => $high === $low
            ? (self::TOP + $bottom) / 2
            : round($bottom - ($value - $low) / ($high - $low) * ($bottom - self::TOP), 1);

        $grid = '';
        foreach (array_unique([$high, $low], SORT_REGULAR) as $value) {
            $grid .= '<line class="grid" x1="' . self::LEFT . '" x2="' . $right . '" y1="' . $y($value) . '" y2="' . $y($value) . '"/>'
                . '<text x="' . (self::LEFT - 10) . '" y="' . ($y($value) + 4) . '" text-anchor="end">' . h(Reading::number($value)) . '</text>';
        }
        $line = [];
        $marks = '';
        foreach ($points as $index => $point) {
            [$px, $py] = [$x($times[$index]), $y($values[$index])];
            $line[] = "{$px},{$py}";
            $label = $point->shown() . ', ' . $point->date . ($point->isFlagged() ? ', flag ' . $point->flag : '');
            // The larger, unseen circle makes the point easier to hover.
            $marks .= '<g><title>' . h($label) . '</title><circle class="hit" cx="' . $px . '" cy="' . $py . '" r="12"/>'
                . '<circle class="point" cx="' . $px . '" cy="' . $py . '" r="4"/>'
                . ($point->isFlagged() ? '<text class="flag" x="' . $px . '" y="' . ($py - 9) . '" text-anchor="middle">' . h($point->flag) . '</text>' : '')
                . '</g>';
        }
        $summary = $trend->latest()->name . ': ' . count($points) . ' values from ' . $points[0]->date . ' to ' . $points[count($points) - 1]->date
            . '. The values are in the table.';

        return '<svg class="chart" viewBox="0 0 ' . self::WIDTH . ' ' . self::HEIGHT . '" role="img" aria-label="' . h($summary) . '">' . $grid
            . '<text x="' . self::LEFT . '" y="' . (self::HEIGHT - 6) . '">' . h(substr($points[0]->date, 0, 10)) . '</text>'
            . '<text x="' . $right . '" y="' . (self::HEIGHT - 6) . '" text-anchor="end">' . h(substr($points[count($points) - 1]->date, 0, 10)) . '</text>'
            . '<polyline class="line" points="' . implode(' ', $line) . '"/>' . $marks . '</svg>';
    }
}

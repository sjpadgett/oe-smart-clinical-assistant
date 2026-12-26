<?php

/**
 * Page chrome.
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
use DateTimeZone;

final class View
{
    public static function header(string $title): void
    {
        Session::securityHeaders();
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . h($title . ' · ' . Config::APP_NAME) . '</title>'
            . '<link rel="stylesheet" href="assets/app.css"><script src="assets/app.js" defer></script></head><body>';
    }

    public static function footer(): void
    {
        echo '<footer>Check the source record before acting.</footer></body></html>';
    }

    public static function error(int $status, string $title, string $message): never
    {
        http_response_code($status);
        self::header($title);
        echo '<main><h1>' . h($title) . '</h1><p class="notice" role="alert">' . h($message) . '</p></main>';
        self::footer();
        exit;
    }

    /**
     * The bar that names the patient on every page. It is always shown, even when OpenEMR shows
     * its own banner: the app may be on another screen from the chart.
     *
     * @param array<string, string> $query what else the tab needs to show the same thing after Refresh
     */
    public static function patientBar(Launch $launch, Chart $chart, DateTimeImmutable $now, string $tab, array $query = []): string
    {
        $patient = PatientHeader::from($chart->patient, $now);
        $links = '';
        foreach (['briefing' => 'Briefing', 'timeline' => 'Timeline', 'results' => 'Results', 'data' => 'Data'] as $key => $label) {
            $links .= '<a href="index.php?' . h(http_build_query(['lid' => $launch->id, 'tab' => $key])) . '"'
                . ($key === $tab ? ' aria-current="page"' : '') . '>' . $label . '</a>';
        }

        return '<header class="patient"><div><strong class="name">' . h($patient->name) . '</strong> '
            . '<span>Born ' . h($patient->birthDate) . ' (' . h($patient->age) . ')</span> '
            . '<span>Sex: ' . h($patient->sex) . '</span> <span>MRN: ' . h($patient->recordNumber) . '</span></div>'
            . '<div class="actions">' . self::action($launch, 'refresh.php', 'Refresh', ['tab' => $tab] + $query)
            . self::action($launch, 'close.php', 'Close') . '</div>'
            . '<p class="lock">Locked to this patient. To change patients, launch again from the chart.<br>'
            . 'Data loaded ' . h(self::time($chart->loadedAt)) . '</p><nav>' . $links . '</nav></header>';
    }

    /**
     * A button that posts to one of the app's pages.
     *
     * @param array<string, string> $fields
     */
    public static function action(Launch $launch, string $script, string $label, array $fields = []): string
    {
        $html = '<form method="post" action="' . h($script) . '">';
        foreach (['lid' => $launch->id, 'csrf' => $launch->csrf] + $fields as $name => $value) {
            $html .= '<input type="hidden" name="' . h($name) . '" value="' . h($value) . '">';
        }

        return $html . '<button type="submit">' . h($label) . '</button></form>';
    }

    /**
     * @param list<string> $headings
     * @param string $rows the body's rows, already escaped
     */
    public static function table(array $headings, string $rows): string
    {
        $cells = implode('', array_map(static fn(string $heading): string => '<th scope="col">' . h($heading) . '</th>', $headings));

        return '<table><thead><tr>' . $cells . '</tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    /** A link to the record a statement came from. */
    public static function sourceLink(Launch $launch, string $id): string
    {
        return '<a href="index.php?' . h(http_build_query(['lid' => $launch->id, 'tab' => 'source', 'id' => $id])) . '">Source</a>';
    }

    public static function time(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone(Config::timezone()))
            ->format('Y-m-d H:i T');
    }
}

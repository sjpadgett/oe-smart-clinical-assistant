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
     */
    public static function patientBar(Launch $launch, Chart $chart, DateTimeImmutable $now): string
    {
        $patient = PatientHeader::from($chart->patient, $now);
        $action = static fn(string $script, string $label): string => '<form method="post" action="' . $script . '">'
            . '<input type="hidden" name="lid" value="' . h($launch->id) . '">'
            . '<input type="hidden" name="csrf" value="' . h($launch->csrf) . '">'
            . '<button type="submit">' . $label . '</button></form>';

        return '<header class="patient"><div><strong class="name">' . h($patient->name) . '</strong> '
            . '<span>Born ' . h($patient->birthDate) . ' (' . h($patient->age) . ')</span> '
            . '<span>Sex: ' . h($patient->sex) . '</span> <span>MRN: ' . h($patient->recordNumber) . '</span></div>'
            . '<div class="actions">' . $action('refresh.php', 'Refresh') . $action('close.php', 'Close') . '</div>'
            . '<p class="lock">Locked to this patient. To change patients, launch again from the chart.<br>'
            . 'Data loaded ' . h(self::time($chart->loadedAt)) . '</p></header>';
    }

    public static function time(int $timestamp): string
    {
        return (new DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new DateTimeZone(Config::timezone()))
            ->format('Y-m-d H:i T');
    }
}

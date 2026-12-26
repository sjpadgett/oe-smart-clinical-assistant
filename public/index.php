<?php

/**
 * The patient's page. One tab at a time, all from the records loaded once.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

use OpenEMR\ClinicalAssistant\AccessLog;
use OpenEMR\ClinicalAssistant\BriefingTab;
use OpenEMR\ClinicalAssistant\ChartLoader;
use OpenEMR\ClinicalAssistant\Config;
use OpenEMR\ClinicalAssistant\DataTab;
use OpenEMR\ClinicalAssistant\Http;
use OpenEMR\ClinicalAssistant\Launch;
use OpenEMR\ClinicalAssistant\LaunchStore;
use OpenEMR\ClinicalAssistant\PatientUnavailable;
use OpenEMR\ClinicalAssistant\Period;
use OpenEMR\ClinicalAssistant\ResultsTab;
use OpenEMR\ClinicalAssistant\Session;
use OpenEMR\ClinicalAssistant\SourceTab;
use OpenEMR\ClinicalAssistant\TimelineTab;
use OpenEMR\ClinicalAssistant\View;

const ENDED = 'This session has ended, so the patient\'s data is no longer shown. Open the app again from the chart.';

// Running out of memory or time stops PHP with a blank page, which says nothing about why.
register_shutdown_function(static function (): void {
    $error = error_get_last();
    if ($error !== null && $error['type'] === E_ERROR && !headers_sent()) {
        ini_set('memory_limit', '-1');
        View::error(500, 'The page could not be shown', 'The server ran out of memory or time, or hit an error, so nothing is shown. '
            . 'This is not a statement about the patient\'s records. Tell your administrator.');
    }
});
// A very large chart needs more than PHP's default of 128 MB. A server that fixes the limit keeps it.
$limit = ini_get('memory_limit');
$megabytes = (int)$limit * (['g' => 1024, 'm' => 1, 'k' => 1 / 1024][strtolower(substr($limit, -1))] ?? 1 / 1048576);
if ($limit !== '-1' && $megabytes < 512) {
    ini_set('memory_limit', '512M');
}
Session::start();
$launch = Launch::find($_GET['lid'] ?? null);
if ($launch === null) {
    View::error(401, 'Session ended', ENDED);
}
$chart = $launch->chart;
if ($chart === null) {
    Session::release();
    $loader = new ChartLoader(new Http(Config::verifyTls()), $launch->issuer, $launch->accessToken, $launch->patientId, $launch->scope);
    // Where waiting counts toward PHP's time limit (Windows), the usual 30 seconds is shorter than one slow answer.
    set_time_limit(180);
    try {
        $chart = $loader->load(time(), $launch->allDates);
    } catch (PatientUnavailable $exception) {
        AccessLog::write('patient-unavailable', $launch->id, $launch->user, ['status' => $exception->status]);
        View::error(502, 'The patient could not be opened', $exception->explanation());
    }
    $packed = $chart->pack();
    Session::resume();
    // It may have expired or been closed in another window while loading.
    if (Launch::find($launch->id) === null) {
        View::error(401, 'Session ended', ENDED);
    }
    LaunchStore::update($launch->id, ['chart' => $packed]);
    AccessLog::write('load', $launch->id, $launch->user, ['sources' => AccessLog::outcomes($chart)]);
}

// Reload when the sign-in ends, which replaces the patient's data with the message above.
header('Refresh: ' . max(1, $launch->expiresAt - time() + 1));
$now = (new DateTimeImmutable())->setTimezone(new DateTimeZone(Config::timezone()));
$asked = static fn(string $name): string => is_string($_GET[$name] ?? null) ? $_GET[$name] : '';
$tab = in_array($asked('tab'), ['timeline', 'results', 'data', 'source'], true) ? $asked('tab') : 'briefing';
$query = array_filter(match ($tab) {
    'briefing' => ['period' => $asked('period'), 'from' => $asked('from')],
    'timeline' => ['type' => $asked('type')],
    default => [],
}, static fn(string $value): bool => $value !== '');
[$title, $content] = match ($tab) {
    'timeline' => ['Timeline', TimelineTab::render($chart, $launch, $asked('type'))],
    'results' => ['Results', ResultsTab::render($chart, $launch)],
    'source' => ['Source record', SourceTab::render($chart, $asked('id'))],
    'data' => ['Data', DataTab::render($chart)],
    default => ['Briefing', BriefingTab::render(
        $chart,
        $launch,
        Period::choose($asked('period'), $asked('from'), $chart, $launch->encounterId, $now),
        $now,
        Config::referralDays()
    )],
};
View::header($title);
echo View::patientBar($launch, $chart, $now, $tab, $query) . '<main>' . $content . '</main>';
View::footer();

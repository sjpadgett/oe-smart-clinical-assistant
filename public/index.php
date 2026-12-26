<?php

/**
 * The patient's page. Step 1 has the Data tab: what loaded, what didn't, and why.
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
use OpenEMR\ClinicalAssistant\ChartLoader;
use OpenEMR\ClinicalAssistant\Config;
use OpenEMR\ClinicalAssistant\DataTab;
use OpenEMR\ClinicalAssistant\Http;
use OpenEMR\ClinicalAssistant\Launch;
use OpenEMR\ClinicalAssistant\LaunchStore;
use OpenEMR\ClinicalAssistant\PatientUnavailable;
use OpenEMR\ClinicalAssistant\Session;
use OpenEMR\ClinicalAssistant\View;

const ENDED = 'This session has ended, so the patient\'s data is no longer shown. Open the app again from the chart.';

Session::start();
$launch = Launch::find($_GET['lid'] ?? null);
if ($launch === null) {
    View::error(401, 'Session ended', ENDED);
}
$chart = $launch->chart;
if ($chart === null) {
    Session::release();
    $loader = new ChartLoader(new Http(Config::verifyTls()), $launch->issuer, $launch->accessToken, $launch->patientId, $launch->scope);
    try {
        $chart = $loader->load(time());
    } catch (PatientUnavailable $exception) {
        AccessLog::write('patient-unavailable', $launch->id, $launch->user, ['status' => $exception->status]);
        View::error(502, 'The patient could not be opened', $exception->explanation());
    }
    Session::resume();
    // It may have expired or been closed in another window while loading.
    if (Launch::find($launch->id) === null) {
        View::error(401, 'Session ended', ENDED);
    }
    LaunchStore::update($launch->id, ['chart' => $chart->toArray()]);
    AccessLog::write('load', $launch->id, $launch->user, ['sources' => AccessLog::outcomes($chart)]);
}

// Reload when the sign-in ends, which replaces the patient's data with the message above.
header('Refresh: ' . max(1, $launch->expiresAt - time() + 1));
$now = (new DateTimeImmutable())->setTimezone(new DateTimeZone(Config::timezone()));
View::header('Data');
echo View::patientBar($launch, $chart, $now) . '<main>' . DataTab::render($chart) . '</main>';
View::footer();

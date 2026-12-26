<?php

/**
 * Loads the patient's records again.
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

use OpenEMR\ClinicalAssistant\Launch;
use OpenEMR\ClinicalAssistant\LaunchStore;
use OpenEMR\ClinicalAssistant\Session;
use OpenEMR\ClinicalAssistant\View;

Session::start();
$launch = Launch::find($_POST['lid'] ?? null);
if ($launch === null || !is_string($_POST['csrf'] ?? null) || !hash_equals($launch->csrf, $_POST['csrf'])) {
    View::error(401, 'Session ended', 'Open the app again from the chart.');
}
// Once all dates are asked for, later refreshes keep them.
LaunchStore::update($launch->id, ['chart' => null, 'all_dates' => $launch->allDates || ($_POST['all'] ?? null) === '1']);
// Back to the same tab, showing the same thing. index.php checks each value.
$query = array_filter(array_intersect_key($_POST, ['tab' => 0, 'period' => 0, 'from' => 0, 'type' => 0]), is_string(...));
header('Location: index.php?' . http_build_query(['lid' => $launch->id] + $query), true, 303);

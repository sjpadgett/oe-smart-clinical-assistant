<?php

/**
 * Where OpenEMR returns after sign-in: exchanges the code and locks the launch to its patient.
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
use OpenEMR\ClinicalAssistant\Config;
use OpenEMR\ClinicalAssistant\Http;
use OpenEMR\ClinicalAssistant\Launch;
use OpenEMR\ClinicalAssistant\LaunchStore;
use OpenEMR\ClinicalAssistant\Session;
use OpenEMR\ClinicalAssistant\Smart;
use OpenEMR\ClinicalAssistant\View;

Session::start();

$id = is_string($_GET['state'] ?? null) ? LaunchStore::consumeState($_GET['state']) : null;
$record = $id !== null ? LaunchStore::get($id) : null;
if ($id === null || $record === null) {
    View::error(400, 'Sign-in not recognized', 'This sign-in was already used or took too long. Open the app again from the chart.');
}
$issuer = is_string($record['issuer'] ?? null) ? $record['issuer'] : '';
$client = Config::clientFor($issuer);
$code = $_GET['code'] ?? null;
if (isset($_GET['error']) || !is_string($code) || $code === '' || $client === null) {
    LaunchStore::forget($id);
    View::error(400, 'Sign-in was not completed', 'OpenEMR did not give this app access. Open the app again from the chart.');
}
$scope = is_string($record['requested_scope'] ?? null) ? $record['requested_scope'] : '';
try {
    $token = (new Smart(new Http(Config::verifyTls())))->exchangeCode(
        is_string($record['token_endpoint'] ?? null) ? $record['token_endpoint'] : '',
        $client,
        $code,
        is_string($record['verifier'] ?? null) ? $record['verifier'] : ''
    );
} catch (RuntimeException $exception) {
    LaunchStore::forget($id);
    error_log('Clinical Assistant: ' . $exception->getMessage());
    View::error(502, 'Sign-in failed', 'OpenEMR refused the app\'s sign-in. Ask your administrator to check that the app is enabled and registered.');
}
$values = Launch::fromToken($token, $scope, time());
if ($values === null) {
    LaunchStore::forget($id);
    View::error(400, 'No patient', 'OpenEMR did not say which patient to open. Open the app from a patient\'s chart.');
}
LaunchStore::update($id, $values);
session_regenerate_id(true);
AccessLog::write('launch', $id, is_string($values['user']) ? $values['user'] : 'unknown');
header('Location: index.php?' . http_build_query(['lid' => $id]));

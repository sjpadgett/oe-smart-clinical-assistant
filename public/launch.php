<?php

/**
 * The launch address: starts the sign-in for a launch from the chart or a standalone one.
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

use OpenEMR\ClinicalAssistant\Config;
use OpenEMR\ClinicalAssistant\Http;
use OpenEMR\ClinicalAssistant\LaunchStore;
use OpenEMR\ClinicalAssistant\Scopes;
use OpenEMR\ClinicalAssistant\Session;
use OpenEMR\ClinicalAssistant\Smart;
use OpenEMR\ClinicalAssistant\View;

$host = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? null;
if (is_string($host) && !Config::isAppHost($host)) {
    $query = $_SERVER['QUERY_STRING'] ?? null;
    header('Location: ' . Config::launchUri() . (is_string($query) ? '?' . $query : ''), true, 302);
    exit;
}
Session::start();

$issuer = $_GET['iss'] ?? null;
if (!is_string($issuer) || $issuer === '') {
    View::header('Sign in');
    echo '<main><h1>' . h(Config::APP_NAME) . '</h1><p>Open this app from a patient\'s chart, or sign in here and choose a patient.</p><ul>';
    foreach (array_keys(Config::clients()) as $registered) {
        echo '<li><a href="launch.php?' . h(http_build_query(['iss' => $registered])) . '">' . h($registered) . '</a></li>';
    }
    echo '</ul>' . (Config::clients() === [] ? '<p class="notice">No OpenEMR server is registered yet. See the README.</p>' : '') . '</main>';
    View::footer();
    exit;
}

$issuer = Config::normalizeIssuer($issuer);
$client = Config::clientFor($issuer);
if ($client === null) {
    View::error(400, 'This app can\'t open here', 'The app is not registered with the OpenEMR server that opened it. Ask your administrator to register it.');
}
$launch = is_string($_GET['launch'] ?? null) && $_GET['launch'] !== '' ? $_GET['launch'] : null;
try {
    $configuration = (new Smart(new Http(Config::verifyTls())))->discover($issuer);
} catch (RuntimeException $exception) {
    error_log('Clinical Assistant: ' . $exception->getMessage());
    View::error(502, 'OpenEMR did not answer', 'The app could not read OpenEMR\'s sign-in settings. Try again, or tell your administrator.');
}

$state = Smart::randomToken();
$verifier = Smart::randomToken(48);
$scope = Scopes::forLaunch(is_string($client['scope'] ?? null) ? $client['scope'] : '', $launch !== null);
LaunchStore::create([
    'issuer' => $issuer,
    'token_endpoint' => $configuration['token_endpoint'],
    'verifier' => $verifier,
    'requested_scope' => $scope,
], $state);
header('Location: ' . Smart::authorizeUrl(
    is_string($configuration['authorization_endpoint']) ? $configuration['authorization_endpoint'] : '',
    is_string($client['client_id'] ?? null) ? $client['client_id'] : '',
    $issuer,
    $scope,
    $state,
    $verifier,
    $launch
));

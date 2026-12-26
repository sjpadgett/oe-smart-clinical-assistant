<?php

/**
 * Registers the app with an OpenEMR server: php bin/register.php --iss=<FHIR base URL>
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
use OpenEMR\ClinicalAssistant\Smart;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$options = getopt('', ['iss:', 'force']);
$issuer = is_string($options['iss'] ?? null) ? Config::normalizeIssuer($options['iss']) : '';
if (preg_match('~^https?://.+/fhir$~', $issuer) !== 1) {
    fwrite(STDERR, "Usage: php bin/register.php --iss=https://ehr.example.org/apis/default/fhir [--force]\n");
    exit(1);
}
if (Config::clientFor($issuer) !== null && !isset($options['force'])) {
    fwrite(STDERR, "Already registered with {$issuer}. Use --force to register again; that makes a new client in OpenEMR.\n");
    exit(1);
}
try {
    $result = (new Smart(new Http(Config::verifyTls())))->register($issuer);
    Config::saveClient($issuer, $result['client']);
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
echo "Registered with {$issuer}\n";
if ($result['not_offered'] !== []) {
    echo 'Not offered by this server, so those records will show as not authorized: ' . implode(' ', $result['not_offered']) . "\n";
}
echo 'Next: in OpenEMR, open Admin > System > API Clients and enable "' . Config::APP_NAME . "\".\n";

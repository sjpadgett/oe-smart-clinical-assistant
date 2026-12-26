<?php

/**
 * A stand-in for OpenEMR's SMART and FHIR endpoints. The launch value picks the patient, and the patient picks how the server misbehaves.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$base = 'http://' . $_SERVER['HTTP_HOST'] . '/fhir';
$path = (string)parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$log = (string)getenv('MOCK_LOG');
$send = static function (mixed $body, int $status = 200): never {
    http_response_code($status);
    header('Content-Type: application/json');
    echo is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};
if (str_starts_with($path, '/fhir') || $path === '/registration') {
    file_put_contents($log, json_encode(['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'query' => $_GET,
        'auth' => $_SERVER['HTTP_AUTHORIZATION'] ?? '', 'body' => (string)file_get_contents('php://input')]) . "\n", FILE_APPEND);
}

$types = ['Patient', 'Encounter', 'Condition', 'Observation', 'MedicationRequest', 'AllergyIntolerance', 'DiagnosticReport',
    'ServiceRequest', 'Task', 'QuestionnaireResponse'];
$scopes = array_merge(['openid', 'fhirUser', 'launch', 'launch/patient'], array_map(static fn(string $t): string => "user/{$t}.rs", $types));

if ($path === '/fhir/.well-known/smart-configuration') {
    $send(['authorization_endpoint' => "http://{$_SERVER['HTTP_HOST']}/authorize", 'token_endpoint' => "http://{$_SERVER['HTTP_HOST']}/token",
        'scopes_supported' => $scopes]);
}
if ($path === '/registration') {
    $send(['client_id' => 'client-1', 'client_secret' => 'secret-1']);
}
if ($path === '/authorize') {
    $code = base64_encode((string)json_encode(['patient' => $_GET['launch'] ?? 'pat-ok', 'challenge' => $_GET['code_challenge'], 'scope' => $_GET['scope']]));
    header('Location: ' . $_GET['redirect_uri'] . '?' . http_build_query(['code' => $code, 'state' => $_GET['state']]));
    exit;
}
if ($path === '/token') {
    $code = json_decode((string)base64_decode((string)$_POST['code']), true);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', (string)$_POST['code_verifier'], true)), '+/', '-_'), '=');
    if (!is_array($code) || $challenge !== $code['challenge'] || $_POST['client_secret'] !== 'secret-1') {
        $send(['error' => 'invalid_grant'], 400);
    }
    $scope = $code['scope'];
    if ($code['patient'] === 'pat-scopes') {
        $category = 'http://terminology.hl7.org/CodeSystem/observation-category|laboratory';
        $scope = str_replace([' user/Task.rs', 'user/Observation.rs'], ['', "user/Observation.rs?category={$category}"], $scope);
    }
    $claims = rtrim(strtr(base64_encode((string)json_encode(['fhirUser' => 'Practitioner/dr-1'])), '+/', '-_'), '=');
    $send(array_filter([
        'access_token' => 'token-' . $code['patient'], 'token_type' => 'Bearer', 'scope' => $scope, 'id_token' => "x.{$claims}.x",
        'expires_in' => $code['patient'] === 'pat-short' ? 33 : 3600,
        'patient' => $code['patient'] === 'none' ? null : $code['patient'],
    ]));
}
if ($path === '/fhir/metadata') {
    $offered = str_ends_with($_SERVER['HTTP_AUTHORIZATION'] ?? '', 'pat-old') ? array_diff($types, ['Task']) : $types;
    $send(['resourceType' => 'CapabilityStatement', 'rest' => [['resource' => array_map(static fn(string $t): array => ['type' => $t], array_values($offered))]]]);
}

$patient = substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', strlen('Bearer token-'));
$type = explode('/', $path)[2] ?? '';
if ($type === 'Patient') {
    $send(['resourceType' => 'Patient', 'id' => $patient === 'pat-wrong' ? 'pat-other' : $patient, 'birthDate' => '1959-03-14', 'gender' => 'male',
        'name' => [['use' => 'official', 'given' => ['Test'], 'family' => "<b>{$patient}</b>"]],
        'identifier' => [
            ['type' => ['coding' => [['code' => 'SS']]], 'value' => '999-00-1111'],
            ['type' => ['coding' => [['code' => 'PT']]], 'value' => 'MRN-7'],
        ]]);
}
$record = static fn(string $id, ?string $owner): array => ['resource' => ['resourceType' => $type, 'id' => $id]
    + ($owner === null ? [] : [['AllergyIntolerance' => 'patient', 'Task' => 'for'][$type] ?? 'subject' => ['reference' => "Patient/{$owner}"]])];
$bundle = static fn(array $entries, ?string $next = null): array => ['resourceType' => 'Bundle', 'entry' => $entries,
    'link' => $next === null ? [] : [['relation' => 'next', 'url' => $next]]];

if ($patient === 'pat-faults') {
    $labs = str_ends_with((string)($_GET['category'] ?? ''), 'laboratory');
    match (true) {
        $type === 'Encounter' => $send(['message' => 'denied'], 403),
        $type === 'Condition' => $send('Fatal error', 500),
        $type === 'Observation' && $labs && isset($_GET['page']) => $send('gone', 500),
        $type === 'Observation' && $labs => $send($bundle([$record('lab-1', $patient)], "{$base}/Observation?category=laboratory&page=2")),
        $type === 'Observation' => $send($bundle([$record('v-1', $patient), $record('v-2', 'pat-other')])),
        $type === 'MedicationRequest' => $send($bundle([$record('m-1', $patient)], 'https://evil.example/fhir/MedicationRequest?page=2')),
        $type === 'AllergyIntolerance' => $send('<html>not json</html>'),
        $type === 'DiagnosticReport' => $send($bundle([['resource' => ['resourceType' => 'OperationOutcome']]])),
        $type === 'ServiceRequest' => $send($bundle([$record('r-1', $patient)], "{$base}/ServiceRequest?loop=1")),
        $type === 'QuestionnaireResponse' => $send($bundle([$record('q-1', null)])),
        default => $send($bundle([])),
    };
}
if ($type === 'Task') {
    // Two pages, the second given as a query-only link.
    $send(isset($_GET['page']) ? $bundle([$record('t-2', $patient)]) : $bundle([$record('t-1', $patient)], '?page=2'));
}
$send($type === 'AllergyIntolerance' ? $bundle([]) : $bundle([$record("{$type}-1", $patient)]));

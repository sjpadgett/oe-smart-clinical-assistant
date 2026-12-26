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
if ($patient === 'pat-denied' && $type !== 'Patient' || $patient === 'pat-nodemo') {
    $send(['error' => 'An error occurred', 'message' => 'Organization policy does not have permit access resource'], 403);
}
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
if ($patient === 'pat-trends' && $type === 'Observation') {
    $coding = static fn(string $code, string $name): array => ['coding' => [['system' => 'http://loinc.org', 'code' => $code, 'display' => $name]]];
    $make = static fn(string $id, array $fields): array => ['resource' => $fields + ['resourceType' => 'Observation', 'id' => $id, 'status' => 'final',
        'subject' => ['reference' => 'Patient/pat-trends']]];
    $a1c = static fn(string $id, float $value, string $date, array $more = []): array => $make($id, $more + ['code' => $coding('4548-4', 'Hemoglobin A1c'),
        'effectiveDateTime' => $date, 'valueQuantity' => ['value' => $value, 'unit' => '%']]);
    $flag = static fn(string $code): array => ['interpretation' => [['coding' => [['code' => $code]]]]];
    if (str_ends_with((string)($_GET['category'] ?? ''), 'vital-signs')) {
        $mmHg = static fn(float $value): array => ['valueQuantity' => ['value' => $value, 'unit' => 'mm[Hg]']];
        $pressure = static fn(string $id, string $date, float $high, float $low): array => $make($id, ['code' => $coding('85354-9', 'Blood pressure'), 'effectiveDateTime' => $date,
            'component' => [['code' => $coding('8480-6', 'Systolic blood pressure')] + $mmHg($high), ['code' => $coding('8462-4', 'Diastolic blood pressure')] + $mmHg($low)]]);
        $oxygen = ['code' => $coding('2708-6', 'Oxygen saturation'), 'effectiveDateTime' => '2026-06-01T14:00:00+00:00', 'valueQuantity' => ['value' => 97, 'unit' => '%']];
        $send($bundle([$pressure('bp-1', '2026-01-10T15:00:00+00:00', 142, 88), $pressure('bp-2', '2026-06-01T14:00:00+00:00', 131, 88), $make('ox-1', $oxygen),
            $make('ox-2', $oxygen),
            $make('hc-1', ['code' => $coding('9843-4', 'Head circumference'), 'dataAbsentReason' => ['text' => 'unknown']]),
            $make('panel', ['code' => $coding('85353-1', 'Vital signs panel'), 'hasMember' => [['reference' => 'Observation/bp-1']]])]));
    }
    $labs = [
        $a1c('a1c-2', 7.4, '2025-09-01T12:00:00+00:00', $flag('H')),
            $a1c('a1c-3', 6.9, '2026-06-01T12:00:00+00:00', $flag('N') + ['referenceRange' => [['low' => ['value' => 4], 'high' => ['value' => 5.6]]]]),
        $a1c('a1c-void', 19, '2026-07-01T12:00:00+00:00', ['status' => 'entered-in-error'] + $flag('HH')),
        $make('k-1', ['code' => $coding('2823-3', 'Potassium'), 'effectiveDateTime' => '2026-01-01', 'valueQuantity' => ['value' => 4.1, 'unit' => 'mmol/L']]),
        $make('k-2', ['code' => $coding('2823-3', 'Potassium'), 'effectiveDateTime' => '2026-02-01', 'valueQuantity' => ['value' => 16, 'unit' => 'mg/dL']]),
        $make('txt', ['code' => $coding('5778-6', 'Urine color'), 'effectiveDateTime' => '2026-02-01', 'valueString' => '<i>Amber</i>']),
        $make('nc-1', ['code' => ['text' => 'House panel'], 'effectiveDateTime' => '2026-01-01', 'valueQuantity' => ['value' => 1, 'unit' => 'U']]),
        $make('nc-2', ['code' => ['text' => 'House panel'], 'effectiveDateTime' => '2026-02-01', 'valueQuantity' => ['value' => 2, 'unit' => 'U']]),
    ];
    // Like OpenEMR, a search by date leaves out older results and those with no date.
    $send($bundle(isset($_GET['date']) ? $labs : [...$labs, $a1c('a1c-1', 8.8, '2019-03-01T12:00:00+00:00', $flag('HH')),
        $make('undated', ['code' => $coding('4548-4', 'Hemoglobin A1c'), 'valueQuantity' => ['value' => 9.9, 'unit' => '%']])]));
}
if ($patient === 'pat-nurse' && $type === 'Encounter') {
    $send(['error' => 'An error occurred'], 403);
}
if ($patient === 'pat-large') {
    // Decades of care, at about the size OpenEMR sends each record.
    $ago = static fn(int $days): string => gmdate('Y-m-d\TH:i:sP', time() - $days * 86400);
    $padding = ['meta' => ['versionId' => '1', 'lastUpdated' => $ago(400), 'profile' => array_fill(0, 3, 'http://hl7.org/fhir/us/core/StructureDefinition/us-core-observation')],
        'performer' => [['reference' => 'Organization/' . str_repeat('a', 36), 'type' => 'Organization']], 'encounter' => ['reference' => 'Encounter/' . str_repeat('b', 36)]];
    $labs = str_ends_with((string)($_GET['category'] ?? ''), 'laboratory');
    $count = ['Encounter' => 500, 'Condition' => 300, 'Observation' => $labs ? 5000 : 3000, 'MedicationRequest' => 500, 'AllergyIntolerance' => 30,
        'DiagnosticReport' => 700, 'ServiceRequest' => 100, 'Task' => 100, 'QuestionnaireResponse' => 200][$type] ?? 0;
    $entries = [];
    for ($i = 0; $i < $count; $i++) {
        $test = $labs ? $i % 60 : 60 + $i % 10;
        $quantity = static fn(int $shift): array => ['valueQuantity' => ['value' => 80 + ($i * 7 + $shift) % 60, 'unit' => 'mg/dL',
            'system' => 'http://unitsofmeasure.org', 'code' => 'mg/dL']];
        $entries[] = ['fullUrl' => "{$base}/{$type}/{$type}-{$labs}-{$i}", 'resource' => $record("{$type}-{$labs}-{$i}", $patient)['resource'] + $padding + match ($type) {
            'Observation' => ['status' => 'final', 'effectiveDateTime' => $ago(intdiv($i, 8)),
                'code' => ['coding' => [['system' => 'http://loinc.org', 'code' => "L-{$test}", 'display' => "Test {$test}"]]],
                'interpretation' => [['coding' => [['code' => $i % 9 === 0 ? 'H' : 'N']]]], 'referenceRange' => [['low' => ['value' => 70], 'high' => ['value' => 99]]]]
                + ($labs ? $quantity(0) : ['component' => [
                    ['code' => ['coding' => [['system' => 'http://loinc.org', 'code' => "S-{$test}", 'display' => "Part {$test}"]]]] + $quantity(1),
                ]]),
            'Encounter' => ['status' => 'finished', 'class' => ['display' => 'ambulatory'], 'period' => ['start' => $ago(30 + $i * 14)], 'reasonCode' => [['text' => 'Visit']]],
            'QuestionnaireResponse' => ['status' => 'completed', 'authored' => $ago($i * 9), 'item' => array_fill(0, 60, ['linkId' => 'q', 'text' => str_repeat('Question ', 12),
                'answer' => [['valueCoding' => ['system' => 'http://loinc.org', 'code' => 'LA6568-5', 'display' => 'Not at all']]]])],
            default => ['status' => 'active', 'authoredOn' => $ago($i * 9), 'recordedDate' => $ago($i * 9), 'effectiveDateTime' => $ago($i), 'code' => ['text' => "{$type} {$i}"],
                'medicationCodeableConcept' => ['text' => "Drug {$i}"], 'clinicalStatus' => ['coding' => [['code' => 'active']]]],
        }];
    }
    $send($bundle($entries));
}
if ($patient === 'pat-brief') {
    $ago = static fn(int $days): string => gmdate('Y-m-d\TH:i:sP', time() - $days * 86400);
    $make = static fn(string $id, array $fields): array => ['resource' => $record($id, $patient)['resource'] + $fields];
    $named = static fn(string $name): array => ['coding' => [['system' => 'http://example.org', 'code' => 'c', 'display' => $name]]];
    $state = static fn(string $code): array => ['clinicalStatus' => ['coding' => [['code' => $code]]]];
    $kind = static fn(string $code): array => ['category' => [['coding' => [['code' => $code]], 'text' => $code]]];
    $drug = static fn(string $id, string $name, string $status, int $added, int $modified): array => $make($id, ['status' => $status, 'authoredOn' => $ago($added),
        'medicationCodeableConcept' => $named($name), 'meta' => ['lastUpdated' => $ago($modified)]]);
    $lab = static fn(string $id, string $name, string $flag, int $days): array => $make($id, ['status' => 'final', 'code' => $named($name), 'effectiveDateTime' => $ago($days),
        'valueQuantity' => ['value' => 6.8, 'unit' => 'mmol/L'], 'interpretation' => [['coding' => [['code' => $flag]]]]]);
    $send($bundle(match ($type) {
        'Encounter' => [
            $make('enc-1', ['status' => 'finished', 'class' => ['display' => 'ambulatory'], 'period' => ['start' => $ago(60)], 'reasonCode' => [['text' => 'Follow <up>']]]),
            $make('enc-2', ['status' => 'finished', 'class' => ['display' => 'ambulatory'], 'period' => ['start' => $ago(200)]]),
        ],
        'Condition' => [
            $make('c-new', $state('active') + $kind('problem-list-item') + ['code' => $named('Hypertension'), 'recordedDate' => $ago(10)]),
            $make('c-old', $state('active') + $kind('problem-list-item') + ['code' => $named('Asthma'), 'recordedDate' => $ago(900)]),
            $make('c-gone', $state('resolved') + $kind('problem-list-item') + ['code' => $named('Bronchitis')]),
            $make('c-visit', $state('active') + $kind('encounter-diagnosis') + ['code' => $named('Sprain'), 'recordedDate' => $ago(60)]),
        ],
        'MedicationRequest' => [
            $drug('m-new', 'Lisinopril', 'active', 5, 5), $drug('m-same', 'Albuterol', 'active', 400, 400), $drug('m-mod', 'Metformin', 'active', 400, 8),
            $drug('m-stop', 'Naproxen', 'stopped', 400, 7), $drug('m-old', 'Amoxicillin', 'stopped', 800, 700), $drug('m-end', 'Prednisone', 'completed', 20, 20),
        ],
        'Observation' => str_ends_with((string)($_GET['category'] ?? ''), 'laboratory')
            ? [$lab('l-ok', 'Sodium', 'N', 3), $lab('l-crit', 'Potassium', 'HH', 4), $lab('l-before', 'Calcium', 'LL', 90)] : [],
        'DiagnosticReport' => [$make('dr-1', ['status' => 'final', 'code' => $named('Metabolic panel'), 'effectiveDateTime' => $ago(4)] + $kind('LAB'))],
        'ServiceRequest' => [$make('r-open', ['status' => 'active', 'code' => $named('Cardiology consult'), 'authoredOn' => $ago(45),
            'performer' => [['display' => 'Dr. Heart']]])],
        'Task' => [$make('t-late', ['status' => 'requested', 'description' => 'Call about results', 'authoredOn' => $ago(20), 'restriction' => ['period' => ['end' => $ago(3)]]])],
        'QuestionnaireResponse' => [
            $make('q-in', ['status' => 'completed', 'authored' => $ago(2), '_questionnaire' => ['extension' => [
                ['url' => 'http://hl7.org/fhir/StructureDefinition/display', 'valueString' => 'PHQ-9'],
            ]]]),
            $make('q-undated', ['status' => 'completed']),
        ],
        default => [],
    }));
}
if ($type === 'Task') {
    // Two pages, the second given as a query-only link.
    $send(isset($_GET['page']) ? $bundle([$record('t-2', $patient)]) : $bundle([$record('t-1', $patient)], '?page=2'));
}
$send($type === 'AllergyIntolerance' ? $bundle([]) : $bundle([$record("{$type}-1", $patient)]));

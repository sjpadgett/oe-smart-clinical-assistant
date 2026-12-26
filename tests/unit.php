<?php

/**
 * Unit checks: php tests/unit.php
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

use OpenEMR\ClinicalAssistant\Access;
use OpenEMR\ClinicalAssistant\Launch;
use OpenEMR\ClinicalAssistant\LoadStatus;
use OpenEMR\ClinicalAssistant\PatientGuard;
use OpenEMR\ClinicalAssistant\PatientHeader;
use OpenEMR\ClinicalAssistant\Scopes;
use OpenEMR\ClinicalAssistant\Section;
use OpenEMR\ClinicalAssistant\Source;

$failures = 0;
$check = static function (string $what, bool $ok) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failures += $ok ? 0 : 1;
};
$sources = Source::all();
$base = 'https://ehr.example/fhir';

$guard = new PatientGuard($base, 'p1');
$owns = static fn(string $reference): bool => $guard->owns(['resourceType' => 'Encounter', 'subject' => ['reference' => $reference]], $sources['encounters']);
$check('guard: relative reference', $owns('Patient/p1'));
$check('guard: absolute reference on this server', $owns("{$base}/Patient/p1"));
$check('guard: versioned reference', $owns('Patient/p1/_history/3'));
$check('guard: another patient', !$owns('Patient/p2'));
$check('guard: an id that starts the same', !$owns('Patient/p10'));
$check('guard: same id on another server', !$owns('https://other.example/fhir/Patient/p1'));
$check('guard: same id, another type', !$owns('Group/p1'));
$check('guard: no reference', !$guard->owns(['resourceType' => 'Encounter'], $sources['encounters']));
$check('guard: wrong resource type', !$guard->owns(['resourceType' => 'Condition', 'subject' => ['reference' => 'Patient/p1']], $sources['encounters']));
$check('guard: Task names its patient in for', $guard->owns(['resourceType' => 'Task', 'for' => ['reference' => 'Patient/p1']], $sources['tasks']));
$check('guard: Patient id must match', $guard->isPatient(['resourceType' => 'Patient', 'id' => 'p1']) && !$guard->isPatient(['resourceType' => 'Patient', 'id' => 'p2']));

$category = 'http://terminology.hl7.org/CodeSystem/observation-category|laboratory';
$check('scopes: v2 read', Scopes::access('openid user/Task.rs', $sources['tasks']) === Access::Full);
$check('scopes: v1 read', Scopes::access('user/Task.read', $sources['tasks']) === Access::Full);
$check('scopes: none', Scopes::access('user/Task.cud patient/Task.rs', $sources['tasks']) === Access::None);
$check('scopes: read without search', Scopes::access('user/Task.r', $sources['tasks']) === Access::None);
$check('scopes: filter that covers the source', Scopes::access("user/Observation.rs?category={$category}", $sources['labs']) === Access::Full);
$check('scopes: filter that does not', Scopes::access("user/Observation.rs?category={$category}", $sources['vitals']) === Access::Limited);
$check('scopes: every one asked for is read-only', preg_grep('~^user/[A-Za-z]+\.rs$|^(openid|fhirUser|launch|launch/patient)$~', Scopes::registration(), PREG_GREP_INVERT) === []);
$check('scopes: chart launch asks for launch only', !str_contains(Scopes::forLaunch(implode(' ', Scopes::registration()), true), 'launch/patient'));

$now = (int)strtotime('2026-12-26T12:00:00Z');
$check('source: labs search', $sources['labs']->search('p1', $now) === 'Observation?patient=p1&category=' . rawurlencode($category) . '&date=ge2024-12-26');
$check('source: undated search has no date', !str_contains($sources['conditions']->search('p1', $now), 'date'));

foreach (LoadStatus::cases() as $status) {
    $says = str_contains((new Section($status))->emptyText(), 'None recorded');
    $check("section: \"None recorded\" only when loaded ({$status->value})", $says === ($status === LoadStatus::Loaded));
}
$check('section: a dated search claims only dated records', (new Section(LoadStatus::Loaded, since: '2024-12-26'))->emptyText() === 'None dated since 2024-12-26');
$section = new Section(LoadStatus::Partial, [['id' => 'a']], ['why'], 2, '2024-12-26');
$check('section: survives the session', Section::fromArray($section->toArray()) == $section);
$check('section: unreadable data is a failure', Section::fromArray([])->status === LoadStatus::Failed);

$today = new DateTimeImmutable('2026-12-26');
$header = static fn(array $patient): PatientHeader => PatientHeader::from($patient, $today);
$check('header: age before the birthday', $header(['birthDate' => '1959-12-27'])->age === '66 years');
$check('header: age on the birthday', $header(['birthDate' => '1959-12-26'])->age === '67 years');
$check('header: infant', $header(['birthDate' => '2026-06-20'])->age === '6 months');
$check('header: partial birth date', $header(['birthDate' => '1959'])->age === 'age unknown');
$check('header: deceased', $header(['birthDate' => '1959-01-01', 'deceasedBoolean' => true])->age === 'deceased');
$check('header: never shows an SSN', $header(['identifier' => [['type' => ['coding' => [['code' => 'SS']]], 'value' => '1']]])->recordNumber === 'not recorded');

$check('launch: no patient', Launch::fromToken(['access_token' => 'x'], '', $now) === null);
$check('launch: patient that is not an id', Launch::fromToken(['access_token' => 'x', 'patient' => '../Patient'], '', $now) === null);
$check('launch: scope defaults to what was asked', (Launch::fromToken(['access_token' => 'x', 'patient' => 'p1'], 'a b', $now)['scope'] ?? '') === 'a b');

echo $failures === 0 ? "All passed\n" : "{$failures} failed\n";
exit($failures === 0 ? 0 : 1);

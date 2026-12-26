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

// Dates are shown in the configured zone.
$config = (string)tempnam(sys_get_temp_dir(), 'ca-');
file_put_contents($config, "<?php return ['app_url' => 'http://localhost', 'timezone' => 'America/New_York'];");
putenv("CA_CONFIG={$config}");
register_shutdown_function(static fn(): bool => unlink($config));

use OpenEMR\ClinicalAssistant\Access;
use OpenEMR\ClinicalAssistant\Chart;
use OpenEMR\ClinicalAssistant\Entry;
use OpenEMR\ClinicalAssistant\Fhir;
use OpenEMR\ClinicalAssistant\Launch;
use OpenEMR\ClinicalAssistant\LoadStatus;
use OpenEMR\ClinicalAssistant\PatientGuard;
use OpenEMR\ClinicalAssistant\PatientHeader;
use OpenEMR\ClinicalAssistant\Period;
use OpenEMR\ClinicalAssistant\ReviewItem;
use OpenEMR\ClinicalAssistant\ReviewRules;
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

$check('date: shown in the configured zone', Fhir::when('2026-12-01T02:30:00+00:00')[1] === '2026-11-30 21:30');
$check('date: a midnight is a date without a time', Fhir::when('2026-12-01T05:00:00+00:00')[1] === '2026-12-01');
$check('date: a summer time sent with the winter offset', Fhir::when('2026-07-14T14:00:00-05:00', $now) === [strtotime('2026-07-14T18:00:00Z'), '2026-07-14 14:00']);
$check('date: a winter date sent with the summer offset', Fhir::when('2026-01-10T00:00:00-04:00', (int)strtotime('2026-07-01T12:00:00Z'))[1] === '2026-01-10');
$check('date: a correct offset is left alone', Fhir::when('2026-07-14T14:00:00-04:00', $now)[1] === '2026-07-14 14:00');
$check('date: a partial date is shown, not placed', Fhir::when('2026-12') === [null, '2026-12']);
$unknown = ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/data-absent-reason', 'code' => 'unknown', 'display' => 'Unknown']]];
$check('concept: an unknown code is not a name', Fhir::concept($unknown) === '');

$today = new DateTimeImmutable('2026-12-26 12:00', new DateTimeZone('America/New_York'));
/** @param array<string, list<array<mixed>>|Section> $records kinds not given loaded and were empty */
$chart = static function (array $records) use ($sources, $now): Chart {
    $sections = [];
    foreach (array_keys($sources) as $key) {
        $given = $records[$key] ?? [];
        $sections[$key] = $given instanceof Section ? $given : new Section(LoadStatus::Loaded, $given);
    }

    return new Chart([], $sections, $now);
};
$visit = static fn(string $id, string $date): array => ['id' => $id, 'period' => ['start' => $date]];
$visits = $chart(['encounters' => [$visit('e1', '2026-10-01T14:00:00+00:00'), $visit('e2', '2026-11-01T14:00:00+00:00'), $visit('e3', '2026-12-26T14:00:00+00:00')]]);
$period = static fn(string $choice, string $from = '', ?Chart $of = null, ?string $open = null): Period => Period::choose($choice, $from, $of ?? $visits, $open, $today);
$check('period: the last encounter is before today', $period('')->lastEncounter?->recordId === 'e2');
$check('period: or before the one open in the chart', $period('', '', null, 'e2')->lastEncounter?->recordId === 'e1');
$check('period: starts at the last encounter', $period('encounter')->start === strtotime('2026-11-01T14:00:00Z'));
$check('period: days', $period('30')->start === strtotime('2026-11-26T05:00:00Z') && $period('30')->lastEncounter?->recordId === 'e2');
$check('period: custom', $period('custom', '2026-05-01')->start === strtotime('2026-05-01T04:00:00Z'));
foreach (['2026-02-31', '2027-01-01', 'x'] as $bad) {
    $check("period: refuses {$bad} and says so", $period('custom', $bad)->choice === 'encounter' && str_contains($period('custom', $bad)->note, 'can\'t be used'));
}
$check('period: no encounter falls back and says so', $period('', '', $chart([]))->choice === '90' && str_contains($period('', '', $chart([]))->note, 'No earlier encounter'));
$check('period: a failed load is not "no encounter"', str_contains($period('', '', $chart(['encounters' => new Section(LoadStatus::Failed)]))->note, 'did not fully load'));

$lab = static fn(string $id, string $flag, string $date, string $status = 'final'): array => ['id' => $id, 'status' => $status, 'code' => ['text' => $id],
    'valueQuantity' => ['value' => 1, 'unit' => 'x'], 'interpretation' => [['coding' => [['code' => $flag]]]]] + ($date === '' ? [] : ['effectiveDateTime' => $date]);
$task = static fn(string $id, string $status, string $due): array => ['id' => $id, 'status' => $status, 'description' => $id, 'restriction' => ['period' => ['end' => $due]]];
$referral = static fn(string $id, string $status, string $date): array => ['id' => $id, 'status' => $status, 'authoredOn' => $date];
$busy = $chart([
    'labs' => [$lab('normal', 'N', '2026-12-01'), $lab('high', 'H', '2026-12-02'), $lab('low', 'L', '2026-12-04'), $lab('panic', 'HH', '2026-12-01'),
        $lab('early', 'LL', '2026-01-01'), $lab('void', 'HH', '2026-12-05', 'entered-in-error'), $lab('undated', 'H', '')],
    'referrals' => [$referral('r-31', 'active', '2026-11-25'), $referral('r-30', 'active', '2026-11-26'),
        $referral('r-done', 'completed', '2026-01-01'), $referral('r-undated', 'active', '')],
    'tasks' => [$task('t-late', 'in-progress', '2026-12-25'), $task('t-today', 'requested', '2026-12-26'), $task('t-done', 'completed', '2026-01-01')],
    'allergies' => new Section(LoadStatus::NotAuthorized),
]);
$items = ReviewRules::items($busy, $period('30'), $today, 30);
$check('rules: raise these, in this order', array_map(static fn(ReviewItem $item): ?string => $item->recordId, $items) === ['panic', 'low', 'high', 'r-31', 't-late', null]);
$check('rules: levels', array_column($items, 'level') === ['High', 'Medium', 'Medium', 'Medium', 'Medium', 'Info']);
$check('rules: a referral says only what is recorded', str_contains($items[3]->text, 'No reply or completion is recorded in OpenEMR.'));
$check('rules: missing data names the kind', str_contains($items[5]->text, 'Allergies: Not authorized'));
$check('rules: undated records they could not judge are named', count(ReviewRules::unchecked($busy)) === 2);
$check('chart: survives the session', Chart::unpack($busy->pack())?->toArray() === $busy->toArray() && Chart::unpack('x') === null);
$check('rules: a quiet chart raises nothing', ReviewRules::items($chart([]), $period('30'), $today, 30) === [] && ReviewRules::unchecked($chart([])) === []);

$entry = static fn(string $source, array $record): Entry => Entry::all($chart([$source => [$record]]), $source)[0];
$allergy = $entry('allergies', ['text' => ['div' => "<div xmlns='http://www.w3.org/1999/xhtml'>Bee &amp; wasp stings</div>"],
    'code' => $unknown]);
$check('entry: an uncoded allergy keeps its own title', $allergy->name === 'Bee & wasp stings');
$coded = $entry('allergies', ['text' => ['div' => '<div>PCN</div>'], 'code' => ['coding' => [['system' => 'x', 'code' => '1', 'display' => 'Penicillin']]]]);
$check('entry: a coded one shows both names', $coded->name === 'Penicillin' && str_contains($coded->detail, 'Recorded as: PCN'));
$report = $entry('reports', ['category' => [['text' => 'Laboratory']], 'result' => [['display' => 'INR'], ['display' => 'Glucose'], ['display' => 'Glucose'], []]]);
$check('entry: a report without a code lists its tests', $report->name === 'Laboratory' && $report->detail === 'Tests: INR, Glucose');
$modified = static fn(string $at): ?int => $entry('medications', ['meta' => ['lastUpdated' => $at]])->updated;
$check('entry: the time of the request is not a modified date', $modified('2026-12-26T12:00:01+00:00') === null && $modified('2026-12-20T12:00:00+00:00') !== null);
$check('entry: a refuted problem is void', $entry('conditions', ['verificationStatus' => ['coding' => [['code' => 'refuted']]]])->isVoid());

echo $failures === 0 ? "All passed\n" : "{$failures} failed\n";
exit($failures === 0 ? 0 : 1);

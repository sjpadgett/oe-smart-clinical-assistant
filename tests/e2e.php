<?php

/**
 * The app against the mock server, through real HTTP: php tests/e2e.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/ca-e2e-' . bin2hex(random_bytes(4));
mkdir($work);
mkdir("{$work}/sessions");
$port = static function (): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $name = (string)stream_socket_get_name($socket, false);
    fclose($socket);

    return (int)substr((string)strrchr($name, ':'), 1);
};
[$appPort, $ehrPort] = [$port(), $port()];
$app = "http://127.0.0.1:{$appPort}";
$issuer = "http://127.0.0.1:{$ehrPort}/fhir";
file_put_contents("{$work}/config.php", '<?php return ' . var_export(['app_url' => $app, 'data_dir' => $work, 'timezone' => 'UTC'], true) . ';');
$environment = getenv() + [];
$environment['CA_CONFIG'] = "{$work}/config.php";
$environment['MOCK_LOG'] = "{$work}/fhir.log";
$start = static fn(array $command, string $name) => proc_open(
    [PHP_BINARY, ...$command],
    [1 => ['file', "{$work}/{$name}.log", 'a'], 2 => ['file', "{$work}/{$name}.log", 'a']],
    $pipes,
    $root,
    $environment
);
$servers = [
    $start(['-d', 'error_reporting=-1', '-d', 'log_errors=1', '-d', "session.save_path={$work}/sessions", '-S', "127.0.0.1:{$appPort}", '-t', 'public'], 'app'),
    $start(['-S', "127.0.0.1:{$ehrPort}", 'tests/mock/ehr.php'], 'ehr'),
];
register_shutdown_function(static function () use ($servers, $work): void {
    foreach ($servers as $server) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach ([...(glob("{$work}/sessions/*") ?: []), ...array_filter(glob("{$work}/*") ?: [], is_file(...))] as $file) {
        unlink($file);
    }
    rmdir("{$work}/sessions");
    rmdir($work);
});
foreach ([$appPort, $ehrPort] as $wait) {
    for ($try = 0; $try < 50 && !($socket = @fsockopen('127.0.0.1', $wait)); $try++) {
        usleep(100000);
    }
}

$failures = 0;
$check = static function (string $what, bool $ok) use (&$failures): void {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    $failures += $ok ? 0 : 1;
};
/** @return array{status: int, body: string, url: string, headers: string} */
$http = static function (string $url, ?array $post = null, string $jar = 'one', bool $follow = true) use ($work): array {
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => $follow, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => "{$work}/{$jar}.jar", CURLOPT_COOKIEFILE => "{$work}/{$jar}.jar"]);
    if ($post !== null) {
        curl_setopt($handle, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $raw = (string)curl_exec($handle);
    $size = (int)curl_getinfo($handle, CURLINFO_HEADER_SIZE);
    $result = ['status' => (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => substr($raw, $size),
        'url' => (string)curl_getinfo($handle, CURLINFO_EFFECTIVE_URL), 'headers' => substr($raw, 0, $size)];
    unset($handle);

    return $result;
};
/** Launches, then opens the Data tab, which most checks here read. */
$launch = static function (string $patient, string $jar = 'one') use ($http, $app, $issuer): array {
    $page = $http("{$app}/launch.php?" . http_build_query(['iss' => $issuer, 'launch' => $patient]), null, $jar);

    return $page['status'] === 200 ? $http($page['url'] . '&tab=data', null, $jar) : $page;
};
$row = static function (string $body, string $label): string {
    preg_match('~<tr[^>]*><th scope="row">' . preg_quote($label, '~') . '.*?</tr>~s', $body, $match);

    return $match[0] ?? '';
};
$requests = static fn(): array => array_map(static fn(string $line): array => (array)json_decode($line, true), file("{$work}/fhir.log", FILE_IGNORE_NEW_LINES) ?: []);

$check('launch refused before registering', $launch('pat-ok')['status'] === 400);
$register = proc_open([PHP_BINARY, 'bin/register.php', "--iss={$issuer}"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
$check('registers', proc_close($register) === 0 && str_contains($output, 'Registered'));
$sent = (array)json_decode((string)array_values(array_filter($requests(), static fn(array $r): bool => $r['path'] === '/registration'))[0]['body'], true);
$check('registers as evidence-based decision support', $sent['dsi_type'] === 'evidence' && count($sent['dsi_source_attributes']) === 13);

$page = $launch('pat-ok');
$check('opens the patient', $page['status'] === 200 && str_contains($page['body'], 'MRN: MRN-7') && str_contains($page['body'], 'Locked to this patient'));
$check('escapes the name', str_contains($page['body'], '&lt;b&gt;pat-ok&lt;/b&gt;') && !str_contains($page['body'], '<b>pat-ok'));
$check('never shows the SSN', !str_contains($page['body'], '999-00-1111'));
$check('token is not in the page', !str_contains($page['body'] . $page['headers'], 'token-pat-ok'));
$check('says everything loaded', str_contains($page['body'], 'Every kind of record loaded'));
$check('empty and complete says none recorded', str_contains($row($page['body'], 'Allergies'), 'None recorded'));
$check('says undated records are not included', str_contains($page['body'], 'records without a date are not included'));
$check('follows a query-only next link', str_contains($row($page['body'], 'Tasks'), '<td>2</td>'));
$check('reloads when the sign-in ends', preg_match('/^Refresh: \d+/mi', $page['headers']) === 1);
$check('can close itself when the dialog closes', str_contains($page['body'], 'src="assets/app.js"') && str_contains($page['headers'], "connect-src 'self'")
    && $http("{$app}/assets/app.js")['status'] === 200);
$check('is not cached', str_contains($page['headers'], 'no-store'));
$check('only the registered server may frame it', str_contains($page['headers'], "frame-ancestors 'self' http://127.0.0.1:{$ehrPort}"));

$other = $launch('pat-b');
$again = $http($page['url']);
$check('two windows keep their own patients', str_contains($other['body'], 'pat-b') && !str_contains($other['body'], 'pat-ok')
    && str_contains($again['body'], 'pat-ok') && !str_contains($again['body'], 'pat-b'));
$check('another browser cannot open the launch', $http($page['url'], null, 'two')['status'] === 401);

['body' => $faults, 'url' => $faultsUrl] = $launch('pat-faults');
$expect = [
    'Encounters' => ['not-authorized', 'Not authorized'],
    'Problems and diagnoses' => ['failed', 'Could not load'],
    'Lab results' => ['partial', 'A later page of results could not be loaded'],
    'Vital signs' => ['partial', '1 record was left out'],
    'Medications' => ['partial', 'cannot follow'],
    'Allergies' => ['failed', 'unreadable'],
    'Diagnostic reports' => ['partial', 'reported a problem'],
    'Referrals' => ['partial', 'cannot follow'],
    'Questionnaire responses' => ['partial', 'could not be confirmed'],
];
foreach ($expect as $label => [$class, $text]) {
    $html = $row($faults, $label);
    $check("fault: {$label}", str_contains($html, "class=\"{$class}\"") && str_contains($html, $text) && !str_contains($html, 'None recorded'));
}
$check('fault: vitals counts only this patient\'s record', str_contains($row($faults, 'Vital signs'), '<td>1</td>'));
$check('fault: warns at the top', str_contains($faults, 'Some records are missing'));
$check('fault: a source that worked still says none recorded', str_contains($row($faults, 'Tasks'), 'None recorded'));

$limited = $launch('pat-scopes')['body'];
$check('scope not granted', str_contains($row($limited, 'Tasks'), 'Permission was not given'));
$check('category scope covers labs', str_contains($row($limited, 'Lab results'), 'class="loaded"'));
$check('category scope does not cover vitals', str_contains($row($limited, 'Vital signs'), 'class="partial"'));
require_once "{$root}/src/bootstrap.php";
$hurried = new OpenEMR\ClinicalAssistant\ChartLoader(
    new OpenEMR\ClinicalAssistant\Http(false),
    $issuer,
    'token-pat-ok',
    'pat-ok',
    'user/*.rs',
    0
);
$problems = $hurried->load(time())->sections['tasks']->problems;
$check('slow server: pages not asked for are missing, not absent', $problems === ['Loading took too long, so later pages of results were not asked for.']);
$check('older server without tasks', str_contains($row($launch('pat-old')['body'], 'Tasks'), 'Not offered by this server'));

// A browser of its own: one browser keeps only eight launches.
$trends = $launch('pat-trends', 'three');
parse_str((string)parse_url($trends['url'], PHP_URL_QUERY), $trendQuery);
preg_match('/name="csrf" value="([^"]+)"/', $trends['body'], $trendCsrf);
$tab = static fn(string $query): array => $http("{$app}/index.php?" . http_build_query(['lid' => $trendQuery['lid']]) . "&{$query}", null, 'three');
$reload = static fn(array $fields): string => $http("{$app}/refresh.php", ['lid' => $trendQuery['lid'], 'csrf' => $trendCsrf[1], 'tab' => 'results'] + $fields, 'three')['body'];
$results = $tab('tab=results')['body'];
$card = static fn(string $body, string $name): string => (string)current(array_filter(
    explode('<section class="trend">', $body),
    static fn(string $part): bool => str_starts_with($part, "<h3>{$name}")
));
$check('results: change skips the voided result', str_contains($card($results, 'Hemoglobin A1c'), 'Down 0.5 from 7.4 on 2025-09-01 12:00'));
$check('results: voided result is listed, not charted', str_contains($card($results, 'Hemoglobin A1c'), '<tr class="void">')
    && substr_count($card($results, 'Hemoglobin A1c'), 'class="point"') === 2);
$check('results: range as sent, or says it was not', str_contains($card($results, 'Hemoglobin A1c'), '4 to 5.6')
    && str_contains($card($results, 'Hemoglobin A1c'), 'Not supplied by the API'));
$check('results: different units are not joined', substr_count($results, '<h3>Potassium') === 2 && !str_contains($card($results, 'Potassium'), '<svg'));
$check('results: text is listed and escaped', str_contains($card($results, 'Urine color'), '&lt;i&gt;Amber&lt;/i&gt;'));
$check('results: no LOINC code is not compared', str_contains($card($results, 'House panel'), 'no LOINC code') && !str_contains($card($results, 'House panel'), '<svg'));
$check('results: blood pressure components', str_contains($card($results, 'Systolic blood pressure'), 'Down 11 from 142')
    && str_contains($card($results, 'Diastolic blood pressure'), 'No change'));
$check('results: a repeated vital sign is listed once', substr_count($card($results, 'Oxygen saturation'), '>Source<') === 1);
$check('results: vitals without a value are left out', !str_contains($results, 'Head circumference') && !str_contains($results, 'Vital signs panel'));
$check('results: says what the period leaves out', str_contains($results, 'results without a date, are not shown') && !str_contains($results, '2019-03-01'));
$all = $reload(['all' => '1']);
$check('results: all dates adds older and undated ones', str_contains($all, '<h1>Results') && str_contains($all, '2019-03-01')
    && str_contains($all, 'Date not recorded') && !str_contains($all, 'Load all dates'));
$check('results: refresh keeps all dates', str_contains($reload([]), '2019-03-01'));
$check('results: a failed load is not an empty one', str_contains($http($faultsUrl . '&tab=results')['body'], 'A later page of results could not be loaded'));
$check('source: shows a loaded record', str_contains($tab('tab=source&id=a1c-2')['body'], '&quot;value&quot;: 7.4'));
$check('source: only this launch\'s records', str_contains($tab('tab=source&id=lab-1')['body'], 'not in the data loaded'));

$brief = $launch('pat-brief', 'three');
$view = static fn(string $query): string => $http(str_replace('tab=data', $query, $brief['url']), null, 'three')['body'];
$body = $view('tab=');
$part = static function (string $body, string $heading): string {
    preg_match('~<h2>' . preg_quote($heading, '~') . '</h2>(.*?)(?=<h2>|</main>)~s', $body, $match);

    return $match[1] ?? '';
};
$has = static fn(string $html, string $name, string $mark): bool => str_contains($html, "<td>{$name} <span class=\"mark\">{$mark}<");
$check('briefing: opens first', str_contains($body, '<h1>Briefing</h1>') && str_contains($body, 'aria-current="true">Since last encounter'));
$check('briefing: last encounter, escaped', str_contains($part($body, 'Last encounter'), 'ambulatory: Follow &lt;up&gt;'));
$review = $part($body, 'Items to review');
$check('briefing: items name their rule and record', str_contains($review, 'Potassium 6.8 mmol/L, flagged HH')
    && str_contains($review, 'R1: ') && str_contains($review, 'id=l-crit')
    && str_contains($review, 'R3: ') && str_contains($review, 'R4: ') && !str_contains($review, 'Calcium'));
$problems = $part($body, 'Active problems');
$check('briefing: new problems are marked', $has($problems, 'Hypertension', 'new') && str_contains($problems, '<td>Asthma<'));
$check('briefing: other problems are counted, not lost', str_contains($problems, '1 encounter diagnosis') && str_contains($problems, '1 not active'));
$drugs = $part($body, 'Medications');
$check('briefing: medication changes', $has($drugs, 'Lisinopril', 'new') && $has($drugs, 'Metformin', 'record modified')
    && $has($drugs, 'Naproxen', 'stopped') && str_contains($drugs, '<td>Albuterol<'));
$check('briefing: an end date is not "stopped"', preg_match('~may still be in use</h3>.*Prednisone~s', $drugs) === 1);
$check('briefing: no allergies is not "no known allergies"', str_contains($part($body, 'Allergies'), 'None recorded')
    && str_contains($part($body, 'Allergies'), 'Check the chart'));
$labsPart = $part($body, 'Lab results in the period');
$check('briefing: labs in the period, flagged first', strpos($labsPart, 'Potassium') < strpos($labsPart, 'Sodium') && !str_contains($labsPart, 'Calcium'));
$check('briefing: a longer period adds the older result', str_contains($part($view('tab=briefing&period=365'), 'Items to review'), 'Calcium'));
$check('briefing: a period older than the labs says so', str_contains($view('tab=briefing&period=custom&from=2010-01-01'), 'loaded only from'));
$check('briefing: open referral, task and questionnaire', str_contains($part($body, 'Open referrals'), 'To: Dr. Heart')
    && str_contains($part($body, 'Open tasks'), 'Call about results')
    && str_contains($part($body, 'Questionnaires completed in the period'), 'PHQ-9'));
preg_match('/name="csrf" value="([^"]+)"/', $brief['body'], $briefCsrf);
parse_str((string)parse_url($brief['url'], PHP_URL_QUERY), $briefQuery);
$fields = ['lid' => $briefQuery['lid'], 'csrf' => $briefCsrf[1], 'tab' => 'briefing', 'period' => '365'];
$check('briefing: refresh keeps the period', str_contains($http("{$app}/refresh.php", $fields, 'three')['body'], 'aria-current="true">1 year'));
$faulty = $http(str_replace('tab=data', 'tab=briefing', $faultsUrl))['body'];
$check('briefing: what failed is an item and never "none"', substr_count($part($faulty, 'Items to review'), 'R5: ') === 9 && !str_contains($part($faulty, 'Allergies'), 'None')
    && str_contains($faulty, 'encounters did not fully load'));

$timeline = $view('tab=timeline');
$order = array_map(static fn(string $id): int|false => strpos($timeline, "id={$id}\""), ['q-in', 'dr-1', 'm-new', 'c-new', 'r-open', 'enc-1', 'c-old', 'q-undated']);
$sorted = $order;
sort($sorted);
$check('timeline: every kind, newest first, undated last', !in_array(false, $order, true) && $order === $sorted);
$apart = $part($timeline, 'Without a full date');
$check('timeline: undated records are listed apart', str_contains($apart, 'id=q-undated') && str_contains($apart, 'id=c-gone') && !str_contains($apart, 'id=q-in'));
$check('timeline: says the reports are limited to a period', str_contains($timeline, 'Diagnostic reports are loaded only from'));
$check('timeline: encounter status is not shown', !str_contains($timeline, 'finished'));
$only = $view('tab=timeline&type=referrals');
$check('timeline: filter by type', str_contains($only, 'id=r-open') && !str_contains($only, 'id=enc-1') && str_contains($only, 'aria-current="true">Referrals (1)'));
$again = $http("{$app}/refresh.php", ['tab' => 'timeline', 'type' => 'referrals'] + $fields, 'three')['body'];
$check('timeline: refresh keeps the filter', str_contains($again, 'aria-current="true">Referrals'));
$check('timeline: an unknown filter shows everything', str_contains($view('tab=timeline&type=tasks'), 'aria-current="true">All'));
$missing = $http(str_replace('tab=data', 'tab=timeline&type=encounters', $faultsUrl))['body'];
$check('timeline: a failed load is not an empty one', str_contains($missing, 'Encounters: Not authorized') && !str_contains($missing, 'None recorded'));

// What OpenEMR sends a user whose role lets them do little.
$denied = $launch('pat-denied', 'four');
$tabs = array_map(static fn(string $name): string => $http(str_replace('tab=data', "tab={$name}", $denied['url']), null, 'four')['body'], ['briefing', 'timeline', 'results']);
$check('denied: every kind says so on the Data tab', substr_count($denied['body'], 'OpenEMR does not allow this user') === 10);
$check('denied: no tab says there is none', !preg_match('/None (recorded|dated|open|active|marked)|No earlier encounter/', implode('', $tabs))
    && substr_count($tabs[0], 'R5: ') === 10);
$nurse = $launch('pat-nurse', 'four');
$nurseBriefing = $http(str_replace('tab=data', 'tab=briefing', $nurse['url']), null, 'four')['body'];
$check('denied: a Clinician, who can\'t read encounters, gets 90 days and is told why', str_contains($nurseBriefing, 'encounters did not fully load. Showing the last 90 days')
    && substr_count($nurseBriefing, 'R5: ') === 1);
$noDemographics = $launch('pat-nodemo', 'four');
$check('denied: without demographics nothing opens, and it says why', $noDemographics['status'] === 502 && str_contains($noDemographics['body'], 'patient&#039;s demographics'));

$wrong = $launch('pat-wrong');
$check('refuses a different patient', $wrong['status'] === 502 && !str_contains($wrong['body'], 'pat-other') && !str_contains($wrong['body'], 'MRN-7'));
$check('refuses a launch with no patient', $launch('none')['status'] === 400);

preg_match('/name="csrf" value="([^"]+)"/', $page['body'], $csrf);
parse_str((string)parse_url($page['url'], PHP_URL_QUERY), $query);
$check('refresh needs the CSRF token', $http("{$app}/refresh.php", ['lid' => $query['lid'], 'csrf' => 'x'])['status'] === 401);
$before = count($requests());
$check('refresh loads again', $http("{$app}/refresh.php", ['lid' => $query['lid'], 'csrf' => $csrf[1]])['status'] === 200 && count($requests()) > $before);
$before = count($requests());
$http($page['url']);
$check('a page view does not reload', count($requests()) === $before);
$closed = $http("{$app}/close.php", ['lid' => $query['lid'], 'csrf' => $csrf[1]]);
$check('close drops the patient', $closed['status'] === 200 && $http($page['url'])['status'] === 401);

$start = $http("{$app}/launch.php?" . http_build_query(['iss' => $issuer, 'launch' => 'pat-ok']), null, 'one', false);
preg_match('/^Location: (.+)\r$/mi', $start['headers'], $to);
$authorized = $http($to[1], null, 'one', false);
preg_match('/^Location: (.+)\r$/mi', $authorized['headers'], $to);
$http($to[1], null, 'one', false);
$check('a sign-in works once', $http($to[1], null, 'one', false)['status'] === 400);

$short = $launch('pat-short');
$check('short sign-in opens', $short['status'] === 200);
$stored = static fn(): string => implode('', array_map('file_get_contents', glob("{$work}/sessions/*") ?: []));
$before = $stored();
sleep(4);
$expired = $http($short['url']);
$check('an expired sign-in hides the patient', $expired['status'] === 401 && !str_contains($expired['body'], 'pat-short'));
$check('and drops the stored records and token', str_contains($before, 'token-pat-short') && !str_contains($stored(), 'pat-short'));

$fhir = array_filter($requests(), static fn(array $r): bool => str_starts_with($r['path'], '/fhir'));
$check('only GET requests to FHIR', array_unique(array_column($fhir, 'method')) === ['GET']);
$labs = array_values(array_filter($fhir, static fn(array $r): bool => str_ends_with($r['query']['category'] ?? '', '|laboratory')))[0]['query'];
$check('labs are searched by patient, category and date', $labs['patient'] === 'pat-ok' && str_starts_with($labs['date'], 'ge'));
$access = (string)file_get_contents("{$work}/access.log");
$check('access log names the user and outcomes', str_contains($access, 'Practitioner/dr-1') && str_contains($access, '"labs":"partial"'));
$check('access log has no patient, token or launch id', !preg_match('/pat-|token-|MRN|' . preg_quote((string)$query['lid'], '/') . '/', $access));
$errors = preg_grep('/(Warning|Notice|Deprecated|Fatal error|Uncaught)/', file("{$work}/app.log", FILE_IGNORE_NEW_LINES) ?: []) ?: [];
$check('no PHP errors', $errors === []);
echo implode("\n", array_slice($errors, 0, 10)), $errors === [] ? '' : "\n";

echo $failures === 0 ? "All passed\n" : "{$failures} failed\n";
exit($failures === 0 ? 0 : 1);

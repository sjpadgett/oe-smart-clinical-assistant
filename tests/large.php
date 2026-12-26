<?php

/**
 * Opens a very large chart under PHP's default memory limit and prints the time and size of each page.
 *
 * Run: php tests/large.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

/** The specification's target for the Briefing, less the time OpenEMR itself takes. */
const SECONDS = 5.0;

$root = dirname(__DIR__);
$work = sys_get_temp_dir() . '/ca-large-' . bin2hex(random_bytes(4));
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
$environment = ['CA_CONFIG' => "{$work}/config.php", 'MOCK_LOG' => "{$work}/fhir.log"] + getenv();
$start = static fn(array $command, string $name) => proc_open(
    [PHP_BINARY, ...$command],
    [1 => ['file', "{$work}/{$name}.log", 'a'], 2 => ['file', "{$work}/{$name}.log", 'a']],
    $pipes,
    $root,
    $environment
);
$servers = [
    $start(['-d', 'memory_limit=128M', '-d', 'log_errors=1', '-d', "session.save_path={$work}/sessions", '-S', "127.0.0.1:{$appPort}", '-t', 'public'], 'app'),
    $start(['-d', 'memory_limit=512M', '-S', "127.0.0.1:{$ehrPort}", 'tests/mock/ehr.php'], 'ehr'),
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
$http = static function (string $url) use ($work): array {
    $handle = curl_init($url);
    curl_setopt_array($handle, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIEJAR => "{$work}/jar", CURLOPT_COOKIEFILE => "{$work}/jar"]);
    $body = (string)curl_exec($handle);

    return ['status' => curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'body' => $body, 'url' => curl_getinfo($handle, CURLINFO_EFFECTIVE_URL),
        'seconds' => curl_getinfo($handle, CURLINFO_TOTAL_TIME)];
};
$register = proc_open([PHP_BINARY, 'bin/register.php', "--iss={$issuer}"], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
stream_get_contents($pipes[1]);
proc_close($register);

$failures = 0;
$page = $http("{$app}/launch.php?" . http_build_query(['iss' => $issuer, 'launch' => 'pat-large']));
$url = $page['url'];
$pages = ['Briefing, with loading' => $page];
foreach (['briefing&period=365', 'timeline', 'results', 'data'] as $tab) {
    $pages[$tab] = $http("{$url}&tab={$tab}");
}
foreach ($pages as $name => $page) {
    $ok = $page['status'] === 200 && str_contains($page['body'], '</html>') && $page['seconds'] < SECONDS;
    $failures += $ok ? 0 : 1;
    printf("%s %-24s HTTP %d  %5.2f s  %6d KB\n", $ok ? 'ok  ' : 'FAIL', $name, $page['status'], $page['seconds'], strlen($page['body']) / 1024);
}
// Read, not stat: Windows reports an old size for a file that was just written.
$sessions = array_sum(array_map(static fn(string $file): int => strlen((string)file_get_contents($file)), glob("{$work}/sessions/*") ?: []));
printf("     session file %d KB\n", $sessions / 1024);
$loads = preg_match_all('~fhir\\\\?/Patient~', (string)file_get_contents("{$work}/fhir.log"));
$failures += $loads === 1 ? 0 : 1;
echo $loads === 1 ? 'ok  ' : 'FAIL', " loaded from OpenEMR once, not on every page ({$loads})\n";
echo implode('', array_slice(preg_grep('/(Warning|Fatal error|Uncaught)/', file("{$work}/app.log") ?: []) ?: [], 0, 5));
echo $failures === 0 ? "All passed\n" : "{$failures} failed\n";
exit($failures === 0 ? 0 : 1);

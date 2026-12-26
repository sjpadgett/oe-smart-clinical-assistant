<?php

/**
 * Loads a patient's records and notes how complete each kind is.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalAssistant;

final class ChartLoader
{
    /** The most pages followed for one source, so a huge history can't stall the page. */
    public const MAX_PAGES = 20;

    private readonly PatientGuard $guard;
    private float $started = 0.0;

    public function __construct(
        private readonly Http $http,
        private readonly string $base,
        private readonly string $accessToken,
        private readonly string $patientId,
        private readonly string $grantedScopes,
        /** After this many seconds no further pages are asked for. */
        private readonly int $pageSeconds = 60,
    ) {
        $this->guard = new PatientGuard($base, $patientId);
    }

    /**
     * @param bool $allDates search without a date limit, which also finds records that have no date
     * @throws PatientUnavailable when the patient can't be read, without which nothing is shown
     */
    public function load(int $now, bool $allDates = false): Chart
    {
        $this->started = microtime(true);
        $first = $this->get([
            'patient' => $this->base . '/Patient/' . rawurlencode($this->patientId),
            'metadata' => $this->base . '/metadata',
        ]);
        $patient = json_decode($first['patient']['body'], true);
        if ($first['patient']['status'] !== 200 || !is_array($patient) || !$this->guard->isPatient($patient)) {
            throw new PatientUnavailable($first['patient']['status']);
        }
        $supported = $this->supportedTypes($first['metadata']);

        $sections = [];
        $urls = [];
        $limited = [];
        foreach (Source::all() as $key => $source) {
            $access = Scopes::access($this->grantedScopes, $source);
            if ($supported !== null && !in_array($source->type, $supported, true)) {
                $sections[$key] = new Section(LoadStatus::Unsupported);
            } elseif ($access === Access::None) {
                $sections[$key] = new Section(LoadStatus::NotAuthorized, problems: ['Permission was not given at sign-in.']);
            } else {
                $urls[$key] = $this->base . '/' . $source->search($this->patientId, $now, $allDates);
                $limited[$key] = $access === Access::Limited;
            }
        }
        $responses = $this->get($urls);
        $ordered = [];
        foreach (Source::all() as $key => $source) {
            if (isset($sections[$key])) {
                $ordered[$key] = $sections[$key];
                continue;
            }
            // Not kept here while it is read: a large chart is held only once.
            $response = $responses[$key];
            unset($responses[$key]);
            $ordered[$key] = $this->section($source, $urls[$key], $response, $limited[$key], $source->since($now, $allDates));
        }

        return new Chart($patient, $ordered, $now);
    }

    /**
     * @param array<string, string> $urls
     * @return array<string, array{status: int, body: string}>
     */
    private function get(array $urls): array
    {
        return $this->http->getAll($urls, [
            'Authorization' => 'Bearer ' . $this->accessToken,
            'Accept' => 'application/fhir+json',
        ]);
    }

    /**
     * @param array{status: int, body: string} $response
     * @return list<string>|null the types the server offers, or null when it can't be told
     */
    private function supportedTypes(array $response): ?array
    {
        $statement = json_decode($response['body'], true);
        $rest = is_array($statement) && is_array($statement['rest'] ?? null) ? ($statement['rest'][0] ?? null) : null;
        $resources = is_array($rest) ? ($rest['resource'] ?? null) : null;
        if ($response['status'] !== 200 || !is_array($resources) || $resources === []) {
            return null;
        }

        return array_values(array_filter(array_column($resources, 'type'), is_string(...)));
    }

    /** @param array{status: int, body: string} $response the first page */
    private function section(Source $source, string $url, array $response, bool $limited, ?string $since): Section
    {
        if (in_array($response['status'], [401, 403], true)) {
            return new Section(LoadStatus::NotAuthorized, problems: ['OpenEMR does not allow this user to see these records.']);
        }
        $records = [];
        $problems = $limited ? ['Permission was given for only some of these records.'] : [];
        $rejected = 0;
        $seen = [$url => true];
        for ($page = 1;; $page++) {
            $bundle = json_decode($response['body'], true);
            $response['body'] = '';
            if ($response['status'] !== 200 || !is_array($bundle) || ($bundle['resourceType'] ?? null) !== 'Bundle') {
                if ($page === 1) {
                    return new Section(LoadStatus::Failed, problems: [$response['status'] === 0
                        ? 'The server did not answer in time.'
                        : "The server answered with an error or an unreadable response (HTTP {$response['status']})."]);
                }
                $problems[] = 'A later page of results could not be loaded.';
                break;
            }
            foreach (is_array($bundle['entry'] ?? null) ? $bundle['entry'] : [] as $entry) {
                $record = is_array($entry) ? ($entry['resource'] ?? null) : null;
                if (!is_array($record) || ($record['resourceType'] ?? null) === 'OperationOutcome') {
                    $problems['outcome'] = 'The server reported a problem with some of these records.';
                } elseif (!$this->guard->owns($record, $source)) {
                    $rejected++;
                } elseif (is_string($record['id'] ?? null)) {
                    $records[$record['id']] = $record;
                } else {
                    $problems['id'] = 'A record without an id was left out.';
                }
            }
            $next = $this->nextPage($bundle, $url);
            if ($next === null) {
                break;
            }
            if (microtime(true) - $this->started >= $this->pageSeconds) {
                $problems[] = 'Loading took too long, so later pages of results were not asked for.';
                break;
            }
            if ($next === '' || isset($seen[$next]) || $page >= self::MAX_PAGES) {
                $problems[] = $page >= self::MAX_PAGES
                    ? 'There are more records than the app loads.'
                    : 'The server gave a next page the app cannot follow.';
                break;
            }
            $seen[$next] = true;
            $url = $next;
            $response = $this->get(['next' => $next])['next'];
        }
        if ($rejected > 0) {
            $problems[] = $rejected === 1
                ? '1 record was left out because it could not be confirmed as this patient\'s.'
                : "{$rejected} records were left out because they could not be confirmed as this patient's.";
        }

        return new Section(
            $problems === [] ? LoadStatus::Loaded : LoadStatus::Partial,
            array_values($records),
            array_values($problems),
            $rejected,
            $since
        );
    }

    /**
     * @param array<mixed> $bundle
     * @return string|null the next page's URL, '' when it isn't on this server, null when there is none
     */
    private function nextPage(array $bundle, string $current): ?string
    {
        foreach (is_array($bundle['link'] ?? null) ? $bundle['link'] : [] as $link) {
            if (!is_array($link) || ($link['relation'] ?? null) !== 'next') {
                continue;
            }
            $url = is_string($link['url'] ?? null) ? $link['url'] : '';
            if (str_starts_with($url, '?')) {
                $url = explode('?', $current, 2)[0] . $url;
            } elseif ($url !== '' && !str_contains($url, '://') && !str_starts_with($url, '/')) {
                $url = $this->base . '/' . $url;
            }

            // The token goes only to this FHIR server.
            return str_starts_with($url, $this->base . '/') && !str_contains($url, '/../') ? $url : '';
        }

        return null;
    }
}

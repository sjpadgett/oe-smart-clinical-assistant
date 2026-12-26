<?php

/**
 * A kind of record the app loads: how to ask for it and which field names its patient.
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

use DateTimeImmutable;

final class Source
{
    /** How far back dated searches go. */
    public const YEARS = 2;

    /** @param array<string, string> $query search parameters besides the patient */
    private function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $type,
        public readonly string $patientField,
        public readonly array $query = [],
        public readonly bool $dated = false,
        public readonly ?string $category = null,
    ) {
    }

    /** @return array<string, self> everything loaded besides the Patient itself */
    public static function all(): array
    {
        $observation = 'http://terminology.hl7.org/CodeSystem/observation-category|';
        $sources = [
            new self('encounters', 'Encounters', 'Encounter', 'subject'),
            new self('conditions', 'Problems and diagnoses', 'Condition', 'subject'),
            new self('labs', 'Lab results', 'Observation', 'subject', ['category' => $observation . 'laboratory'], true, 'laboratory'),
            new self('vitals', 'Vital signs', 'Observation', 'subject', ['category' => $observation . 'vital-signs'], true, 'vital-signs'),
            new self('medications', 'Medications', 'MedicationRequest', 'subject'),
            new self('allergies', 'Allergies', 'AllergyIntolerance', 'patient'),
            new self('reports', 'Diagnostic reports', 'DiagnosticReport', 'subject', [], true),
            // Paged: OpenEMR honors _count for these two.
            new self('referrals', 'Referrals', 'ServiceRequest', 'subject', ['category' => 'http://snomed.info/sct|3457005', '_count' => '100']),
            new self('tasks', 'Tasks', 'Task', 'for', ['_count' => '100']),
            new self('questionnaires', 'Questionnaire responses', 'QuestionnaireResponse', 'subject'),
        ];

        return array_combine(array_column($sources, 'key'), $sources);
    }

    /** The first date searched, or null when the search has no date limit. */
    public function since(int $now, bool $allDates = false): ?string
    {
        return $this->dated && !$allDates ? (new DateTimeImmutable('@' . $now))->modify('-' . self::YEARS . ' years')->format('Y-m-d') : null;
    }

    public function search(string $patientId, int $now, bool $allDates = false): string
    {
        $query = ['patient' => $patientId] + $this->query;
        $since = $this->since($now, $allDates);
        if ($since !== null) {
            $query['date'] = 'ge' . $since;
        }

        return $this->type . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}

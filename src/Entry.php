<?php

/**
 * One loaded record in a line: what it is, its status and its date.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\ClinicalAssistant;

final class Entry
{
    /**
     * @param int|null $time null when the record has no usable date
     * @param string $date the date to show, or '' when there is none
     * @param int|null $updated when the record last changed, or null when that isn't known
     */
    private function __construct(
        public readonly string $source,
        public readonly string $recordId,
        public readonly string $name,
        public readonly string $detail,
        public readonly string $status,
        public readonly ?int $time,
        public readonly string $date,
        public readonly ?int $updated,
    ) {
    }

    /** @return list<self> a source's records, newest first, undated last */
    public static function all(Chart $chart, string $source): array
    {
        $entries = [];
        foreach (($chart->sections[$source] ?? null)->records ?? [] as $record) {
            $entries[] = self::from($source, $record, $chart->loadedAt);
        }

        return self::sorted($entries);
    }

    /**
     * @param list<self> $entries
     * @return list<self> newest first, undated last
     */
    public static function sorted(array $entries): array
    {
        usort($entries, static fn(self $a, self $b): int => ($b->time ?? PHP_INT_MIN) <=> ($a->time ?? PHP_INT_MIN));

        return $entries;
    }

    public function isVoid(): bool
    {
        return $this->status === 'entered-in-error';
    }

    public function isSince(int $start): bool
    {
        return $this->time !== null && $this->time >= $start;
    }

    public function isUpdatedSince(int $start): bool
    {
        return $this->updated !== null && $this->updated >= $start;
    }

    /** @param array<mixed> $record */
    private static function from(string $source, array $record, int $loadedAt): self
    {
        $status = Fhir::text($record, 'status');
        [$name, $detail, $sent] = match ($source) {
            // OpenEMR gives every encounter the type "check up" and the status "finished", so neither is shown.
            'encounters' => [
                Fhir::first(Fhir::text($record['class'] ?? null, 'display'), 'Encounter'),
                [Fhir::concept(Fhir::items($record, 'reasonCode')[0] ?? null)],
                Fhir::text($record['period'] ?? null, 'start'),
            ],
            'conditions' => [
                Fhir::first(Fhir::concept($record['code'] ?? null), 'Unnamed problem'),
                [Fhir::concept(Fhir::items($record, 'category')[0] ?? null)],
                Fhir::text($record, 'recordedDate'),
            ],
            'medications' => [
                Fhir::first(
                    Fhir::concept($record['medicationCodeableConcept'] ?? null),
                    Fhir::text($record['medicationReference'] ?? null, 'display'),
                    'Unnamed medication'
                ),
                self::dosage(Fhir::items($record, 'dosageInstruction')[0] ?? []),
                Fhir::text($record, 'authoredOn'),
            ],
            'allergies' => [...self::allergy($record), Fhir::text($record, 'recordedDate')],
            'reports' => [
                ...self::report($record),
                Fhir::first(Fhir::text($record, 'effectiveDateTime'), Fhir::text($record, 'issued')),
            ],
            'referrals' => [
                Fhir::first(Fhir::concept($record['code'] ?? null), 'Referral'),
                [
                    self::labelled('To', Fhir::text(Fhir::items($record, 'performer')[0] ?? null, 'display')),
                    self::labelled('For', Fhir::concept(Fhir::items($record, 'reasonCode')[0] ?? null)),
                ],
                Fhir::text($record, 'authoredOn'),
            ],
            'tasks' => [
                Fhir::first(Fhir::text($record, 'description'), Fhir::concept($record['code'] ?? null), 'Unnamed task'),
                [self::labelled('Priority', Fhir::text($record, 'priority')), self::labelled('Due', self::due($record)[1])],
                Fhir::text($record, 'authoredOn'),
            ],
            'questionnaires' => [self::questionnaire($record), [], Fhir::text($record, 'authored')],
            default => [$source, [], ''],
        };
        if (in_array($source, ['conditions', 'allergies'], true)) {
            $status = Fhir::code($record['clinicalStatus'] ?? null);
            $verified = Fhir::code($record['verificationStatus'] ?? null);
            $status = in_array($verified, ['entered-in-error', 'refuted'], true) ? 'entered-in-error' : $status;
        }
        [$time, $date] = Fhir::when($sent);
        $updated = Fhir::when(Fhir::text($record['meta'] ?? null, 'lastUpdated'))[0];

        return new self(
            $source,
            Fhir::text($record, 'id'),
            $name,
            implode('. ', array_filter($detail, static fn(string $part): bool => $part !== '')),
            $source === 'encounters' ? '' : $status,
            $time,
            $date,
            // Without a modified date OpenEMR sends the time of the request, which says nothing about the record.
            $updated !== null && $updated < $loadedAt - 60 ? $updated : null,
        );
    }

    /**
     * When a task is due, and how to show it.
     *
     * @param array<mixed> $task
     * @return array{int|null, string}
     */
    public static function due(array $task): array
    {
        return Fhir::when(Fhir::text(Fhir::map($task['restriction'] ?? null, 'period'), 'end'));
    }

    private static function labelled(string $label, string $text): string
    {
        return $text === '' ? '' : "{$label}: {$text}";
    }

    /**
     * @param array<mixed> $dosage
     * @return list<string>
     */
    private static function dosage(array $dosage): array
    {
        $dose = Fhir::map(Fhir::items($dosage, 'doseAndRate')[0] ?? null, 'doseQuantity');

        return [
            Fhir::text($dosage, 'text'),
            is_numeric($dose['value'] ?? null) ? trim('Dose ' . Reading::number((float)$dose['value']) . ' ' . Fhir::text($dose, 'unit')) : '',
            Fhir::concept($dosage['route'] ?? null),
            Fhir::concept(Fhir::map($dosage, 'timing')['code'] ?? null),
        ];
    }

    /**
     * OpenEMR keeps the allergy's own title only in the narrative, and it is the only name an allergy
     * without a code has. When the code says something else, both are shown.
     *
     * @param array<mixed> $record
     * @return array{string, list<string>}
     */
    private static function allergy(array $record): array
    {
        $title = trim(html_entity_decode(strip_tags(Fhir::text($record['text'] ?? null, 'div')), ENT_QUOTES | ENT_HTML5));
        $code = Fhir::concept($record['code'] ?? null);
        $reaction = Fhir::items(Fhir::items($record, 'reaction')[0] ?? null, 'manifestation')[0] ?? null;

        return [
            Fhir::first($code, $title, 'Unnamed allergy'),
            [
                $title !== '' && $code !== '' && strcasecmp($title, $code) !== 0 ? "Recorded as: {$title}" : '',
                self::labelled('Reaction', Fhir::concept($reaction)),
                self::labelled('Criticality', Fhir::text($record, 'criticality')),
            ],
        ];
    }

    /**
     * A report often has no code, so the tests in it say what it is.
     *
     * @param array<mixed> $record
     * @return array{string, list<string>}
     */
    private static function report(array $record): array
    {
        $code = Fhir::concept($record['code'] ?? null);
        $category = Fhir::concept(Fhir::items($record, 'category')[0] ?? null);
        $tests = array_map(static fn(array $result): string => Fhir::text($result, 'display'), Fhir::items($record, 'result'));
        $tests = array_filter(array_unique($tests), static fn(string $test): bool => $test !== '');

        return [
            Fhir::first($code, $category, 'Unnamed report'),
            [$code === '' ? '' : $category, self::labelled('Tests', implode(', ', $tests))],
        ];
    }

    /** @param array<mixed> $record */
    private static function questionnaire(array $record): string
    {
        foreach (Fhir::items($record['_questionnaire'] ?? null, 'extension') as $extension) {
            if (Fhir::text($extension, 'url') === 'http://hl7.org/fhir/StructureDefinition/display' && Fhir::text($extension, 'valueString') !== '') {
                return Fhir::text($extension, 'valueString');
            }
        }

        return 'Unnamed questionnaire';
    }
}

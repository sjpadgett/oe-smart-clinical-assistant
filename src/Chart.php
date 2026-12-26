<?php

/**
 * A patient and their loaded records.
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

final class Chart
{
    /**
     * @param array<mixed> $patient the FHIR Patient
     * @param array<string, Section> $sections by source key
     * @param int $loadedAt when loading started, so nothing entered since is implied to be here
     */
    public function __construct(
        public readonly array $patient,
        public readonly array $sections,
        public readonly int $loadedAt,
    ) {
    }

    public function isComplete(): bool
    {
        foreach ($this->sections as $section) {
            if (!$section->isComplete()) {
                return false;
            }
        }

        return true;
    }

    /** @return array<string, mixed> for the session */
    public function toArray(): array
    {
        return [
            'patient' => $this->patient,
            'sections' => array_map(static fn(Section $section): array => $section->toArray(), $this->sections),
            'loaded_at' => $this->loadedAt,
        ];
    }

    /** @param array<mixed> $data what toArray() returned */
    public static function fromArray(array $data): self
    {
        $sections = [];
        foreach (is_array($data['sections'] ?? null) ? $data['sections'] : [] as $key => $section) {
            $sections[(string)$key] = Section::fromArray(is_array($section) ? $section : []);
        }

        return new self(
            is_array($data['patient'] ?? null) ? $data['patient'] : [],
            $sections,
            is_int($data['loaded_at'] ?? null) ? $data['loaded_at'] : 0
        );
    }
}

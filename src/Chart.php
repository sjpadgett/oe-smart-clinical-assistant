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
    /** @var list<Reading>|null */
    private ?array $labs = null;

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

    /** @return list<Reading> every lab value, read once however many parts of a page ask */
    public function labs(): array
    {
        if ($this->labs === null) {
            $this->labs = [];
            foreach (($this->sections['labs'] ?? null)->records ?? [] as $record) {
                array_push($this->labs, ...Reading::fromObservation($record));
            }
        }

        return $this->labs;
    }

    /**
     * For the session, which PHP reads whole on every request. Kept as arrays, a large chart is too big to
     * save under PHP's default memory limit, and PHP doesn't say so: every page would load it again.
     */
    public function pack(): string
    {
        $json = json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return (string)gzdeflate($json, 1);
    }

    /** @return self|null null when it can't be read, so it is loaded again */
    public static function unpack(string $packed): ?self
    {
        $json = @gzinflate($packed);
        $data = is_string($json) ? json_decode($json, true) : null;

        return is_array($data) ? self::fromArray($data) : null;
    }

    /** @return array<string, mixed> */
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

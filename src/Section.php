<?php

/**
 * One source's records, and how complete they are.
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

/**
 * Pages take the words for an empty section from emptyText(), so "none recorded" can only be said
 * after a complete load.
 */
final class Section
{
    /**
     * @param list<array<mixed>> $records only records confirmed to be this patient's
     * @param list<string> $problems why the section isn't complete, in words for the clinician
     * @param int $rejected records left out because they weren't confirmed to be this patient's
     */
    public function __construct(
        public readonly LoadStatus $status,
        public readonly array $records = [],
        public readonly array $problems = [],
        public readonly int $rejected = 0,
        public readonly ?string $since = null,
    ) {
    }

    public function isComplete(): bool
    {
        return $this->status === LoadStatus::Loaded;
    }

    /**
     * What to say when there is nothing to list. A dated search can't find a record that has no
     * date, so it only says that none is dated in the period.
     */
    public function emptyText(): string
    {
        return match ($this->status) {
            LoadStatus::Loaded => $this->since === null ? 'None recorded' : 'None dated since ' . $this->since,
            LoadStatus::Partial => 'Incomplete: there may be records that are not shown',
            LoadStatus::Failed, LoadStatus::NotAuthorized, LoadStatus::Unsupported => $this->status->label(),
        };
    }

    /** @return array<string, mixed> for the session */
    public function toArray(): array
    {
        return ['status' => $this->status->value] + get_object_vars($this);
    }

    /** @param array<mixed> $data what toArray() returned */
    public static function fromArray(array $data): self
    {
        $records = is_array($data['records'] ?? null) ? $data['records'] : [];
        $problems = is_array($data['problems'] ?? null) ? $data['problems'] : [];

        return new self(
            LoadStatus::tryFrom(is_string($data['status'] ?? null) ? $data['status'] : '') ?? LoadStatus::Failed,
            array_values(array_filter($records, is_array(...))),
            array_values(array_filter($problems, is_string(...))),
            is_int($data['rejected'] ?? null) ? $data['rejected'] : 0,
            is_string($data['since'] ?? null) ? $data['since'] : null,
        );
    }
}

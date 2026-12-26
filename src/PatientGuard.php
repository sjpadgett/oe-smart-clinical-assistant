<?php

/**
 * Confirms that a record belongs to the patient the app was opened for.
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
 * The app's user/ scopes let its token read any patient the clinician can, so this check, not the
 * token, is what keeps another patient's records off the page. A record that doesn't name its
 * patient is refused too: it can't be confirmed.
 */
final class PatientGuard
{
    public function __construct(private readonly string $base, private readonly string $patientId)
    {
    }

    /** @param array<mixed> $record */
    public function isPatient(array $record): bool
    {
        return ($record['resourceType'] ?? null) === 'Patient' && ($record['id'] ?? null) === $this->patientId;
    }

    /** @param array<mixed> $record */
    public function owns(array $record, Source $source): bool
    {
        $field = $record[$source->patientField] ?? null;
        $reference = is_array($field) ? ($field['reference'] ?? null) : null;
        if (($record['resourceType'] ?? null) !== $source->type || !is_string($reference)) {
            return false;
        }
        // An absolute reference counts only when it is to this server.
        if (str_starts_with($reference, $this->base . '/')) {
            $reference = substr($reference, strlen($this->base) + 1);
        }

        return explode('/_history/', $reference, 2)[0] === 'Patient/' . $this->patientId;
    }
}

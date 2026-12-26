<?php

/**
 * The launch's patient could not be read, or the server returned someone else.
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

use RuntimeException;

final class PatientUnavailable extends RuntimeException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct("The patient could not be read (HTTP {$status}).");
    }

    public function explanation(): string
    {
        return match ($this->status) {
            200 => 'OpenEMR returned a different patient from the one this app was opened for, so nothing is shown.',
            401 => 'The sign-in has ended. Open the app again from the chart.',
            403 => 'OpenEMR does not allow this user to see the patient\'s demographics, which the app needs.',
            0 => 'OpenEMR did not answer in time. Try again.',
            default => "OpenEMR could not return the patient (HTTP {$this->status}). Try again.",
        };
    }
}

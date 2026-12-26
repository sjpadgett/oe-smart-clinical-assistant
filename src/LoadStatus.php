<?php

/**
 * How loading a source ended.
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

enum LoadStatus: string
{
    case Loaded = 'loaded';
    case Partial = 'partial';
    case Failed = 'failed';
    case NotAuthorized = 'not-authorized';
    case Unsupported = 'unsupported';

    public function label(): string
    {
        return match ($this) {
            self::Loaded => 'Loaded',
            self::Partial => 'Incomplete',
            self::Failed => 'Could not load',
            self::NotAuthorized => 'Not authorized',
            self::Unsupported => 'Not offered by this server',
        };
    }
}

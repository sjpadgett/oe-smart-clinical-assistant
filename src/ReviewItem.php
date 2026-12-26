<?php

/**
 * Something a review rule raised.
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

final class ReviewItem
{
    /**
     * @param string $rule the rule's ID and what it checks, so the reader can see why it was raised
     * @param string|null $recordId null when it is about a kind of record, not one record
     */
    public function __construct(
        public readonly string $level,
        public readonly string $rule,
        public readonly string $text,
        public readonly string $date = '',
        public readonly ?string $recordId = null,
    ) {
    }
}

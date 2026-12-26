<?php

/**
 * What the app tells OpenEMR about itself as an evidence-based decision support app.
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
 * OpenEMR shows these source attributes to clinicians beside the app's Launch button. The rules
 * they describe are in docs/SPEC.md, section 4.
 */
final class DecisionSupport
{
    /** @return array{dsi_type: string, dsi_source_attributes: list<array{name: string, value: string}>} */
    public static function registration(): array
    {
        $notUsed = 'Not used by any rule.';
        $attributes = [
            'evidence_based_citation' => 'None. The rules report facts recorded in the chart (laboratory flags, open referrals, '
                . 'overdue tasks). They are not taken from research or a guideline and recommend no treatment.',
            'evidence_based_developer' => 'Jerry Padgett, https://github.com/sjpadgett/oe-smart-clinical-assistant',
            'evidence_based_funding' => 'None.',
            'evidence_based_dates' => 'In development; no release yet.',
            'evidence_based_race' => $notUsed,
            'evidence_based_ethnicity' => $notUsed,
            'evidence_based_language' => $notUsed,
            'evidence_based_sexual_orientation' => $notUsed,
            'evidence_based_gender_identity' => $notUsed,
            'evidence_based_sex' => 'Shown in the header. ' . $notUsed,
            'evidence_based_dob' => 'Shown in the header. ' . $notUsed,
            'evidence_based_sdoh' => $notUsed,
            'evidence_based_health_status' => $notUsed,
        ];

        return [
            'dsi_type' => 'evidence',
            'dsi_source_attributes' => array_map(
                static fn(string $name, string $value): array => ['name' => $name, 'value' => $value],
                array_keys($attributes),
                array_values($attributes)
            ),
        ];
    }
}

<?php

/**
 * Settings. Copy to config.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

return [
    // Public URL of the public/ folder.
    'app_url' => 'https://localhost/clinical-assistant',

    // Sent to OpenEMR when the app registers.
    'contact' => 'admin@example.org',

    // Set to false only for a development server with a self-signed certificate.
    'verify_tls' => true,

    // For the times shown on the page, for example 'America/New_York'. Empty uses PHP's setting.
    // Use the same zone as OpenEMR, or times can be an hour out across a clock change.
    'timezone' => '',

    // Days a referral may stay open before the Briefing lists it for review.
    'referral_days' => 30,

    // Where credentials and the access log are kept. Empty uses var/. Never put it under public/.
    'data_dir' => '',
];

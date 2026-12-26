<?php

/**
 * The PHP session and the security headers.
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
 * OpenEMR opens the app in a frame on another site, so the cookie has to be SameSite=None and
 * Secure there, or the browser drops it after sign-in.
 */
final class Session
{
    public static function start(): void
    {
        $https = $_SERVER['HTTPS'] ?? '';
        $secure = str_starts_with(Config::appUrl(), 'https://')
            && (($https !== '' && $https !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $path = parse_url(Config::appUrl(), PHP_URL_PATH);
        session_name('oe_clinical_assistant');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => (is_string($path) ? rtrim($path, '/') : '') . '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $secure ? 'None' : 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        // An access token lasts an hour; an idle session shouldn't be collected sooner.
        ini_set('session.gc_maxlifetime', '3600');
        session_start();
    }

    /** Lets the browser's other windows go on while this one loads. */
    public static function release(): void
    {
        session_write_close();
    }

    public static function resume(): void
    {
        session_start();
    }

    public static function securityHeaders(): void
    {
        $ancestors = implode(' ', ["'self'", ...Config::frameAncestors()]);
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; connect-src 'self'; "
            . "form-action 'self'; base-uri 'none'; frame-ancestors {$ancestors}");
    }
}

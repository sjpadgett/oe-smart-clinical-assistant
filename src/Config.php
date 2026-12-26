<?php

/**
 * Settings (config.php) and the OpenEMR servers this app is registered with (var/clients.json).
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

/**
 * The registered servers are also the issuer allowlist: the app launches only against a server
 * it is registered with, so a forged ?iss= never receives a code or a token.
 */
final class Config
{
    public const APP_NAME = 'OpenEMR Clinical Assistant';

    /** @var array<mixed>|null */
    private static ?array $config = null;

    /** @return array<mixed> */
    private static function all(): array
    {
        if (self::$config === null) {
            $override = getenv('CA_CONFIG');
            $file = is_string($override) && $override !== '' ? $override : dirname(__DIR__) . '/config.php';
            $loaded = is_file($file) ? require $file : null;
            if (!is_array($loaded)) {
                throw new RuntimeException('Copy config.sample.php to config.php and set app_url.');
            }
            self::$config = $loaded;
            if (self::string('app_url') === '') {
                throw new RuntimeException('config.php must set app_url, the public URL of the public/ folder.');
            }
        }

        return self::$config;
    }

    private static function string(string $key): string
    {
        $value = self::all()[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    public static function appUrl(string $path = ''): string
    {
        return rtrim(self::string('app_url'), '/') . ($path !== '' ? '/' . $path : '');
    }

    public static function launchUri(): string
    {
        return self::appUrl('launch.php');
    }

    public static function redirectUri(): string
    {
        return self::appUrl('callback.php');
    }

    public static function contact(): string
    {
        return self::string('contact') !== '' ? self::string('contact') : 'admin@example.org';
    }

    /** On unless config.php sets it to exactly false. */
    public static function verifyTls(): bool
    {
        return (self::all()['verify_tls'] ?? true) !== false;
    }

    /** Kept once found: a large chart asks for it thousands of times, and the list is slow to build. */
    public static function timezone(): string
    {
        static $found = null;
        if (!is_string($found)) {
            $zone = self::string('timezone');
            $found = in_array($zone, timezone_identifiers_list(), true) ? $zone : date_default_timezone_get();
        }

        return $found;
    }

    /** How many days a referral may stay open before the Briefing raises it. */
    public static function referralDays(): int
    {
        $days = self::all()['referral_days'] ?? null;

        return is_int($days) && $days > 0 ? $days : 30;
    }

    /** Where clients.json and access.log are kept. Must not be reachable from the web. */
    public static function dataDir(): string
    {
        return self::string('data_dir') !== '' ? self::string('data_dir') : dirname(__DIR__) . '/var';
    }

    public static function normalizeIssuer(string $issuer): string
    {
        return rtrim(trim($issuer), '/');
    }

    /** @return array<string, array<mixed>> issuer => client record */
    public static function clients(): array
    {
        $file = self::dataDir() . '/clients.json';
        $decoded = is_file($file) ? json_decode((string)file_get_contents($file), true) : [];
        if (!is_array($decoded)) {
            throw new RuntimeException('clients.json cannot be read.');
        }
        $clients = [];
        foreach ($decoded as $issuer => $client) {
            if (is_array($client) && is_string($client['client_id'] ?? null)) {
                $clients[(string)$issuer] = $client;
            }
        }

        return $clients;
    }

    /** @return array<mixed>|null */
    public static function clientFor(string $issuer): ?array
    {
        return self::clients()[self::normalizeIssuer($issuer)] ?? null;
    }

    /** @param array<string, mixed> $client */
    public static function saveClient(string $issuer, array $client): void
    {
        $clients = self::clients();
        $clients[self::normalizeIssuer($issuer)] = $client;
        $file = self::dataDir() . '/clients.json';
        $temporary = $file . '.' . bin2hex(random_bytes(4));
        $json = json_encode($clients, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (file_put_contents($temporary, $json . "\n") === false || !chmod($temporary, 0600) || !rename($temporary, $file)) {
            throw new RuntimeException("Cannot write {$file}.");
        }
    }

    /**
     * Whether the request came to app_url's own host. The sign-in state is in that host's cookie,
     * so a launch opened under another name would come back without it.
     */
    public static function isAppHost(string $requestHost): bool
    {
        $url = parse_url(self::appUrl());
        if ($requestHost === '' || !is_array($url)) {
            return true;
        }
        $expected = strtolower(($url['host'] ?? '') . (isset($url['port']) ? ':' . $url['port'] : ''));
        $default = ($url['scheme'] ?? '') === 'http' ? ':80' : ':443';

        return in_array(strtolower($requestHost), [$expected, $expected . $default], true);
    }

    /** @return list<string> the origins of the registered servers, which may frame the app */
    public static function frameAncestors(): array
    {
        $origins = [];
        foreach (array_keys(self::clients()) as $issuer) {
            $url = parse_url($issuer);
            if (isset($url['scheme'], $url['host'])) {
                $origins[] = $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
            }
        }

        return array_values(array_unique($origins));
    }
}

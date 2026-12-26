<?php

/**
 * A signed-in launch, locked to the patient the server named.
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
 * The only place the app takes its patient from. If the app ever follows the chart from patient
 * to patient (FHIRcast), this is the class that changes.
 */
final class Launch
{
    private function __construct(
        public readonly string $id,
        public readonly string $issuer,
        public readonly string $accessToken,
        public readonly string $patientId,
        public readonly ?string $encounterId,
        public readonly string $scope,
        public readonly string $user,
        public readonly int $expiresAt,
        public readonly string $csrf,
        public readonly ?Chart $chart,
        public readonly bool $allDates,
    ) {
    }

    /** The launch for ?lid=, or null when it is unknown, expired or never finished signing in. */
    public static function find(mixed $id): ?self
    {
        $record = is_string($id) ? LaunchStore::get($id) : null;
        if (!is_string($id) || $record === null || !is_string($record['access_token'] ?? null) || !is_string($record['patient'] ?? null)) {
            return null;
        }
        $text = static fn(string $key): string => is_string($record[$key] ?? null) ? $record[$key] : '';

        return new self(
            $id,
            $text('issuer'),
            $text('access_token'),
            $text('patient'),
            $text('encounter') !== '' ? $text('encounter') : null,
            $text('scope'),
            $text('user'),
            is_int($record['expires_at'] ?? null) ? $record['expires_at'] : 0,
            $text('csrf'),
            is_array($record['chart'] ?? null) ? Chart::fromArray($record['chart']) : null,
            ($record['all_dates'] ?? null) === true,
        );
    }

    /**
     * What to keep from a token response, or null when it names no usable patient.
     *
     * @param array<mixed> $token
     * @return array<string, mixed>|null
     */
    public static function fromToken(array $token, string $requestedScope, int $now): ?array
    {
        $patient = $token['patient'] ?? null;
        if (!self::isId($patient)) {
            return null;
        }
        $expiresIn = is_numeric($token['expires_in'] ?? null) ? (int)$token['expires_in'] : 3600;

        return [
            'access_token' => $token['access_token'] ?? null,
            'patient' => $patient,
            'encounter' => self::isId($token['encounter'] ?? null) ? $token['encounter'] : null,
            // A server may leave scope out when it granted exactly what was asked for.
            'scope' => is_string($token['scope'] ?? null) ? $token['scope'] : $requestedScope,
            'user' => self::userFrom($token['id_token'] ?? null),
            'expires_at' => $now + $expiresIn - 30,
            'verifier' => null,
        ];
    }

    private static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9\-.]{1,64}$/D', $value) === 1;
    }

    /**
     * Who signed in, for the access log only. The ID token came straight from the token endpoint,
     * so its signature isn't checked; it is never used to allow anything.
     */
    private static function userFrom(mixed $idToken): string
    {
        $payload = is_string($idToken) ? (explode('.', $idToken)[1] ?? '') : '';
        $decoded = base64_decode(strtr($payload, '-_', '+/'), true);
        $claims = $decoded === false ? null : json_decode($decoded, true);
        $user = is_array($claims) ? ($claims['fhirUser'] ?? $claims['sub'] ?? null) : null;

        return is_string($user) ? $user : 'unknown';
    }
}

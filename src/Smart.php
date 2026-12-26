<?php

/**
 * SMART App Launch: discovery, PKCE, the authorize URL, the token exchange and registration.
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

final class Smart
{
    public function __construct(private readonly Http $http)
    {
    }

    /** @return array<mixed> the server's .well-known/smart-configuration */
    public function discover(string $issuer): array
    {
        $response = $this->http->request('GET', $issuer . '/.well-known/smart-configuration', ['Accept' => 'application/json']);
        $configuration = json_decode($response['body'], true);
        if (
            $response['status'] !== 200 || !is_array($configuration)
            || !is_string($configuration['authorization_endpoint'] ?? null)
            || !is_string($configuration['token_endpoint'] ?? null)
        ) {
            throw new RuntimeException("No SMART configuration at {$issuer} (HTTP {$response['status']}).");
        }

        return $configuration;
    }

    public static function randomToken(int $bytes = 32): string
    {
        return self::base64Url(random_bytes(max(16, $bytes)));
    }

    private static function base64Url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function authorizeUrl(
        string $endpoint,
        string $clientId,
        string $issuer,
        string $scope,
        string $state,
        string $verifier,
        ?string $launch
    ): string {
        $query = [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => Config::redirectUri(),
            'scope' => $scope,
            'state' => $state,
            'aud' => $issuer,
            'code_challenge' => self::base64Url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
        ];
        if ($launch !== null) {
            $query['launch'] = $launch;
        }

        return $endpoint . (str_contains($endpoint, '?') ? '&' : '?') . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param array<mixed> $client
     * @return array<mixed> the token response
     */
    public function exchangeCode(string $endpoint, array $client, string $code, string $verifier): array
    {
        $response = $this->http->request('POST', $endpoint, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ], http_build_query([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => Config::redirectUri(),
            'client_id' => $client['client_id'] ?? '',
            'client_secret' => $client['client_secret'] ?? '',
            'code_verifier' => $verifier,
        ]));
        $token = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($token) || !is_string($token['access_token'] ?? null)) {
            $error = is_array($token) && is_string($token['error'] ?? null) ? $token['error'] : 'no access token';
            throw new RuntimeException("The token request failed (HTTP {$response['status']}: {$error}).");
        }

        return $token;
    }

    /**
     * Registers the app (RFC 7591) with the scopes it needs that the server offers.
     *
     * @return array{client: array<string, mixed>, not_offered: list<string>}
     */
    public function register(string $issuer): array
    {
        $configuration = $this->discover($issuer);
        $wanted = Scopes::registration();
        $offered = is_array($configuration['scopes_supported'] ?? null)
            ? array_filter($configuration['scopes_supported'], is_string(...))
            : $wanted;
        $scopes = array_values(array_intersect($wanted, $offered));
        foreach (['launch', 'user/Patient.rs'] as $required) {
            if (!in_array($required, $scopes, true)) {
                throw new RuntimeException("The server doesn't offer the {$required} scope. Is the FHIR API turned on?");
            }
        }
        // OpenEMR leaves registration out of smart-configuration; it sits beside authorize.
        $authorize = is_string($configuration['authorization_endpoint'] ?? null) ? $configuration['authorization_endpoint'] : '';
        $endpoint = $configuration['registration_endpoint'] ?? null;
        if (!is_string($endpoint) || $endpoint === '') {
            $endpoint = (string)preg_replace('~/authorize/?$~', '/registration', $authorize);
        }
        $response = $this->http->request('POST', $endpoint, [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], json_encode([
            'application_type' => 'private',
            'client_name' => Config::APP_NAME,
            'contacts' => [Config::contact()],
            'redirect_uris' => [Config::redirectUri()],
            // OpenEMR keeps initiate_login_uri as the app's SMART launch address.
            'initiate_login_uri' => Config::launchUri(),
            'launch_uris' => [Config::launchUri()],
            'grant_types' => ['authorization_code'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'client_secret_post',
            'scope' => implode(' ', $scopes),
        ] + DecisionSupport::registration(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $client = json_decode($response['body'], true);
        if (
            $response['status'] < 200 || $response['status'] >= 300 || !is_array($client)
            || !is_string($client['client_id'] ?? null) || !is_string($client['client_secret'] ?? null)
        ) {
            $reason = is_array($client) ? ($client['error_description'] ?? $client['error'] ?? null) : null;
            throw new RuntimeException("Registration was refused (HTTP {$response['status']})" . (is_string($reason) ? ": {$reason}" : '.'));
        }

        return [
            'client' => [
                'client_id' => $client['client_id'],
                'client_secret' => $client['client_secret'],
                'scope' => implode(' ', $scopes),
                'registration_client_uri' => $client['registration_client_uri'] ?? null,
                'registration_access_token' => $client['registration_access_token'] ?? null,
                'registered' => gmdate('c'),
            ],
            'not_offered' => array_values(array_diff($wanted, $scopes)),
        ];
    }
}

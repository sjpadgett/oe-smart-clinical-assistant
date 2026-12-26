<?php

/**
 * HTTP requests with curl, several at once.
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

use InvalidArgumentException;

/**
 * A request that can't connect comes back with status 0, never an exception, so one broken
 * endpoint can't take the others down with it.
 */
final class Http
{
    public function __construct(private readonly bool $verifyTls, private readonly int $timeout = 45)
    {
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        return $this->run(['one' => $this->handle($method, $url, $headers, $body)])['one'];
    }

    /**
     * @param array<string, string> $urls key => URL
     * @param array<string, string> $headers
     * @return array<string, array{status: int, body: string}>
     */
    public function getAll(array $urls, array $headers): array
    {
        return $this->run(array_map(fn(string $url): \CurlHandle => $this->handle('GET', $url, $headers, null), $urls));
    }

    /**
     * @param array<string, string> $headers
     * @throws InvalidArgumentException for an empty method or URL, which is a coding error
     */
    private function handle(string $method, string $url, array $headers, ?string $body): \CurlHandle
    {
        if ($method === '' || $url === '') {
            throw new InvalidArgumentException('A request needs a method and a URL.');
        }
        $handle = curl_init();
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            // A redirect could carry the token to another server.
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => $this->verifyTls,
            CURLOPT_SSL_VERIFYHOST => $this->verifyTls ? 2 : 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }

        return $handle;
    }

    /**
     * @template K of string
     * @param array<K, \CurlHandle> $handles
     * @return array<K, array{status: int, body: string}>
     */
    private function run(array $handles): array
    {
        $multi = curl_multi_init();
        foreach ($handles as $handle) {
            curl_multi_add_handle($multi, $handle);
        }
        do {
            $state = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $state === CURLM_OK);
        $errors = [];
        while (is_array($info = curl_multi_info_read($multi))) {
            if ($info['result'] !== CURLE_OK) {
                $errors[spl_object_id($info['handle'])] = true;
            }
        }
        $results = [];
        foreach ($handles as $key => $handle) {
            // A response cut off part-way has a 200 status; it still failed.
            $failed = isset($errors[spl_object_id($handle)]);
            $results[$key] = [
                'status' => $failed ? 0 : curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                'body' => $failed ? '' : (string)curl_multi_getcontent($handle),
            ];
            curl_multi_remove_handle($multi, $handle);
        }

        return $results;
    }
}

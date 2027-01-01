<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Semaphore\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreHttpException;
use LibreNMS\Plugins\Semaphore\Exceptions\SemaphoreTransportException;
use RuntimeException;

/**
 * Thin, strictly validated HTTP client for the Semaphore UI REST API.
 */
class SemaphoreClient
{
    /** Validate and normalize a Semaphore base URL. */
    public static function validatedBaseUrl(string $raw, bool $allowHttp = false): string
    {
        $url = rtrim(trim($raw), '/');
        if ($url === '') {
            throw new InvalidArgumentException('SEMAPHORE_URL is not configured.');
        }
        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new InvalidArgumentException('SEMAPHORE_URL must be a valid URL.');
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && ! ($allowHttp && $scheme === 'http')) {
            throw new InvalidArgumentException('SEMAPHORE_URL must use HTTPS unless SEMAPHORE_ALLOW_HTTP=true.');
        }
        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('SEMAPHORE_URL must not contain credentials, query strings, or fragments.');
        }

        return $url;
    }

    public function baseUrl(): string
    {
        return self::validatedBaseUrl(
            (string) config('semaphore.url', ''),
            (bool) config('semaphore.allow_http', false)
        );
    }

    /** @return array<string,mixed>|list<mixed> */
    public function get(string $path): array
    {
        return $this->request('GET', $path);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|list<mixed>
     */
    public function post(string $path, array $payload = []): array
    {
        return $this->request('POST', $path, $payload);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|list<mixed>
     */
    public function put(string $path, array $payload = []): array
    {
        return $this->request('PUT', $path, $payload);
    }

    /** @return array<string,mixed>|list<mixed> */
    public function delete(string $path): array
    {
        return $this->request('DELETE', $path);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>|list<mixed>
     */
    protected function request(string $method, string $path, array $payload = []): array
    {
        $token = trim((string) config('semaphore.token', ''));
        if ($token === '') {
            throw new RuntimeException('SEMAPHORE_TOKEN is not configured.');
        }
        $cleanPath = ltrim($path, '/');
        if ($cleanPath === '' || str_contains($cleanPath, '..') || preg_match('/[\x00-\x1F\x7F\s]/', $cleanPath)) {
            throw new InvalidArgumentException('Invalid Semaphore API path.');
        }

        $timeout = max(2, min(30, (int) config('semaphore.timeout_seconds', 10)));
        $endpoint = $this->baseUrl().'/api/'.$cleanPath;

        $http = Http::acceptJson()
            ->withToken($token)
            ->timeout($timeout)
            ->connectTimeout(min(5, $timeout));

        $options = ['allow_redirects' => false];
        $caBundle = trim((string) config('semaphore.ca_bundle', ''));
        if ($caBundle !== '') {
            if (! is_readable($caBundle)) {
                throw new InvalidArgumentException("Configured SEMAPHORE_CA_BUNDLE is missing or unreadable: {$caBundle}");
            }
            $options['verify'] = $caBundle;
        }
        $http = $http->withOptions($options);

        try {
            $jsonBody = $payload === [] ? '{}' : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $response = match ($method) {
                'POST' => $http->withBody($jsonBody, 'application/json')->post($endpoint),
                'PUT' => $http->withBody($jsonBody, 'application/json')->put($endpoint),
                'DELETE' => $http->delete($endpoint),
                default => $http->get($endpoint),
            };
        } catch (ConnectionException $e) {
            throw new SemaphoreTransportException(
                'Semaphore API connection/timeout error (outcome may be ambiguous): '.$e->getMessage(),
                0,
                $e
            );
        } catch (\Throwable $e) {
            throw new SemaphoreTransportException(
                'Semaphore API transport error: '.$e->getMessage(),
                0,
                $e
            );
        }

        if (! $response->successful()) {
            $status = $response->status();
            $body = trim((string) $response->body());
            $snippet = $body !== '' ? ': '.substr(preg_replace('/\s+/', ' ', $body), 0, 160) : '';
            throw new SemaphoreHttpException("Semaphore API returned HTTP {$status}{$snippet}", $status);
        }

        if ($response->status() === 204 || trim((string) $response->body()) === '') {
            return [];
        }

        $decoded = $response->json();
        if (! is_array($decoded)) {
            throw new RuntimeException('Semaphore API returned an unexpected non-JSON response.');
        }

        return $decoded;
    }
}

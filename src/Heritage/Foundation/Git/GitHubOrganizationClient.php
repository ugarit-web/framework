<?php

declare(strict_types=1);

namespace Heritage\Foundation\Git;

use RuntimeException;

/**
 * Class GitHubOrganizationClient
 *
 * Lightweight HTTP client for interacting with the GitHub REST API v3 and Packagist API
 * during Scribe Git and Artifact synchronization workflows. Supports token verification,
 * organization membership checks, automated repository provisioning, remote tag inspection,
 * and Packagist package synchronization.
 */
class GitHubOrganizationClient
{
    /**
     * Default public GitHub OAuth App Client ID used for browser-based Device Flow sign-in.
     *
     * Note: Device Flow does NOT use a Client Secret. Can be overridden via UGARIT_GITHUB_CLIENT_ID
     * or the `--client-id` option on `php scribe git:auth`.
     *
     * @var string
     */
    public const DEFAULT_OAUTH_CLIENT_ID = 'Ov23liXYT9Ifmt7qHAp9';

    /**
     * Base URL for the GitHub REST API.
     *
     * @var string
     */
    protected string $apiBaseUrl;

    /**
     * Base URL for GitHub OAuth endpoints (Device Flow authorization and token polling).
     *
     * @var string
     */
    protected string $oauthBaseUrl;

    /**
     * Optional custom HTTP transport callback for unit testing without network calls.
     *
     * Signature: fn(string $method, string $url, array $headers, ?string $body): array{status: int, body: string, headers: array<string, string>}
     *
     * @var callable|null
     */
    protected $transport;

    /**
     * Create a new GitHub organization API client instance.
     *
     * @param  string  $apiBaseUrl  GitHub REST API root URL.
     * @param  callable|null  $transport  Optional HTTP transport override for testing.
     * @param  string  $oauthBaseUrl  GitHub OAuth web root URL for Device Flow endpoints.
     */
    public function __construct(
        string $apiBaseUrl = 'https://api.github.com',
        ?callable $transport = null,
        string $oauthBaseUrl = 'https://github.com'
    ) {
        $this->apiBaseUrl = rtrim($apiBaseUrl, '/');
        $this->transport = $transport;
        $this->oauthBaseUrl = rtrim($oauthBaseUrl, '/');
    }

    /**
     * Request a GitHub OAuth Device Flow authorization code for browser-based CLI sign-in.
     *
     * @param  string  $clientId  Public GitHub OAuth App Client ID (no secret required).
     * @param  string  $scope  Space-delimited OAuth scopes to request.
     * @return array{device_code: string, user_code: string, verification_uri: string, expires_in: int, interval: int}
     *
     * @throws \RuntimeException When GitHub rejects the device code request.
     */
    public function requestDeviceCode(string $clientId, string $scope = 'repo read:org'): array
    {
        $clientId = trim($clientId);
        if ($clientId === '') {
            throw new RuntimeException('A GitHub OAuth App Client ID is required for browser sign-in.');
        }

        $headers = [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'User-Agent: Ugarit-Scribe-CLI/1.0',
        ];

        $body = http_build_query([
            'client_id' => $clientId,
            'scope' => $scope,
        ]);

        $response = $this->request('POST', "{$this->oauthBaseUrl}/login/device/code", $headers, $body);
        $data = (array) json_decode($response['body'], true);

        if ($response['status'] !== 200 || empty($data['device_code']) || empty($data['user_code'])) {
            $error = (string) ($data['error_description'] ?? ($data['error'] ?? $this->extractMessage($response['body'])));

            throw new RuntimeException(
                sprintf('GitHub device authorization request failed (HTTP %d): %s', $response['status'], $error)
            );
        }

        return [
            'device_code' => (string) $data['device_code'],
            'user_code' => (string) $data['user_code'],
            'verification_uri' => (string) ($data['verification_uri'] ?? 'https://github.com/login/device'),
            'expires_in' => max(1, (int) ($data['expires_in'] ?? 900)),
            'interval' => max(1, (int) ($data['interval'] ?? 5)),
        ];
    }

    /**
     * Poll GitHub's OAuth Device Flow token endpoint until the user approves access in the browser.
     *
     * @param  string  $clientId  Public GitHub OAuth App Client ID.
     * @param  string  $deviceCode  Device code returned by {@see requestDeviceCode()}.
     * @param  int  $interval  Initial polling interval in seconds.
     * @param  int  $expiresIn  Maximum seconds to keep polling before timing out.
     * @param  callable|null  $sleep  Optional sleep callback `fn(int $seconds): void` for unit testing.
     * @return string Issued GitHub OAuth access token.
     *
     * @throws \RuntimeException When authorization is denied, expires, or fails.
     */
    public function pollDeviceAccessToken(
        string $clientId,
        string $deviceCode,
        int $interval = 5,
        int $expiresIn = 900,
        ?callable $sleep = null
    ): string {
        $headers = [
            'Accept: application/json',
            'Content-Type: application/x-www-form-urlencoded',
            'User-Agent: Ugarit-Scribe-CLI/1.0',
        ];

        $body = http_build_query([
            'client_id' => trim($clientId),
            'device_code' => $deviceCode,
            'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code',
        ]);

        $waitSeconds = max(1, $interval);
        $elapsed = 0;
        $sleepFn = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };

        while ($elapsed < $expiresIn) {
            $sleepFn($waitSeconds);
            $elapsed += $waitSeconds;

            $response = $this->request('POST', "{$this->oauthBaseUrl}/login/oauth/access_token", $headers, $body);
            $data = (array) json_decode($response['body'], true);

            if (! empty($data['access_token'])) {
                return (string) $data['access_token'];
            }

            $error = (string) ($data['error'] ?? '');

            // Continue polling while the user has not yet completed browser approval.
            if ($error === 'authorization_pending') {
                continue;
            }

            // Honor RFC 8628 slow_down backoff instruction (increase interval by 5 seconds).
            if ($error === 'slow_down') {
                $waitSeconds = isset($data['interval']) ? max($waitSeconds + 1, (int) $data['interval']) : $waitSeconds + 5;

                continue;
            }

            $description = (string) ($data['error_description'] ?? ($error !== '' ? $error : $this->extractMessage($response['body'])));

            throw new RuntimeException("GitHub browser authorization failed: {$description}");
        }

        throw new RuntimeException('GitHub browser authorization timed out before approval was completed.');
    }

    /**
     * Verify a GitHub Personal Access Token and return the authenticated user profile.
     *
     * @param  string  $token  GitHub Personal Access Token.
     * @return array{login: string, name: string, scopes: string}
     *
     * @throws \RuntimeException When authentication fails.
     */
    public function verifyToken(string $token): array
    {
        $response = $this->request('GET', "{$this->apiBaseUrl}/user", $this->githubHeaders($token));

        if ($response['status'] !== 200) {
            throw new RuntimeException(
                sprintf('GitHub token verification failed with HTTP %d: %s', $response['status'], $this->extractMessage($response['body']))
            );
        }

        $data = (array) json_decode($response['body'], true);

        return [
            'login' => (string) ($data['login'] ?? ''),
            'name' => (string) ($data['name'] ?? ($data['login'] ?? '')),
            'scopes' => (string) ($response['headers']['x-oauth-scopes'] ?? ''),
        ];
    }

    /**
     * Verify that the target organization (or personal owner namespace) exists and is accessible.
     *
     * @param  string  $organization  Target GitHub organization or owner slug.
     * @param  string  $token  GitHub Personal Access Token.
     * @return array{login: string, type: string}
     *
     * @throws \RuntimeException When the organization or owner namespace cannot be accessed.
     */
    public function verifyOrganization(string $organization, string $token): array
    {
        $orgSlug = rawurlencode(trim($organization));
        $orgResponse = $this->request('GET', "{$this->apiBaseUrl}/orgs/{$orgSlug}", $this->githubHeaders($token));

        if ($orgResponse['status'] === 200) {
            $data = (array) json_decode($orgResponse['body'], true);

            return [
                'login' => (string) ($data['login'] ?? $organization),
                'type' => 'Organization',
            ];
        }

        // Fall back to checking a personal GitHub user account when the owner slug is a user.
        $userResponse = $this->request('GET', "{$this->apiBaseUrl}/users/{$orgSlug}", $this->githubHeaders($token));

        if ($userResponse['status'] === 200) {
            $data = (array) json_decode($userResponse['body'], true);

            return [
                'login' => (string) ($data['login'] ?? $organization),
                'type' => (string) ($data['type'] ?? 'User'),
            ];
        }

        throw new RuntimeException(
            sprintf('Unable to access GitHub organization or owner [%s] (HTTP %d).', $organization, $orgResponse['status'])
        );
    }

    /**
     * Check whether a repository exists under the given organization or owner.
     *
     * @param  string  $owner  Organization or user login.
     * @param  string  $repo  Repository name.
     * @param  string  $token  GitHub Personal Access Token.
     * @return array<string, mixed>|null Repository metadata array if found, or null if 404.
     */
    public function getRepository(string $owner, string $repo, string $token): ?array
    {
        $url = sprintf('%s/repos/%s/%s', $this->apiBaseUrl, rawurlencode($owner), rawurlencode($repo));
        $response = $this->request('GET', $url, $this->githubHeaders($token));

        if ($response['status'] === 200) {
            return (array) json_decode($response['body'], true);
        }

        if ($response['status'] === 404) {
            return null;
        }

        throw new RuntimeException(
            sprintf('Failed to inspect GitHub repository [%s/%s] (HTTP %d): %s', $owner, $repo, $response['status'], $this->extractMessage($response['body']))
        );
    }

    /**
     * Ensure that a repository exists on the target organization (or personal account), creating it if absent.
     *
     * @param  string  $owner  Target organization or user login.
     * @param  string  $repo  Repository name.
     * @param  string  $token  GitHub Personal Access Token.
     * @param  string  $authenticatedUser  Login of the authenticated token owner.
     * @param  string  $description  Human-readable repository description.
     * @param  bool  $private  Whether a newly created repository should be private.
     * @return array{created: bool, clone_url: string, html_url: string, private: bool}
     */
    public function ensureRepository(
        string $owner,
        string $repo,
        string $token,
        string $authenticatedUser,
        string $description = '',
        bool $private = true
    ): array {
        $existing = $this->getRepository($owner, $repo, $token);

        if ($existing !== null) {
            return [
                'created' => false,
                'clone_url' => (string) ($existing['clone_url'] ?? "https://github.com/{$owner}/{$repo}.git"),
                'html_url' => (string) ($existing['html_url'] ?? "https://github.com/{$owner}/{$repo}"),
                'private' => (bool) ($existing['private'] ?? $private),
            ];
        }

        // Provision under /user/repos if owner matches authenticated user, otherwise /orgs/{org}/repos.
        $endpoint = strcasecmp($owner, $authenticatedUser) === 0
            ? "{$this->apiBaseUrl}/user/repos"
            : sprintf('%s/orgs/%s/repos', $this->apiBaseUrl, rawurlencode($owner));

        $payload = json_encode([
            'name' => $repo,
            'description' => $description,
            'private' => $private,
            'auto_init' => false,
        ], JSON_UNESCAPED_SLASHES);

        $response = $this->request('POST', $endpoint, $this->githubHeaders($token), (string) $payload);

        if (! in_array($response['status'], [200, 201], true)) {
            throw new RuntimeException(
                sprintf('Failed to create GitHub repository [%s/%s] (HTTP %d): %s', $owner, $repo, $response['status'], $this->extractMessage($response['body']))
            );
        }

        $created = (array) json_decode($response['body'], true);

        return [
            'created' => true,
            'clone_url' => (string) ($created['clone_url'] ?? "https://github.com/{$owner}/{$repo}.git"),
            'html_url' => (string) ($created['html_url'] ?? "https://github.com/{$owner}/{$repo}"),
            'private' => (bool) ($created['private'] ?? $private),
        ];
    }

    /**
     * Trigger Packagist package creation or metadata synchronization for a public repository.
     *
     * @param  string  $repositoryUrl  Public GitHub repository URL (e.g. https://github.com/ugarit-artifacts/i18n).
     * @param  string  $username  Packagist username.
     * @param  string  $apiToken  Packagist API token.
     * @return array{action: string, status: string}
     */
    public function syncPackagist(string $repositoryUrl, string $username, string $apiToken): array
    {
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'User-Agent: Ugarit-Scribe-CLI/1.0',
        ];
        $body = (string) json_encode(['repository' => ['url' => $repositoryUrl]], JSON_UNESCAPED_SLASHES);
        $query = http_build_query(['username' => $username, 'apiToken' => $apiToken]);

        // Attempt update-package first; if not yet registered on Packagist, fall back to create-package.
        $updateResponse = $this->request('POST', "https://packagist.org/api/update-package?{$query}", $headers, $body);

        if ($updateResponse['status'] >= 200 && $updateResponse['status'] < 300) {
            return ['action' => 'updated', 'status' => 'success'];
        }

        $createResponse = $this->request('POST', "https://packagist.org/api/create-package?{$query}", $headers, $body);

        if ($createResponse['status'] >= 200 && $createResponse['status'] < 300) {
            return ['action' => 'created', 'status' => 'success'];
        }

        throw new RuntimeException(
            sprintf('Packagist sync failed for [%s] (HTTP %d): %s', $repositoryUrl, $createResponse['status'], $this->extractMessage($createResponse['body']))
        );
    }

    /**
     * Build standard GitHub REST API v3 request headers.
     *
     * @param  string  $token
     * @return array<int, string>
     */
    protected function githubHeaders(string $token): array
    {
        return [
            "Authorization: Bearer {$token}",
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: 2022-11-28',
            'Content-Type: application/json',
            'User-Agent: Ugarit-Scribe-CLI/1.0',
        ];
    }

    /**
     * Execute an HTTP request using cURL (or injected test transport).
     *
     * @param  string  $method
     * @param  string  $url
     * @param  array<int, string>  $headers
     * @param  string|null  $body
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    protected function request(string $method, string $url, array $headers = [], ?string $body = null): array
    {
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $headers, $body);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException("Unable to initialize cURL request to [{$url}].");
        }

        $responseHeaders = [];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$responseHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $len;
            },
        ];

        // Leverage the operating system's native Root CA store (critical on Windows PHP CLI setups
        // without curl.cainfo configured in php.ini) while preserving full TLS peer verification.
        if (defined('CURLOPT_SSL_OPTIONS') && defined('CURLSSLOPT_NATIVE_CA')) {
            $options[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }

        curl_setopt_array($ch, $options);

        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $rawBody = curl_exec($ch);

        if ($rawBody === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP request to [{$url}] failed: {$err}");
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return [
            'status' => $status,
            'body' => (string) $rawBody,
            'headers' => $responseHeaders,
        ];
    }

    /**
     * Extract a readable error message from a JSON API response body.
     *
     * @param  string  $body
     * @return string
     */
    protected function extractMessage(string $body): string
    {
        $decoded = json_decode($body, true);

        if (is_array($decoded) && isset($decoded['message'])) {
            return (string) $decoded['message'];
        }

        return trim($body) !== '' ? trim($body) : 'Unknown API error';
    }
}

<?php

declare(strict_types=1);

namespace Heritage\Foundation\Git;

use RuntimeException;

/**
 * Class GitCredentialStore
 *
 * Manages secure storage and resolution of Git organization credentials for Scribe CLI
 * commands using a hybrid model:
 * 1. Per-project environment overrides (.env variables UGARIT_GIT_*), verified against .gitignore.
 * 2. Developer-scoped global credential store (~/.ugarit/git-credentials.json) outside repositories.
 *
 * Tokens are never written into .git/config or committed configuration files; instead, they
 * are injected per process invocation via ephemeral Git HTTP extra headers.
 */
class GitCredentialStore
{
    /**
     * Custom path override for the global credentials JSON file (primarily used in tests).
     *
     * @var string|null
     */
    protected ?string $customStorePath = null;

    /**
     * Create a new Git credential store instance.
     *
     * @param  string|null  $customStorePath  Optional explicit file path for the global credential store.
     */
    public function __construct(?string $customStorePath = null)
    {
        $this->customStorePath = $customStorePath;
    }

    /**
     * Resolve the absolute filesystem path to the developer's global credential store file.
     *
     * @return string
     *
     * @throws \RuntimeException When the user home directory cannot be determined.
     */
    public function getStorePath(): string
    {
        if ($this->customStorePath !== null) {
            return $this->customStorePath;
        }

        // Resolve the user home directory across POSIX (HOME) and Windows (USERPROFILE).
        $home = getenv('USERPROFILE') ?: getenv('HOME') ?: ($_SERVER['USERPROFILE'] ?? $_SERVER['HOME'] ?? '');

        if ($home === '') {
            throw new RuntimeException('Unable to resolve the developer home directory for ~/.ugarit/git-credentials.json.');
        }

        return rtrim((string) $home, '/\\').DIRECTORY_SEPARATOR.'.ugarit'.DIRECTORY_SEPARATOR.'git-credentials.json';
    }

    /**
     * Save organization credentials into the developer's global credential store.
     *
     * @param  string  $organization  Target GitHub organization or owner slug.
     * @param  string  $username  Authenticated GitHub username.
     * @param  string  $token  Personal Access Token or Fine-Grained Organization Token.
     * @param  array<string, string>  $extra  Optional metadata (such as artifacts_organization or packagist credentials).
     * @return string The path where credentials were stored.
     */
    public function saveGlobalCredentials(
        string $organization,
        string $username,
        string $token,
        array $extra = []
    ): string {
        $storePath = $this->getStorePath();
        $dir = dirname($storePath);

        // Ensure ~/.ugarit directory exists with restricted permissions where supported.
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        $payload = $this->readRawStore();
        $orgKey = strtolower(trim($organization));

        // Store credentials keyed by organization slug so multiple organizations can coexist cleanly.
        $payload['default_organization'] = $orgKey;
        $payload['organizations'][$orgKey] = array_merge([
            'organization' => trim($organization),
            'username' => trim($username),
            'token' => trim($token),
            'updated_at' => gmdate('c'),
        ], $extra);

        $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        file_put_contents($storePath, $encoded.PHP_EOL);

        // Apply strict owner-only read/write permissions on POSIX systems.
        if (DIRECTORY_SEPARATOR === '/') {
            @chmod($storePath, 0600);
        }

        return $storePath;
    }

    /**
     * Resolve credentials for a given organization, preferring environment overrides over the global store.
     *
     * @param  string|null  $organization  Target organization slug (falls back to configured or default org).
     * @param  array<string, mixed>  $envOverrides  Optional explicit environment map for testing.
     * @return array{organization: string, artifacts_organization: string, username: string, token: string, packagist_username: string, packagist_token: string}|null
     */
    public function resolveCredentials(?string $organization = null, array $envOverrides = []): ?array
    {
        $envUser = $this->readEnv('UGARIT_GIT_USERNAME', $envOverrides);
        $envToken = $this->readEnv('UGARIT_GIT_TOKEN', $envOverrides);
        $envOrg = $this->readEnv('UGARIT_GIT_ORG', $envOverrides);
        $envArtifactsOrg = $this->readEnv('UGARIT_GIT_ARTIFACTS_ORG', $envOverrides);
        $envPackagistUser = $this->readEnv('PACKAGIST_USERNAME', $envOverrides);
        $envPackagistToken = $this->readEnv('PACKAGIST_API_TOKEN', $envOverrides);

        $store = $this->readRawStore();
        $targetOrg = trim((string) ($organization ?: $envOrg ?: ($store['default_organization'] ?? '')));
        $orgKey = strtolower($targetOrg);
        $storedEntry = ($orgKey !== '' && isset($store['organizations'][$orgKey]))
            ? (array) $store['organizations'][$orgKey]
            : [];

        // Fall back to default_organization entry if the requested organization shares credentials (e.g. artifacts org).
        if ($storedEntry === [] && ! empty($store['default_organization'])) {
            $defaultKey = (string) $store['default_organization'];
            $candidate = (array) ($store['organizations'][$defaultKey] ?? []);
            if ($candidate !== []) {
                $storedEntry = $candidate;
            }
        }

        $resolvedUser = $envUser !== '' ? $envUser : (string) ($storedEntry['username'] ?? '');
        $resolvedToken = $envToken !== '' ? $envToken : (string) ($storedEntry['token'] ?? '');
        $resolvedOrg = $targetOrg !== '' ? $targetOrg : (string) ($storedEntry['organization'] ?? '');
        $resolvedArtifactsOrg = $envArtifactsOrg !== ''
            ? $envArtifactsOrg
            : (string) ($storedEntry['artifacts_organization'] ?? $resolvedOrg);

        if ($resolvedUser === '' || $resolvedToken === '') {
            return null;
        }

        return [
            'organization' => $resolvedOrg,
            'artifacts_organization' => $resolvedArtifactsOrg !== '' ? $resolvedArtifactsOrg : $resolvedOrg,
            'username' => $resolvedUser,
            'token' => $resolvedToken,
            'packagist_username' => $envPackagistUser !== '' ? $envPackagistUser : (string) ($storedEntry['packagist_username'] ?? ''),
            'packagist_token' => $envPackagistToken !== '' ? $envPackagistToken : (string) ($storedEntry['packagist_token'] ?? ''),
        ];
    }

    /**
     * Write project-specific Git environment variables into the project's .env file safely.
     *
     * Verifies that .gitignore protects .env before writing any secret token.
     *
     * @param  string  $basePath  Project root path.
     * @param  array<string, string>  $variables  Key-value map of UGARIT_GIT_* variables.
     * @return void
     *
     * @throws \RuntimeException When .gitignore does not ignore .env.
     */
    public function writeProjectEnv(string $basePath, array $variables): void
    {
        $gitignorePath = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'.gitignore';

        if (! is_file($gitignorePath)) {
            throw new RuntimeException('Refusing to write Git token to .env because .gitignore is missing.');
        }

        $gitignore = (string) file_get_contents($gitignorePath);
        if (! preg_match('/^\s*\/?\.env\s*$/m', $gitignore)) {
            throw new RuntimeException('Refusing to write Git token to .env because .env is not listed in .gitignore.');
        }

        $envPath = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'.env';
        $contents = is_file($envPath) ? (string) file_get_contents($envPath) : '';

        // Upsert each requested environment variable without disturbing existing lines.
        foreach ($variables as $key => $value) {
            $escaped = str_contains($value, ' ') ? '"'.$value.'"' : $value;
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

            if (preg_match($pattern, $contents)) {
                $contents = (string) preg_replace($pattern, "{$key}={$escaped}", $contents);
            } else {
                $contents = rtrim($contents).PHP_EOL."{$key}={$escaped}".PHP_EOL;
            }
        }

        file_put_contents($envPath, $contents);
    }

    /**
     * Build ephemeral Git CLI arguments that authenticate HTTPS operations in memory
     * without persisting credentials inside .git/config.
     *
     * @param  string  $username  GitHub username.
     * @param  string  $token  GitHub Personal Access Token.
     * @param  string  $hostUrl  Target HTTPS Git host prefix.
     * @return array<int, string>
     */
    public function buildEphemeralGitAuthArgs(
        string $username,
        string $token,
        string $hostUrl = 'https://github.com/'
    ): array {
        $basic = base64_encode("{$username}:{$token}");

        return [
            '-c',
            "http.{$hostUrl}.extraheader=Authorization: Basic {$basic}",
        ];
    }

    /**
     * Read and decode the raw JSON store from disk, returning an empty structure if absent.
     *
     * @return array<string, mixed>
     */
    protected function readRawStore(): array
    {
        $path = $this->getStorePath();

        if (! is_file($path)) {
            return ['organizations' => []];
        }

        // Strip optional UTF-8 BOM written by Windows editors or PowerShell 5.1 Set-Content.
        $raw = ltrim((string) file_get_contents($path), "\xEF\xBB\xBF");
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : ['organizations' => []];
    }

    /**
     * Read a single environment variable from explicit overrides, $_ENV, or getenv().
     *
     * @param  string  $key
     * @param  array<string, mixed>  $overrides
     * @return string
     */
    protected function readEnv(string $key, array $overrides = []): string
    {
        if (array_key_exists($key, $overrides)) {
            return trim((string) $overrides[$key]);
        }

        $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        return is_string($val) ? trim($val) : '';
    }
}

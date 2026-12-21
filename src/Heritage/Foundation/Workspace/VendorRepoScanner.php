<?php

declare(strict_types=1);

namespace Heritage\Foundation\Workspace;

use Heritage\Foundation\Git\ArtifactSubtreeManager;
use Heritage\Foundation\Git\GitCredentialStore;
use Heritage\Foundation\Git\GitHubOrganizationClient;
use RuntimeException;

/**
 * Class VendorRepoScanner
 *
 * Automatically discovers every Ugarit package and artifact installed under
 * `vendor/{ugarit,ugaritco,ugarit-artifacts}/*`, resolving Composer path symlinks
 * or Windows junctions to their canonical Git repositories via `realpath()`.
 *
 * Eliminates the need for any manual repository list: editing any file directly
 * inside `vendor/` updates the underlying repository immediately, and the scanner
 * detects only dirty or ahead repositories for safe Push, Tag, and Packagist ops.
 */
class VendorRepoScanner
{
    /**
     * Default vendor namespaces scanned for Ugarit Git repositories.
     */
    public const DEFAULT_OWNERS = ['ugarit', 'ugaritco', 'ugarit-artifacts'];

    /**
     * Low-level Git runner and version validator.
     *
     * @var \Heritage\Foundation\Git\ArtifactSubtreeManager
     */
    protected ArtifactSubtreeManager $git;

    /**
     * Credential store for ephemeral HTTPS authentication.
     *
     * @var \Heritage\Foundation\Git\GitCredentialStore
     */
    protected GitCredentialStore $credentials;

    /**
     * HTTP client for Packagist API synchronization.
     *
     * @var \Heritage\Foundation\Git\GitHubOrganizationClient
     */
    protected GitHubOrganizationClient $http;

    /**
     * Create a new VendorRepoScanner instance.
     *
     * @param  \Heritage\Foundation\Git\ArtifactSubtreeManager|null  $git
     * @param  \Heritage\Foundation\Git\GitCredentialStore|null  $credentials
     * @param  \Heritage\Foundation\Git\GitHubOrganizationClient|null  $http
     */
    public function __construct(
        ?ArtifactSubtreeManager $git = null,
        ?GitCredentialStore $credentials = null,
        ?GitHubOrganizationClient $http = null
    ) {
        $this->credentials = $credentials ?? new GitCredentialStore;
        $this->git = $git ?? new ArtifactSubtreeManager($this->credentials);
        $this->http = $http ?? new GitHubOrganizationClient;
    }

    /**
     * Discover all Git-backed Ugarit packages and artifacts under `vendor/`.
     *
     * @param  string  $basePath  Application root path containing `vendor/`.
     * @param  array<int, string>  $owners  Vendor owner directories to scan.
     * @return array<int, array{package: string, vendor_path: string, real_path: string, is_symlink: bool, branch: string, remote_url: string, dirty: bool, ahead: int, status: string, token_free: bool}>
     */
    public function discover(string $basePath, array $owners = self::DEFAULT_OWNERS): array
    {
        $vendorRoot = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'vendor';

        if (! is_dir($vendorRoot)) {
            return [];
        }

        $discovered = [];
        $seenRealPaths = [];

        foreach ($owners as $owner) {
            $ownerDir = $vendorRoot.DIRECTORY_SEPARATOR.$owner;
            if (! is_dir($ownerDir)) {
                continue;
            }

            $entries = scandir($ownerDir) ?: [];
            sort($entries);

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                    continue;
                }

                $vendorPath = $ownerDir.DIRECTORY_SEPARATOR.$entry;
                if (! is_dir($vendorPath)) {
                    continue;
                }

                $realPath = realpath($vendorPath);
                if ($realPath === false || ! is_dir($realPath.DIRECTORY_SEPARATOR.'.git')) {
                    continue;
                }

                // Deduplicate when two vendor aliases point to the same underlying Git repository.
                if (isset($seenRealPaths[$realPath])) {
                    continue;
                }
                $seenRealPaths[$realPath] = true;

                $packageName = "{$owner}/{$entry}";
                $isSymlink = is_link($vendorPath) || strtolower(str_replace('\\', '/', $vendorPath)) !== strtolower(str_replace('\\', '/', $realPath));

                $discovered[] = $this->inspectRepo($packageName, $vendorPath, $realPath, $isSymlink);
            }
        }

        return $discovered;
    }

    /**
     * Inspect Git state, branch, remote URL, ahead count, and secret hygiene for one repository.
     *
     * @param  string  $packageName
     * @param  string  $vendorPath
     * @param  string  $realPath
     * @param  bool  $isSymlink
     * @return array{package: string, vendor_path: string, real_path: string, is_symlink: bool, branch: string, remote_url: string, dirty: bool, ahead: int, status: string, token_free: bool}
     */
    protected function inspectRepo(string $packageName, string $vendorPath, string $realPath, bool $isSymlink): array
    {
        $branch = 'detached';
        try {
            $b = trim($this->git->runGit($realPath, ['branch', '--show-current']));
            if ($b !== '') {
                $branch = $b;
            }
        } catch (\Throwable) {
            // Keep detached fallback.
        }

        $remoteUrl = '';
        try {
            $remoteUrl = trim($this->git->runGit($realPath, ['remote', 'get-url', 'origin']));
        } catch (\Throwable) {
            // Remote origin may not be configured on local-only test repos.
        }

        $dirty = false;
        try {
            $dirty = trim($this->git->runGit($realPath, ['status', '--porcelain'])) !== '';
        } catch (\Throwable) {
            $dirty = false;
        }

        $ahead = 0;
        if ($branch !== 'detached' && $remoteUrl !== '') {
            try {
                $count = trim($this->git->runGit($realPath, ['rev-list', '--count', "origin/{$branch}..HEAD"]));
                $ahead = (int) $count;
            } catch (\Throwable) {
                $ahead = 0;
            }
        }

        $tokenFree = $this->isConfigTokenFree($realPath);

        if (! $tokenFree) {
            $status = 'TOKEN LEAK WARNING';
        } elseif ($dirty && $ahead > 0) {
            $status = "Modified + Ahead ({$ahead})";
        } elseif ($dirty) {
            $status = 'Modified';
        } elseif ($ahead > 0) {
            $status = "Ahead ({$ahead})";
        } else {
            $status = 'Clean';
        }

        return [
            'package' => $packageName,
            'vendor_path' => $vendorPath,
            'real_path' => $realPath,
            'is_symlink' => $isSymlink,
            'branch' => $branch,
            'remote_url' => $remoteUrl,
            'dirty' => $dirty,
            'ahead' => $ahead,
            'status' => $status,
            'token_free' => $tokenFree,
        ];
    }

    /**
     * Find a single discovered repository by package name (`owner/name`) or short slug (`name`).
     *
     * @param  string  $basePath
     * @param  string  $identifier
     * @return array{package: string, vendor_path: string, real_path: string, is_symlink: bool, branch: string, remote_url: string, dirty: bool, ahead: int, status: string, token_free: bool}
     */
    public function findRepo(string $basePath, string $identifier): array
    {
        $needle = strtolower(trim($identifier));
        foreach ($this->discover($basePath) as $repo) {
            $short = strtolower(basename($repo['package']));
            if (strtolower($repo['package']) === $needle || $short === $needle) {
                return $repo;
            }
        }

        throw new RuntimeException("No Git-backed Ugarit package matching [{$identifier}] was found in vendor/.");
    }

    /**
     * Return the `git diff` output (including untracked file summary) for a single vendor repository.
     *
     * @param  string  $basePath
     * @param  string  $identifier
     * @return array{package: string, real_path: string, status: string, diff: string}
     */
    public function diff(string $basePath, string $identifier): array
    {
        $repo = $this->findRepo($basePath, $identifier);
        $statusText = trim($this->git->runGit($repo['real_path'], ['status', '--short']));
        $diffText = $this->git->runGit($repo['real_path'], ['diff']);

        return [
            'package' => $repo['package'],
            'real_path' => $repo['real_path'],
            'status' => $statusText,
            'diff' => $diffText,
        ];
    }

    /**
     * Push ahead commits for changed or selected vendor repositories (Development Push only).
     *
     * Never creates tags and never touches Packagist. Refuses dirty repos, detached HEAD,
     * and any repository whose `.git/config` contains leaked tokens.
     *
     * @param  string  $basePath
     * @param  string|null  $identifier
     * @param  bool  $changedOnly
     * @param  bool  $dryRun
     * @return array<int, array{package: string, branch: string, ahead: int, action: string, detail: string}>
     */
    public function push(string $basePath, ?string $identifier = null, bool $changedOnly = false, bool $dryRun = false): array
    {
        $targets = $identifier !== null
            ? [$this->findRepo($basePath, $identifier)]
            : $this->discover($basePath);

        $results = [];

        foreach ($targets as $repo) {
            if ($changedOnly && ! $repo['dirty'] && $repo['ahead'] === 0) {
                continue;
            }

            if (! $repo['token_free']) {
                throw new RuntimeException("Refusing to push [{$repo['package']}]: potential secret found in .git/config.");
            }

            if ($repo['dirty']) {
                if ($dryRun) {
                    $results[] = [
                        'package' => $repo['package'],
                        'branch' => $repo['branch'],
                        'ahead' => $repo['ahead'],
                        'action' => 'BLOCKED (dirty)',
                        'detail' => 'Commit changes before pushing',
                    ];

                    continue;
                }

                throw new RuntimeException("Refusing to push [{$repo['package']}]: uncommitted changes present in {$repo['real_path']}. Commit them first.");
            }

            if ($repo['ahead'] === 0) {
                $results[] = [
                    'package' => $repo['package'],
                    'branch' => $repo['branch'],
                    'ahead' => 0,
                    'action' => 'SKIP',
                    'detail' => 'Already up to date',
                ];

                continue;
            }

            if ($repo['branch'] === 'detached') {
                throw new RuntimeException("Refusing to push [{$repo['package']}]: repository is in detached HEAD state.");
            }

            if ($dryRun) {
                $results[] = [
                    'package' => $repo['package'],
                    'branch' => $repo['branch'],
                    'ahead' => $repo['ahead'],
                    'action' => 'WOULD PUSH',
                    'detail' => "{$repo['ahead']} commit(s) -> origin/{$repo['branch']}",
                ];

                continue;
            }

            $auth = $this->resolveHttpsAuth($repo['remote_url']);
            $this->git->runGit($repo['real_path'], ['push', 'origin', $repo['branch']], $auth);

            $results[] = [
                'package' => $repo['package'],
                'branch' => $repo['branch'],
                'ahead' => $repo['ahead'],
                'action' => 'PUSHED',
                'detail' => "{$repo['ahead']} commit(s) -> origin/{$repo['branch']}",
            ];
        }

        return $results;
    }

    /**
     * Create and push an immutable release tag (`vX.YY.ZZ`) on a single vendor repository.
     *
     * @param  string  $basePath
     * @param  string  $identifier
     * @param  string  $version
     * @param  bool  $dryRun
     * @return array{package: string, tag: string, action: string}
     */
    public function tag(string $basePath, string $identifier, string $version, bool $dryRun = false): array
    {
        $repo = $this->findRepo($basePath, $identifier);
        $normalized = ltrim(trim($version), 'vV');
        $this->git->validateVersion($normalized);
        $tagName = "v{$normalized}";

        if (! $repo['token_free']) {
            throw new RuntimeException("Refusing to tag [{$repo['package']}]: potential secret found in .git/config.");
        }

        if ($repo['dirty']) {
            throw new RuntimeException("Refusing to tag [{$repo['package']}]: uncommitted changes exist.");
        }

        $auth = $this->resolveHttpsAuth($repo['remote_url']);
        $remoteRefs = $this->git->listRemoteRefs($repo['real_path'], $repo['remote_url'], $auth);

        if (isset($remoteRefs["refs/tags/{$tagName}"]) || isset($remoteRefs["refs/tags/{$tagName}^{}"])) {
            throw new RuntimeException("Immutable tag [{$tagName}] already exists on [{$repo['package']}].");
        }

        if ($dryRun) {
            return ['package' => $repo['package'], 'tag' => $tagName, 'action' => 'WOULD TAG'];
        }

        $this->git->runGit($repo['real_path'], ['tag', '-a', $tagName, '-m', "Release {$tagName}"]);
        $this->git->runGit($repo['real_path'], ['push', 'origin', "refs/tags/{$tagName}"], $auth);

        return ['package' => $repo['package'], 'tag' => $tagName, 'action' => 'TAGGED'];
    }

    /**
     * Trigger Packagist API sync for one or all discovered vendor repositories.
     *
     * @param  string  $basePath
     * @param  string|null  $identifier
     * @param  bool  $dryRun
     * @return array<int, array{package: string, status: string}>
     */
    public function syncPackagist(string $basePath, ?string $identifier = null, bool $dryRun = false): array
    {
        $targets = $identifier !== null
            ? [$this->findRepo($basePath, $identifier)]
            : $this->discover($basePath);

        $creds = $this->credentials->resolveCredentials();
        $results = [];

        foreach ($targets as $repo) {
            if ($repo['remote_url'] === '') {
                continue;
            }

            if ($dryRun) {
                $results[] = ['package' => $repo['package'], 'status' => 'WOULD SYNC'];

                continue;
            }

            if ($creds === null || $creds['packagist_username'] === '' || $creds['packagist_token'] === '') {
                throw new RuntimeException('Packagist credentials are missing. Configure them via [php scribe git:auth].');
            }

            $url = preg_replace('/\.git$/i', '', $repo['remote_url']);
            $sync = $this->http->syncPackagist((string) $url, $creds['packagist_username'], $creds['packagist_token']);
            $results[] = ['package' => $repo['package'], 'status' => strtoupper($sync['action'])];
        }

        return $results;
    }

    /**
     * Verify that `.git/config` inside the target repository has no leaked token literals.
     *
     * @param  string  $realPath
     * @return bool
     */
    protected function isConfigTokenFree(string $realPath): bool
    {
        $cfg = $realPath.DIRECTORY_SEPARATOR.'.git'.DIRECTORY_SEPARATOR.'config';
        if (! is_file($cfg)) {
            return true;
        }

        $text = (string) file_get_contents($cfg);

        return ! preg_match('/Authorization\s*:|ghp_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}/i', $text);
    }

    /**
     * Resolve ephemeral HTTPS credentials if the remote URL uses HTTPS.
     *
     * @param  string  $remoteUrl
     * @return array{username: string, token: string}|null
     */
    protected function resolveHttpsAuth(string $remoteUrl): ?array
    {
        if (! str_starts_with($remoteUrl, 'https://')) {
            return null;
        }

        $creds = $this->credentials->resolveCredentials();

        return $creds !== null ? ['username' => $creds['username'], 'token' => $creds['token']] : null;
    }
}

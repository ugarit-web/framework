<?php

declare(strict_types=1);

namespace Heritage\Foundation\Workspace;

use Heritage\Foundation\Git\GitCredentialStore;
use Heritage\Foundation\Git\GitHubOrganizationClient;
use RuntimeException;

/**
 * Class WorkspaceSyncManager
 *
 * Orchestrates fail-closed pre-flight guards, history-aware change detection,
 * `--dry-run` simulation, resumable multi-repository Development Push batches
 * (`--resume`), upstream Pull operations, Release Tagging, and Packagist Publishing.
 */
class WorkspaceSyncManager
{
    /**
     * Subtree Git execution helper.
     *
     * @var \Heritage\Foundation\Workspace\WorkspaceSubtreeManager
     */
    protected WorkspaceSubtreeManager $subtree;

    /**
     * Persistent sync state and batch store.
     *
     * @var \Heritage\Foundation\Workspace\WorkspaceStateStore
     */
    protected WorkspaceStateStore $state;

    /**
     * Exclusive workspace concurrency lock manager.
     *
     * @var \Heritage\Foundation\Workspace\WorkspaceLockManager
     */
    protected WorkspaceLockManager $lock;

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
     * Create a new WorkspaceSyncManager instance.
     *
     * @param  \Heritage\Foundation\Workspace\WorkspaceSubtreeManager  $subtree
     * @param  \Heritage\Foundation\Workspace\WorkspaceStateStore  $state
     * @param  \Heritage\Foundation\Workspace\WorkspaceLockManager  $lock
     * @param  \Heritage\Foundation\Git\GitCredentialStore|null  $credentials
     * @param  \Heritage\Foundation\Git\GitHubOrganizationClient|null  $http
     */
    public function __construct(
        WorkspaceSubtreeManager $subtree,
        WorkspaceStateStore $state,
        WorkspaceLockManager $lock,
        ?GitCredentialStore $credentials = null,
        ?GitHubOrganizationClient $http = null
    ) {
        $this->subtree = $subtree;
        $this->state = $state;
        $this->lock = $lock;
        $this->credentials = $credentials ?? new GitCredentialStore;
        $this->http = $http ?? new GitHubOrganizationClient;
    }

    /**
     * Execute all mandatory fail-closed pre-flight security guards before mutating remote repositories.
     *
     * @param  string  $basePath
     * @param  \Heritage\Foundation\Workspace\WorkspaceConfig  $config
     * @param  array<int, array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}>  $targets
     * @param  bool  $checkReachability
     * @param  array{username: string, token: string}|null  $auth
     * @return void
     *
     * @throws \RuntimeException When any safety invariant is violated.
     */
    public function assertPreFlightSafe(
        string $basePath,
        WorkspaceConfig $config,
        array $targets,
        bool $checkReachability = true,
        ?array $auth = null
    ): void {
        if ($this->subtree->hasMergeConflicts($basePath)) {
            throw new RuntimeException('Pre-flight failed: unresolved merge conflicts detected in the repository.');
        }

        if (! $this->subtree->isWorkingTreeClean($basePath)) {
            throw new RuntimeException('Pre-flight failed: uncommitted changes detected in the working tree. Commit or stash changes first.');
        }

        if (! $this->subtree->isGitConfigTokenFree($basePath)) {
            throw new RuntimeException('Pre-flight failed: potential GitHub token or Authorization header detected inside .git/config.');
        }

        if ($checkReachability) {
            foreach ($targets as $target) {
                $targetAuth = str_starts_with($target['repo'], 'https://') ? $auth : null;
                $this->subtree->listRemoteRefs($basePath, $target['repo'], $targetAuth);
            }
        }
    }

    /**
     * Execute Development Push across selected (or changed, or resumable) workspace mappings.
     *
     * Strictly pushes branch commits only — never creates tags and never updates Packagist.
     *
     * @param  string  $basePath
     * @param  \Heritage\Foundation\Workspace\WorkspaceConfig  $config
     * @param  string|null  $onlyPrefix  Explicit single prefix to push.
     * @param  bool  $changedOnly  Detect and push only prefixes whose subtree tree SHA changed.
     * @param  bool  $dryRun  Preview affected repositories and diff summaries without pushing or saving state.
     * @param  bool  $resume  Resume an interrupted `pending_batch` skipping already-completed prefixes.
     * @param  array{username: string, token: string}|null  $auth  Optional HTTPS auth override.
     * @return array{dry_run: bool, resumed: bool, results: array<int, array<string, mixed>>}
     */
    public function push(
        string $basePath,
        WorkspaceConfig $config,
        ?string $onlyPrefix = null,
        bool $changedOnly = false,
        bool $dryRun = false,
        bool $resume = false,
        ?array $auth = null
    ): array {
        $resolvedAuth = $auth ?? $this->resolveAuth($config->motherOrg);

        return $this->lock->withLock('workspace:push', function () use (
            $basePath,
            $config,
            $onlyPrefix,
            $changedOnly,
            $dryRun,
            $resume,
            $resolvedAuth
        ): array {
            $targets = $this->selectPushTargets($config, $onlyPrefix, $resume);

            // Execute fail-closed pre-flight guards (skip remote reachability only during local dry-run if offline).
            $this->assertPreFlightSafe($basePath, $config, $targets, ! $dryRun, $resolvedAuth);

            $plan = [];
            foreach ($targets as $mapping) {
                $prefix = $mapping['prefix'];
                $stored = $this->state->getRepositoryState($prefix);
                $info = $this->subtree->splitInfo($basePath, $prefix);
                $diffLines = $this->subtree->diffTrees($basePath, $stored['last_tree_sha'] ?? null, $info['tree_sha']);
                $hasChanged = $stored === null || ($stored['last_tree_sha'] ?? null) !== $info['tree_sha'];

                if ($changedOnly && ! $hasChanged && ! $resume) {
                    $plan[] = [
                        'prefix' => $prefix,
                        'repo' => $mapping['repo'],
                        'branch' => $mapping['branch'],
                        'last_tree_sha' => $stored['last_tree_sha'] ?? null,
                        'new_tree_sha' => $info['tree_sha'],
                        'diff_count' => 0,
                        'action' => 'SKIP',
                        'status' => 'unchanged',
                    ];

                    continue;
                }

                $plan[] = [
                    'prefix' => $prefix,
                    'repo' => $mapping['repo'],
                    'branch' => $mapping['branch'],
                    'last_tree_sha' => $stored['last_tree_sha'] ?? null,
                    'new_tree_sha' => $info['tree_sha'],
                    'diff_count' => count($diffLines),
                    'action' => $dryRun ? 'WOULD PUSH' : 'PUSH',
                    'status' => 'pending',
                ];
            }

            if ($dryRun) {
                return [
                    'dry_run' => true,
                    'resumed' => $resume,
                    'results' => $plan,
                ];
            }

            // Initialize a new persistent batch only when not resuming an existing one.
            $toPushPrefixes = array_values(array_map(
                static fn (array $item): string => $item['prefix'],
                array_filter($plan, static fn (array $item): bool => $item['action'] === 'PUSH')
            ));

            if (! $resume && $toPushPrefixes !== []) {
                $this->state->startBatch($toPushPrefixes, 'push');
            }

            $results = [];
            $failed = false;

            foreach ($plan as $item) {
                if ($item['action'] === 'SKIP') {
                    $results[] = $item;

                    continue;
                }

                $mapping = $config->findMapping($item['prefix']);
                if ($mapping === null) {
                    continue;
                }

                $targetAuth = str_starts_with($mapping['repo'], 'https://') ? $resolvedAuth : null;

                try {
                    $pushRes = $this->subtree->pushPrefix(
                        $basePath,
                        $mapping['prefix'],
                        $mapping['repo'],
                        $mapping['branch'],
                        $targetAuth
                    );

                    // Atomically record successful state and mark batch item completed immediately.
                    $this->state->recordSync(
                        $mapping['prefix'],
                        $pushRes['split_sha'],
                        $pushRes['tree_sha'],
                        $pushRes['remote_sha'],
                        'push'
                    );
                    $this->state->updateBatchItem($mapping['prefix'], 'completed');

                    $results[] = array_merge($item, [
                        'action' => $pushRes['pushed'] ? 'PUSHED' : 'SKIP',
                        'status' => $pushRes['pushed'] ? ($pushRes['grafted'] ? 'grafted' : 'pushed') : 'already_synced',
                        'remote_sha' => $pushRes['remote_sha'],
                    ]);
                } catch (\Throwable $e) {
                    $this->state->updateBatchItem($mapping['prefix'], 'failed', $e->getMessage());
                    $failed = true;

                    throw new RuntimeException(
                        sprintf('Partial push failure at [%s]: %s. Fix the issue and run [php scribe workspace:push --resume] to continue safely.', $mapping['prefix'], $e->getMessage()),
                        0,
                        $e
                    );
                }
            }

            if (! $failed) {
                $this->state->clearPendingBatch();
            }

            return [
                'dry_run' => false,
                'resumed' => $resume,
                'results' => $results,
            ];
        });
    }

    /**
     * Pull upstream changes into one or all mapped prefixes inside the central monorepo.
     *
     * @param  string  $basePath
     * @param  \Heritage\Foundation\Workspace\WorkspaceConfig  $config
     * @param  string|null  $onlyPrefix
     * @param  array{username: string, token: string}|null  $auth
     * @return array<int, array<string, mixed>>
     */
    public function pull(
        string $basePath,
        WorkspaceConfig $config,
        ?string $onlyPrefix = null,
        ?array $auth = null
    ): array {
        $resolvedAuth = $auth ?? $this->resolveAuth($config->motherOrg);

        return $this->lock->withLock('workspace:pull', function () use ($basePath, $config, $onlyPrefix, $resolvedAuth): array {
            $targets = $onlyPrefix !== null
                ? [$this->requireMapping($config, $onlyPrefix)]
                : $config->mappings;

            $this->assertPreFlightSafe($basePath, $config, $targets, true, $resolvedAuth);

            $results = [];
            foreach ($targets as $mapping) {
                $targetAuth = str_starts_with($mapping['repo'], 'https://') ? $resolvedAuth : null;
                $res = $this->subtree->pullPrefix(
                    $basePath,
                    $mapping['prefix'],
                    $mapping['repo'],
                    $mapping['branch'],
                    $targetAuth
                );

                $this->state->recordSync(
                    $mapping['prefix'],
                    $res['split_sha'],
                    $res['tree_sha'],
                    $res['remote_sha'],
                    'pull'
                );

                $results[] = [
                    'prefix' => $mapping['prefix'],
                    'repo' => $mapping['repo'],
                    'action' => strtoupper($res['action']),
                    'tree_sha' => $res['tree_sha'],
                    'remote_sha' => $res['remote_sha'],
                ];
            }

            return $results;
        });
    }

    /**
     * Create and push an immutable release tag (`vX.YY.ZZ`) on a single mapped repository.
     *
     * @param  string  $basePath
     * @param  \Heritage\Foundation\Workspace\WorkspaceConfig  $config
     * @param  string  $prefix
     * @param  string  $version
     * @param  bool  $dryRun
     * @param  array{username: string, token: string}|null  $auth
     * @return array{prefix: string, repo: string, tag: string, target_sha: string|null, dry_run: bool}
     */
    public function tag(
        string $basePath,
        WorkspaceConfig $config,
        string $prefix,
        string $version,
        bool $dryRun = false,
        ?array $auth = null
    ): array {
        $mapping = $this->requireMapping($config, $prefix);
        $resolvedAuth = $auth ?? $this->resolveAuth($config->motherOrg);
        $targetAuth = str_starts_with($mapping['repo'], 'https://') ? $resolvedAuth : null;

        if ($dryRun) {
            $tagName = 'v'.ltrim(trim($version), 'vV');

            return [
                'prefix' => $mapping['prefix'],
                'repo' => $mapping['repo'],
                'tag' => $tagName,
                'target_sha' => null,
                'dry_run' => true,
            ];
        }

        return $this->lock->withLock('workspace:tag', function () use ($basePath, $mapping, $version, $targetAuth): array {
            $res = $this->subtree->createAndPushTag(
                $basePath,
                $mapping['repo'],
                $mapping['branch'],
                $version,
                $targetAuth
            );

            $stored = $this->state->getRepositoryState($mapping['prefix']);
            if ($stored !== null) {
                $this->state->recordSync(
                    $mapping['prefix'],
                    (string) ($stored['last_split_sha'] ?? ''),
                    (string) ($stored['last_tree_sha'] ?? ''),
                    (string) ($stored['last_remote_sha'] ?? $res['target_sha']),
                    'tag',
                    $res['tag']
                );
            }

            return [
                'prefix' => $mapping['prefix'],
                'repo' => $mapping['repo'],
                'tag' => $res['tag'],
                'target_sha' => $res['target_sha'],
                'dry_run' => false,
            ];
        });
    }

    /**
     * Trigger Packagist API synchronization for one or all public mapped packages.
     *
     * @param  \Heritage\Foundation\Workspace\WorkspaceConfig  $config
     * @param  string|null  $onlyPrefix
     * @param  bool  $dryRun
     * @return array<int, array{prefix: string, packagist: string, status: string}>
     */
    public function syncPackagist(
        WorkspaceConfig $config,
        ?string $onlyPrefix = null,
        bool $dryRun = false
    ): array {
        $targets = $onlyPrefix !== null
            ? [$this->requireMapping($config, $onlyPrefix)]
            : array_values(array_filter(
                $config->mappings,
                static fn (array $m): bool => ! $m['private'] && $m['packagist'] !== null
            ));

        $creds = $this->credentials->resolveCredentials($config->motherOrg);
        $results = [];

        foreach ($targets as $mapping) {
            if ($mapping['private'] || $mapping['packagist'] === null) {
                $results[] = [
                    'prefix' => $mapping['prefix'],
                    'packagist' => $mapping['packagist'] ?? '(none)',
                    'status' => 'SKIP (private or no packagist slug)',
                ];

                continue;
            }

            if ($dryRun) {
                $results[] = [
                    'prefix' => $mapping['prefix'],
                    'packagist' => $mapping['packagist'],
                    'status' => 'WOULD SYNC',
                ];

                continue;
            }

            if ($creds === null || $creds['packagist_username'] === '' || $creds['packagist_token'] === '') {
                throw new RuntimeException('Packagist credentials are missing. Configure them via [php scribe git:auth].');
            }

            $repoUrl = preg_replace('/\.git$/i', '', $mapping['repo']);
            $sync = $this->http->syncPackagist((string) $repoUrl, $creds['packagist_username'], $creds['packagist_token']);

            $results[] = [
                'prefix' => $mapping['prefix'],
                'packagist' => $mapping['packagist'],
                'status' => strtoupper($sync['action']),
            ];
        }

        return $results;
    }

    /**
     * Resolve target mappings for a push or resume run.
     *
     * @param  \Heritage\Foundation\Workspace\WorkspaceConfig  $config
     * @param  string|null  $onlyPrefix
     * @param  bool  $resume
     * @return array<int, array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}>
     */
    protected function selectPushTargets(WorkspaceConfig $config, ?string $onlyPrefix, bool $resume): array
    {
        if ($resume) {
            $batch = $this->state->getPendingBatch();

            if ($batch === null || empty($batch['items'])) {
                throw new RuntimeException('No pending workspace batch found to resume.');
            }

            $targets = [];
            foreach ($batch['items'] as $prefix => $item) {
                if (($item['status'] ?? '') !== 'completed') {
                    $targets[] = $this->requireMapping($config, (string) $prefix);
                }
            }

            if ($targets === []) {
                $this->state->clearPendingBatch();
            }

            return $targets;
        }

        return $onlyPrefix !== null
            ? [$this->requireMapping($config, $onlyPrefix)]
            : $config->mappings;
    }

    /**
     * Resolve a mapping strictly or throw an exception when missing.
     *
     * @param  \Heritage\Foundation\Workspace\WorkspaceConfig  $config
     * @param  string  $prefix
     * @return array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}
     */
    protected function requireMapping(WorkspaceConfig $config, string $prefix): array
    {
        $mapping = $config->findMapping($prefix);

        if ($mapping === null) {
            throw new RuntimeException("Prefix [{$prefix}] is not registered in workspace.json.");
        }

        return $mapping;
    }

    /**
     * Resolve ephemeral HTTPS Git credentials for the workspace organization if configured.
     *
     * @param  string  $org
     * @return array{username: string, token: string}|null
     */
    protected function resolveAuth(string $org): ?array
    {
        $creds = $this->credentials->resolveCredentials($org);

        if ($creds === null) {
            return null;
        }

        return [
            'username' => $creds['username'],
            'token' => $creds['token'],
        ];
    }
}

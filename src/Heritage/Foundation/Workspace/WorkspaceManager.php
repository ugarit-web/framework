<?php

declare(strict_types=1);

namespace Heritage\Foundation\Workspace;

use Heritage\Foundation\Git\GitCredentialStore;
use Heritage\Foundation\Git\GitHubOrganizationClient;

/**
 * Class WorkspaceManager
 *
 * High-level facade coordinating the single central Ugarit umbrella monorepo.
 * Delegates configuration parsing, persistent state, concurrency locking,
 * subtree execution, and sync orchestration to their dedicated engine classes.
 */
class WorkspaceManager
{
    /**
     * Absolute path to the workspace root directory.
     *
     * @var string
     */
    protected string $basePath;

    /**
     * Persistent sync state store.
     *
     * @var \Heritage\Foundation\Workspace\WorkspaceStateStore
     */
    protected WorkspaceStateStore $state;

    /**
     * Concurrency lock manager.
     *
     * @var \Heritage\Foundation\Workspace\WorkspaceLockManager
     */
    protected WorkspaceLockManager $lock;

    /**
     * Low-level Git subtree manager.
     *
     * @var \Heritage\Foundation\Workspace\WorkspaceSubtreeManager
     */
    protected WorkspaceSubtreeManager $subtree;

    /**
     * Sync orchestration manager.
     *
     * @var \Heritage\Foundation\Workspace\WorkspaceSyncManager
     */
    protected WorkspaceSyncManager $sync;

    /**
     * Credential store.
     *
     * @var \Heritage\Foundation\Git\GitCredentialStore
     */
    protected GitCredentialStore $credentials;

    /**
     * Create a new WorkspaceManager instance for the given workspace root.
     *
     * @param  string  $basePath
     * @param  \Heritage\Foundation\Git\GitCredentialStore|null  $credentials
     * @param  \Heritage\Foundation\Git\GitHubOrganizationClient|null  $http
     */
    public function __construct(
        string $basePath,
        ?GitCredentialStore $credentials = null,
        ?GitHubOrganizationClient $http = null
    ) {
        $this->basePath = rtrim($basePath, '/\\');
        $this->credentials = $credentials ?? new GitCredentialStore;
        $this->state = new WorkspaceStateStore($this->basePath);
        $this->lock = new WorkspaceLockManager($this->basePath);
        $this->subtree = new WorkspaceSubtreeManager(null, $this->credentials);
        $this->sync = new WorkspaceSyncManager($this->subtree, $this->state, $this->lock, $this->credentials, $http);
    }

    /**
     * Load and validate the workspace configuration manifest.
     *
     * @return \Heritage\Foundation\Workspace\WorkspaceConfig
     */
    public function config(): WorkspaceConfig
    {
        return WorkspaceConfig::load($this->basePath);
    }

    /**
     * Access the WorkspaceSyncManager engine directly.
     *
     * @return \Heritage\Foundation\Workspace\WorkspaceSyncManager
     */
    public function sync(): WorkspaceSyncManager
    {
        return $this->sync;
    }

    /**
     * Access the WorkspaceStateStore directly.
     *
     * @return \Heritage\Foundation\Workspace\WorkspaceStateStore
     */
    public function state(): WorkspaceStateStore
    {
        return $this->state;
    }

    /**
     * Access the WorkspaceLockManager directly.
     *
     * @return \Heritage\Foundation\Workspace\WorkspaceLockManager
     */
    public function lock(): WorkspaceLockManager
    {
        return $this->lock;
    }

    /**
     * Access the WorkspaceSubtreeManager directly.
     *
     * @return \Heritage\Foundation\Workspace\WorkspaceSubtreeManager
     */
    public function subtree(): WorkspaceSubtreeManager
    {
        return $this->subtree;
    }

    /**
     * Initialize `workspace.json` and `.ugarit/` directory metadata.
     *
     * @param  string  $motherOrg
     * @param  string  $project
     * @param  array<int, array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}>  $mappings
     * @return string Path to the written `workspace.json` file.
     */
    public function init(
        string $motherOrg = 'ugarit-lab',
        string $project = 'ugarit-workspace',
        array $mappings = []
    ): string {
        $ugaritDir = $this->basePath.DIRECTORY_SEPARATOR.'.ugarit';
        if (! is_dir($ugaritDir)) {
            mkdir($ugaritDir, 0755, true);
        }

        // Ensure .ugarit/workspace.lock is ignored by Git so locks are never committed.
        $gitignore = $ugaritDir.DIRECTORY_SEPARATOR.'.gitignore';
        if (! is_file($gitignore)) {
            file_put_contents($gitignore, "workspace.lock\n*.tmp\n");
        }

        return WorkspaceConfig::write(
            $this->basePath,
            WorkspaceConfig::buildDefaultArray($motherOrg, $project, $mappings)
        );
    }

    /**
     * Inspect synchronization status across every repository defined in `workspace.json`.
     *
     * @return array<int, array{prefix: string, type: string, repo: string, last_tree_sha: string, current_tree_sha: string, status: string}>
     */
    public function status(): array
    {
        $config = $this->config();
        $pending = $this->state->getPendingBatch();
        $pendingItems = is_array($pending['items'] ?? null) ? $pending['items'] : [];
        $rows = [];

        foreach ($config->mappings as $mapping) {
            $prefix = $mapping['prefix'];
            $stored = $this->state->getRepositoryState($prefix);
            $lastTree = isset($stored['last_tree_sha']) ? substr((string) $stored['last_tree_sha'], 0, 7) : '-';
            $absDir = $this->basePath.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $prefix);

            if (! is_dir($absDir)) {
                $rows[] = [
                    'prefix' => $prefix,
                    'type' => $mapping['type'],
                    'repo' => $mapping['repo'],
                    'last_tree_sha' => $lastTree,
                    'current_tree_sha' => '-',
                    'status' => 'Missing Locally',
                ];

                continue;
            }

            try {
                $info = $this->subtree->splitInfo($this->basePath, $prefix);
                $currentTree = substr($info['tree_sha'], 0, 7);

                if (isset($pendingItems[$prefix]) && ($pendingItems[$prefix]['status'] ?? '') !== 'completed') {
                    $status = 'Pending Resume ('.($pendingItems[$prefix]['status'] ?? 'pending').')';
                } elseif ($stored === null) {
                    $status = 'Untracked Sync';
                } elseif (($stored['last_tree_sha'] ?? '') !== $info['tree_sha']) {
                    $status = 'Ahead (Changed)';
                } else {
                    $status = 'Synced';
                }
            } catch (\Throwable) {
                $currentTree = '-';
                $status = 'Split Error';
            }

            $rows[] = [
                'prefix' => $prefix,
                'type' => $mapping['type'],
                'repo' => $mapping['repo'],
                'last_tree_sha' => $lastTree,
                'current_tree_sha' => $currentTree,
                'status' => $status,
            ];
        }

        return $rows;
    }

    /**
     * Compute tree-based file diffs (`A`, `M`, `D`, `R`) for one or all mapped prefixes.
     *
     * @param  string|null  $onlyPrefix
     * @return array<string, array<int, string>>
     */
    public function diff(?string $onlyPrefix = null): array
    {
        $config = $this->config();
        $targets = $onlyPrefix !== null
            ? array_filter([$config->findMapping($onlyPrefix)])
            : $config->mappings;

        $diffs = [];
        foreach ($targets as $mapping) {
            $prefix = $mapping['prefix'];
            $stored = $this->state->getRepositoryState($prefix);
            $info = $this->subtree->splitInfo($this->basePath, $prefix);
            $diffs[$prefix] = $this->subtree->diffTrees(
                $this->basePath,
                $stored['last_tree_sha'] ?? null,
                $info['tree_sha']
            );
        }

        return $diffs;
    }

    /**
     * Run a comprehensive health diagnostic check across the central workspace environment.
     *
     * @param  bool  $checkRemote  Whether to verify live remote repository reachability.
     * @return array<int, array{check: string, ok: bool, detail: string}>
     */
    public function doctor(bool $checkRemote = true): array
    {
        $checks = [];

        // 1. Git binary availability.
        try {
            $gitVersion = trim($this->subtree->runGit($this->basePath, ['--version']));
            $checks[] = ['check' => 'Git Binary', 'ok' => true, 'detail' => $gitVersion];
        } catch (\Throwable $e) {
            $checks[] = ['check' => 'Git Binary', 'ok' => false, 'detail' => $e->getMessage()];
        }

        // 2. workspace.json validity.
        $config = null;
        try {
            $config = $this->config();
            $checks[] = [
                'check' => 'workspace.json Schema',
                'ok' => true,
                'detail' => sprintf('%d mapping(s) valid (%s/%s)', count($config->mappings), $config->motherOrg, $config->project),
            ];
        } catch (\Throwable $e) {
            $checks[] = ['check' => 'workspace.json Schema', 'ok' => false, 'detail' => $e->getMessage()];
        }

        // 3. Working tree cleanliness.
        $clean = is_dir($this->basePath.DIRECTORY_SEPARATOR.'.git')
            ? $this->subtree->isWorkingTreeClean($this->basePath)
            : true;
        $checks[] = ['check' => 'Working Tree Clean', 'ok' => $clean, 'detail' => $clean ? 'Clean' : 'Uncommitted changes detected'];

        // 4. Merge conflict check.
        $conflicts = is_dir($this->basePath.DIRECTORY_SEPARATOR.'.git')
            ? $this->subtree->hasMergeConflicts($this->basePath)
            : false;
        $checks[] = ['check' => 'Merge Conflicts', 'ok' => ! $conflicts, 'detail' => $conflicts ? 'Unresolved conflicts found' : 'None'];

        // 5. .git/config token leak scan.
        $tokenFree = $this->subtree->isGitConfigTokenFree($this->basePath);
        $checks[] = ['check' => '.git/config Secret Hygiene', 'ok' => $tokenFree, 'detail' => $tokenFree ? 'No tokens leaked' : 'Possible secret detected in .git/config!'];

        // 6. Lock file state.
        $locked = $this->lock->isLocked();
        $stale = $locked && $this->lock->isStale();
        $checks[] = [
            'check' => 'Workspace Lock',
            'ok' => ! $locked,
            'detail' => $locked ? ($stale ? 'Stale lock present (safe to reclaim)' : 'Active lock held') : 'Unlocked',
        ];

        // 7. Pending batch status.
        $pending = $this->state->getPendingBatch();
        $checks[] = [
            'check' => 'Pending Resume Batch',
            'ok' => $pending === null,
            'detail' => $pending === null ? 'None' : sprintf('Interrupted %s batch present (run --resume)', $pending['operation'] ?? 'push'),
        ];

        // 8. Optional remote reachability.
        if ($checkRemote && $config !== null) {
            $creds = $this->credentials->resolveCredentials($config->motherOrg);
            $auth = $creds !== null ? ['username' => $creds['username'], 'token' => $creds['token']] : null;

            foreach ($config->mappings as $mapping) {
                try {
                    $targetAuth = str_starts_with($mapping['repo'], 'https://') ? $auth : null;
                    $this->subtree->listRemoteRefs($this->basePath, $mapping['repo'], $targetAuth);
                    $checks[] = ['check' => "Remote [{$mapping['prefix']}]", 'ok' => true, 'detail' => 'Reachable'];
                } catch (\Throwable $e) {
                    $checks[] = ['check' => "Remote [{$mapping['prefix']}]", 'ok' => false, 'detail' => $e->getMessage()];
                }
            }
        }

        return $checks;
    }
}

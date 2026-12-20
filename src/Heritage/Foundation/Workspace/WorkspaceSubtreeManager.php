<?php

declare(strict_types=1);

namespace Heritage\Foundation\Workspace;

use Heritage\Foundation\Git\ArtifactSubtreeManager;
use Heritage\Foundation\Git\GitCredentialStore;
use RuntimeException;

/**
 * Class WorkspaceSubtreeManager
 *
 * Low-level Git Subtree execution layer for the umbrella monorepo workspace.
 * Computes pure subtree commit SHAs and Git tree SHAs (rather than relying on
 * naive `git diff` alone), handles deletes and renames accurately, performs
 * fast-forward grafting without force-pushing, and verifies pre-flight Git hygiene.
 */
class WorkspaceSubtreeManager
{
    /**
     * Reusable low-level Git runner and version validator.
     *
     * @var \Heritage\Foundation\Git\ArtifactSubtreeManager
     */
    protected ArtifactSubtreeManager $git;

    /**
     * Credential store used to inject ephemeral HTTP auth headers.
     *
     * @var \Heritage\Foundation\Git\GitCredentialStore
     */
    protected GitCredentialStore $credentials;

    /**
     * Create a new WorkspaceSubtreeManager instance.
     *
     * @param  \Heritage\Foundation\Git\ArtifactSubtreeManager|null  $git
     * @param  \Heritage\Foundation\Git\GitCredentialStore|null  $credentials
     */
    public function __construct(
        ?ArtifactSubtreeManager $git = null,
        ?GitCredentialStore $credentials = null
    ) {
        $this->credentials = $credentials ?? new GitCredentialStore;
        $this->git = $git ?? new ArtifactSubtreeManager($this->credentials);
    }

    /**
     * Run a raw Git command inside the workspace root with non-interactive safeguards.
     *
     * @param  string  $basePath
     * @param  array<int, string>  $args
     * @param  array{username: string, token: string}|null  $auth
     * @return string
     */
    public function runGit(string $basePath, array $args, ?array $auth = null): string
    {
        return $this->git->runGit($basePath, $args, $auth);
    }

    /**
     * Verify that the workspace working tree has zero uncommitted changes.
     *
     * @param  string  $basePath
     * @return bool
     */
    public function isWorkingTreeClean(string $basePath): bool
    {
        $status = trim($this->git->runGit($basePath, ['status', '--porcelain']));

        return $status === '';
    }

    /**
     * Verify that there are zero unresolved merge conflicts in the index or Git state.
     *
     * @param  string  $basePath
     * @return bool
     */
    public function hasMergeConflicts(string $basePath): bool
    {
        $gitDir = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'.git';

        if (is_file($gitDir.DIRECTORY_SEPARATOR.'MERGE_HEAD')) {
            return true;
        }

        $unmerged = trim($this->git->runGit($basePath, ['ls-files', '--unmerged']));

        return $unmerged !== '';
    }

    /**
     * Verify that `.git/config` does not persist any raw GitHub token or Authorization header.
     *
     * @param  string  $basePath
     * @return bool True when `.git/config` is free of leaked credentials.
     */
    public function isGitConfigTokenFree(string $basePath): bool
    {
        $configFile = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'.git'.DIRECTORY_SEPARATOR.'config';

        if (! is_file($configFile)) {
            return true;
        }

        $contents = (string) file_get_contents($configFile);

        return ! preg_match('/Authorization\s*:|ghp_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,}/i', $contents);
    }

    /**
     * Extract the isolated subtree commit SHA and its canonical Git tree SHA for a prefix.
     *
     * @param  string  $basePath
     * @param  string  $prefix
     * @return array{split_sha: string, tree_sha: string}
     *
     * @throws \RuntimeException When the prefix does not exist or yields an empty subtree.
     */
    public function splitInfo(string $basePath, string $prefix): array
    {
        $normalized = trim(str_replace('\\', '/', $prefix), '/');
        $splitSha = trim($this->git->runGit($basePath, ['subtree', 'split', "--prefix={$normalized}"]));

        if ($splitSha === '') {
            throw new RuntimeException("Subtree split produced an empty SHA for prefix [{$normalized}].");
        }

        $treeSha = trim($this->git->runGit($basePath, ['rev-parse', "{$splitSha}^{tree}"]));

        return [
            'split_sha' => $splitSha,
            'tree_sha' => $treeSha,
        ];
    }

    /**
     * Compute a human-readable diff summary (`--name-status`) between a previous tree SHA and a new tree SHA.
     *
     * Properly captures additions (`A`), modifications (`M`), deletions (`D`), and renames (`R`).
     *
     * @param  string  $basePath
     * @param  string|null  $fromTreeSha
     * @param  string  $toTreeSha
     * @return array<int, string>
     */
    public function diffTrees(string $basePath, ?string $fromTreeSha, string $toTreeSha): array
    {
        if ($fromTreeSha === null || $fromTreeSha === '') {
            $files = trim($this->git->runGit($basePath, ['ls-tree', '-r', '--name-only', $toTreeSha]));

            return $files === '' ? [] : array_map(
                static fn (string $f): string => "A\t{$f}",
                preg_split('/\r?\n/', $files) ?: []
            );
        }

        if ($fromTreeSha === $toTreeSha) {
            return [];
        }

        $output = trim($this->git->runGit($basePath, ['diff-tree', '-r', '-M', '--name-status', $fromTreeSha, $toTreeSha]));

        return $output === '' ? [] : (preg_split('/\r?\n/', $output) ?: []);
    }

    /**
     * List all refs on a remote repository (`git ls-remote`).
     *
     * @param  string  $basePath
     * @param  string  $remoteUrl
     * @param  array{username: string, token: string}|null  $auth
     * @return array<string, string>
     */
    public function listRemoteRefs(string $basePath, string $remoteUrl, ?array $auth = null): array
    {
        return $this->git->listRemoteRefs($basePath, $remoteUrl, $auth);
    }

    /**
     * Push a prefix's isolated subtree history to its target remote branch WITHOUT creating tags.
     *
     * Strict Development Push only: supports fast-forward grafting when the standalone
     * repository has independent prior commits, preserving both histories cleanly.
     *
     * @param  string  $basePath
     * @param  string  $prefix
     * @param  string  $remoteUrl
     * @param  string  $branch
     * @param  array{username: string, token: string}|null  $auth
     * @return array{split_sha: string, tree_sha: string, remote_sha: string, pushed: bool, grafted: bool}
     */
    public function pushPrefix(
        string $basePath,
        string $prefix,
        string $remoteUrl,
        string $branch = 'main',
        ?array $auth = null
    ): array {
        $info = $this->splitInfo($basePath, $prefix);
        $splitSha = $info['split_sha'];
        $splitTree = $info['tree_sha'];

        $remoteRefs = $this->git->listRemoteRefs($basePath, $remoteUrl, $auth);
        $branchRef = "refs/heads/{$branch}";
        $remoteHeadSha = $remoteRefs[$branchRef] ?? null;

        $commitToPush = $splitSha;
        $grafted = false;

        if ($remoteHeadSha !== null && $remoteHeadSha !== $splitSha) {
            $tempRef = 'refs/ugarit-ws/remote-'.md5($remoteUrl.$branch);
            $this->git->runGit($basePath, ['fetch', '--no-tags', $remoteUrl, "{$branchRef}:{$tempRef}"], $auth);

            try {
                $remoteTree = trim($this->git->runGit($basePath, ['rev-parse', "{$remoteHeadSha}^{tree}"]));

                // Skip push completely if the remote branch already matches the exact same Git tree (idempotent).
                if ($remoteTree === $splitTree) {
                    return [
                        'split_sha' => $splitSha,
                        'tree_sha' => $splitTree,
                        'remote_sha' => $remoteHeadSha,
                        'pushed' => false,
                        'grafted' => false,
                    ];
                }

                // If remote HEAD is not an ancestor of splitSha, graft a fast-forward merge commit.
                try {
                    $this->git->runGit($basePath, ['merge-base', '--is-ancestor', $remoteHeadSha, $splitSha]);
                } catch (RuntimeException) {
                    $msg = sprintf('chore(sync): synchronize %s from central workspace monorepo', basename($prefix));
                    $commitToPush = trim($this->git->runGit($basePath, [
                        'commit-tree',
                        $splitTree,
                        '-p',
                        $remoteHeadSha,
                        '-p',
                        $splitSha,
                        '-m',
                        $msg,
                    ]));
                    $grafted = true;
                }
            } finally {
                try {
                    $this->git->runGit($basePath, ['update-ref', '-d', $tempRef]);
                } catch (RuntimeException) {
                    // Ignore cleanup failures on temporary ref.
                }
            }
        }

        if ($commitToPush === $remoteHeadSha) {
            return [
                'split_sha' => $splitSha,
                'tree_sha' => $splitTree,
                'remote_sha' => $remoteHeadSha,
                'pushed' => false,
                'grafted' => false,
            ];
        }

        $this->git->runGit($basePath, ['push', $remoteUrl, "{$commitToPush}:{$branchRef}"], $auth);

        return [
            'split_sha' => $splitSha,
            'tree_sha' => $splitTree,
            'remote_sha' => $commitToPush,
            'pushed' => true,
            'grafted' => $grafted,
        ];
    }

    /**
     * Pull upstream changes (or import for the first time) into the given monorepo prefix via `git subtree add/pull --squash`.
     *
     * @param  string  $basePath
     * @param  string  $prefix
     * @param  string  $remoteUrl
     * @param  string  $branch
     * @param  array{username: string, token: string}|null  $auth
     * @return array{action: string, split_sha: string, tree_sha: string, remote_sha: string}
     */
    public function pullPrefix(
        string $basePath,
        string $prefix,
        string $remoteUrl,
        string $branch = 'main',
        ?array $auth = null
    ): array {
        $normalized = trim(str_replace('\\', '/', $prefix), '/');
        $absDir = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $normalized);
        $subcommand = is_dir($absDir) ? 'pull' : 'add';

        // If the directory already exists natively in the monorepo without prior `git-subtree-dir`
        // history, replace its tracked contents with the fetched remote tree and record a subtree
        // sync commit so future `git subtree pull` invocations work seamlessly.
        if ($subcommand === 'pull' && ! $this->hasSubtreeHistory($basePath, $normalized)) {
            $tempRef = 'refs/ugarit-ws/pull-'.md5($remoteUrl.$branch);
            $this->git->runGit($basePath, ['fetch', '--no-tags', $remoteUrl, "refs/heads/{$branch}:{$tempRef}"], $auth);

            try {
                $remoteSha = trim($this->git->runGit($basePath, ['rev-parse', $tempRef]));
                $this->git->runGit($basePath, ['rm', '-r', '-f', '--ignore-unmatch', $normalized]);
                $this->git->runGit($basePath, ['read-tree', "--prefix={$normalized}/", '-u', $remoteSha]);
                $msg = sprintf(
                    "chore(workspace): sync %s (%s) from upstream\n\ngit-subtree-dir: %s\ngit-subtree-split: %s",
                    $normalized,
                    $branch,
                    $normalized,
                    $remoteSha
                );
                $this->git->runGit($basePath, ['commit', '-m', $msg]);
            } finally {
                try {
                    $this->git->runGit($basePath, ['update-ref', '-d', $tempRef]);
                } catch (RuntimeException) {
                    // Ignore cleanup failures on temporary ref.
                }
            }

            $info = $this->splitInfo($basePath, $normalized);

            return [
                'action' => 'pulled',
                'split_sha' => $info['split_sha'],
                'tree_sha' => $info['tree_sha'],
                'remote_sha' => $remoteSha,
            ];
        }

        $this->git->runGit(
            $basePath,
            [
                'subtree',
                $subcommand,
                "--prefix={$normalized}",
                $remoteUrl,
                $branch,
                '--squash',
                '-m',
                sprintf('chore(workspace): %s %s (%s) from upstream', $subcommand === 'add' ? 'import' : 'pull', $normalized, $branch),
            ],
            $auth
        );

        $info = $this->splitInfo($basePath, $normalized);
        $remoteRefs = $this->git->listRemoteRefs($basePath, $remoteUrl, $auth);
        $remoteSha = $remoteRefs["refs/heads/{$branch}"] ?? $info['split_sha'];

        return [
            'action' => $subcommand === 'add' ? 'imported' : 'pulled',
            'split_sha' => $info['split_sha'],
            'tree_sha' => $info['tree_sha'],
            'remote_sha' => $remoteSha,
        ];
    }

    /**
     * Check whether the monorepo Git history contains a prior `git-subtree-dir` marker for a prefix.
     *
     * @param  string  $basePath
     * @param  string  $prefix
     * @return bool
     */
    protected function hasSubtreeHistory(string $basePath, string $prefix): bool
    {
        $log = trim($this->git->runGit($basePath, ['log', '--grep', "git-subtree-dir: {$prefix}", '-n', '1', '--format=%H']));

        return $log !== '';
    }

    /**
     * Create and push an immutable annotated release tag (`vX.YY.ZZ`) directly onto a remote repository's branch tip.
     *
     * Strictly separated from Development Push and Packagist Publishing. Fails if the tag already exists remotely.
     *
     * @param  string  $basePath
     * @param  string  $remoteUrl
     * @param  string  $branch
     * @param  string  $version
     * @param  array{username: string, token: string}|null  $auth
     * @return array{tag: string, target_sha: string}
     */
    public function createAndPushTag(
        string $basePath,
        string $remoteUrl,
        string $branch,
        string $version,
        ?array $auth = null
    ): array {
        $normalizedVersion = ltrim(trim($version), 'vV');
        $this->git->validateVersion($normalizedVersion);
        $tagName = "v{$normalizedVersion}";

        $remoteRefs = $this->git->listRemoteRefs($basePath, $remoteUrl, $auth);

        if (isset($remoteRefs["refs/tags/{$tagName}"]) || isset($remoteRefs["refs/tags/{$tagName}^{}"])) {
            throw new RuntimeException(
                "Tag [{$tagName}] already exists on remote [{$remoteUrl}]. Overwriting immutable release tags is forbidden."
            );
        }

        $branchRef = "refs/heads/{$branch}";
        $targetSha = $remoteRefs[$branchRef] ?? null;

        if ($targetSha === null) {
            throw new RuntimeException("Remote branch [{$branch}] was not found on [{$remoteUrl}]. Push code first with [workspace:push].");
        }

        // Fetch target commit object locally so the annotated tag can reference it reliably.
        $tempRef = 'refs/ugarit-ws/tag-target-'.md5($remoteUrl.$branch);
        $this->git->runGit($basePath, ['fetch', '--no-tags', $remoteUrl, "{$branchRef}:{$tempRef}"], $auth);
        $tempTag = 'ugarit-ws-tmp-tag-'.bin2hex(random_bytes(4));

        try {
            $this->git->runGit($basePath, ['tag', '-a', $tempTag, $targetSha, '-m', "Release {$tagName}"]);
            $this->git->runGit($basePath, ['push', $remoteUrl, "refs/tags/{$tempTag}:refs/tags/{$tagName}"], $auth);
        } finally {
            try {
                $this->git->runGit($basePath, ['tag', '-d', $tempTag]);
            } catch (RuntimeException) {
                // Ignore temporary tag cleanup errors.
            }
            try {
                $this->git->runGit($basePath, ['update-ref', '-d', $tempRef]);
            } catch (RuntimeException) {
                // Ignore temporary ref cleanup errors.
            }
        }

        return [
            'tag' => $tagName,
            'target_sha' => $targetSha,
        ];
    }
}

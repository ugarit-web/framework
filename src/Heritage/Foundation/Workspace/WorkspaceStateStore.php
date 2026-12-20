<?php

declare(strict_types=1);

namespace Heritage\Foundation\Workspace;

use RuntimeException;

/**
 * Class WorkspaceStateStore
 *
 * Persists per-repository Git subtree synchronization state and resumable batch
 * progress inside `.ugarit/workspace-state.json`. Enables history-aware change
 * detection (via tree SHA and split commit SHA) and safe `--resume` recovery after
 * partial multi-repository push failures.
 */
class WorkspaceStateStore
{
    /**
     * Relative path to the persistent workspace state file.
     */
    public const STATE_REL_PATH = '.ugarit/workspace-state.json';

    /**
     * Absolute path to the workspace root directory.
     *
     * @var string
     */
    protected string $basePath;

    /**
     * Create a new WorkspaceStateStore instance for the given workspace root.
     *
     * @param  string  $basePath
     */
    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, '/\\');
    }

    /**
     * Resolve the absolute filesystem path to `.ugarit/workspace-state.json`.
     *
     * @return string
     */
    public function getStatePath(): string
    {
        return $this->basePath.DIRECTORY_SEPARATOR.'.ugarit'.DIRECTORY_SEPARATOR.'workspace-state.json';
    }

    /**
     * Load the full state payload from disk, returning an initialized default structure if absent.
     *
     * @return array{version: string, repositories: array<string, array<string, mixed>>, pending_batch: array<string, mixed>|null}
     */
    public function load(): array
    {
        $path = $this->getStatePath();

        if (! is_file($path)) {
            return [
                'version' => '1.00.00',
                'repositories' => [],
                'pending_batch' => null,
            ];
        }

        // Strip optional UTF-8 BOM for Windows interoperability.
        $raw = ltrim((string) file_get_contents($path), "\xEF\xBB\xBF");
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw new RuntimeException(
                sprintf('Workspace state file [%s] is corrupted and cannot be parsed as JSON.', $path)
            );
        }

        return [
            'version' => (string) ($decoded['version'] ?? '1.00.00'),
            'repositories' => is_array($decoded['repositories'] ?? null) ? $decoded['repositories'] : [],
            'pending_batch' => is_array($decoded['pending_batch'] ?? null) ? $decoded['pending_batch'] : null,
        ];
    }

    /**
     * Retrieve stored sync metadata for a single monorepo prefix.
     *
     * @param  string  $prefix
     * @return array<string, mixed>|null
     */
    public function getRepositoryState(string $prefix): ?array
    {
        $state = $this->load();
        $key = $this->normalizePrefix($prefix);

        return isset($state['repositories'][$key]) && is_array($state['repositories'][$key])
            ? $state['repositories'][$key]
            : null;
    }

    /**
     * Record a successful synchronization snapshot for a single monorepo prefix.
     *
     * @param  string  $prefix
     * @param  string  $splitSha
     * @param  string  $treeSha
     * @param  string  $remoteSha
     * @param  string  $operation  Either "push" or "pull".
     * @param  string|null  $lastTag  Optional latest immutable tag recorded for this prefix.
     * @return void
     */
    public function recordSync(
        string $prefix,
        string $splitSha,
        string $treeSha,
        string $remoteSha,
        string $operation = 'push',
        ?string $lastTag = null
    ): void {
        $state = $this->load();
        $key = $this->normalizePrefix($prefix);
        $existing = $state['repositories'][$key] ?? [];

        $state['repositories'][$key] = array_merge($existing, [
            'prefix' => $key,
            'last_split_sha' => $splitSha,
            'last_tree_sha' => $treeSha,
            'last_remote_sha' => $remoteSha,
            'last_operation' => $operation,
            'last_tag' => $lastTag ?? ($existing['last_tag'] ?? null),
            'last_synced_at' => gmdate('c'),
        ]);

        $this->save($state);
    }

    /**
     * Persist a newly initialized batch of target prefixes so failed pushes can resume safely.
     *
     * @param  array<int, string>  $prefixes
     * @param  string  $operation
     * @return void
     */
    public function startBatch(array $prefixes, string $operation = 'push'): void
    {
        $state = $this->load();
        $items = [];

        foreach ($prefixes as $prefix) {
            $key = $this->normalizePrefix($prefix);
            $items[$key] = [
                'prefix' => $key,
                'status' => 'pending',
                'error' => null,
                'updated_at' => gmdate('c'),
            ];
        }

        $state['pending_batch'] = [
            'operation' => $operation,
            'started_at' => gmdate('c'),
            'items' => $items,
        ];

        $this->save($state);
    }

    /**
     * Mark a single prefix inside the active `pending_batch` as `completed` or `failed`.
     *
     * @param  string  $prefix
     * @param  string  $status  Either "completed" or "failed".
     * @param  string|null  $error  Optional error message when status is "failed".
     * @return void
     */
    public function updateBatchItem(string $prefix, string $status, ?string $error = null): void
    {
        $state = $this->load();

        if ($state['pending_batch'] === null) {
            return;
        }

        $key = $this->normalizePrefix($prefix);
        $state['pending_batch']['items'][$key] = [
            'prefix' => $key,
            'status' => $status,
            'error' => $error,
            'updated_at' => gmdate('c'),
        ];

        $this->save($state);
    }

    /**
     * Retrieve the currently active `pending_batch`, if one exists.
     *
     * @return array<string, mixed>|null
     */
    public function getPendingBatch(): ?array
    {
        return $this->load()['pending_batch'];
    }

    /**
     * Clear the active `pending_batch` once all items have completed successfully.
     *
     * @return void
     */
    public function clearPendingBatch(): void
    {
        $state = $this->load();
        $state['pending_batch'] = null;
        $this->save($state);
    }

    /**
     * Atomically write the state array to `.ugarit/workspace-state.json`.
     *
     * @param  array<string, mixed>  $state
     * @return void
     */
    protected function save(array $state): void
    {
        $path = $this->getStatePath();
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $encoded = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL;
        $tmpPath = $path.'.tmp';

        file_put_contents($tmpPath, $encoded);
        rename($tmpPath, $path);
    }

    /**
     * Normalize a prefix key to forward slashes without leading or trailing slashes.
     *
     * @param  string  $prefix
     * @return string
     */
    protected function normalizePrefix(string $prefix): string
    {
        return trim(str_replace('\\', '/', $prefix), '/');
    }
}

<?php

declare(strict_types=1);

namespace Heritage\Foundation\Workspace;

use RuntimeException;

/**
 * Class WorkspaceLockManager
 *
 * Provides exclusive file-based locking (`.ugarit/workspace.lock`) to prevent
 * concurrent, conflicting workspace synchronization operations (`push`, `pull`, `tag`).
 * Includes automatic detection of stale locks when the owning timestamp exceeds TTL.
 */
class WorkspaceLockManager
{
    /**
     * Default stale lock expiration window in seconds (15 minutes).
     */
    public const DEFAULT_TTL_SECONDS = 900;

    /**
     * Absolute path to the workspace root directory.
     *
     * @var string
     */
    protected string $basePath;

    /**
     * Stale lock expiration window in seconds.
     *
     * @var int
     */
    protected int $ttlSeconds;

    /**
     * Create a new WorkspaceLockManager instance.
     *
     * @param  string  $basePath
     * @param  int  $ttlSeconds
     */
    public function __construct(string $basePath, int $ttlSeconds = self::DEFAULT_TTL_SECONDS)
    {
        $this->basePath = rtrim($basePath, '/\\');
        $this->ttlSeconds = $ttlSeconds;
    }

    /**
     * Resolve the absolute filesystem path to `.ugarit/workspace.lock`.
     *
     * @return string
     */
    public function getLockPath(): string
    {
        return $this->basePath.DIRECTORY_SEPARATOR.'.ugarit'.DIRECTORY_SEPARATOR.'workspace.lock';
    }

    /**
     * Acquire an exclusive workspace lock for the specified operation name.
     *
     * Uses atomic exclusive file creation (`fopen('x')`) so two concurrent processes
     * cannot both acquire the lock simultaneously.
     *
     * @param  string  $operation  Human-readable operation label (e.g. "workspace:push").
     * @return void
     *
     * @throws \RuntimeException When another active process holds the lock.
     */
    public function acquire(string $operation): void
    {
        $lockPath = $this->getLockPath();
        $dir = dirname($lockPath);

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Automatically reclaim stale locks left behind by crashed processes.
        if (is_file($lockPath) && $this->isStale()) {
            @unlink($lockPath);
        }

        $handle = @fopen($lockPath, 'x');

        if ($handle === false) {
            $meta = $this->inspect();
            $holder = $meta !== null
                ? sprintf('%s (pid %s, started %s)', $meta['operation'] ?? 'unknown', $meta['pid'] ?? '?', $meta['acquired_at'] ?? '?')
                : 'another process';

            throw new RuntimeException(
                "Workspace is currently locked by {$holder}. Wait for it to finish or verify stale lock via [php scribe workspace:doctor]."
            );
        }

        $payload = json_encode([
            'operation' => $operation,
            'pid' => getmypid(),
            'host' => gethostname() ?: 'localhost',
            'acquired_at' => gmdate('c'),
            'acquired_unix' => time(),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        fwrite($handle, (string) $payload.PHP_EOL);
        fclose($handle);
    }

    /**
     * Release the active workspace lock file if present.
     *
     * @return void
     */
    public function release(): void
    {
        $lockPath = $this->getLockPath();

        if (is_file($lockPath)) {
            @unlink($lockPath);
        }
    }

    /**
     * Execute a callback while holding an exclusive workspace lock, guaranteeing release on exit.
     *
     * @template T
     *
     * @param  string  $operation
     * @param  callable(): T  $callback
     * @return T
     */
    public function withLock(string $operation, callable $callback): mixed
    {
        $this->acquire($operation);

        try {
            return $callback();
        } finally {
            $this->release();
        }
    }

    /**
     * Determine whether a lock file currently exists on disk.
     *
     * @return bool
     */
    public function isLocked(): bool
    {
        return is_file($this->getLockPath());
    }

    /**
     * Determine whether the existing lock file has exceeded the stale TTL window.
     *
     * @return bool
     */
    public function isStale(): bool
    {
        $meta = $this->inspect();

        if ($meta === null || ! isset($meta['acquired_unix'])) {
            return true;
        }

        return (time() - (int) $meta['acquired_unix']) > $this->ttlSeconds;
    }

    /**
     * Inspect metadata recorded inside the active lock file.
     *
     * @return array<string, mixed>|null
     */
    public function inspect(): ?array
    {
        $lockPath = $this->getLockPath();

        if (! is_file($lockPath)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($lockPath), true);

        return is_array($decoded) ? $decoded : null;
    }
}

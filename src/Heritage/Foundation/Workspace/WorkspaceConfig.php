<?php

declare(strict_types=1);

namespace Heritage\Foundation\Workspace;

use InvalidArgumentException;
use RuntimeException;

/**
 * Class WorkspaceConfig
 *
 * Loads, normalizes, and strictly validates the central `workspace.json` manifest
 * that maps monorepo prefixes (`packages/*`, `artifacts/*`) to their canonical
 * standalone Git repositories.
 */
class WorkspaceConfig
{
    /**
     * Default relative filename of the workspace configuration manifest.
     */
    public const CONFIG_FILENAME = 'workspace.json';

    /**
     * Allowed mapping types inside `workspace.json`.
     */
    public const ALLOWED_TYPES = ['package', 'artifact', 'docs', 'app'];

    /**
     * Workspace manifest version string.
     *
     * @var string
     */
    public readonly string $version;

    /**
     * Name of the GitHub organization owning the central umbrella monorepo.
     *
     * @var string
     */
    public readonly string $motherOrg;

    /**
     * Repository name of the central umbrella monorepo project.
     *
     * @var string
     */
    public readonly string $project;

    /**
     * Normalized list of monorepo-to-repository mappings.
     *
     * @var array<int, array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}>
     */
    public readonly array $mappings;

    /**
     * Create a new validated WorkspaceConfig instance.
     *
     * @param  string  $version
     * @param  string  $motherOrg
     * @param  string  $project
     * @param  array<int, array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}>  $mappings
     */
    public function __construct(
        string $version,
        string $motherOrg,
        string $project,
        array $mappings
    ) {
        $this->version = $version;
        $this->motherOrg = $motherOrg;
        $this->project = $project;
        $this->mappings = $mappings;
    }

    /**
     * Resolve the absolute path to `workspace.json` inside a workspace root directory.
     *
     * @param  string  $basePath
     * @return string
     */
    public static function path(string $basePath): string
    {
        return rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.self::CONFIG_FILENAME;
    }

    /**
     * Load and strictly validate `workspace.json` from the given workspace root path.
     *
     * @param  string  $basePath
     * @return self
     *
     * @throws \RuntimeException When `workspace.json` is missing or contains invalid JSON.
     * @throws \InvalidArgumentException When schema rules or uniqueness constraints fail.
     */
    public static function load(string $basePath): self
    {
        $file = self::path($basePath);

        if (! is_file($file)) {
            throw new RuntimeException(
                sprintf('Workspace configuration file [%s] was not found.', $file)
            );
        }

        // Strip optional UTF-8 BOM written by Windows editors or PowerShell 5.1.
        $raw = ltrim((string) file_get_contents($file), "\xEF\xBB\xBF");
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw new RuntimeException(
                sprintf('Workspace configuration [%s] contains invalid JSON.', $file)
            );
        }

        return self::fromArray($decoded);
    }

    /**
     * Construct and validate a WorkspaceConfig instance from a decoded associative array.
     *
     * @param  array<string, mixed>  $data
     * @return self
     *
     * @throws \InvalidArgumentException When any validation constraint fails.
     */
    public static function fromArray(array $data): self
    {
        $errors = self::validateArray($data);

        if ($errors !== []) {
            throw new InvalidArgumentException(
                'Invalid workspace.json configuration: '.implode(' | ', $errors)
            );
        }

        $mappings = [];
        foreach ((array) $data['mappings'] as $entry) {
            $prefix = trim(str_replace('\\', '/', (string) $entry['prefix']), '/');
            $branch = trim((string) ($entry['branch'] ?? 'main')) ?: 'main';
            $type = strtolower(trim((string) ($entry['type'] ?? 'artifact')));
            $packagist = isset($entry['packagist']) && trim((string) $entry['packagist']) !== ''
                ? trim((string) $entry['packagist'])
                : null;

            $mappings[] = [
                'prefix' => $prefix,
                'repo' => trim((string) $entry['repo']),
                'branch' => $branch,
                'type' => $type,
                'packagist' => $packagist,
                'private' => (bool) ($entry['private'] ?? false),
            ];
        }

        return new self(
            version: trim((string) ($data['version'] ?? '1.00.00')),
            motherOrg: trim((string) ($data['mother_org'] ?? 'ugarit-lab')),
            project: trim((string) ($data['project'] ?? 'ugarit-workspace')),
            mappings: $mappings,
        );
    }

    /**
     * Validate a decoded `workspace.json` array and return all schema violations.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>
     */
    public static function validateArray(array $data): array
    {
        $errors = [];

        if (! isset($data['mappings']) || ! is_array($data['mappings'])) {
            return ['Missing or invalid "mappings" array.'];
        }

        $seenPrefixes = [];
        $seenRepos = [];

        foreach ($data['mappings'] as $index => $entry) {
            if (! is_array($entry)) {
                $errors[] = "mappings[{$index}] must be an object.";

                continue;
            }

            $prefix = trim(str_replace('\\', '/', (string) ($entry['prefix'] ?? '')), '/');
            $repo = trim((string) ($entry['repo'] ?? ''));
            $type = strtolower(trim((string) ($entry['type'] ?? 'artifact')));

            if ($prefix === '' || str_contains($prefix, '..')) {
                $errors[] = "mappings[{$index}].prefix [{$prefix}] is invalid.";

                continue;
            }

            if ($repo === '') {
                $errors[] = "mappings[{$index}].repo is required for prefix [{$prefix}].";

                continue;
            }

            // Reject embedded credentials inside repository URLs to prevent token leaks.
            if (preg_match('#https?://[^/@]+@#i', $repo)) {
                $errors[] = "mappings[{$index}].repo for [{$prefix}] must not contain embedded credentials.";
            }

            if (! in_array($type, self::ALLOWED_TYPES, true)) {
                $errors[] = sprintf(
                    'mappings[%d].type [%s] is not allowed. Expected one of: %s.',
                    $index,
                    $type,
                    implode(', ', self::ALLOWED_TYPES)
                );
            }

            if (isset($seenPrefixes[$prefix])) {
                $errors[] = "Duplicate prefix [{$prefix}] detected in workspace.json.";
            }

            $repoKey = strtolower(rtrim($repo, '/'));
            if (isset($seenRepos[$repoKey])) {
                $errors[] = "Duplicate target repository [{$repo}] detected in workspace.json.";
            }

            $seenPrefixes[$prefix] = true;
            $seenRepos[$repoKey] = true;
        }

        // Reject nested prefixes (e.g. `packages/a` and `packages/a/sub`) to prevent subtree corruption.
        $prefixes = array_keys($seenPrefixes);
        sort($prefixes);
        $count = count($prefixes);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if (str_starts_with($prefixes[$j], $prefixes[$i].'/')) {
                    $errors[] = "Nested prefixes detected: [{$prefixes[$i]}] overlaps with [{$prefixes[$j]}].";
                }
            }
        }

        return $errors;
    }

    /**
     * Find a single mapping by its normalized prefix path.
     *
     * @param  string  $prefix
     * @return array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}|null
     */
    public function findMapping(string $prefix): ?array
    {
        $normalized = trim(str_replace('\\', '/', $prefix), '/');

        foreach ($this->mappings as $mapping) {
            if ($mapping['prefix'] === $normalized) {
                return $mapping;
            }
        }

        return null;
    }

    /**
     * Return a default starter configuration array used by `php scribe workspace:init`.
     *
     * @param  string  $motherOrg
     * @param  string  $project
     * @param  array<int, array{prefix: string, repo: string, branch: string, type: string, packagist: string|null, private: bool}>  $mappings
     * @return array<string, mixed>
     */
    public static function buildDefaultArray(
        string $motherOrg = 'ugarit-lab',
        string $project = 'ugarit-workspace',
        array $mappings = []
    ): array {
        return [
            'version' => '1.00.00',
            'mother_org' => $motherOrg,
            'project' => $project,
            'mappings' => $mappings,
        ];
    }

    /**
     * Persist a configuration array to `workspace.json` inside the given root directory.
     *
     * @param  string  $basePath
     * @param  array<string, mixed>  $data
     * @return string Absolute path written.
     */
    public static function write(string $basePath, array $data): string
    {
        // Validate strictly before persisting to disk.
        self::fromArray($data);

        $file = self::path($basePath);
        file_put_contents(
            $file,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL
        );

        return $file;
    }
}

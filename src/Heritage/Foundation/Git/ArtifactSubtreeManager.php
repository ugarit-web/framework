<?php

declare(strict_types=1);

namespace Heritage\Foundation\Git;

use Heritage\Support\Artifact;
use Heritage\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Class ArtifactSubtreeManager
 *
 * Core Git monorepo-to-multirepo synchronization engine for Ugarit Artifacts.
 * Uses native Git subtree splitting, commit-tree fast-forward grafting, and ephemeral
 * HTTP header authentication so a main Ugarit project operates as a unified monorepo
 * while publishing and pulling individual `artifacts/{slug}` repositories cleanly on
 * the target GitHub organization without exposing tokens in `.git/config`.
 */
class ArtifactSubtreeManager
{
    /**
     * Regular expression enforcing the mandatory Ugarit version format (e.g. 1.00.00).
     */
    public const VERSION_PATTERN = '/^\d+\.\d{2}\.\d{2}$/';

    /**
     * Supported monorepo unit kinds for multi-repository synchronization.
     */
    public const UNIT_ARTIFACT = 'artifact';

    public const UNIT_APP = 'app';

    public const UNIT_UI_ARTIFACT = 'ui-artifact';

    public const UNIT_UI_APP = 'ui-app';

    /**
     * Default relative monorepo directory mapped to each unit kind.
     *
     * @var array<string, string>
     */
    public const UNIT_DIRECTORIES = [
        self::UNIT_ARTIFACT => 'artifacts',
        self::UNIT_APP => 'apps',
        self::UNIT_UI_ARTIFACT => 'resources/js/artifacts',
        self::UNIT_UI_APP => 'resources/js/apps',
    ];

    /**
     * Default repository name prefixes clearly distinguishing domain artifacts, backend apps,
     * reusable frontend kits (partials/types/layouts/navigation without pages), and delivery surfaces
     * inside a single company or project GitHub organization.
     *
     * @var array<string, string>
     */
    public const DEFAULT_UNIT_PREFIXES = [
        self::UNIT_ARTIFACT => 'artifact-',
        self::UNIT_APP => 'app-',
        self::UNIT_UI_ARTIFACT => 'kit-',
        self::UNIT_UI_APP => 'surface-',
    ];

    /**
     * Credential store used to build ephemeral Git authentication arguments.
     *
     * @var \Heritage\Foundation\Git\GitCredentialStore
     */
    protected GitCredentialStore $credentials;

    /**
     * Create a new Artifact subtree manager instance.
     *
     * @param  \Heritage\Foundation\Git\GitCredentialStore|null  $credentials
     */
    public function __construct(?GitCredentialStore $credentials = null)
    {
        $this->credentials = $credentials ?? new GitCredentialStore;
    }

    /**
     * Validate that an artifact version string strictly matches Ugarit's MAJOR.MINOR.PATCH two-digit law.
     *
     * @param  string  $version
     * @return void
     *
     * @throws \InvalidArgumentException When the version violates the X.YY.ZZ standard.
     */
    public function validateVersion(string $version): void
    {
        $normalized = ltrim(trim($version), 'vV');

        if (! preg_match(self::VERSION_PATTERN, $normalized)) {
            throw new InvalidArgumentException(
                sprintf(
                    'Invalid Ugarit version [%s]. Versions must strictly follow MAJOR.MINOR.PATCH with two-digit minor/patch segments (e.g. 1.00.00).',
                    $version
                )
            );
        }
    }

    /**
     * Build the target repository name for an artifact or unit using the configured prefix.
     *
     * @param  string  $slug  Unit slug (e.g. "i18n", "panel").
     * @param  string  $repoPrefix  Optional repository prefix (e.g. "artifact-", "kit-", "surface-").
     * @return string
     */
    public function formatRepositoryName(string $slug, string $repoPrefix = ''): string
    {
        return trim($repoPrefix).strtolower(trim($slug));
    }

    /**
     * Normalize a user-supplied unit kind string to a canonical kind constant or "all".
     *
     * @param  string  $kind  Raw kind flag (e.g. "all", "artifact", "app", "ui-app", "frontend-artifact").
     * @return string
     *
     * @throws \InvalidArgumentException When the kind value is unrecognized.
     */
    public function normalizeUnitKind(string $kind): string
    {
        return match (strtolower(trim($kind))) {
            'all', '*' => 'all',
            'artifact', 'artifacts', 'backend-artifact', 'backend-artifacts' => self::UNIT_ARTIFACT,
            'app', 'apps', 'backend-app', 'backend-apps' => self::UNIT_APP,
            'ui-artifact', 'ui-artifacts', 'frontend-artifact', 'frontend-artifacts' => self::UNIT_UI_ARTIFACT,
            'ui-app', 'ui-apps', 'frontend-app', 'frontend-apps' => self::UNIT_UI_APP,
            default => throw new InvalidArgumentException(
                sprintf('Invalid unit kind [%s]. Expected one of: all, artifact, app, ui-artifact, ui-app.', $kind)
            ),
        };
    }

    /**
     * Resolve the repository name prefix for a specific unit kind.
     *
     * Precedence order:
     * 1. Explicit `--prefix` CLI override (when non-null).
     * 2. Per-kind entry in `config('artifacts.git.prefixes')`.
     * 3. Legacy single `repo_prefix` config value for backend artifacts only (when non-empty).
     * 4. Built-in `DEFAULT_UNIT_PREFIXES` so backend and frontend repos are always unambiguous.
     *
     * @param  string  $kind  Canonical unit kind constant.
     * @param  array<string, string>|null  $configuredPrefixes  Optional map from config('artifacts.git.prefixes').
     * @param  string|null  $explicitOverride  Optional CLI `--prefix` override.
     * @param  string  $legacyPrefix  Optional legacy `artifacts.git.repo_prefix` value.
     * @return string
     */
    public function resolveUnitPrefix(
        string $kind,
        ?array $configuredPrefixes = null,
        ?string $explicitOverride = null,
        string $legacyPrefix = ''
    ): string {
        if ($explicitOverride !== null) {
            return $explicitOverride;
        }

        if (is_array($configuredPrefixes) && array_key_exists($kind, $configuredPrefixes) && is_string($configuredPrefixes[$kind])) {
            return $configuredPrefixes[$kind];
        }

        if ($kind === self::UNIT_ARTIFACT && $legacyPrefix !== '') {
            return $legacyPrefix;
        }

        return self::DEFAULT_UNIT_PREFIXES[$kind] ?? '';
    }

    /**
     * Discover all modular units inside the monorepo across backend and frontend directories.
     *
     * Ordering guarantees backend artifacts appear first, followed by backend apps,
     * frontend artifacts, and finally frontend apps. Within each kind, units are
     * topologically sorted according to their declared `requires` dependencies.
     *
     * @param  string  $basePath  Main project root directory.
     * @param  array<int, string>|string  $kinds  "all", a single unit kind string, or a list of unit kinds.
     * @return array<int, array{kind: string, id: string, slug: string, name: string, version: string, description: string, path: string, rel_path: string, requires: array<int, string>}>
     */
    public function discoverMonorepoUnits(string $basePath, array|string $kinds = 'all'): array
    {
        // Expand requested kinds into the canonical processing order.
        if (is_string($kinds)) {
            $normalized = $this->normalizeUnitKind($kinds);
            $targetKinds = $normalized === 'all'
                ? array_keys(self::UNIT_DIRECTORIES)
                : [$normalized];
        } else {
            $targetKinds = [];
            foreach ($kinds as $k) {
                $normalized = $this->normalizeUnitKind((string) $k);
                if ($normalized === 'all') {
                    $targetKinds = array_keys(self::UNIT_DIRECTORIES);
                    break;
                }
                $targetKinds[] = $normalized;
            }
            $targetKinds = array_values(array_unique($targetKinds));
        }

        $allUnits = [];

        foreach ($targetKinds as $kind) {
            if ($kind === self::UNIT_ARTIFACT) {
                foreach ($this->discoverMonorepoArtifacts($basePath) as $artifact) {
                    $allUnits[] = ['kind' => self::UNIT_ARTIFACT] + $artifact;
                }

                continue;
            }

            $relDir = self::UNIT_DIRECTORIES[$kind];
            foreach ($this->discoverGenericUnitsInDirectory($basePath, $kind, $relDir) as $unit) {
                $allUnits[] = $unit;
            }
        }

        return $allUnits;
    }

    /**
     * Discover non-artifact units (backend apps, frontend artifacts, frontend apps)
     * in the given directory and sort them topologically by their declared `requires`.
     *
     * @param  string  $basePath  Main project root directory.
     * @param  string  $kind  Canonical unit kind constant.
     * @param  string  $relDir  Relative directory path using forward slashes.
     * @return array<int, array{kind: string, id: string, slug: string, name: string, version: string, description: string, path: string, rel_path: string, requires: array<int, string>}>
     */
    protected function discoverGenericUnitsInDirectory(string $basePath, string $kind, string $relDir): array
    {
        $absDir = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relDir);

        if (! is_dir($absDir)) {
            return [];
        }

        $entries = scandir($absDir) ?: [];
        sort($entries);

        $raw = [];
        $depGraph = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $dir = $absDir.DIRECTORY_SEPARATOR.$entry;
            if (! is_dir($dir)) {
                continue;
            }

            $meta = $this->readGenericUnitMetadata($dir, $kind, $entry);
            $id = $meta['id'];
            $raw[$id] = [
                'kind' => $kind,
                'id' => $id,
                'slug' => $entry,
                'name' => $meta['name'],
                'version' => ltrim($meta['version'], 'vV'),
                'description' => $meta['description'],
                'path' => $dir,
                'rel_path' => "{$relDir}/{$entry}",
                'requires' => $meta['requires'],
            ];
            $depGraph[$id] = $meta['requires'];
        }

        return array_values($this->topologicalSortUnits($raw, $depGraph));
    }

    /**
     * Extract metadata for a backend app or frontend unit from optional manifest files
     * (`app.php`, `ui.json`, `package.json`, or `composer.json`), falling back to safe defaults.
     *
     * @param  string  $dir  Absolute path to the unit directory.
     * @param  string  $kind  Canonical unit kind constant.
     * @param  string  $slug  Directory slug name.
     * @return array{id: string, name: string, version: string, description: string, requires: array<int, string>}
     */
    protected function readGenericUnitMetadata(string $dir, string $kind, string $slug): array
    {
        $defaultLabel = match ($kind) {
            self::UNIT_APP => 'Backend App',
            self::UNIT_UI_ARTIFACT => 'Frontend Artifact',
            self::UNIT_UI_APP => 'Frontend App',
            default => 'Unit',
        };

        $meta = [
            'id' => strtolower($slug),
            'name' => Str::studly($slug).' '.$defaultLabel,
            'version' => '1.00.00',
            'description' => '',
            'requires' => [],
        ];

        // 1. Check backend PHP manifest (`app.php`).
        $appManifest = $dir.DIRECTORY_SEPARATOR.'app.php';
        if ($kind === self::UNIT_APP && is_file($appManifest)) {
            $loaded = require $appManifest;
            if (is_array($loaded)) {
                $meta['id'] = (string) ($loaded['id'] ?? $meta['id']);
                $meta['name'] = (string) ($loaded['name'] ?? $meta['name']);
                $meta['version'] = (string) ($loaded['version'] ?? $meta['version']);
                $meta['description'] = (string) ($loaded['description'] ?? $meta['description']);
                $meta['requires'] = is_array($loaded['requires'] ?? null)
                    ? array_values(array_unique(array_map('strval', $loaded['requires'])))
                    : $meta['requires'];

                return $meta;
            }
            if (is_object($loaded)) {
                $meta['id'] = isset($loaded->id) && $loaded->id !== '' ? (string) $loaded->id : $meta['id'];
                $meta['name'] = isset($loaded->name) && $loaded->name !== '' ? (string) $loaded->name : $meta['name'];
                $meta['version'] = isset($loaded->version) && $loaded->version !== '' ? (string) $loaded->version : $meta['version'];
                $meta['description'] = isset($loaded->description) ? (string) $loaded->description : $meta['description'];
                $meta['requires'] = isset($loaded->requires) && is_array($loaded->requires)
                    ? array_values(array_unique(array_map('strval', $loaded->requires)))
                    : $meta['requires'];

                return $meta;
            }
        }

        // 2. Check JSON manifests in precedence order (`ui.json`, `package.json`, `composer.json`).
        $candidates = in_array($kind, [self::UNIT_UI_APP, self::UNIT_UI_ARTIFACT], true)
            ? ['ui.json', 'package.json']
            : ['composer.json'];

        foreach ($candidates as $filename) {
            $file = $dir.DIRECTORY_SEPARATOR.$filename;
            if (! is_file($file)) {
                continue;
            }

            $decoded = json_decode((string) file_get_contents($file), true);
            if (! is_array($decoded)) {
                continue;
            }

            if (isset($decoded['id']) && is_string($decoded['id']) && $decoded['id'] !== '') {
                $meta['id'] = $decoded['id'];
            }
            if (isset($decoded['name']) && is_string($decoded['name']) && $decoded['name'] !== '') {
                $meta['name'] = $decoded['name'];
            }
            if (isset($decoded['version']) && is_string($decoded['version']) && preg_match(self::VERSION_PATTERN, ltrim($decoded['version'], 'vV'))) {
                $meta['version'] = ltrim($decoded['version'], 'vV');
            }
            if (isset($decoded['description']) && is_string($decoded['description'])) {
                $meta['description'] = $decoded['description'];
            }
            if (isset($decoded['requires']) && is_array($decoded['requires'])) {
                $meta['requires'] = array_values(array_unique(array_map('strval', $decoded['requires'])));
            }

            break;
        }

        return $meta;
    }

    /**
     * Perform depth-first topological sorting with cycle protection over a unit map.
     *
     * @param  array<string, array<string, mixed>>  $raw  Units keyed by ID.
     * @param  array<string, array<int, string>>  $depGraph  Dependency IDs keyed by unit ID.
     * @return array<string, array<string, mixed>>
     */
    protected function topologicalSortUnits(array $raw, array $depGraph): array
    {
        $sorted = [];
        $visited = [];
        $visiting = [];

        $visit = static function (string $id) use (&$visit, &$depGraph, &$raw, &$sorted, &$visited, &$visiting): void {
            if (isset($visited[$id]) || isset($visiting[$id])) {
                return;
            }

            $visiting[$id] = true;

            foreach ($depGraph[$id] ?? [] as $dep) {
                if (isset($raw[$dep])) {
                    $visit($dep);
                }
            }

            unset($visiting[$id]);
            $visited[$id] = true;
            $sorted[$id] = $raw[$id];
        };

        foreach (array_keys($raw) as $id) {
            $visit($id);
        }

        return $sorted;
    }

    /**
     * Discover all modular artifacts inside the monorepo sorted topologically by `$requires`.
     *
     * @param  string  $basePath  Main project root directory.
     * @param  string  $artifactsRelDir  Relative path to the artifacts directory (default: "artifacts").
     * @return array<string, array{id: string, slug: string, name: string, version: string, description: string, path: string, rel_path: string, requires: array<int, string>}>
     */
    public function discoverMonorepoArtifacts(string $basePath, string $artifactsRelDir = 'artifacts'): array
    {
        $relDir = trim(str_replace('\\', '/', $artifactsRelDir), '/');
        $absDir = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relDir);

        if (! is_dir($absDir)) {
            return [];
        }

        $entries = scandir($absDir) ?: [];
        sort($entries);

        $raw = [];
        $depGraph = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $dir = $absDir.DIRECTORY_SEPARATOR.$entry;
            if (! is_dir($dir)) {
                continue;
            }

            $artFile = $dir.DIRECTORY_SEPARATOR.'art.php';
            if (! is_file($artFile)) {
                continue;
            }

            $manifest = require $artFile;
            if (! $manifest instanceof Artifact) {
                continue;
            }

            $id = (isset($manifest->id) && $manifest->id !== '') ? (string) $manifest->id : strtolower($entry);
            $deps = [];

            foreach (is_array($manifest->requires ?? null) ? $manifest->requires : [] as $req) {
                $depSlug = Str::before((string) $req, '.');
                if ($depSlug !== '' && $depSlug !== $id) {
                    $deps[] = $depSlug;
                }
            }

            $raw[$id] = [
                'id' => $id,
                'slug' => $entry,
                'name' => (isset($manifest->name) && $manifest->name !== '') ? (string) $manifest->name : Str::studly($id).' Domain',
                'version' => ltrim((isset($manifest->version) && $manifest->version !== '') ? (string) $manifest->version : '1.00.00', 'vV'),
                'description' => isset($manifest->description) ? (string) $manifest->description : '',
                'path' => $dir,
                'rel_path' => "{$relDir}/{$entry}",
                'requires' => array_values(array_unique($deps)),
            ];
            $depGraph[$id] = $raw[$id]['requires'];
        }

        // Perform depth-first topological sort with cycle protection.
        $sorted = [];
        $visited = [];
        $visiting = [];

        $visit = static function (string $id) use (&$visit, &$depGraph, &$raw, &$sorted, &$visited, &$visiting): void {
            if (isset($visited[$id]) || isset($visiting[$id])) {
                return;
            }

            $visiting[$id] = true;

            foreach ($depGraph[$id] ?? [] as $dep) {
                if (isset($raw[$dep])) {
                    $visit($dep);
                }
            }

            unset($visiting[$id]);
            $visited[$id] = true;
            $sorted[$id] = $raw[$id];
        };

        foreach (array_keys($raw) as $id) {
            $visit($id);
        }

        return $sorted;
    }

    /**
     * Check whether the specified relative path inside the repository has uncommitted changes.
     *
     * @param  string  $basePath
     * @param  string  $relPath
     * @return bool
     */
    public function hasUncommittedChanges(string $basePath, string $relPath): bool
    {
        $output = $this->runGit($basePath, ['status', '--porcelain', '--', $relPath]);

        return trim($output) !== '';
    }

    /**
     * Detect the GitHub organization or owner slug from the project's `origin` remote URL if configured.
     *
     * @param  string  $basePath
     * @return string|null
     */
    public function detectOriginOrganization(string $basePath): ?string
    {
        if (! is_dir(rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'.git')) {
            return null;
        }

        $proc = $this->createGitProcess($basePath, ['remote', 'get-url', 'origin']);
        $proc->run();

        if (! $proc->isSuccessful()) {
            return null;
        }

        $url = trim($proc->getOutput());

        if (preg_match('#github\.com[:/]([^/]+)/([^/.]+)(?:\.git)?$#i', $url, $matches)) {
            return $matches[1];
        }

        return null;
    }

    /**
     * Split a single monorepo artifact directory (`artifacts/{slug}`) into an isolated root history
     * and push it (with optional `vX.YY.ZZ` tag) to its standalone repository URL without force-pushing.
     *
     * @param  string  $basePath  Main monorepo root path.
     * @param  string  $relPrefix  Relative artifact prefix using forward slashes (e.g. "artifacts/i18n").
     * @param  string  $remoteUrl  Clean HTTPS or local Git repository URL (never containing tokens).
     * @param  string  $version  Artifact semantic version (e.g. "1.00.00").
     * @param  bool  $pushTag  Whether to create and push the `v{version}` tag if not already on remote.
     * @param  array{username: string, token: string}|null  $auth  Optional credentials for HTTPS remote operations.
     * @param  string  $targetBranch  Target branch on the standalone artifact repository (default: "main").
     * @return array{commit_sha: string, tag: string|null, tag_pushed: bool, grafted: bool}
     */
    public function publishSubtree(
        string $basePath,
        string $relPrefix,
        string $remoteUrl,
        string $version,
        bool $pushTag = true,
        ?array $auth = null,
        string $targetBranch = 'main'
    ): array {
        $normalizedPrefix = trim(str_replace('\\', '/', $relPrefix), '/');
        $normalizedVersion = ltrim(trim($version), 'vV');
        $this->validateVersion($normalizedVersion);

        if ($this->hasUncommittedChanges($basePath, $normalizedPrefix)) {
            throw new RuntimeException(
                "Artifact [{$normalizedPrefix}] has uncommitted changes in the working tree. Commit changes in the main repository before publishing."
            );
        }

        // 1. Extract the pure subtree history for `artifacts/{slug}` into a standalone root commit SHA.
        $splitSha = trim($this->runGit($basePath, ['subtree', 'split', "--prefix={$normalizedPrefix}"]));

        if ($splitSha === '') {
            throw new RuntimeException("Git subtree split returned an empty SHA for prefix [{$normalizedPrefix}].");
        }

        // 2. Inspect remote refs (branch + tags) to ensure fast-forward safety and tag immutability.
        $remoteRefs = $this->listRemoteRefs($basePath, $remoteUrl, $auth);
        $remoteBranchRef = "refs/heads/{$targetBranch}";
        $remoteHeadSha = $remoteRefs[$remoteBranchRef] ?? null;
        $commitToPush = $splitSha;
        $grafted = false;

        if ($remoteHeadSha !== null && $remoteHeadSha !== $splitSha) {
            // Fetch remote branch tip into a temporary local ref so we can verify ancestry.
            $tempFetchRef = 'refs/ugarit-sync/remote-'. md5($remoteUrl.$targetBranch);
            $this->runGit($basePath, ['fetch', '--no-tags', $remoteUrl, "{$remoteBranchRef}:{$tempFetchRef}"], $auth);

            try {
                $isAncestor = $this->isAncestor($basePath, $remoteHeadSha, $splitSha);

                if (! $isAncestor) {
                    // Check whether remote tree is already identical to split tree; if so, remoteHeadSha is already synced.
                    $splitTree = trim($this->runGit($basePath, ['rev-parse', "{$splitSha}^{tree}"]));
                    $remoteTree = trim($this->runGit($basePath, ['rev-parse', "{$remoteHeadSha}^{tree}"]));

                    if ($splitTree === $remoteTree) {
                        $commitToPush = $remoteHeadSha;
                    } else {
                        // Graft a fast-forward merge commit whose tree equals the exact monorepo artifact tree,
                        // preserving both the existing standalone repository history and the monorepo split parent.
                        $commitMessage = sprintf('chore(sync): synchronize %s v%s from monorepo', basename($normalizedPrefix), $normalizedVersion);
                        $commitToPush = trim($this->runGit($basePath, [
                            'commit-tree',
                            $splitTree,
                            '-p',
                            $remoteHeadSha,
                            '-p',
                            $splitSha,
                            '-m',
                            $commitMessage,
                        ]));
                        $grafted = true;
                    }
                }
            } finally {
                $this->deleteLocalRefSilently($basePath, $tempFetchRef);
            }
        }

        // 3. Push the split (or fast-forward grafted) commit to the standalone artifact repository branch.
        if ($commitToPush !== $remoteHeadSha) {
            $this->runGit($basePath, ['push', $remoteUrl, "{$commitToPush}:{$remoteBranchRef}"], $auth);
        }

        // 4. Create and push an immutable annotated tag `v{version}` when requested and not yet present on remote.
        $tagName = "v{$normalizedVersion}";
        $remoteTagExists = isset($remoteRefs["refs/tags/{$tagName}"]) || isset($remoteRefs["refs/tags/{$tagName}^{}"]);
        $tagPushed = false;

        if ($pushTag && ! $remoteTagExists) {
            $tempTagName = 'ugarit-tmp-tag-'.bin2hex(random_bytes(4));

            try {
                $this->runGit($basePath, ['tag', '-a', $tempTagName, $commitToPush, '-m', "Release {$tagName}"]);
                $this->runGit($basePath, ['push', $remoteUrl, "refs/tags/{$tempTagName}:refs/tags/{$tagName}"], $auth);
                $tagPushed = true;
            } finally {
                $this->runGitSilently($basePath, ['tag', '-d', $tempTagName]);
            }
        }

        return [
            'commit_sha' => $commitToPush,
            'tag' => $pushTag ? $tagName : null,
            'tag_pushed' => $tagPushed,
            'grafted' => $grafted,
        ];
    }

    /**
     * Import a standalone artifact repository into `artifacts/{slug}` (if missing) or pull
     * its latest upstream changes into the monorepo via `git subtree add/pull --squash`.
     *
     * @param  string  $basePath  Main monorepo root path.
     * @param  string  $slug  Artifact slug (e.g. "billing").
     * @param  string  $remoteUrl  Clean HTTPS or local Git repository URL.
     * @param  string  $ref  Branch or tag reference to pull (default: "main").
     * @param  array{username: string, token: string}|null  $auth  Optional credentials for HTTPS remote operations.
     * @param  string  $artifactsRelDir  Relative artifacts directory (default: "artifacts").
     * @return array{action: string, prefix: string}
     */
    public function pullSubtree(
        string $basePath,
        string $slug,
        string $remoteUrl,
        string $ref = 'main',
        ?array $auth = null,
        string $artifactsRelDir = 'artifacts'
    ): array {
        $cleanSlug = strtolower(trim($slug));
        $relPrefix = trim(str_replace('\\', '/', $artifactsRelDir), '/').'/'.$cleanSlug;
        $absPrefix = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relPrefix);

        $subcommand = is_dir($absPrefix) ? 'pull' : 'add';

        $this->runGit(
            $basePath,
            [
                'subtree',
                $subcommand,
                "--prefix={$relPrefix}",
                $remoteUrl,
                $ref,
                '--squash',
                '-m',
                sprintf('chore(artifact): %s %s (%s) into monorepo', $subcommand === 'add' ? 'import' : 'pull', $cleanSlug, $ref),
            ],
            $auth
        );

        return [
            'action' => $subcommand === 'add' ? 'imported' : 'updated',
            'prefix' => $relPrefix,
        ];
    }

    /**
     * Inspect synchronization state between a local monorepo artifact and its remote repository.
     *
     * @param  string  $basePath
     * @param  array{id: string, slug: string, version: string, rel_path: string}  $artifact
     * @param  string  $remoteUrl
     * @param  array{username: string, token: string}|null  $auth
     * @return array{dirty: bool, published: bool, latest_remote_tag: string|null, status: string}
     */
    public function inspectSyncStatus(
        string $basePath,
        array $artifact,
        string $remoteUrl,
        ?array $auth = null
    ): array {
        $dirty = $this->hasUncommittedChanges($basePath, $artifact['rel_path']);

        try {
            $refs = $this->listRemoteRefs($basePath, $remoteUrl, $auth);
        } catch (\Throwable) {
            return [
                'dirty' => $dirty,
                'published' => false,
                'latest_remote_tag' => null,
                'status' => $dirty ? 'Modified (Unpublished)' : 'Not Published',
            ];
        }

        if ($refs === []) {
            return [
                'dirty' => $dirty,
                'published' => false,
                'latest_remote_tag' => null,
                'status' => $dirty ? 'Modified (Empty Remote)' : 'Empty Remote',
            ];
        }

        // Extract semantic tags `vX.YY.ZZ` and sort them naturally to find the latest tag.
        $tags = [];
        foreach (array_keys($refs) as $refName) {
            if (str_starts_with($refName, 'refs/tags/') && ! str_ends_with($refName, '^{}')) {
                $tags[] = substr($refName, strlen('refs/tags/'));
            }
        }
        usort($tags, static fn (string $a, string $b): int => version_compare(ltrim($a, 'vV'), ltrim($b, 'vV')));
        $latestTag = $tags !== [] ? end($tags) : null;

        $expectedTag = 'v'.ltrim($artifact['version'], 'vV');

        if ($dirty) {
            $status = 'Modified (Uncommitted)';
        } elseif ($latestTag === null || $latestTag !== $expectedTag) {
            $status = "Needs Tag ({$expectedTag})";
        } else {
            $status = 'Synced';
        }

        return [
            'dirty' => $dirty,
            'published' => true,
            'latest_remote_tag' => $latestTag ?: 'None',
            'status' => $status,
        ];
    }

    /**
     * List all Git references on a remote repository (`git ls-remote`).
     *
     * @param  string  $basePath
     * @param  string  $remoteUrl
     * @param  array{username: string, token: string}|null  $auth
     * @return array<string, string> Map of ref name => SHA.
     */
    public function listRemoteRefs(string $basePath, string $remoteUrl, ?array $auth = null): array
    {
        $output = $this->runGit($basePath, ['ls-remote', $remoteUrl], $auth);
        $refs = [];

        foreach (preg_split('/\r?\n/', trim($output)) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $parts = preg_split('/\s+/', trim($line), 2);
            if (count($parts) === 2) {
                $refs[$parts[1]] = $parts[0];
            }
        }

        return $refs;
    }

    /**
     * Execute a Git command with non-interactive environment flags and optional ephemeral HTTP auth.
     *
     * @param  string  $cwd
     * @param  array<int, string>  $args
     * @param  array{username: string, token: string}|null  $auth
     * @return string Standard output from Git.
     *
     * @throws \RuntimeException When the Git command exits with a non-zero code.
     */
    public function runGit(string $cwd, array $args, ?array $auth = null): string
    {
        $process = $this->createGitProcess($cwd, $args, $auth);
        $process->run();

        if (! $process->isSuccessful()) {
            // Scrub any Authorization header fragments before surfacing error output.
            $sanitizedError = (string) preg_replace('/Authorization:\s*Basic\s+[A-Za-z0-9+\/=]+/i', 'Authorization: [REDACTED]', $process->getErrorOutput() ?: $process->getOutput());

            throw new RuntimeException(
                sprintf('Git command failed (exit %d): %s', $process->getExitCode(), trim($sanitizedError))
            );
        }

        return $process->getOutput();
    }

    /**
     * Check whether `$ancestorSha` is a Git ancestor of `$descendantSha`.
     *
     * @param  string  $cwd
     * @param  string  $ancestorSha
     * @param  string  $descendantSha
     * @return bool
     */
    protected function isAncestor(string $cwd, string $ancestorSha, string $descendantSha): bool
    {
        $proc = $this->createGitProcess($cwd, ['merge-base', '--is-ancestor', $ancestorSha, $descendantSha]);
        $proc->run();

        return $proc->isSuccessful();
    }

    /**
     * Delete a temporary local Git reference without throwing on failure.
     *
     * @param  string  $cwd
     * @param  string  $ref
     * @return void
     */
    protected function deleteLocalRefSilently(string $cwd, string $ref): void
    {
        $this->runGitSilently($cwd, ['update-ref', '-d', $ref]);
    }

    /**
     * Run a Git command ignoring non-zero exit codes.
     *
     * @param  string  $cwd
     * @param  array<int, string>  $args
     * @return void
     */
    protected function runGitSilently(string $cwd, array $args): void
    {
        $proc = $this->createGitProcess($cwd, $args);
        $proc->run();
    }

    /**
     * Construct a configured Symfony Process for a Git invocation with non-interactive safeguards.
     *
     * @param  string  $cwd
     * @param  array<int, string>  $args
     * @param  array{username: string, token: string}|null  $auth
     * @return \Symfony\Component\Process\Process
     */
    protected function createGitProcess(string $cwd, array $args, ?array $auth = null): Process
    {
        $cmd = ['git'];

        // Inject ephemeral HTTP Basic auth only when credentials are provided and remote uses HTTPS.
        if ($auth !== null && ($auth['username'] ?? '') !== '' && ($auth['token'] ?? '') !== '') {
            $cmd = array_merge(
                $cmd,
                $this->credentials->buildEphemeralGitAuthArgs($auth['username'], $auth['token'])
            );
        }

        $cmd = array_merge($cmd, $args);

        $env = [
            'GIT_TERMINAL_PROMPT' => '0',
            'GCM_INTERACTIVE' => 'never',
        ];

        $process = new Process($cmd, $cwd, $env);
        $process->setTimeout(300);

        return $process;
    }
}

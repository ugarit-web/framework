<?php

declare(strict_types=1);

namespace Heritage\Foundation;

use Heritage\Filesystem\Filesystem;

/**
 * Caches discovered modular artifacts and their conventional resource paths
 * (providers, config files, migrations, translations, views, and routes) into
 * `bootstrap/cache/artifacts.php` so every CLI invocation, HTTP request, and
 * test boot avoids repeated filesystem scanning, `art.php` evaluation, and
 * `composer.json` parsing.
 */
class ArtifactManifest
{
    /**
     * The route files checked inside each artifact root, in loading order.
     *
     * @var array<int, string>
     */
    protected const ROUTE_FILES = ['routes/web.php', 'routes/api.php'];

    /**
     * The loaded manifest payload.
     *
     * @var array<string, mixed>|null
     */
    public ?array $manifest = null;

    /**
     * Create a new artifact manifest instance.
     *
     * @param  \Heritage\Filesystem\Filesystem  $files  Filesystem helper for reading/writing cache files.
     * @param  \Heritage\Foundation\Application  $app   The Ugarit application instance.
     * @param  string  $manifestPath                    Absolute path to `bootstrap/cache/artifacts.php`.
     */
    public function __construct(
        public Filesystem $files,
        public Application $app,
        public string $manifestPath,
    ) {}

    /**
     * Return all discovered artifacts filtered by the active `config('artifacts.artifacts')` toggles.
     *
     * @param  array<string, bool>  $toggles  Optional artifact enable/disable map from config/artifacts.php.
     * @return array<string, array{
     *     id: string,
     *     dir: string,
     *     providers: array<int, string>,
     *     configs: array<int, string>,
     *     migrations: string|null,
     *     lang: string|null,
     *     views: string|null,
     *     routes: array<int, string>
     * }>
     */
    public function artifacts(array $toggles = []): array
    {
        $entries = $this->getManifest()['artifacts'] ?? [];

        if ($toggles === []) {
            return $entries;
        }

        // Filter disabled artifacts dynamically so runtime/test config overrides are always honored.
        return array_filter(
            $entries,
            static function (array $entry, string $id) use ($toggles): bool {
                $folder = basename($entry['dir']);

                if (isset($toggles[$id]) && $toggles[$id] === false) {
                    return false;
                }

                if (isset($toggles[$folder]) && $toggles[$folder] === false) {
                    return false;
                }

                return true;
            },
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Retrieve the cached manifest if present and fresh, otherwise rebuild it.
     *
     * @return array<string, mixed>
     */
    protected function getManifest(): array
    {
        if ($this->manifest !== null) {
            return $this->manifest;
        }

        $fingerprint = $this->computeFingerprint();

        if (is_file($this->manifestPath)) {
            $cached = $this->files->getRequire($this->manifestPath);

            if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint) {
                return $this->manifest = $cached;
            }
        }

        return $this->build($fingerprint);
    }

    /**
     * Scan all artifact search roots, pre-resolve conventional resources, and write the cache file.
     *
     * @param  string|null  $fingerprint  Pre-computed directory fingerprint, or null to compute now.
     * @return array<string, mixed>       The newly built manifest payload.
     */
    public function build(?string $fingerprint = null): array
    {
        $searchRoots = $this->app->artifactSearchRoots();
        $resolved = [];

        foreach ($searchRoots as $rootInfo) {
            $rootDir = $rootInfo['path'];
            $items = @scandir($rootDir);

            if ($items === false) {
                continue;
            }

            foreach ($items as $item) {
                if ($item === '.' || $item === '..' || str_starts_with($item, '.')) {
                    continue;
                }

                $artifactDir = $rootDir.DIRECTORY_SEPARATOR.$item;

                if (! is_dir($artifactDir)) {
                    continue;
                }

                $artFile = $artifactDir.DIRECTORY_SEPARATOR.'art.php';
                $composerFile = $artifactDir.DIRECTORY_SEPARATOR.'composer.json';

                // In vendor roots, ignore packages that do not declare an art.php manifest.
                if ($rootInfo['source'] === 'vendor' && ! is_file($artFile)) {
                    continue;
                }

                $artifactId = $item;
                $artifactProviders = [];

                if (is_file($artFile)) {
                    $art = require $artFile;

                    if (is_object($art)) {
                        $artifactId = (string) ($art->id ?? $item);

                        if (isset($art->providers) && is_array($art->providers)) {
                            $artifactProviders = array_merge($artifactProviders, $art->providers);
                        }
                    }
                }

                if (is_file($composerFile)) {
                    $content = json_decode((string) file_get_contents($composerFile), true);
                    $ugaritProviders = $content['extra']['ugarit']['providers'] ?? [];

                    if (is_array($ugaritProviders)) {
                        $artifactProviders = array_merge($artifactProviders, $ugaritProviders);
                    }
                }

                // Pre-resolve conventional resource paths once during build so boot() avoids disk I/O.
                $configs = glob($artifactDir.'/config/*.php') ?: [];
                $migrations = is_dir($path = $artifactDir.'/database/migrations') ? $path : null;
                $lang = is_dir($path = $artifactDir.'/lang') ? $path : null;
                $views = is_dir($path = $artifactDir.'/resources/views') ? $path : null;
                $routes = [];

                foreach (static::ROUTE_FILES as $routeFile) {
                    if (is_file($fullRoute = $artifactDir.'/'.$routeFile)) {
                        $routes[] = $fullRoute;
                    }
                }

                $resolved[(string) $artifactId] = [
                    'id' => (string) $artifactId,
                    'dir' => rtrim($artifactDir, '/\\'),
                    'providers' => array_values(array_unique($artifactProviders)),
                    'configs' => $configs,
                    'migrations' => $migrations,
                    'lang' => $lang,
                    'views' => $views,
                    'routes' => $routes,
                ];
            }
        }

        $payload = [
            'fingerprint' => $fingerprint ?? $this->computeFingerprint(),
            'artifacts' => $resolved,
        ];

        $this->write($payload);

        return $this->manifest = $payload;
    }

    /**
     * Compute a lightweight O(1) mtime fingerprint over the artifact root directories
     * and config/artifacts.php so adding or removing an artifact invalidates the cache automatically.
     *
     * @return string  SHA-1 fingerprint string.
     */
    protected function computeFingerprint(): string
    {
        $parts = [];

        foreach ($this->app->artifactSearchRoots() as $rootInfo) {
            $path = $rootInfo['path'];
            $parts[] = $path.':'.(int) @filemtime($path);
        }

        $configFile = $this->app->configPath('artifacts.php');

        if (is_file($configFile)) {
            $parts[] = $configFile.':'.(int) @filemtime($configFile);
        }

        return sha1(implode('|', $parts));
    }

    /**
     * Persist the manifest payload to disk when the cache directory is writable.
     *
     * @param  array<string, mixed>  $manifest
     * @return void
     */
    protected function write(array $manifest): void
    {
        $dirname = dirname($this->manifestPath);

        if (! is_dir($dirname) || ! is_writable($dirname)) {
            return;
        }

        $this->files->replace(
            $this->manifestPath,
            '<?php return '.var_export($manifest, true).';'
        );
    }
}

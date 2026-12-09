<?php

declare(strict_types=1);

namespace Heritage\Foundation\Support\Providers;

use Heritage\Support\ServiceProvider;

/**
 * Loads the resources of every discovered artifact by convention, so an artifact's own service
 * provider only binds its services:
 *
 * | Path                    | Loaded as                                        |
 * | :---------------------- | :----------------------------------------------- |
 * | `config/*.php`          | merged under the file's name (`config/geography.php` → `geography`) |
 * | `database/migrations`   | a migration path                                 |
 * | `lang`                  | translations under the artifact id (`library::genre.label`) |
 * | `resources/views`       | views under the artifact id (`library::index`)   |
 * | `routes/web.php`, `routes/api.php` | route files, unless the routes are cached |
 *
 * A missing path is skipped. The configuration files are published with the `{id}-config` tag,
 * and the artifact's `{Studly}DatabaseSeeder` is found by Seeder::discoverArtifactSeeders().
 */
class ArtifactResourcesServiceProvider extends ServiceProvider
{
    /**
     * The route files of an artifact, relative to its root, in loading order.
     *
     * @var array<int, string>
     */
    protected const ROUTE_FILES = ['routes/web.php', 'routes/api.php'];

    /**
     * The artifacts whose resources are loaded.
     *
     * @var array<string, string> Artifact id => absolute root path.
     */
    protected array $artifacts = [];

    /**
     * Optional pre-resolved resource metadata from ArtifactManifest, keyed by artifact id,
     * eliminating repeated glob(), is_dir(), and is_file() syscalls on every boot.
     *
     * @var array<string, array<string, mixed>>
     */
    protected array $manifestEntries = [];

    /**
     * Add an artifact whose resources are loaded.
     *
     * @param  string  $id                     The artifact id, also the namespace of its translations and views.
     * @param  string  $path                   The absolute root path of the artifact.
     * @param  array<string, mixed>|null  $manifest  Optional pre-resolved resource paths from ArtifactManifest.
     * @return $this
     */
    public function addArtifact(string $id, string $path, ?array $manifest = null): static
    {
        $this->artifacts[$id] = rtrim($path, '/\\');

        if ($manifest !== null) {
            $this->manifestEntries[$id] = $manifest;
        }

        return $this;
    }

    /**
     * The artifacts whose resources are loaded.
     *
     * @return array<string, string> Artifact id => absolute root path.
     */
    public function artifacts(): array
    {
        return $this->artifacts;
    }

    /**
     * Merge the configuration files of every artifact.
     *
     * @return void
     */
    public function register(): void
    {
        foreach ($this->artifacts as $id => $path) {
            $configs = $this->manifestEntries[$id]['configs']
                ?? (glob($path.'/config/*.php') ?: []);

            foreach ($configs as $file) {
                $this->mergeConfigFrom($file, pathinfo($file, PATHINFO_FILENAME));
            }
        }
    }

    /**
     * Load the migrations, translations, views and routes of every artifact, and offer its
     * configuration files to `vendor:publish --tag={id}-config`.
     *
     * @return void
     */
    public function boot(): void
    {
        foreach ($this->artifacts as $id => $path) {
            $entry = $this->manifestEntries[$id] ?? null;

            if ($this->app->runningInConsole()) {
                $configs = $entry !== null
                    ? ($entry['configs'] ?? [])
                    : (glob($path.'/config/*.php') ?: []);

                if ($configs !== []) {
                    $this->publishes(
                        array_combine($configs, array_map(fn (string $file) => $this->app->configPath(basename($file)), $configs)),
                        "{$id}-config"
                    );
                }
            }

            $migrations = $entry !== null
                ? ($entry['migrations'] ?? null)
                : (is_dir($dir = $path.'/database/migrations') ? $dir : null);

            if ($migrations !== null) {
                $this->loadMigrationsFrom($migrations);
            }

            $lang = $entry !== null
                ? ($entry['lang'] ?? null)
                : (is_dir($dir = $path.'/lang') ? $dir : null);

            if ($lang !== null) {
                $this->loadTranslationsFrom($lang, $id);
            }

            $views = $entry !== null
                ? ($entry['views'] ?? null)
                : (is_dir($dir = $path.'/resources/views') ? $dir : null);

            if ($views !== null) {
                $this->loadViewsFrom($views, $id);
            }

            if ($entry !== null) {
                foreach ($entry['routes'] ?? [] as $file) {
                    $this->loadRoutesFrom($file);
                }
            } else {
                foreach (static::ROUTE_FILES as $routes) {
                    if (is_file($file = $path.'/'.$routes)) {
                        $this->loadRoutesFrom($file);
                    }
                }
            }
        }
    }
}

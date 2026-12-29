<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Console\ConfirmableTrait;
use Heritage\Filesystem\Filesystem;
use Heritage\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

use function Ugarit\Prompts\text;

/**
 * Update the application name across environment files, package metadata,
 * configuration fallbacks, translation dictionaries, Blade templates, and
 * frontend entry points without modifying framework namespaces or dependencies.
 */
#[AsCommand(name: 'app:name')]
class AppNameCommand extends Command
{
    use ConfirmableTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:name
                    {name? : The new application name (English / default)}
                    {--name-ar= : The new Arabic application name (lang/ar/app.php)}
                    {--slug= : Optional slug override for cache, session, redis, and package names}
                    {--legal-name= : Optional English legal name override (lang/en/app.php)}
                    {--legal-name-ar= : Optional Arabic legal name override (lang/ar/app.php)}
                    {--no-sync-lang : Skip running lang:sync after updating translation files}
                    {--dry-run : Preview all planned changes without writing any files}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update the application name across all project branding files';

    /**
     * Whether any file was modified during this command run.
     *
     * @var bool
     */
    protected bool $hasChanges = false;

    /**
     * Create a new command instance.
     *
     * @param  Filesystem  $files
     */
    public function __construct(protected Filesystem $files)
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        // Confirm execution when running in production without --dry-run or --force.
        if (! $dryRun && ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        // Resolve the primary (English / default) application name from argument or prompt.
        $name = trim((string) ($this->argument('name') ?? ''));

        if ($name === '' && $this->input->isInteractive()) {
            $currentName = (string) ($this->ugarit['config']['app.name'] ?? '');
            $name = trim(text(
                label: 'What is the new application name (English / default)?',
                placeholder: 'Acme Platform',
                default: $currentName,
                required: 'An application name is required.',
            ));
        }

        if ($name === '') {
            $this->components->error('Please provide a new application name.');

            return self::FAILURE;
        }

        // Capture optional Arabic name interactively when invoked without explicit flags.
        $nameAr = $this->option('name-ar');

        if ($nameAr === null && $this->input->isInteractive() && $this->files->exists($this->ugarit->langPath('ar/app.php'))) {
            $inputAr = trim(text(
                label: 'What is the Arabic application name (leave blank to keep current)?',
                placeholder: 'منصة أكمي',
            ));
            $nameAr = $inputAr !== '' ? $inputAr : null;
        } else {
            $nameAr = $nameAr !== null && trim((string) $nameAr) !== '' ? trim((string) $nameAr) : null;
        }

        // Derive a safe slug for cache/redis/session prefixes and package names.
        $slugOption = trim((string) ($this->option('slug') ?? ''));
        $slug = $slugOption !== '' ? Str::slug($slugOption) : Str::slug($name);

        if ($slug === '') {
            $slug = 'app';
        }

        $legalName = $this->normalizeOptionalOption('legal-name');
        $legalNameAr = $this->normalizeOptionalOption('legal-name-ar');
        $oldAppName = trim((string) ($this->ugarit['config']['app.name'] ?? ''));

        if ($dryRun) {
            $this->components->warn('Dry run enabled — no files will be modified.');
        }

        $this->hasChanges = false;

        // 1. Update environment files (.env and .env.example).
        $this->updateEnvFile('.env', $name, $dryRun);
        $this->updateEnvFile('.env.example', $name, $dryRun);

        // 2. Update project metadata (composer.json and package.json).
        $this->updateComposerJson($oldAppName, $name, $slug, $dryRun);
        $this->updatePackageJson($slug, $dryRun);

        // 3. Update framework configuration fallbacks without altering namespaces.
        $this->updateConfigFiles($name, $slug, $dryRun);

        // 4. Update all occurrences inside every lang/{locale}/app.php file.
        $this->updateLangFiles($name, $nameAr, $slug, $legalName, $legalNameAr, $dryRun);

        // 5. Update Blade root template and frontend entry files.
        $this->updateBladeEntry($name, $dryRun);
        $this->updateJsEntries($name, $dryRun);

        // 6. Synchronize JSON translations and clear runtime caches on real runs.
        if (! $dryRun) {
            $this->runPostUpdateTasks();
        }

        if ($dryRun) {
            $this->components->info('Dry run complete. Re-run without --dry-run to apply these changes.');
        } else {
            $this->components->info("Application name updated to \"{$name}\".");

            if ($this->hasChanges) {
                $this->components->warn('Run your frontend build (e.g. "vp build" or "npm run build") to refresh VITE_APP_NAME and php_*.json translations.');
            }
        }

        return self::SUCCESS;
    }

    /**
     * Normalize an optional string CLI option to null when omitted or blank.
     *
     * @param  string  $key
     * @return string|null
     */
    protected function normalizeOptionalOption(string $key): ?string
    {
        $value = $this->option($key);

        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Update APP_NAME and linked variables in an environment file.
     *
     * @param  string  $relativePath
     * @param  string  $name
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateEnvFile(string $relativePath, string $name, bool $dryRun): void
    {
        $path = $this->ugarit->basePath($relativePath);

        if (! $this->files->exists($path)) {
            return;
        }

        $original = $this->files->get($path);
        $formattedValue = $this->formatEnvValue($name);

        // Replace APP_NAME when present, preserving trailing newline conventions.
        $updated = preg_replace('/^APP_NAME=.*$/m', 'APP_NAME='.$formattedValue, $original);

        if ($updated === null) {
            $this->components->twoColumnDetail($relativePath, '<fg=red>failed</>');

            return;
        }

        // Keep MAIL_FROM_NAME and VITE_APP_NAME bound to "${APP_NAME}" when present.
        $updated = preg_replace('/^MAIL_FROM_NAME=(?!["\']?\$\{APP_NAME\}["\']?$).*$/m', 'MAIL_FROM_NAME="${APP_NAME}"', $updated) ?? $updated;
        $updated = preg_replace('/^VITE_APP_NAME=(?!["\']?\$\{APP_NAME\}["\']?$).*$/m', 'VITE_APP_NAME="${APP_NAME}"', $updated) ?? $updated;

        $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
    }

    /**
     * Format an environment variable value, quoting it when it contains spaces or special characters.
     *
     * @param  string  $value
     * @return string
     */
    protected function formatEnvValue(string $value): string
    {
        if (preg_match('/[\s#"\'$=\\\\]/', $value) === 1) {
            $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);

            return '"'.$escaped.'"';
        }

        return $value;
    }

    /**
     * Update composer.json name (preserving vendor prefix) and description without touching dependencies.
     *
     * @param  string  $oldName
     * @param  string  $newName
     * @param  string  $slug
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateComposerJson(string $oldName, string $newName, string $slug, bool $dryRun): void
    {
        $relativePath = 'composer.json';
        $path = $this->ugarit->basePath($relativePath);

        if (! $this->files->exists($path)) {
            return;
        }

        $original = $this->files->get($path);
        $updated = $original;

        // Replace only the top-level "name" value while preserving its vendor prefix.
        $updated = preg_replace_callback(
            '/^(\s*"name"\s*:\s*")([^"\/]+\/)?([^"]+)(")/m',
            static function (array $matches) use ($slug): string {
                return $matches[1].$matches[2].$slug.$matches[4];
            },
            $updated,
            1
        ) ?? $updated;

        // Replace the previous app name inside the top-level "description" field when present,
        // while preserving references to the Ugarit framework itself (e.g. "Ugarit framework").
        if ($oldName !== '' && $oldName !== $newName) {
            $updated = preg_replace_callback(
                '/^(\s*"description"\s*:\s*")([^"]*)(")/m',
                static function (array $matches) use ($oldName, $newName): string {
                    $description = $matches[2];
                    $pattern = '/\b'.preg_quote($oldName, '/').'\b/i';

                    // Never replace "Ugarit" when it refers to the underlying framework, core, or ecosystem.
                    if (strcasecmp($oldName, 'Ugarit') === 0) {
                        $pattern = '/\b'.preg_quote($oldName, '/').'\b(?!\s+(?:framework|ecosystem|core)\b)/i';
                    }

                    $replaced = preg_replace($pattern, $newName, $description) ?? $description;

                    return $matches[1].$replaced.$matches[3];
                },
                $updated,
                1
            ) ?? $updated;
        }

        $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
    }

    /**
     * Update package.json name field when it exists.
     *
     * @param  string  $slug
     * @param  bool  $dryRun
     * @return void
     */
    protected function updatePackageJson(string $slug, bool $dryRun): void
    {
        $relativePath = 'package.json';
        $path = $this->ugarit->basePath($relativePath);

        if (! $this->files->exists($path)) {
            return;
        }

        $original = $this->files->get($path);
        $decoded = json_decode($original, true);

        if (! is_array($decoded) || ! array_key_exists('name', $decoded)) {
            $this->components->twoColumnDetail($relativePath, '<fg=gray>skipped (no name field)</>');

            return;
        }

        // Preserve any npm scope prefix (e.g., @org/app-name).
        $updated = preg_replace_callback(
            '/^(\s*"name"\s*:\s*")(@[^"\/]+\/)?([^"]+)(")/m',
            static function (array $matches) use ($slug): string {
                return $matches[1].$matches[2].$slug.$matches[4];
            },
            $original,
            1
        ) ?? $original;

        $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
    }

    /**
     * Update application name and slug fallbacks across standard config files.
     *
     * @param  string  $name
     * @param  string  $slug
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateConfigFiles(string $name, string $slug, bool $dryRun): void
    {
        $phpName = $this->escapeSingleQuotedPhp($name);
        $phpSlug = $this->escapeSingleQuotedPhp($slug);

        $targets = [
            'config/app.php' => [
                "/('name'\s*=>\s*env\(\s*'APP_NAME'\s*,\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2(\s*\))/" => "\${1}'{$phpName}'\${3}",
            ],
            'config/mail.php' => [
                "/('name'\s*=>\s*env\(\s*'MAIL_FROM_NAME'\s*,\s*env\(\s*'APP_NAME'\s*,\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2(\s*\)\s*\))/" => "\${1}'{$phpName}'\${3}",
            ],
            'config/logging.php' => [
                "/('username'\s*=>\s*env\(\s*'LOG_SLACK_USERNAME'\s*,\s*env\(\s*'APP_NAME'\s*,\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2(\s*\)\s*\))/" => "\${1}'{$phpName}'\${3}",
            ],
            'config/cache.php' => [
                "/(Str::slug\(\s*\(string\)\s*env\(\s*'APP_NAME'\s*,\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2(\s*\)\s*\))/" => "\${1}'{$phpSlug}'\${3}",
            ],
            'config/database.php' => [
                "/(Str::slug\(\s*\(string\)\s*env\(\s*'APP_NAME'\s*,\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2(\s*\)\s*\))/" => "\${1}'{$phpSlug}'\${3}",
            ],
            'config/session.php' => [
                "/(Str::slug\(\s*\(string\)\s*env\(\s*'APP_NAME'\s*,\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2(\s*\)\s*\))/" => "\${1}'{$phpSlug}'\${3}",
            ],
        ];

        foreach ($targets as $relativePath => $patterns) {
            $path = $this->ugarit->basePath($relativePath);

            if (! $this->files->exists($path)) {
                continue;
            }

            $original = $this->files->get($path);
            $updated = $original;

            foreach ($patterns as $pattern => $replacement) {
                $updated = preg_replace($pattern, $replacement, $updated) ?? $updated;
            }

            $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
        }
    }

    /**
     * Update all occurrences of the application name in every lang/{locale}/app.php file.
     *
     * @param  string  $name
     * @param  string|null  $nameAr
     * @param  string  $slug
     * @param  string|null  $legalName
     * @param  string|null  $legalNameAr
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateLangFiles(
        string $name,
        ?string $nameAr,
        string $slug,
        ?string $legalName,
        ?string $legalNameAr,
        bool $dryRun
    ): void {
        $langDir = $this->ugarit->langPath();

        if (! $this->files->isDirectory($langDir)) {
            return;
        }

        foreach ($this->files->directories($langDir) as $localeDir) {
            $locale = basename($localeDir);
            $relativePath = "lang/{$locale}/app.php";
            $path = "{$localeDir}/app.php";

            if (! $this->files->exists($path)) {
                continue;
            }

            $isArabic = $locale === 'ar' || str_starts_with($locale, 'ar_') || str_starts_with($locale, 'ar-');
            $targetName = $isArabic ? $nameAr : $name;

            if ($isArabic && $targetName === null && $legalNameAr === null) {
                $this->components->twoColumnDetail($relativePath, '<fg=gray>skipped (pass --name-ar)</>');

                continue;
            }

            $data = require $path;

            if (! is_array($data)) {
                continue;
            }

            $oldName = isset($data['name']) && is_string($data['name']) ? trim($data['name']) : '';
            $original = $this->files->get($path);
            $updated = $original;

            // Replace every occurrence of the old localized app name inside single- or double-quoted entries.
            $updated = preg_replace_callback(
                "/^(\s*'([^']+)'\s*=>\s*)(')((?:\\\\.|[^'\\\\])*)(')(,?)/m",
                function (array $matches) use ($oldName, $targetName, $isArabic, $legalName, $legalNameAr): string {
                    $prefix = $matches[1];
                    $key = $matches[2];
                    $value = stripcslashes($matches[4]);
                    $comma = $matches[6];

                    if ($key === 'name' && $targetName !== null) {
                        $newValue = $targetName;
                    } elseif ($key === 'legal_name' && $isArabic && $legalNameAr !== null) {
                        $newValue = $legalNameAr;
                    } elseif ($key === 'legal_name' && ! $isArabic && $legalName !== null) {
                        $newValue = $legalName;
                    } elseif ($targetName !== null && $oldName !== '' && $oldName !== $targetName) {
                        $newValue = $isArabic
                            ? str_replace($oldName, $targetName, $value)
                            : str_ireplace($oldName, $targetName, $value);
                    } else {
                        return $matches[0];
                    }

                    return $prefix."'".$this->escapeSingleQuotedPhp($newValue)."'".$comma;
                },
                $updated
            ) ?? $updated;

            // Note: Keep explicit slug override untouched inside lang files unless it contains the old name.
            if (! $isArabic && $slug !== '' && $this->option('slug') !== null) {
                $phpSlug = $this->escapeSingleQuotedPhp($slug);
                $updated = preg_replace(
                    "/^(\s*'slug'\s*=>\s*)'(?:\\\\.|[^'\\\\])*'/m",
                    "\${1}'{$phpSlug}'",
                    $updated
                ) ?? $updated;
            }

            $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
        }

        // Also update flat JSON translation files (e.g. lang/en.json, lang/ar.json) used by React/Vue starter kits.
        $this->updateJsonLangFiles($langDir, $name, $nameAr, $slug, $legalName, $legalNameAr, $dryRun);
    }

    /**
     * Update application branding keys (`app.*`) inside flat lang/{locale}.json translation files.
     *
     * @param  string  $langDir
     * @param  string  $name
     * @param  string|null  $nameAr
     * @param  string  $slug
     * @param  string|null  $legalName
     * @param  string|null  $legalNameAr
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateJsonLangFiles(
        string $langDir,
        string $name,
        ?string $nameAr,
        string $slug,
        ?string $legalName,
        ?string $legalNameAr,
        bool $dryRun
    ): void {
        foreach ($this->files->files($langDir) as $file) {
            if (strtolower($file->getExtension()) !== 'json') {
                continue;
            }

            $locale = $file->getBasename('.json');
            $relativePath = "lang/{$locale}.json";
            $path = $file->getPathname();

            $isArabic = $locale === 'ar' || str_starts_with($locale, 'ar_') || str_starts_with($locale, 'ar-');
            $targetName = $isArabic ? $nameAr : $name;

            if ($isArabic && $targetName === null && $legalNameAr === null) {
                $this->components->twoColumnDetail($relativePath, '<fg=gray>skipped (pass --name-ar)</>');

                continue;
            }

            $original = $this->files->get($path);
            $decoded = json_decode($original, true);

            if (! is_array($decoded)) {
                continue;
            }

            $oldName = isset($decoded['app.name']) && is_string($decoded['app.name']) ? trim($decoded['app.name']) : '';
            $changed = false;

            // Update only `app.*` branding keys so framework/starter-kit documentation strings stay intact.
            foreach ($decoded as $key => $value) {
                if (! is_string($key) || ! is_string($value) || ! str_starts_with($key, 'app.')) {
                    continue;
                }

                $newValue = $value;

                if ($key === 'app.name' && $targetName !== null) {
                    $newValue = $targetName;
                } elseif ($key === 'app.legal_name' && $isArabic && $legalNameAr !== null) {
                    $newValue = $legalNameAr;
                } elseif ($key === 'app.legal_name' && ! $isArabic && $legalName !== null) {
                    $newValue = $legalName;
                } elseif ($key === 'app.slug' && ! $isArabic && $slug !== '' && $this->option('slug') !== null) {
                    $newValue = $slug;
                } elseif ($targetName !== null && $oldName !== '' && $oldName !== $targetName) {
                    if ($isArabic) {
                        $newValue = str_replace($oldName, $targetName, $value);
                    } else {
                        $pattern = strcasecmp($oldName, 'Ugarit') === 0
                            ? '/\b'.preg_quote($oldName, '/').'\b(?!\s+(?:framework|ecosystem|core|starter\s+kit)\b)/i'
                            : '/\b'.preg_quote($oldName, '/').'\b/i';
                        $newValue = preg_replace($pattern, $targetName, $value) ?? $value;
                    }
                }

                if ($newValue !== $value) {
                    $decoded[$key] = $newValue;
                    $changed = true;
                }
            }

            if (! $changed) {
                $this->components->twoColumnDetail($relativePath, '<fg=gray>unchanged</>');

                continue;
            }

            $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if ($encoded === false) {
                continue;
            }

            $updated = $encoded."\n";
            $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
        }
    }

    /**
     * Update the fallback application name inside resources/views/app.blade.php.
     *
     * @param  string  $name
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateBladeEntry(string $name, bool $dryRun): void
    {
        $relativePath = 'resources/views/app.blade.php';
        $path = $this->ugarit->basePath($relativePath);

        if (! $this->files->exists($path)) {
            return;
        }

        $original = $this->files->get($path);
        $phpName = $this->escapeSingleQuotedPhp($name);

        $updated = preg_replace(
            "/(config\(\s*'app\.name'\s*,\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2(\s*\))/",
            "\${1}'{$phpName}'\${3}",
            $original
        ) ?? $original;

        $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
    }

    /**
     * Update VITE_APP_NAME fallbacks inside frontend entry files.
     *
     * @param  string  $name
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateJsEntries(string $name, bool $dryRun): void
    {
        $jsName = $this->escapeSingleQuotedPhp($name);
        $candidates = [
            'resources/js/app.ts',
            'resources/js/app.tsx',
            'lang/app.ts',
        ];

        foreach ($candidates as $relativePath) {
            $path = $this->ugarit->basePath($relativePath);

            if (! $this->files->exists($path)) {
                continue;
            }

            $original = $this->files->get($path);
            $updated = preg_replace(
                "/(import\.meta\.env\.VITE_APP_NAME\s*\|\|\s*)(['\"])(?:\\\\.|(?!\\2).)*\\2/",
                "\${1}'{$jsName}'",
                $original
            ) ?? $original;

            $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
        }
    }

    /**
     * Synchronize JSON translations and clear config/view caches after updating files.
     *
     * @return void
     */
    protected function runPostUpdateTasks(): void
    {
        $commands = $this->getApplication()?->all() ?? [];

        if (! $this->option('no-sync-lang') && isset($commands['lang:sync'])) {
            $this->callSilent('lang:sync');
            $this->components->twoColumnDetail('lang:sync', '<fg=green>synced</>');
        }

        if (isset($commands['config:clear'])) {
            $this->callSilent('config:clear');
            $this->components->twoColumnDetail('config:clear', '<fg=green>cleared</>');
        }

        if (isset($commands['view:clear'])) {
            $this->callSilent('view:clear');
            $this->components->twoColumnDetail('view:clear', '<fg=green>cleared</>');
        }
    }

    /**
     * Write updated contents to disk (or report planned change in dry-run mode).
     *
     * @param  string  $relativePath
     * @param  string  $absolutePath
     * @param  string  $original
     * @param  string  $updated
     * @param  bool  $dryRun
     * @return void
     */
    protected function writeIfChanged(
        string $relativePath,
        string $absolutePath,
        string $original,
        string $updated,
        bool $dryRun
    ): void {
        if ($original === $updated) {
            $this->components->twoColumnDetail($relativePath, '<fg=gray>unchanged</>');

            return;
        }

        $this->hasChanges = true;

        if ($dryRun) {
            $this->components->twoColumnDetail($relativePath, '<fg=yellow>would update</>');

            return;
        }

        $this->files->put($absolutePath, $updated);
        $this->components->twoColumnDetail($relativePath, '<fg=green>updated</>');
    }

    /**
     * Escape a string for safe embedding inside single-quoted PHP or JS literals.
     *
     * @param  string  $value
     * @return string
     */
    protected function escapeSingleQuotedPhp(string $value): string
    {
        return str_replace(['\\', "'"], ['\\\\', "\\'"], $value);
    }
}

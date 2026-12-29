<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Console\ConfirmableTrait;
use Symfony\Component\Console\Attribute\AsCommand;

use function Ugarit\Prompts\text;

/**
 * Orchestrate complete application rebranding by delegating name updates to
 * `app:name` and logo/icon updates to `app:image`.
 */
#[AsCommand(name: 'app:brand')]
class AppBrandCommand extends Command
{
    use ConfirmableTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:brand
                    {--name= : The new application name (English / default)}
                    {--name-ar= : The new Arabic application name (lang/ar/app.php)}
                    {--slug= : Optional slug override for cache, session, redis, and package names}
                    {--legal-name= : Optional English legal name override (lang/en/app.php)}
                    {--legal-name-ar= : Optional Arabic legal name override (lang/ar/app.php)}
                    {--logo= : Path to the new logo file (.svg, .png, .webp, .jpg, .jpeg)}
                    {--favicon= : Optional path to a custom favicon.ico file}
                    {--apple-icon= : Optional path to a custom apple-touch-icon.png file}
                    {--monochrome : Replace SVG fills and strokes with currentColor for theme compatibility}
                    {--primary= : Primary brand accent hex color (e.g. #0F62FE)}
                    {--primary-hover= : Optional override for primary hover hex color}
                    {--primary-pressed= : Optional override for primary pressed hex color}
                    {--secondary= : Optional override for secondary button hex color}
                    {--accent= : Optional override for light mode soft accent wash hex color}
                    {--accent-foreground= : Optional override for accent text hex color}
                    {--background= : Optional override for light mode canvas background hex color}
                    {--foreground= : Optional override for light mode primary text hex color}
                    {--no-sync-lang : Skip running lang:sync after updating translation files}
                    {--dry-run : Preview all planned changes without writing any files}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update the application name, logo, and icons in a single workflow';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');

        if (! $dryRun && ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $name = $this->normalizeOption('name');
        $nameAr = $this->normalizeOption('name-ar');
        $slug = $this->normalizeOption('slug');
        $legalName = $this->normalizeOption('legal-name');
        $legalNameAr = $this->normalizeOption('legal-name-ar');
        $logo = $this->normalizeOption('logo');
        $favicon = $this->normalizeOption('favicon');
        $appleIcon = $this->normalizeOption('apple-icon');
        $primary = $this->normalizeOption('primary');

        $hasAnyOption = $name !== null
            || $nameAr !== null
            || $slug !== null
            || $legalName !== null
            || $legalNameAr !== null
            || $logo !== null
            || $favicon !== null
            || $appleIcon !== null
            || $primary !== null;

        // Collect brand details interactively when the command is invoked without options.
        if (! $hasAnyOption && $this->input->isInteractive()) {
            $name = $this->promptOptional('New application name (English, leave blank to skip):', 'Acme Platform');
            $nameAr = $this->promptOptional('New application name (Arabic, leave blank to skip):', 'منصة أكمي');
            $logo = $this->promptOptional('Path to new logo file (leave blank to skip):', 'assets/logo.svg');
            $primary = $this->promptOptional('Primary brand accent hex color (leave blank to skip):', '#0F62FE');
        }

        $shouldUpdateName = $name !== null;
        $shouldUpdateImage = $logo !== null || $favicon !== null || $appleIcon !== null;
        $shouldUpdateColors = $primary !== null;

        if (! $shouldUpdateName && ! $shouldUpdateImage && ! $shouldUpdateColors) {
            $this->components->error('Nothing to update. Provide --name, --logo (or --favicon / --apple-icon), and/or --primary.');

            return self::FAILURE;
        }

        // 1. Update the application name via app:name.
        if ($shouldUpdateName) {
            $this->components->info('Updating application name...');

            $nameArgs = array_filter([
                'name' => $name,
                '--name-ar' => $nameAr,
                '--slug' => $slug,
                '--legal-name' => $legalName,
                '--legal-name-ar' => $legalNameAr,
                '--no-sync-lang' => (bool) $this->option('no-sync-lang'),
                '--dry-run' => $dryRun,
                '--force' => $force,
            ], static fn (mixed $value): bool => $value !== null && $value !== false);

            $exitCode = $this->call('app:name', $nameArgs);

            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }
        }

        // 2. Update the application logo and browser icons via app:image.
        if ($shouldUpdateImage) {
            $this->components->info('Updating application logo and icons...');

            $imageArgs = array_filter([
                'logo' => $logo,
                '--favicon' => $favicon,
                '--apple-icon' => $appleIcon,
                '--monochrome' => (bool) $this->option('monochrome'),
                '--dry-run' => $dryRun,
                '--force' => $force,
            ], static fn (mixed $value): bool => $value !== null && $value !== false);

            $exitCode = $this->call('app:image', $imageArgs);

            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
            }
        }

        // 3. Update brand color tokens across light/dark CSS foundations via app:colors.
        if ($shouldUpdateColors) {
            $this->components->info('Updating application color tokens...');

            $colorArgs = array_filter([
                '--primary' => $primary,
                '--primary-hover' => $this->normalizeOption('primary-hover'),
                '--primary-pressed' => $this->normalizeOption('primary-pressed'),
                '--secondary' => $this->normalizeOption('secondary'),
                '--accent' => $this->normalizeOption('accent'),
                '--accent-foreground' => $this->normalizeOption('accent-foreground'),
                '--background' => $this->normalizeOption('background'),
                '--foreground' => $this->normalizeOption('foreground'),
                '--dry-run' => $dryRun,
                '--force' => $force,
            ], static fn (mixed $value): bool => $value !== null && $value !== false);

            $exitCode = $this->call('app:colors', $colorArgs);

            if ($exitCode !== self::SUCCESS) {
                return $exitCode;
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
    protected function normalizeOption(string $key): ?string
    {
        $value = $this->option($key);

        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Prompt the user for an optional text value, returning null when left empty.
     *
     * @param  string  $label
     * @param  string  $placeholder
     * @return string|null
     */
    protected function promptOptional(string $label, string $placeholder): ?string
    {
        $value = trim(text(label: $label, placeholder: $placeholder));

        return $value !== '' ? $value : null;
    }
}

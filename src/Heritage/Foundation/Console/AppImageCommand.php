<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Console\ConfirmableTrait;
use Heritage\Filesystem\Filesystem;
use Symfony\Component\Console\Attribute\AsCommand;

use function Ugarit\Prompts\text;

/**
 * Update the application logo, browser favicons, touch icons, and frontend
 * brand icon components (Vue and React) from a source SVG or raster image.
 */
#[AsCommand(name: 'app:image')]
class AppImageCommand extends Command
{
    use ConfirmableTrait;

    /**
     * Supported logo file extensions.
     *
     * @var array<int, string>
     */
    protected array $allowedLogoExtensions = ['svg', 'png', 'webp', 'jpg', 'jpeg'];

    /**
     * Supported favicon.ico source extensions.
     *
     * @var array<int, string>
     */
    protected array $allowedFaviconExtensions = ['ico', 'png'];

    /**
     * Supported apple-touch-icon source extensions.
     *
     * @var array<int, string>
     */
    protected array $allowedAppleIconExtensions = ['png'];

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:image
                    {logo? : Path to the new logo file (.svg, .png, .webp, .jpg, .jpeg)}
                    {--favicon= : Optional path to a custom favicon.ico file}
                    {--apple-icon= : Optional path to a custom apple-touch-icon.png file}
                    {--monochrome : Replace SVG fills and strokes with currentColor for theme compatibility}
                    {--dry-run : Preview all planned changes without writing any files}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update the application logo, favicons, and frontend icon components';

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

        if (! $dryRun && ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $logoInput = trim((string) ($this->argument('logo') ?? ''));
        $faviconInput = trim((string) ($this->option('favicon') ?? ''));
        $appleIconInput = trim((string) ($this->option('apple-icon') ?? ''));

        // Prompt interactively only when no image options were supplied at all.
        if ($logoInput === '' && $faviconInput === '' && $appleIconInput === '' && $this->input->isInteractive()) {
            $logoInput = trim(text(
                label: 'Path to the new logo file (.svg, .png, .webp, .jpg):',
                placeholder: 'assets/logo.svg',
                required: 'Please provide a logo path or use --favicon / --apple-icon.',
            ));
        }

        if ($logoInput === '' && $faviconInput === '' && $appleIconInput === '') {
            $this->components->error('Please provide a logo path or specify --favicon / --apple-icon.');

            return self::FAILURE;
        }

        $logoPath = $logoInput !== '' ? $this->resolveSourcePath($logoInput, $this->allowedLogoExtensions, 'logo') : null;

        if ($logoInput !== '' && $logoPath === null) {
            return self::FAILURE;
        }

        $faviconPath = $faviconInput !== '' ? $this->resolveSourcePath($faviconInput, $this->allowedFaviconExtensions, 'favicon') : null;

        if ($faviconInput !== '' && $faviconPath === null) {
            return self::FAILURE;
        }

        $appleIconPath = $appleIconInput !== '' ? $this->resolveSourcePath($appleIconInput, $this->allowedAppleIconExtensions, 'apple-icon') : null;

        if ($appleIconInput !== '' && $appleIconPath === null) {
            return self::FAILURE;
        }

        if ($dryRun) {
            $this->components->warn('Dry run enabled — no files will be modified.');
        }

        $this->hasChanges = false;
        $monochrome = (bool) $this->option('monochrome');

        // 1. Apply the primary logo (SVG or raster) to public/ and detected frontend components.
        if ($logoPath !== null) {
            $extension = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));

            if ($extension === 'svg') {
                $this->applySvgLogo($logoPath, $monochrome, $dryRun);
            } else {
                $this->applyRasterLogo($logoPath, $extension, $dryRun);
            }
        }

        // 2. Apply explicit or Imagick-generated favicon.ico and apple-touch-icon.png.
        $this->applyBrowserIcons($logoPath, $faviconPath, $appleIconPath, $dryRun);

        if ($dryRun) {
            $this->components->info('Dry run complete. Re-run without --dry-run to apply these changes.');
        } else {
            $this->components->info('Application logo and icons updated successfully.');

            if ($this->hasChanges) {
                $this->components->warn('Run your frontend build (e.g. "vp build" or "npm run build") to refresh bundled icon components.');
            }
        }

        return self::SUCCESS;
    }

    /**
     * Resolve and validate a source image path relative to cwd or basePath.
     *
     * @param  string  $input
     * @param  array<int, string>  $allowedExtensions
     * @param  string  $label
     * @return string|null
     */
    protected function resolveSourcePath(string $input, array $allowedExtensions, string $label): ?string
    {
        $resolved = $this->files->exists($input) ? $input : $this->ugarit->basePath($input);

        if (! $this->files->exists($resolved) || ! $this->files->isFile($resolved)) {
            $this->components->error("The {$label} file was not found: {$input}");

            return null;
        }

        $extension = strtolower(pathinfo($resolved, PATHINFO_EXTENSION));

        if (! in_array($extension, $allowedExtensions, true)) {
            $allowed = implode(', ', $allowedExtensions);
            $this->components->error("Unsupported {$label} format \".{$extension}\". Allowed: {$allowed}.");

            return null;
        }

        return $resolved;
    }

    /**
     * Sanitize and apply an SVG logo to public/favicon.svg and all detected icon components.
     *
     * @param  string  $sourcePath
     * @param  bool  $monochrome
     * @param  bool  $dryRun
     * @return void
     */
    protected function applySvgLogo(string $sourcePath, bool $monochrome, bool $dryRun): void
    {
        $rawSvg = $this->files->get($sourcePath);
        $cleanSvg = $this->sanitizeSvg($rawSvg, $monochrome);

        if ($cleanSvg === null) {
            $this->components->error('The provided SVG file does not contain a valid <svg> element.');

            return;
        }

        // Write browser SVG favicon directly.
        $this->writeTextFile('public/favicon.svg', $this->ugarit->publicPath('favicon.svg'), $cleanSvg, $dryRun);

        // Update all detected Vue logo components.
        foreach (['resources/js/components/shared/brand/LogoIcon.vue', 'resources/js/components/AppLogoIcon.vue'] as $relativePath) {
            $path = $this->ugarit->basePath($relativePath);

            if (! $this->files->exists($path)) {
                continue;
            }

            $vueComponent = $this->buildVueSvgComponent($cleanSvg);
            $this->writeTextFile($relativePath, $path, $vueComponent, $dryRun);
        }

        // Update React logo component when present (react-starter-kit).
        $reactRelative = 'resources/js/components/app-logo-icon.tsx';
        $reactPath = $this->ugarit->basePath($reactRelative);

        if ($this->files->exists($reactPath)) {
            $reactComponent = $this->buildReactSvgComponent($cleanSvg);
            $this->writeTextFile($reactRelative, $reactPath, $reactComponent, $dryRun);
        }
    }

    /**
     * Copy a raster logo into public/assets/images/logo.<ext> and update detected icon components.
     *
     * @param  string  $sourcePath
     * @param  string  $extension
     * @param  bool  $dryRun
     * @return void
     */
    protected function applyRasterLogo(string $sourcePath, string $extension, bool $dryRun): void
    {
        $relativeAsset = "public/assets/images/logo.{$extension}";
        $publicUrl = "/assets/images/logo.{$extension}";
        $destination = $this->ugarit->basePath($relativeAsset);

        $this->copyBinaryFile($relativeAsset, $sourcePath, $destination, $dryRun);

        foreach (['resources/js/components/shared/brand/LogoIcon.vue', 'resources/js/components/AppLogoIcon.vue'] as $relativePath) {
            $path = $this->ugarit->basePath($relativePath);

            if (! $this->files->exists($path)) {
                continue;
            }

            $this->writeTextFile($relativePath, $path, $this->buildVueImgComponent($publicUrl), $dryRun);
        }

        $reactRelative = 'resources/js/components/app-logo-icon.tsx';
        $reactPath = $this->ugarit->basePath($reactRelative);

        if ($this->files->exists($reactPath)) {
            $this->writeTextFile($reactRelative, $reactPath, $this->buildReactImgComponent($publicUrl), $dryRun);
        }
    }

    /**
     * Copy explicit favicon.ico / apple-touch-icon.png files or generate them via Imagick when available.
     *
     * @param  string|null  $logoPath
     * @param  string|null  $faviconPath
     * @param  string|null  $appleIconPath
     * @param  bool  $dryRun
     * @return void
     */
    protected function applyBrowserIcons(?string $logoPath, ?string $faviconPath, ?string $appleIconPath, bool $dryRun): void
    {
        $faviconDest = $this->ugarit->publicPath('favicon.ico');
        $appleDest = $this->ugarit->publicPath('apple-touch-icon.png');

        if ($faviconPath !== null) {
            $this->copyBinaryFile('public/favicon.ico', $faviconPath, $faviconDest, $dryRun);
        }

        if ($appleIconPath !== null) {
            $this->copyBinaryFile('public/apple-touch-icon.png', $appleIconPath, $appleDest, $dryRun);
        }

        // Stop here when no logo was given or both binary icons were explicitly supplied.
        if ($logoPath === null || ($faviconPath !== null && $appleIconPath !== null)) {
            return;
        }

        if (! extension_loaded('imagick')) {
            $missing = [];

            if ($faviconPath === null) {
                $missing[] = 'public/favicon.ico (--favicon)';
            }

            if ($appleIconPath === null) {
                $missing[] = 'public/apple-touch-icon.png (--apple-icon)';
            }

            $this->components->warn('Imagick is not installed; skipping automatic generation of: '.implode(', ', $missing).'.');

            return;
        }

        if ($faviconPath === null) {
            $this->generateRasterIcon('public/favicon.ico', $logoPath, $faviconDest, 32, 'ico', $dryRun);
        }

        if ($appleIconPath === null) {
            $this->generateRasterIcon('public/apple-touch-icon.png', $logoPath, $appleDest, 180, 'png', $dryRun);
        }
    }

    /**
     * Generate a resized favicon.ico or apple-touch-icon.png using Imagick.
     *
     * @param  string  $relativePath
     * @param  string  $sourcePath
     * @param  string  $destination
     * @param  int  $size
     * @param  string  $format
     * @param  bool  $dryRun
     * @return void
     */
    protected function generateRasterIcon(
        string $relativePath,
        string $sourcePath,
        string $destination,
        int $size,
        string $format,
        bool $dryRun
    ): void {
        $this->hasChanges = true;

        if ($dryRun) {
            $this->components->twoColumnDetail($relativePath, "<fg=yellow>would generate ({$size}x{$size})</>");

            return;
        }

        try {
            $imagick = new \Imagick();
            $imagick->setBackgroundColor(new \ImagickPixel('transparent'));
            $imagick->readImage($sourcePath);
            $imagick->setImageFormat($format);
            $imagick->thumbnailImage($size, $size, true, true);
            $this->files->ensureDirectoryExists(dirname($destination));
            $imagick->writeImage($destination);
            $imagick->clear();
            $imagick->destroy();

            $this->components->twoColumnDetail($relativePath, "<fg=green>generated ({$size}x{$size})</>");
        } catch (\Throwable $e) {
            $this->components->warn("Could not generate {$relativePath}: {$e->getMessage()}");
        }
    }

    /**
     * Sanitize an SVG string by removing XML headers, scripts, inline event handlers,
     * and optionally normalizing colors to currentColor.
     *
     * @param  string  $rawSvg
     * @param  bool  $monochrome
     * @return string|null
     */
    protected function sanitizeSvg(string $rawSvg, bool $monochrome): ?string
    {
        // Remove XML declarations and DOCTYPE headers.
        $svg = preg_replace('/<\?xml[^>]*\?>/i', '', $rawSvg) ?? $rawSvg;
        $svg = preg_replace('/<!DOCTYPE[^>]*>/i', '', $svg) ?? $svg;

        // Strip <script> elements and inline event handler attributes.
        $svg = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $svg) ?? $svg;
        $svg = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $svg) ?? $svg;
        $svg = trim($svg);

        if (preg_match('/<svg\b[^>]*>.*<\/svg>/is', $svg, $matches) !== 1) {
            return null;
        }

        $svg = $matches[0];

        if ($monochrome) {
            $svg = preg_replace_callback(
                '/\b(fill|stroke)\s*=\s*(["\'])(.*?)\2/i',
                static function (array $m): string {
                    $attr = $m[1];
                    $quote = $m[2];
                    $val = strtolower(trim($m[3]));

                    if ($val === 'none' || $val === 'transparent' || $val === 'currentcolor' || str_starts_with($val, 'url(')) {
                        return $m[0];
                    }

                    return "{$attr}={$quote}currentColor{$quote}";
                },
                $svg
            ) ?? $svg;
        }

        return $svg;
    }

    /**
     * Build a Vue single-file component wrapping an inline SVG logo.
     *
     * @param  string  $svg
     * @return string
     */
    protected function buildVueSvgComponent(string $svg): string
    {
        $injected = preg_replace(
            '/<svg\b([^>]*)>/i',
            '<svg$1 :class="className" v-bind="$attrs" aria-hidden="true">',
            $svg,
            1
        ) ?? $svg;

        // Remove duplicate aria-hidden or class attributes left over on the root <svg> tag.
        $indented = implode("\n", array_map(static fn (string $line): string => '    '.$line, explode("\n", $injected)));

        return <<<VUE
<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
{$indented}
</template>

VUE;
    }

    /**
     * Build a React TSX component wrapping an inline SVG logo.
     *
     * @param  string  $svg
     * @return string
     */
    protected function buildReactSvgComponent(string $svg): string
    {
        $jsxSvg = $this->convertSvgAttributesToJsx($svg);
        $injected = preg_replace('/<svg\b([^>]*)>/i', '<svg {...props}$1>', $jsxSvg, 1) ?? $jsxSvg;
        $indented = implode("\n", array_map(static fn (string $line): string => '        '.$line, explode("\n", $injected)));

        return <<<TSX
import type { SVGAttributes } from 'react';

export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
{$indented}
    );
}

TSX;
    }

    /**
     * Convert kebab-case SVG attributes to React JSX camelCase attributes.
     *
     * @param  string  $svg
     * @return string
     */
    protected function convertSvgAttributesToJsx(string $svg): string
    {
        $map = [
            'class=' => 'className=',
            'fill-rule=' => 'fillRule=',
            'clip-rule=' => 'clipRule=',
            'fill-opacity=' => 'fillOpacity=',
            'stroke-width=' => 'strokeWidth=',
            'stroke-linecap=' => 'strokeLinecap=',
            'stroke-linejoin=' => 'strokeLinejoin=',
            'stroke-miterlimit=' => 'strokeMiterlimit=',
            'stroke-dasharray=' => 'strokeDasharray=',
            'stroke-dashoffset=' => 'strokeDashoffset=',
            'stroke-opacity=' => 'strokeOpacity=',
            'stop-color=' => 'stopColor=',
            'stop-opacity=' => 'stopOpacity=',
            'xmlns:xlink=' => 'xmlnsXlink=',
            'xlink:href=' => 'xlinkHref=',
        ];

        return str_ireplace(array_keys($map), array_values($map), $svg);
    }

    /**
     * Build a Vue single-file component rendering a raster logo image.
     *
     * @param  string  $publicUrl
     * @return string
     */
    protected function buildVueImgComponent(string $publicUrl): string
    {
        return <<<VUE
<script setup lang="ts">
import type { HTMLAttributes } from 'vue';

defineOptions({
    inheritAttrs: false,
});

type Props = {
    className?: HTMLAttributes['class'];
};

defineProps<Props>();
</script>

<template>
    <img
        src="{$publicUrl}"
        alt=""
        :class="['object-contain', className]"
        v-bind="\$attrs"
        aria-hidden="true"
    />
</template>

VUE;
    }

    /**
     * Build a React TSX component rendering a raster logo image.
     *
     * @param  string  $publicUrl
     * @return string
     */
    protected function buildReactImgComponent(string $publicUrl): string
    {
        return <<<TSX
import type { ImgHTMLAttributes } from 'react';

export default function AppLogoIcon({ className, ...props }: ImgHTMLAttributes<HTMLImageElement>) {
    return (
        <img
            src="{$publicUrl}"
            alt=""
            className={['object-contain', className].filter(Boolean).join(' ')}
            aria-hidden="true"
            {...props}
        />
    );
}

TSX;
    }

    /**
     * Write a text file or report its planned update during dry runs.
     *
     * @param  string  $relativePath
     * @param  string  $absolutePath
     * @param  string  $content
     * @param  bool  $dryRun
     * @return void
     */
    protected function writeTextFile(string $relativePath, string $absolutePath, string $content, bool $dryRun): void
    {
        if ($this->files->exists($absolutePath) && $this->files->get($absolutePath) === $content) {
            $this->components->twoColumnDetail($relativePath, '<fg=gray>unchanged</>');

            return;
        }

        $this->hasChanges = true;

        if ($dryRun) {
            $this->components->twoColumnDetail($relativePath, '<fg=yellow>would update</>');

            return;
        }

        $this->files->ensureDirectoryExists(dirname($absolutePath));
        $this->files->put($absolutePath, $content);
        $this->components->twoColumnDetail($relativePath, '<fg=green>updated</>');
    }

    /**
     * Copy a binary asset file or report its planned copy during dry runs.
     *
     * @param  string  $relativePath
     * @param  string  $sourcePath
     * @param  string  $destination
     * @param  bool  $dryRun
     * @return void
     */
    protected function copyBinaryFile(string $relativePath, string $sourcePath, string $destination, bool $dryRun): void
    {
        $this->hasChanges = true;

        if ($dryRun) {
            $this->components->twoColumnDetail($relativePath, '<fg=yellow>would copy</>');

            return;
        }

        $this->files->ensureDirectoryExists(dirname($destination));
        $this->files->copy($sourcePath, $destination);
        $this->components->twoColumnDetail($relativePath, '<fg=green>updated</>');
    }
}

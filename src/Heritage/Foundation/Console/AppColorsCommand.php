<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Console\ConfirmableTrait;
use Heritage\Filesystem\Filesystem;
use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;

use function Ugarit\Prompts\text;

/**
 * Update the project's semantic brand color tokens in both light and dark CSS
 * foundation layers (`resources/css/semantic/foundation/light.css` and `dark.css`)
 * as well as the Inertia progress bar color in `resources/js/app.tsx` / `app.ts`.
 *
 * Strictly preserves the Ugarit 70-20-10 color distribution law by deriving
 * interactive hover, pressed, and soft wash/accent shades mathematically from
 * the supplied primary hex color using HSL adjustments.
 */
#[AsCommand(name: 'app:colors')]
class AppColorsCommand extends Command
{
    use ConfirmableTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:colors
                    {--primary= : Primary brand accent hex color (e.g. #0F62FE)}
                    {--primary-hover= : Optional override for primary hover hex color}
                    {--primary-pressed= : Optional override for primary pressed hex color}
                    {--secondary= : Optional override for secondary button hex color}
                    {--accent= : Optional override for light mode soft accent wash hex color}
                    {--accent-foreground= : Optional override for accent text hex color}
                    {--background= : Optional override for light mode canvas background hex color}
                    {--foreground= : Optional override for light mode primary text hex color}
                    {--dry-run : Preview all planned CSS token changes without writing any files}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Update project brand color tokens across light/dark CSS foundations and Inertia progress bar';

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

        $primaryInput = $this->normalizeOption('primary');

        if ($primaryInput === null && $this->input->isInteractive()) {
            $primaryInput = $this->normalizeString(text(
                label: 'Primary brand accent hex color (e.g. #0F62FE):',
                placeholder: '#14A800',
                required: 'A primary hex color is required.',
            ));
        }

        if ($primaryInput === null) {
            $this->components->error('Please provide a primary brand hex color using --primary=#RRGGBB.');

            return self::FAILURE;
        }

        try {
            $palette = $this->buildPalette($primaryInput, [
                'primary_hover' => $this->normalizeOption('primary-hover'),
                'primary_pressed' => $this->normalizeOption('primary-pressed'),
                'secondary' => $this->normalizeOption('secondary'),
                'accent' => $this->normalizeOption('accent'),
                'accent_foreground' => $this->normalizeOption('accent-foreground'),
                'background' => $this->normalizeOption('background'),
                'foreground' => $this->normalizeOption('foreground'),
            ]);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->components->warn('Dry run enabled — no files will be modified.');
        }

        $this->hasChanges = false;

        // 1. Update light theme semantic foundation tokens.
        $this->updateCssFoundation(
            'resources/css/semantic/foundation/light.css',
            $this->buildLightTokenMap($palette),
            $dryRun
        );

        // 2. Update dark theme semantic foundation tokens.
        $this->updateCssFoundation(
            'resources/css/semantic/foundation/dark.css',
            $this->buildDarkTokenMap($palette),
            $dryRun
        );

        // 3. Synchronize Inertia progress bar color with primary accent.
        $this->updateInertiaProgressColor($palette['primary'], $dryRun);

        if ($dryRun) {
            $this->components->info('Dry run complete. Re-run without --dry-run to apply these color tokens.');
        } else {
            $this->components->info("Brand color tokens updated for primary {$palette['primary']}.");

            if ($this->hasChanges) {
                $this->components->warn('Run your frontend build (e.g. "vp build" or "npm run build") to apply updated CSS tokens.');
            }
        }

        return self::SUCCESS;
    }

    /**
     * Validate input hex colors and derive a harmonious light/dark token palette.
     *
     * @param  string  $primaryHex
     * @param  array<string, string|null>  $overrides
     * @return array{
     *     primary: string,
     *     primary_rgb: array{0: int, 1: int, 2: int},
     *     light_hover: string,
     *     light_pressed: string,
     *     light_accent: string,
     *     light_accent_foreground: string,
     *     dark_hover: string,
     *     dark_pressed: string,
     *     dark_accent: string,
     *     dark_accent_foreground: string,
     *     secondary: string|null,
     *     background: string|null,
     *     foreground: string|null
     * }
     *
     * @throws InvalidArgumentException When any provided hex value is malformed.
     */
    public function buildPalette(string $primaryHex, array $overrides = []): array
    {
        $primary = $this->normalizeHex($primaryHex, '--primary');
        [$r, $g, $b] = $this->hexToRgb($primary);
        [$h, $s, $l] = $this->rgbToHsl($r, $g, $b);

        $lightHover = isset($overrides['primary_hover']) && $overrides['primary_hover'] !== null
            ? $this->normalizeHex($overrides['primary_hover'], '--primary-hover')
            : $this->hslToHex($h, $s, max(0.05, $l - 0.06));

        $lightPressed = isset($overrides['primary_pressed']) && $overrides['primary_pressed'] !== null
            ? $this->normalizeHex($overrides['primary_pressed'], '--primary-pressed')
            : $this->hslToHex($h, $s, max(0.04, $l - 0.12));

        // Soft tint wash for light mode badges, tags, and active nav states.
        $lightAccent = isset($overrides['accent']) && $overrides['accent'] !== null
            ? $this->normalizeHex($overrides['accent'], '--accent')
            : $this->hslToHex($h, min(0.65, max(0.25, $s * 0.55)), 0.94);

        $lightAccentFg = isset($overrides['accent_foreground']) && $overrides['accent_foreground'] !== null
            ? $this->normalizeHex($overrides['accent_foreground'], '--accent-foreground')
            : $primary;

        // Brighter hover/active tints ensure contrast against dark card surfaces.
        $darkHover = $this->hslToHex($h, min(1.0, max(0.35, $s)), min(0.75, $l + 0.10));
        $darkPressed = $this->hslToHex($h, min(1.0, max(0.35, $s)), min(0.65, $l + 0.04));
        $darkAccent = sprintf('rgba(%d, %d, %d, 0.18)', $r, $g, $b);
        $darkAccentFg = $this->hslToHex($h, min(0.95, max(0.45, $s * 0.9)), min(0.80, max(0.62, $l + 0.24)));

        return [
            'primary' => $primary,
            'primary_rgb' => [$r, $g, $b],
            'light_hover' => $lightHover,
            'light_pressed' => $lightPressed,
            'light_accent' => $lightAccent,
            'light_accent_foreground' => $lightAccentFg,
            'dark_hover' => $darkHover,
            'dark_pressed' => $darkPressed,
            'dark_accent' => $darkAccent,
            'dark_accent_foreground' => $darkAccentFg,
            'secondary' => isset($overrides['secondary']) && $overrides['secondary'] !== null
                ? $this->normalizeHex($overrides['secondary'], '--secondary')
                : null,
            'background' => isset($overrides['background']) && $overrides['background'] !== null
                ? $this->normalizeHex($overrides['background'], '--background')
                : null,
            'foreground' => isset($overrides['foreground']) && $overrides['foreground'] !== null
                ? $this->normalizeHex($overrides['foreground'], '--foreground')
                : null,
        ];
    }

    /**
     * Build the CSS custom property replacement map for light.css.
     *
     * @param  array<string, mixed>  $palette
     * @return array<string, string>
     */
    protected function buildLightTokenMap(array $palette): array
    {
        $tokens = [
            '--primary' => (string) $palette['primary'],
            '--primary-hover' => (string) $palette['light_hover'],
            '--primary-pressed' => (string) $palette['light_pressed'],
            '--accent' => (string) $palette['light_accent'],
            '--accent-foreground' => (string) $palette['light_accent_foreground'],
            '--ring' => (string) $palette['primary'],
            '--sidebar-primary' => (string) $palette['primary'],
            '--sidebar-accent' => (string) $palette['light_accent'],
            '--sidebar-accent-foreground' => (string) $palette['light_accent_foreground'],
            '--sidebar-ring' => (string) $palette['primary'],
            '--chart-1' => (string) $palette['primary'],
            '--chart-5' => (string) $palette['light_pressed'],
        ];

        if ($palette['secondary'] !== null) {
            $tokens['--secondary'] = (string) $palette['secondary'];
            $tokens['--chart-2'] = (string) $palette['secondary'];
        }

        if ($palette['background'] !== null) {
            $tokens['--background'] = (string) $palette['background'];
        }

        if ($palette['foreground'] !== null) {
            $tokens['--foreground'] = (string) $palette['foreground'];
            $tokens['--popover-foreground'] = (string) $palette['foreground'];
            $tokens['--sidebar-foreground'] = (string) $palette['foreground'];
        }

        return $tokens;
    }

    /**
     * Build the CSS custom property replacement map for dark.css.
     *
     * @param  array<string, mixed>  $palette
     * @return array<string, string>
     */
    protected function buildDarkTokenMap(array $palette): array
    {
        return [
            '--primary' => (string) $palette['primary'],
            '--primary-hover' => (string) $palette['dark_hover'],
            '--primary-pressed' => (string) $palette['dark_pressed'],
            '--accent' => (string) $palette['dark_accent'],
            '--accent-foreground' => (string) $palette['dark_accent_foreground'],
            '--ring' => (string) $palette['primary'],
            '--sidebar-primary' => (string) $palette['primary'],
            '--sidebar-accent' => (string) $palette['dark_accent'],
            '--sidebar-accent-foreground' => (string) $palette['dark_accent_foreground'],
            '--sidebar-ring' => (string) $palette['primary'],
            '--chart-1' => (string) $palette['primary'],
            '--chart-2' => (string) $palette['dark_accent_foreground'],
        ];
    }

    /**
     * Replace declared CSS custom properties inside a foundation stylesheet
     * while preserving formatting, alignment spacing, and comments.
     *
     * @param  string  $relativePath
     * @param  array<string, string>  $tokens
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateCssFoundation(string $relativePath, array $tokens, bool $dryRun): void
    {
        $path = $this->ugarit->basePath($relativePath);

        if (! $this->files->exists($path)) {
            $this->components->twoColumnDetail($relativePath, '<fg=gray>skipped (not found)</>');

            return;
        }

        $original = $this->files->get($path);
        $updated = $original;

        foreach ($tokens as $name => $value) {
            $pattern = '/^(\s*'.preg_quote($name, '/').'\s*:\s*)([^;]+)(;)/m';
            $updated = preg_replace($pattern, '${1}'.$value.'${3}', $updated) ?? $updated;
        }

        $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
    }

    /**
     * Synchronize Inertia's top progress bar color inside resources/js/app.tsx or app.ts.
     *
     * @param  string  $primaryHex
     * @param  bool  $dryRun
     * @return void
     */
    protected function updateInertiaProgressColor(string $primaryHex, bool $dryRun): void
    {
        foreach (['resources/js/app.tsx', 'resources/js/app.ts'] as $relativePath) {
            $path = $this->ugarit->basePath($relativePath);

            if (! $this->files->exists($path)) {
                continue;
            }

            $original = $this->files->get($path);
            $updated = preg_replace(
                "/(progress\s*:\s*\{[^}]*color\s*:\s*)(['\"])#[0-9a-fA-F]{3,8}\\2/s",
                "\${1}'{$primaryHex}'",
                $original,
                1
            ) ?? $original;

            $this->writeIfChanged($relativePath, $path, $original, $updated, $dryRun);
        }
    }

    /**
     * Validate and normalize a hex color string to uppercase #RRGGBB format.
     *
     * @param  string  $value
     * @param  string  $flag
     * @return string
     *
     * @throws InvalidArgumentException
     */
    protected function normalizeHex(string $value, string $flag): string
    {
        $trimmed = trim($value);
        if (! str_starts_with($trimmed, '#')) {
            $trimmed = '#'.$trimmed;
        }

        if (preg_match('/^#([0-9a-fA-F]{3})$/', $trimmed, $m) === 1) {
            $c = $m[1];

            return strtoupper('#'.$c[0].$c[0].$c[1].$c[1].$c[2].$c[2]);
        }

        if (preg_match('/^#([0-9a-fA-F]{6})$/', $trimmed) === 1) {
            return strtoupper($trimmed);
        }

        throw new InvalidArgumentException("Invalid hex color [{$value}] for {$flag}. Expected #RRGGBB or #RGB.");
    }

    /**
     * Convert a #RRGGBB hex string into RGB byte integers.
     *
     * @param  string  $hex
     * @return array{0: int, 1: int, 2: int}
     */
    protected function hexToRgb(string $hex): array
    {
        $clean = ltrim($hex, '#');

        return [
            (int) hexdec(substr($clean, 0, 2)),
            (int) hexdec(substr($clean, 2, 2)),
            (int) hexdec(substr($clean, 4, 2)),
        ];
    }

    /**
     * Convert RGB integers (0-255) into normalized HSL floats (0.0-1.0).
     *
     * @param  int  $r
     * @param  int  $g
     * @param  int  $b
     * @return array{0: float, 1: float, 2: float}
     */
    protected function rgbToHsl(int $r, int $g, int $b): array
    {
        $rf = $r / 255.0;
        $gf = $g / 255.0;
        $bf = $b / 255.0;

        $max = max($rf, $gf, $bf);
        $min = min($rf, $gf, $bf);
        $delta = $max - $min;
        $l = ($max + $min) / 2.0;

        if ($delta == 0.0) {
            return [0.0, 0.0, $l];
        }

        $s = $l > 0.5 ? $delta / (2.0 - $max - $min) : $delta / ($max + $min);

        if ($max === $rf) {
            $h = (($gf - $bf) / $delta) + ($gf < $bf ? 6.0 : 0.0);
        } elseif ($max === $gf) {
            $h = (($bf - $rf) / $delta) + 2.0;
        } else {
            $h = (($rf - $gf) / $delta) + 4.0;
        }

        return [$h / 6.0, $s, $l];
    }

    /**
     * Convert normalized HSL floats (0.0-1.0) into an uppercase #RRGGBB hex string.
     *
     * @param  float  $h
     * @param  float  $s
     * @param  float  $l
     * @return string
     */
    protected function hslToHex(float $h, float $s, float $l): string
    {
        $hue2rgb = static function (float $p, float $q, float $t): float {
            if ($t < 0.0) {
                $t += 1.0;
            }
            if ($t > 1.0) {
                $t -= 1.0;
            }
            if ($t < 1.0 / 6.0) {
                return $p + ($q - $p) * 6.0 * $t;
            }
            if ($t < 1.0 / 2.0) {
                return $q;
            }
            if ($t < 2.0 / 3.0) {
                return $p + ($q - $p) * (2.0 / 3.0 - $t) * 6.0;
            }

            return $p;
        };

        if ($s == 0.0) {
            $r = $g = $b = $l;
        } else {
            $q = $l < 0.5 ? $l * (1.0 + $s) : $l + $s - $l * $s;
            $p = 2.0 * $l - $q;
            $r = $hue2rgb($p, $q, $h + 1.0 / 3.0);
            $g = $hue2rgb($p, $q, $h);
            $b = $hue2rgb($p, $q, $h - 1.0 / 3.0);
        }

        return sprintf('#%02X%02X%02X', (int) round($r * 255), (int) round($g * 255), (int) round($b * 255));
    }

    /**
     * Write updated contents to disk or report planned changes in dry-run mode.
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
     * Normalize an optional string CLI option to null when omitted or blank.
     *
     * @param  string  $key
     * @return string|null
     */
    protected function normalizeOption(string $key): ?string
    {
        $value = $this->option($key);

        return $value === null ? null : $this->normalizeString((string) $value);
    }

    /**
     * Trim a string and return null when empty.
     *
     * @param  string  $value
     * @return string|null
     */
    protected function normalizeString(string $value): ?string
    {
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }
}

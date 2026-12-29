<?php

declare(strict_types=1);

namespace Heritage\Tests\Foundation\Console;

use Heritage\Filesystem\Filesystem;
use Heritage\Foundation\Application;
use Heritage\Foundation\Console\AppColorsCommand;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Unit and integration tests for AppColorsCommand palette derivation,
 * dry-run safety, and light/dark CSS foundation token updates.
 */
class AppColorsCommandTest extends TestCase
{
    /**
     * Temporary workspace directories created during tests.
     *
     * @var array<int, string>
     */
    protected array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->deleteDirectory($dir);
        }

        parent::tearDown();
    }

    public function test_it_derives_harmonious_light_and_dark_palette_from_primary_hex(): void
    {
        $command = new AppColorsCommand(new Filesystem);
        $palette = $command->buildPalette('#0f62fe');

        $this->assertSame('#0F62FE', $palette['primary']);
        $this->assertSame([15, 98, 254], $palette['primary_rgb']);
        $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $palette['light_hover']);
        $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $palette['light_pressed']);
        $this->assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $palette['light_accent']);
        $this->assertSame('#0F62FE', $palette['light_accent_foreground']);
        $this->assertSame('rgba(15, 98, 254, 0.18)', $palette['dark_accent']);
        $this->assertNull($palette['secondary']);
    }

    public function test_it_accepts_explicit_overrides_and_rejects_invalid_hex(): void
    {
        $command = new AppColorsCommand(new Filesystem);
        $palette = $command->buildPalette('#0F62FE', [
            'primary_hover' => '#0353E9',
            'primary_pressed' => '#002D9C',
            'accent' => '#EDF5FF',
            'secondary' => '#161616',
            'background' => '#FAFAFA',
            'foreground' => '#111111',
        ]);

        $this->assertSame('#0353E9', $palette['light_hover']);
        $this->assertSame('#002D9C', $palette['light_pressed']);
        $this->assertSame('#EDF5FF', $palette['light_accent']);
        $this->assertSame('#161616', $palette['secondary']);
        $this->assertSame('#FAFAFA', $palette['background']);
        $this->assertSame('#111111', $palette['foreground']);

        $this->expectException(InvalidArgumentException::class);
        $command->buildPalette('not-a-hex');
    }

    public function test_dry_run_never_modifies_files_and_real_run_updates_tokens(): void
    {
        $basePath = $this->createTempDir('ugarit-colors-');
        $lightCss = <<<'CSS'
:root {
    --background: #FFFFFF;
    --foreground: #16211C;
    --primary: #14A800;
    --primary-hover: #118F00;
    --primary-pressed: #0E7700;
    --secondary: #16211C;
    --accent: #EAF6E8;
    --accent-foreground: #14A800;
    --ring: #14A800;
    --sidebar-primary: #14A800;
    --sidebar-accent: #EAF6E8;
    --sidebar-accent-foreground: #14A800;
    --sidebar-ring: #14A800;
    --chart-1: #14A800;
    --chart-2: #16211C;
    --chart-5: #0E7700;
}
CSS;
        $darkCss = <<<'CSS'
.dark {
    --primary: #14A800;
    --primary-hover: #22C55E;
    --primary-pressed: #16A34A;
    --accent: var(--color-green);
    --accent-foreground: #4ADE80;
    --ring: #14A800;
    --sidebar-primary: #14A800;
    --sidebar-accent: rgba(20, 168, 0, 0.18);
    --sidebar-accent-foreground: #4ADE80;
    --sidebar-ring: #14A800;
    --chart-1: #14A800;
    --chart-2: #4ADE80;
}
CSS;
        $appTsx = "void createInertiaApp({\n    progress: {\n        color: '#4B5563',\n    },\n});\n";

        $this->writeFile($basePath.'/resources/css/semantic/foundation/light.css', $lightCss);
        $this->writeFile($basePath.'/resources/css/semantic/foundation/dark.css', $darkCss);
        $this->writeFile($basePath.'/resources/js/app.tsx', $appTsx);

        $app = new Application($basePath);
        $app->instance('env', 'testing');
        $command = new AppColorsCommand(new Filesystem);
        $command->setUgarit($app);

        // 1. Dry-run must leave all files completely untouched.
        $exitDry = $command->run(
            new ArrayInput(['--primary' => '#0F62FE', '--dry-run' => true]),
            new BufferedOutput
        );
        $this->assertSame(0, $exitDry);
        $this->assertSame($lightCss, file_get_contents($basePath.'/resources/css/semantic/foundation/light.css'));
        $this->assertSame($darkCss, file_get_contents($basePath.'/resources/css/semantic/foundation/dark.css'));
        $this->assertSame($appTsx, file_get_contents($basePath.'/resources/js/app.tsx'));

        // 2. Real run updates light.css, dark.css, and app.tsx progress bar color.
        $exitReal = $command->run(
            new ArrayInput(['--primary' => '#0F62FE', '--secondary' => '#1E293B', '--force' => true]),
            new BufferedOutput
        );
        $this->assertSame(0, $exitReal);

        $updatedLight = (string) file_get_contents($basePath.'/resources/css/semantic/foundation/light.css');
        $updatedDark = (string) file_get_contents($basePath.'/resources/css/semantic/foundation/dark.css');
        $updatedApp = (string) file_get_contents($basePath.'/resources/js/app.tsx');

        $this->assertStringContainsString('--primary: #0F62FE;', $updatedLight);
        $this->assertStringContainsString('--secondary: #1E293B;', $updatedLight);
        $this->assertStringContainsString('--primary: #0F62FE;', $updatedDark);
        $this->assertStringContainsString('--accent: rgba(15, 98, 254, 0.18);', $updatedDark);
        $this->assertStringContainsString("color: '#0F62FE'", $updatedApp);
    }

    /**
     * Create an isolated temporary directory and register it for cleanup.
     */
    protected function createTempDir(string $prefix): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.bin2hex(random_bytes(5));
        mkdir($path, 0777, true);
        $this->tempDirs[] = $path;

        return $path;
    }

    /**
     * Write content to a file, creating parent directories as needed.
     */
    protected function writeFile(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($path, $contents);
    }

    /**
     * Recursively remove a temporary directory.
     */
    protected function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}

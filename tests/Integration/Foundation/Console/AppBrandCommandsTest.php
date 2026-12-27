<?php

declare(strict_types=1);

namespace Heritage\Tests\Integration\Foundation\Console;

use Heritage\Filesystem\Filesystem;
use Heritage\Foundation\Application;
use Heritage\Foundation\Console\AppBrandCommand;
use Heritage\Foundation\Console\AppImageCommand;
use Heritage\Foundation\Console\AppNameCommand;
use Heritage\Testing\PendingCommand;
use Orchestra\Testbench\TestCase;

/**
 * Integration tests covering the `app:name`, `app:image`, and `app:brand` Scribe commands.
 */
class AppBrandCommandsTest extends TestCase
{
    /**
     * Temporary isolated application base path created for each test.
     *
     * @var string
     */
    protected string $sandboxPath;

    /**
     * Filesystem instance used to manage sandbox fixtures.
     *
     * @var Filesystem
     */
    protected Filesystem $files;

    /**
     * Prepare an isolated sandbox mirroring a Ugarit application structure.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->files = new Filesystem();
        $this->sandboxPath = sys_get_temp_dir().'/ugarit_brand_test_'.uniqid('', true);
        $this->files->ensureDirectoryExists($this->sandboxPath.'/config');
        $this->files->ensureDirectoryExists($this->sandboxPath.'/lang/en');
        $this->files->ensureDirectoryExists($this->sandboxPath.'/lang/ar');
        $this->files->ensureDirectoryExists($this->sandboxPath.'/public');
        $this->files->ensureDirectoryExists($this->sandboxPath.'/resources/views');
        $this->files->ensureDirectoryExists($this->sandboxPath.'/resources/js/components/shared/brand');

        $this->seedSandboxFixtures();

        // Point the test application's base path to the isolated sandbox directory.
        $this->app->setBasePath($this->sandboxPath);
        $this->app['config']->set('app.name', 'Ugarit');
    }

    /**
     * Remove the temporary sandbox directory after each test.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        $this->files->deleteDirectory($this->sandboxPath);

        parent::tearDown();
    }

    /**
     * Seed representative fixture files inside the sandbox.
     *
     * @return void
     */
    protected function seedSandboxFixtures(): void
    {
        $this->files->put($this->sandboxPath.'/.env', implode("\n", [
            'APP_NAME=Ugarit',
            'MAIL_FROM_NAME="Old Mailer"',
            'VITE_APP_NAME="${APP_NAME}"',
            '',
        ]));

        $this->files->put($this->sandboxPath.'/.env.example', implode("\n", [
            'APP_NAME=Ugarit',
            'MAIL_FROM_NAME="${APP_NAME}"',
            'VITE_APP_NAME="${APP_NAME}"',
            '',
        ]));

        $this->files->put($this->sandboxPath.'/composer.json', json_encode([
            'name' => 'ugarit/lab-vue',
            'description' => 'Ugarit Starter Lab',
            'require' => [
                'ugarit/framework' => '^1.00.00',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->files->put($this->sandboxPath.'/package.json', json_encode([
            'name' => 'ugarit-app',
            'private' => true,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $this->files->put($this->sandboxPath.'/config/app.php', "<?php\nreturn ['name' => env('APP_NAME', 'Ugarit')];\n");
        $this->files->put($this->sandboxPath.'/config/mail.php', "<?php\nreturn ['from' => ['name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Ugarit'))]];\n");
        $this->files->put($this->sandboxPath.'/config/logging.php', "<?php\nreturn ['username' => env('LOG_SLACK_USERNAME', env('APP_NAME', 'Ugarit'))];\n");
        $this->files->put($this->sandboxPath.'/config/cache.php', "<?php\nreturn ['prefix' => env('CACHE_PREFIX', Str::slug((string) env('APP_NAME', 'ugarit')).'-cache-')];\n");
        $this->files->put($this->sandboxPath.'/config/database.php', "<?php\nreturn ['prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'ugarit')).'-database-')];\n");
        $this->files->put($this->sandboxPath.'/config/session.php', "<?php\nreturn ['cookie' => Str::slug((string) env('APP_NAME', 'ugarit')).'-session'];\n");

        $this->files->put($this->sandboxPath.'/lang/en/app.php', implode("\n", [
            '<?php',
            'return [',
            "    'name' => 'Ugarit',",
            "    'legal_name' => 'Ugarit (Ugarit Ecosystem)',",
            "    'slug' => 'Ugarit Ecosystem',",
            "    'banner_description' => 'Ugarit connects professionals.',",
            "    'banner_button' => 'Explore Ugarit',",
            '];',
            '',
        ]));

        $this->files->put($this->sandboxPath.'/lang/ar/app.php', implode("\n", [
            '<?php',
            'return [',
            "    'name' => 'أوغاريت',",
            "    'legal_name' => 'أوغاريت (منظومة أوغاريت)',",
            "    'slug' => 'منظومة أوغاريت',",
            "    'banner_description' => 'تربطك أوغاريت بالمحترفين.',",
            "    'banner_button' => 'استكشف أوغاريت',",
            '];',
            '',
        ]));

        $this->files->put($this->sandboxPath.'/resources/views/app.blade.php', "<title>{{ config('app.name', 'Ugarit') }}</title>\n");
        $this->files->put($this->sandboxPath.'/resources/js/app.ts', "const appName = import.meta.env.VITE_APP_NAME || 'Ugarit';\n");
        $this->files->put($this->sandboxPath.'/lang/app.ts', "const appName = import.meta.env.VITE_APP_NAME || 'LevantC'\n");

        $this->files->put($this->sandboxPath.'/public/favicon.svg', '<svg><rect width="10" height="10" fill="#FF2D20"/></svg>');
        $this->files->put($this->sandboxPath.'/resources/js/components/AppLogoIcon.vue', '<template><svg/></template>');
        $this->files->put($this->sandboxPath.'/resources/js/components/shared/brand/LogoIcon.vue', '<template><svg/></template>');
        $this->files->put($this->sandboxPath.'/resources/js/components/app-logo-icon.tsx', 'export default function AppLogoIcon() { return <svg />; }');
    }

    /**
     * Test that `app:name` updates every target file while protecting dependencies.
     *
     * @return void
     */
    public function test_app_name_updates_all_target_files(): void
    {
        $this->scribe('app:name', [
            'name' => 'Acme Corp',
            '--name-ar' => 'شركة أكمي',
            '--no-sync-lang' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertStringContainsString('APP_NAME="Acme Corp"', $this->files->get($this->sandboxPath.'/.env'));
        $this->assertStringContainsString('MAIL_FROM_NAME="${APP_NAME}"', $this->files->get($this->sandboxPath.'/.env'));
        $this->assertStringContainsString('APP_NAME="Acme Corp"', $this->files->get($this->sandboxPath.'/.env.example'));

        $composer = $this->files->get($this->sandboxPath.'/composer.json');
        $this->assertStringContainsString('"name": "ugarit/acme-corp"', $composer);
        $this->assertStringContainsString('"description": "Acme Corp Starter Lab"', $composer);
        $this->assertStringContainsString('"ugarit/framework": "^1.00.00"', $composer);

        $this->assertStringContainsString('"name": "acme-corp"', $this->files->get($this->sandboxPath.'/package.json'));

        $this->assertStringContainsString("'Acme Corp'", $this->files->get($this->sandboxPath.'/config/app.php'));
        $this->assertStringContainsString("'Acme Corp'", $this->files->get($this->sandboxPath.'/config/mail.php'));
        $this->assertStringContainsString("'Acme Corp'", $this->files->get($this->sandboxPath.'/config/logging.php'));
        $this->assertStringContainsString("'acme-corp'", $this->files->get($this->sandboxPath.'/config/cache.php'));
        $this->assertStringContainsString("'acme-corp'", $this->files->get($this->sandboxPath.'/config/database.php'));
        $this->assertStringContainsString("'acme-corp'", $this->files->get($this->sandboxPath.'/config/session.php'));

        $enLang = $this->files->get($this->sandboxPath.'/lang/en/app.php');
        $this->assertStringContainsString("'name' => 'Acme Corp'", $enLang);
        $this->assertStringContainsString('Explore Acme Corp', $enLang);
        $this->assertStringNotContainsString('Ugarit', $enLang);

        $arLang = $this->files->get($this->sandboxPath.'/lang/ar/app.php');
        $this->assertStringContainsString("'name' => 'شركة أكمي'", $arLang);
        $this->assertStringContainsString('استكشف شركة أكمي', $arLang);
        $this->assertStringNotContainsString('أوغاريت', $arLang);

        $this->assertStringContainsString("config('app.name', 'Acme Corp')", $this->files->get($this->sandboxPath.'/resources/views/app.blade.php'));
        $this->assertStringContainsString("import.meta.env.VITE_APP_NAME || 'Acme Corp'", $this->files->get($this->sandboxPath.'/resources/js/app.ts'));
        $this->assertStringContainsString("import.meta.env.VITE_APP_NAME || 'Acme Corp'", $this->files->get($this->sandboxPath.'/lang/app.ts'));
    }

    /**
     * Test that `app:name --dry-run` does not modify any files on disk.
     *
     * @return void
     */
    public function test_app_name_dry_run_leaves_files_untouched(): void
    {
        $this->scribe('app:name', [
            'name' => 'Dry Run App',
            '--name-ar' => 'تطبيق تجريبي',
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertStringContainsString('APP_NAME=Ugarit', $this->files->get($this->sandboxPath.'/.env'));
        $this->assertStringContainsString("'Ugarit'", $this->files->get($this->sandboxPath.'/config/app.php'));
    }

    /**
     * Test that `app:image` sanitizes SVG logos and updates Vue and React components.
     *
     * @return void
     */
    public function test_app_image_applies_sanitized_svg_logo(): void
    {
        $svgPath = $this->sandboxPath.'/new-logo.svg';
        $this->files->put(
            $svgPath,
            '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" onclick="alert(1)"><script>alert(1)</script><path fill="#14A800" stroke-width="2" fill-rule="evenodd" d="M0 0h24v24H0z"/></svg>'
        );

        $this->scribe('app:image', [
            'logo' => $svgPath,
            '--monochrome' => true,
            '--force' => true,
        ])->assertSuccessful();

        $favicon = $this->files->get($this->sandboxPath.'/public/favicon.svg');
        $this->assertStringNotContainsString('<script>', $favicon);
        $this->assertStringNotContainsString('onclick=', $favicon);
        $this->assertStringContainsString('fill="currentColor"', $favicon);

        $vueLogo = $this->files->get($this->sandboxPath.'/resources/js/components/AppLogoIcon.vue');
        $this->assertStringContainsString(':class="className"', $vueLogo);
        $this->assertStringContainsString('fill="currentColor"', $vueLogo);

        $brandLogo = $this->files->get($this->sandboxPath.'/resources/js/components/shared/brand/LogoIcon.vue');
        $this->assertStringContainsString(':class="className"', $brandLogo);

        $reactLogo = $this->files->get($this->sandboxPath.'/resources/js/components/app-logo-icon.tsx');
        $this->assertStringContainsString('strokeWidth="2"', $reactLogo);
        $this->assertStringContainsString('fillRule="evenodd"', $reactLogo);
    }

    /**
     * Test that `app:image` rejects unsupported file extensions.
     *
     * @return void
     */
    public function test_app_image_rejects_unsupported_extension(): void
    {
        $badPath = $this->sandboxPath.'/logo.txt';
        $this->files->put($badPath, 'not an image');

        $this->scribe('app:image', [
            'logo' => $badPath,
            '--force' => true,
        ])->assertFailed();
    }

    /**
     * Test that `app:brand` orchestrates both `app:name` and `app:image`.
     *
     * @return void
     */
    public function test_app_brand_orchestrates_name_and_image_commands(): void
    {
        $svgPath = $this->sandboxPath.'/brand.svg';
        $this->files->put($svgPath, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#14A800"/></svg>');

        $this->scribe('app:brand', [
            '--name' => 'Nova Hub',
            '--name-ar' => 'مركز نوفا',
            '--logo' => $svgPath,
            '--no-sync-lang' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertStringContainsString('APP_NAME="Nova Hub"', $this->files->get($this->sandboxPath.'/.env'));
        $this->assertStringContainsString("'name' => 'مركز نوفا'", $this->files->get($this->sandboxPath.'/lang/ar/app.php'));
        $this->assertStringContainsString('cx="8"', $this->files->get($this->sandboxPath.'/public/favicon.svg'));
    }
}

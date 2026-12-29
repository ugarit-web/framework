<?php

declare(strict_types=1);

namespace Heritage\Tests\Foundation\Git;

use Heritage\Foundation\Git\ArtifactSubtreeManager;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Unit and integration tests for multi-unit (backend/frontend app and artifact)
 * monorepo discovery and Git subtree synchronization.
 */
class ArtifactSubtreeManagerTest extends TestCase
{
    /**
     * Temporary workspace directories created during each test run.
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

    public function test_it_normalizes_supported_unit_kinds_and_aliases(): void
    {
        $manager = new ArtifactSubtreeManager;

        $this->assertSame('all', $manager->normalizeUnitKind('all'));
        $this->assertSame('all', $manager->normalizeUnitKind('*'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_ARTIFACT, $manager->normalizeUnitKind('backend-artifact'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_ARTIFACT, $manager->normalizeUnitKind('artifacts'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_APP, $manager->normalizeUnitKind('backend-app'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_APP, $manager->normalizeUnitKind('apps'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_UI_ARTIFACT, $manager->normalizeUnitKind('frontend-artifact'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_UI_ARTIFACT, $manager->normalizeUnitKind('ui-artifacts'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_UI_APP, $manager->normalizeUnitKind('frontend-app'));
        $this->assertSame(ArtifactSubtreeManager::UNIT_UI_APP, $manager->normalizeUnitKind('ui-apps'));

        $this->expectException(InvalidArgumentException::class);
        $manager->normalizeUnitKind('invalid-kind');
    }

    public function test_it_resolves_clear_backend_and_frontend_prefixes_with_precedence(): void
    {
        $manager = new ArtifactSubtreeManager;

        // Built-in unambiguous defaults inside one organization.
        $this->assertSame('backend-artifact-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_ARTIFACT));
        $this->assertSame('backend-app-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_APP));
        $this->assertSame('frontend-artifact-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_UI_ARTIFACT));
        $this->assertSame('frontend-app-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_UI_APP));

        // Legacy single prefix only affects backend artifacts when per-kind config is absent.
        $this->assertSame('legacy-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_ARTIFACT, null, null, 'legacy-'));
        $this->assertSame('backend-app-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_APP, null, null, 'legacy-'));

        // Per-kind configuration overrides defaults and legacy values.
        $configured = [
            ArtifactSubtreeManager::UNIT_ARTIFACT => 'be-art-',
            ArtifactSubtreeManager::UNIT_UI_APP => 'fe-app-',
        ];
        $this->assertSame('be-art-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_ARTIFACT, $configured, null, 'legacy-'));
        $this->assertSame('fe-app-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_UI_APP, $configured));

        // Explicit CLI --prefix always wins.
        $this->assertSame('custom-', $manager->resolveUnitPrefix(ArtifactSubtreeManager::UNIT_UI_APP, $configured, 'custom-'));
    }

    public function test_it_discovers_all_four_unit_kinds_in_canonical_and_topological_order(): void
    {
        $root = $this->createTempDir('ugarit-monorepo-');

        // Backend artifact (with valid art.php manifest).
        $this->writeFile(
            $root.'/artifacts/i18n/art.php',
            <<<'PHP'
            <?php
            return new class extends \Heritage\Support\Artifact {
                public string $id = 'i18n';
                public string $name = 'I18n Domain';
                public string $version = '1.02.00';
                public string $description = 'Translations';
            };
            PHP
        );

        // Backend apps (panel requires web).
        $this->writeFile(
            $root.'/apps/panel/app.php',
            "<?php return ['id' => 'panel', 'name' => 'Panel App', 'version' => '1.00.05', 'requires' => ['web']];"
        );
        $this->writeFile(
            $root.'/apps/web/app.php',
            "<?php return ['id' => 'web', 'name' => 'Web App', 'version' => '1.00.01', 'requires' => []];"
        );

        // Frontend artifact using ui.json.
        $this->writeFile(
            $root.'/resources/js/artifacts/i18n/ui.json',
            json_encode([
                'id' => 'i18n',
                'name' => 'I18n UI',
                'version' => '1.01.00',
                'description' => 'React i18n pages',
            ], JSON_THROW_ON_ERROR)
        );

        // Frontend app without manifest (falls back to safe defaults).
        $this->writeFile($root.'/resources/js/apps/panel/pages/Dashboard.tsx', 'export default function Dashboard() { return null; }');

        $manager = new ArtifactSubtreeManager;
        $units = $manager->discoverMonorepoUnits($root, 'all');

        $summary = array_map(
            static fn (array $u): string => $u['kind'].':'.$u['id'].'@'.$u['version'],
            $units
        );

        $this->assertSame([
            'artifact:i18n@1.02.00',
            'app:web@1.00.01',
            'app:panel@1.00.05',
            'ui-artifact:i18n@1.01.00',
            'ui-app:panel@1.00.00',
        ], $summary);
    }

    public function test_it_publishes_and_pulls_a_frontend_app_subtree_to_a_standalone_bare_repo(): void
    {
        $monorepo = $this->createTempDir('ugarit-mono-git-');
        $bareRemote = $this->createTempDir('ugarit-remote-fe-');
        $consumer = $this->createTempDir('ugarit-consumer-');

        $manager = new ArtifactSubtreeManager;

        // Initialize bare standalone remote for frontend-app-panel.
        $manager->runGit($bareRemote, ['init', '--bare', '-b', 'main']);

        // Initialize source monorepo with a frontend app.
        $manager->runGit($monorepo, ['init', '-b', 'main']);
        $manager->runGit($monorepo, ['config', 'user.email', 'test@ugarit.local']);
        $manager->runGit($monorepo, ['config', 'user.name', 'Ugarit Test']);

        $this->writeFile($monorepo.'/resources/js/apps/panel/pages/Home.tsx', 'export default () => <div>Home v1</div>;');
        $this->writeFile($monorepo.'/resources/js/apps/panel/ui.json', json_encode(['id' => 'panel', 'version' => '1.00.00'], JSON_THROW_ON_ERROR));
        $manager->runGit($monorepo, ['add', '-A']);
        $manager->runGit($monorepo, ['commit', '-m', 'feat: initial panel ui']);

        // Publish frontend app subtree.
        $publishResult = $manager->publishSubtree(
            $monorepo,
            'resources/js/apps/panel',
            $bareRemote,
            '1.00.00',
            true
        );

        $this->assertTrue($publishResult['tag_pushed']);
        $this->assertSame('v1.00.00', $publishResult['tag']);

        // Pull into a second consumer monorepo.
        $manager->runGit($consumer, ['init', '-b', 'main']);
        $manager->runGit($consumer, ['config', 'user.email', 'test@ugarit.local']);
        $manager->runGit($consumer, ['config', 'user.name', 'Ugarit Test']);
        $this->writeFile($consumer.'/README.md', '# Consumer Project');
        $manager->runGit($consumer, ['add', '-A']);
        $manager->runGit($consumer, ['commit', '-m', 'chore: init consumer']);

        $pullResult = $manager->pullSubtree(
            $consumer,
            'panel',
            $bareRemote,
            'main',
            null,
            ArtifactSubtreeManager::UNIT_DIRECTORIES[ArtifactSubtreeManager::UNIT_UI_APP]
        );

        $this->assertSame('imported', $pullResult['action']);
        $this->assertSame('resources/js/apps/panel', $pullResult['prefix']);
        $this->assertFileExists($consumer.'/resources/js/apps/panel/pages/Home.tsx');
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
     * Recursively remove a temporary directory including read-only Git object files on Windows.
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
            @chmod($item->getPathname(), 0777);
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}

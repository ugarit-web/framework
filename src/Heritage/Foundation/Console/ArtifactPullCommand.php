<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Git\ArtifactSubtreeManager;
use Heritage\Foundation\Git\GitCredentialStore;
use Heritage\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class ArtifactPullCommand
 *
 * Imports a standalone artifact repository from the configured GitHub organization
 * into `artifacts/{slug}` (when not yet present in the monorepo) or pulls upstream
 * commits into an existing `artifacts/{slug}` directory via `git subtree add/pull --squash`,
 * automatically registering its toggle in `config/artifacts.php` and PSR-4 namespaces in `composer.json`.
 */
#[AsCommand(name: 'artifact:pull')]
class ArtifactPullCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'artifact:pull
                    {slug : The slug of the artifact to import or update (e.g. billing, i18n)}
                    {--ref=main : Branch or tag reference to pull from the artifact repository}
                    {--org= : Override the source GitHub organization slug}
                    {--prefix= : Override the repository name prefix}
                    {--url= : Explicit Git repository URL override (useful for local or custom hosts)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Import or pull an Artifact from its standalone GitHub organization repository into the monorepo';

    /**
     * Execute the console command.
     *
     * @param  \Heritage\Foundation\Git\ArtifactSubtreeManager  $subtree
     * @param  \Heritage\Foundation\Git\GitCredentialStore  $credentialStore
     * @return int
     */
    public function handle(
        ArtifactSubtreeManager $subtree,
        GitCredentialStore $credentialStore
    ): int {
        $basePath = $this->ugarit->basePath();
        $slug = strtolower(trim((string) $this->argument('slug')));
        $ref = trim((string) $this->option('ref')) ?: 'main';
        $explicitUrl = trim((string) ($this->option('url') ?: ''));

        $detectedOrg = $subtree->detectOriginOrganization($basePath) ?: '';
        $artifactsOrg = (string) ($this->option('org')
            ?: config('artifacts.git.artifacts_organization')
            ?: config('artifacts.git.organization')
            ?: $detectedOrg);

        $creds = $credentialStore->resolveCredentials($artifactsOrg !== '' ? $artifactsOrg : null);
        if ($artifactsOrg === '' && $creds !== null) {
            $artifactsOrg = $creds['artifacts_organization'];
        }

        $repoPrefix = $this->option('prefix') !== null
            ? (string) $this->option('prefix')
            : (string) config('artifacts.git.repo_prefix', '');

        $repoName = $subtree->formatRepositoryName($slug, $repoPrefix);
        $remoteUrl = $explicitUrl !== ''
            ? $explicitUrl
            : ($artifactsOrg !== '' ? "https://github.com/{$artifactsOrg}/{$repoName}.git" : '');

        if ($remoteUrl === '') {
            $this->components->error('Unable to determine source organization. Run [php scribe git:auth] or pass [--org=] / [--url=].');

            return self::FAILURE;
        }

        $auth = ($creds !== null && str_starts_with($remoteUrl, 'https://'))
            ? ['username' => $creds['username'], 'token' => $creds['token']]
            : null;

        try {
            $result = $subtree->pullSubtree($basePath, $slug, $remoteUrl, $ref, $auth);
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        // Ensure newly imported artifacts are registered in config/artifacts.php and composer.json PSR-4.
        if ($result['action'] === 'imported') {
            $this->ensureArtifactEnabledInConfig($basePath, $slug);
            $this->ensureArtifactPsr4InComposer($basePath, $slug);
        }

        $this->components->twoColumnDetail(
            $result['prefix'],
            sprintf('<fg=green;options=bold>%s</> from %s (%s)', strtoupper($result['action']), $remoteUrl, $ref)
        );
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Ensure the imported artifact slug is enabled inside config/artifacts.php.
     *
     * @param  string  $basePath
     * @param  string  $slug
     * @return void
     */
    protected function ensureArtifactEnabledInConfig(string $basePath, string $slug): void
    {
        $configFile = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'artifacts.php';

        if (! is_file($configFile)) {
            return;
        }

        $contents = (string) file_get_contents($configFile);
        if (preg_match("/'".preg_quote($slug, '/')."'\s*=>/", $contents)) {
            return;
        }

        $updated = preg_replace(
            "/('artifacts'\s*=>\s*\[\r?\n)/",
            "$1        '{$slug}' => true,\n",
            $contents,
            1
        );

        if (is_string($updated) && $updated !== $contents) {
            file_put_contents($configFile, $updated);
        }
    }

    /**
     * Ensure PSR-4 autoload entries for the imported artifact exist in root composer.json.
     *
     * @param  string  $basePath
     * @param  string  $slug
     * @return void
     */
    protected function ensureArtifactPsr4InComposer(string $basePath, string $slug): void
    {
        $composerFile = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'composer.json';

        if (! is_file($composerFile)) {
            return;
        }

        $decoded = json_decode((string) file_get_contents($composerFile), true);
        if (! is_array($decoded)) {
            return;
        }

        $studly = Str::studly($slug);
        $rootNs = "Ugarit\\Artifacts\\{$studly}\\";
        $psr4 = $decoded['autoload']['psr-4'] ?? [];

        if (isset($psr4[$rootNs])) {
            return;
        }

        $psr4[$rootNs] = "artifacts/{$slug}/src/";
        $artifactDir = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'artifacts'.DIRECTORY_SEPARATOR.$slug;

        if (is_dir($artifactDir.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'factories')) {
            $psr4["Ugarit\\Artifacts\\{$studly}\\Database\\Factories\\"] = "artifacts/{$slug}/database/factories/";
        }
        if (is_dir($artifactDir.DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'seeders')) {
            $psr4["Ugarit\\Artifacts\\{$studly}\\Database\\Seeders\\"] = "artifacts/{$slug}/database/seeders/";
        }

        ksort($psr4);
        $decoded['autoload']['psr-4'] = $psr4;

        file_put_contents(
            $composerFile,
            json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL
        );
    }
}

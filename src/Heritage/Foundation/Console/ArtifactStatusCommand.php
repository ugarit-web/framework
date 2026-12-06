<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Git\ArtifactSubtreeManager;
use Heritage\Foundation\Git\GitCredentialStore;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class ArtifactStatusCommand
 *
 * Displays the monorepo Git synchronization status of every modular domain artifact
 * in `artifacts/`, comparing its local `art.php` version and working tree cleanliness
 * against its standalone repository and tags on the configured GitHub organization.
 */
#[AsCommand(name: 'artifact:status')]
class ArtifactStatusCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'artifact:status
                    {--org= : Override the target GitHub organization for artifacts}
                    {--prefix= : Override the repository name prefix}
                    {--offline : Inspect local monorepo state only without querying remote Git refs}
                    {--json : Output synchronization status as JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show Git synchronization and version tag status of monorepo Artifacts';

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
        $artifacts = $subtree->discoverMonorepoArtifacts($basePath);

        if ($artifacts === []) {
            $this->components->warn('No modular artifacts found in [artifacts/].');

            return self::SUCCESS;
        }

        $detectedOrg = $subtree->detectOriginOrganization($basePath) ?: '';
        $artifactsOrg = (string) ($this->option('org')
            ?: config('artifacts.git.artifacts_organization')
            ?: config('artifacts.git.organization')
            ?: $detectedOrg);

        $repoPrefix = $this->option('prefix') !== null
            ? (string) $this->option('prefix')
            : (string) config('artifacts.git.repo_prefix', '');

        $creds = $credentialStore->resolveCredentials($artifactsOrg !== '' ? $artifactsOrg : null);
        if ($artifactsOrg === '' && $creds !== null) {
            $artifactsOrg = $creds['artifacts_organization'];
        }

        $auth = ($creds !== null)
            ? ['username' => $creds['username'], 'token' => $creds['token']]
            : null;

        $offline = (bool) $this->option('offline') || $artifactsOrg === '';
        $rows = [];
        $jsonPayload = [];

        foreach ($artifacts as $art) {
            $repoName = $subtree->formatRepositoryName($art['slug'], $repoPrefix);
            $targetSlug = $artifactsOrg !== '' ? "{$artifactsOrg}/{$repoName}" : "(unconfigured)/{$repoName}";
            $remoteUrl = $artifactsOrg !== '' ? "https://github.com/{$artifactsOrg}/{$repoName}.git" : '';

            if ($offline) {
                $dirty = is_dir($basePath.DIRECTORY_SEPARATOR.'.git')
                    ? $subtree->hasUncommittedChanges($basePath, $art['rel_path'])
                    : false;
                $latestTag = '-';
                $status = $dirty ? 'Modified (Local)' : 'Clean (Offline)';
            } else {
                $sync = $subtree->inspectSyncStatus($basePath, $art, $remoteUrl, $auth);
                $latestTag = $sync['latest_remote_tag'] ?? 'None';
                $status = $sync['status'];
            }

            $deps = $art['requires'] !== [] ? implode(', ', $art['requires']) : 'None';

            $rows[] = [
                $art['id'],
                'v'.$art['version'],
                $deps,
                $targetSlug,
                $latestTag,
                $status,
            ];

            $jsonPayload[] = [
                'id' => $art['id'],
                'version' => 'v'.$art['version'],
                'requires' => $art['requires'],
                'repository' => $targetSlug,
                'latest_remote_tag' => $latestTag,
                'status' => $status,
            ];
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($jsonPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info(sprintf('Monorepo Artifact Synchronization Status (%d artifacts in topological order)', count($rows)));
        $this->table(
            ['Artifact ID', 'Local Version', 'Requires', 'Target Repository', 'Remote Tag', 'Sync Status'],
            $rows
        );
        $this->newLine();

        return self::SUCCESS;
    }
}

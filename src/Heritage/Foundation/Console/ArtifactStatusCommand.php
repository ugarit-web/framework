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
                    {--kind=all : Unit kind to inspect (all, artifact, app, ui-artifact, ui-app)}
                    {--org= : Override the target GitHub organization for units}
                    {--prefix= : Override the repository name prefix}
                    {--offline : Inspect local monorepo state only without querying remote Git refs}
                    {--json : Output synchronization status as JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show Git synchronization and version tag status of monorepo units (artifacts and apps)';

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

        try {
            $kindOption = $subtree->normalizeUnitKind((string) $this->option('kind'));
        } catch (\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $units = $subtree->discoverMonorepoUnits($basePath, $kindOption);

        if ($units === []) {
            $this->components->warn("No monorepo units found for kind [{$kindOption}].");

            return self::SUCCESS;
        }

        $detectedOrg = $subtree->detectOriginOrganization($basePath) ?: '';
        $targetOrg = (string) ($this->option('org')
            ?: config('artifacts.git.organization')
            ?: config('artifacts.git.artifacts_organization')
            ?: $detectedOrg);

        $configuredPrefixes = config('artifacts.git.prefixes');
        $configuredPrefixes = is_array($configuredPrefixes) ? $configuredPrefixes : null;
        $legacyPrefix = (string) config('artifacts.git.repo_prefix', '');
        $explicitPrefix = $this->option('prefix') !== null ? (string) $this->option('prefix') : null;

        $creds = $credentialStore->resolveCredentials($targetOrg !== '' ? $targetOrg : null);
        if ($targetOrg === '' && $creds !== null) {
            $targetOrg = $creds['organization'] !== '' ? $creds['organization'] : $creds['artifacts_organization'];
        }

        $auth = ($creds !== null)
            ? ['username' => $creds['username'], 'token' => $creds['token']]
            : null;

        $offline = (bool) $this->option('offline') || $targetOrg === '';
        $rows = [];
        $jsonPayload = [];

        foreach ($units as $unit) {
            $repoPrefix = $subtree->resolveUnitPrefix($unit['kind'], $configuredPrefixes, $explicitPrefix, $legacyPrefix);
            $repoName = $subtree->formatRepositoryName($unit['slug'], $repoPrefix);
            $targetSlug = $targetOrg !== '' ? "{$targetOrg}/{$repoName}" : "(unconfigured)/{$repoName}";
            $remoteUrl = $targetOrg !== '' ? "https://github.com/{$targetOrg}/{$repoName}.git" : '';

            if ($offline) {
                $dirty = is_dir($basePath.DIRECTORY_SEPARATOR.'.git')
                    ? $subtree->hasUncommittedChanges($basePath, $unit['rel_path'])
                    : false;
                $latestTag = '-';
                $status = $dirty ? 'Modified (Local)' : 'Clean (Offline)';
            } else {
                $sync = $subtree->inspectSyncStatus($basePath, $unit, $remoteUrl, $auth);
                $latestTag = $sync['latest_remote_tag'] ?? 'None';
                $status = $sync['status'];
            }

            $deps = $unit['requires'] !== [] ? implode(', ', $unit['requires']) : 'None';

            $rows[] = [
                $unit['kind'],
                $unit['id'],
                'v'.$unit['version'],
                $deps,
                $targetSlug,
                $latestTag,
                $status,
            ];

            $jsonPayload[] = [
                'kind' => $unit['kind'],
                'id' => $unit['id'],
                'path' => $unit['rel_path'],
                'version' => 'v'.$unit['version'],
                'requires' => $unit['requires'],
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
        $this->components->info(sprintf('Monorepo Unit Synchronization Status (%d units, kind: %s)', count($rows), $kindOption));
        $this->table(
            ['Kind', 'ID', 'Local Version', 'Requires', 'Target Repository', 'Remote Tag', 'Sync Status'],
            $rows
        );
        $this->newLine();

        return self::SUCCESS;
    }
}

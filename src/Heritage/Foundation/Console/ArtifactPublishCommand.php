<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Git\ArtifactSubtreeManager;
use Heritage\Foundation\Git\GitCredentialStore;
use Heritage\Foundation\Git\GitHubOrganizationClient;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class ArtifactPublishCommand
 *
 * Splits one or all modular domain artifacts (`artifacts/{slug}`) out of the main
 * Ugarit monorepo using `git subtree split`, ensures each target repository exists
 * on the configured GitHub organization via the GitHub REST API, pushes the isolated
 * commit history and `vX.YY.ZZ` tag safely via ephemeral HTTP headers, and optionally
 * triggers Packagist synchronization.
 */
#[AsCommand(name: 'artifact:publish')]
class ArtifactPublishCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'artifact:publish
                    {slug? : The slug of the unit to publish (e.g. i18n, panel, users)}
                    {--kind=artifact : Unit kind to publish (all, artifact, app, ui-artifact, ui-app)}
                    {--all : Publish all units of the selected kind in topological dependency order}
                    {--org= : Override the target GitHub organization for units}
                    {--prefix= : Override the repository name prefix}
                    {--public : Create newly provisioned repositories as public}
                    {--private : Create newly provisioned repositories as private}
                    {--no-tag : Push the split branch without creating or pushing the vX.YY.ZZ tag}
                    {--packagist : Synchronize public backend artifact repositories with Packagist API}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Split and publish monorepo units (artifacts and apps) to standalone GitHub repositories';

    /**
     * Execute the console command.
     *
     * @param  \Heritage\Foundation\Git\ArtifactSubtreeManager  $subtree
     * @param  \Heritage\Foundation\Git\GitCredentialStore  $credentialStore
     * @param  \Heritage\Foundation\Git\GitHubOrganizationClient  $github
     * @return int
     */
    public function handle(
        ArtifactSubtreeManager $subtree,
        GitCredentialStore $credentialStore,
        GitHubOrganizationClient $github
    ): int {
        $basePath = $this->ugarit->basePath();
        $slugArg = $this->argument('slug') ? strtolower(trim((string) $this->argument('slug'))) : null;
        $publishAll = (bool) $this->option('all');

        if ($slugArg === null && ! $publishAll) {
            $this->components->error('Specify a unit slug (e.g. [php scribe artifact:publish i18n --kind=artifact]) or pass [--all].');

            return self::FAILURE;
        }

        try {
            $kindOption = $subtree->normalizeUnitKind((string) $this->option('kind'));
        } catch (\InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $discovered = $subtree->discoverMonorepoUnits($basePath, $kindOption);

        if ($discovered === []) {
            $this->components->warn("No monorepo units found for kind [{$kindOption}].");

            return self::FAILURE;
        }

        // Filter target units while preserving canonical kind and topological dependency order.
        if ($publishAll) {
            $targets = $discovered;
        } else {
            $targets = array_values(array_filter(
                $discovered,
                static fn (array $unit): bool => $unit['id'] === $slugArg || strtolower($unit['slug']) === $slugArg
            ));

            if ($targets === []) {
                $this->components->error("Unit [{$slugArg}] was not found for kind [{$kindOption}].");

                return self::FAILURE;
            }
        }

        $detectedOrg = $subtree->detectOriginOrganization($basePath) ?: '';
        $targetOrg = (string) ($this->option('org')
            ?: config('artifacts.git.organization')
            ?: config('artifacts.git.artifacts_organization')
            ?: $detectedOrg);

        $creds = $credentialStore->resolveCredentials($targetOrg !== '' ? $targetOrg : null);

        if ($creds === null) {
            $this->components->error('No GitHub organization credentials found. Run [php scribe git:auth] first.');

            return self::FAILURE;
        }

        if ($targetOrg === '') {
            $targetOrg = $creds['organization'] !== '' ? $creds['organization'] : $creds['artifacts_organization'];
        }

        $configuredPrefixes = config('artifacts.git.prefixes');
        $configuredPrefixes = is_array($configuredPrefixes) ? $configuredPrefixes : null;
        $legacyPrefix = (string) config('artifacts.git.repo_prefix', '');
        $explicitPrefix = $this->option('prefix') !== null ? (string) $this->option('prefix') : null;

        $defaultVis = (string) config('artifacts.git.visibility', 'private');
        $isPrivate = $this->option('public') ? false : ($this->option('private') ? true : ($defaultVis !== 'public'));
        $pushTag = ! $this->option('no-tag');
        $syncPackagist = (bool) $this->option('packagist');

        $this->newLine();
        $this->components->info(sprintf('Publishing [%d] unit(s) to GitHub organization [%s]...', count($targets), $targetOrg));

        foreach ($targets as $unit) {
            $repoPrefix = $subtree->resolveUnitPrefix($unit['kind'], $configuredPrefixes, $explicitPrefix, $legacyPrefix);
            $repoName = $subtree->formatRepositoryName($unit['slug'], $repoPrefix);
            $fullRepoName = "{$targetOrg}/{$repoName}";

            try {
                // 1. Validate version law before touching remote APIs.
                $subtree->validateVersion($unit['version']);

                // 2. Ensure target repository exists on GitHub organization.
                $repoMeta = $github->ensureRepository(
                    $targetOrg,
                    $repoName,
                    $creds['token'],
                    $creds['username'],
                    $unit['description'] !== '' ? $unit['description'] : "{$unit['name']} for the Ugarit Ecosystem",
                    $isPrivate
                );

                // 3. Split subtree and push branch + immutable tag safely.
                $result = $subtree->publishSubtree(
                    $basePath,
                    $unit['rel_path'],
                    $repoMeta['clone_url'],
                    $unit['version'],
                    $pushTag,
                    ['username' => $creds['username'], 'token' => $creds['token']]
                );

                $tagBadge = $result['tag_pushed']
                    ? "tag {$result['tag']} PUSHED"
                    : ($pushTag ? "tag {$result['tag']} EXISTS" : 'no-tag');

                $this->components->twoColumnDetail(
                    "[{$unit['kind']}] {$fullRepoName}",
                    sprintf('<fg=green;options=bold>PUBLISHED</> (%s, %s)', substr($result['commit_sha'], 0, 7), $tagBadge)
                );

                // 4. Trigger Packagist API sync when requested for public backend artifact repositories.
                if ($syncPackagist && $unit['kind'] === ArtifactSubtreeManager::UNIT_ARTIFACT && ! $repoMeta['private']) {
                    if ($creds['packagist_username'] === '' || $creds['packagist_token'] === '') {
                        $this->components->warn("Skipping Packagist sync for [{$fullRepoName}]: Packagist credentials not configured in git:auth.");
                    } else {
                        $pkgSync = $github->syncPackagist(
                            $repoMeta['html_url'],
                            $creds['packagist_username'],
                            $creds['packagist_token']
                        );
                        $this->components->twoColumnDetail(
                            "Packagist ({$fullRepoName})",
                            sprintf('<fg=green;options=bold>%s</>', strtoupper($pkgSync['action']))
                        );
                    }
                }
            } catch (\Throwable $e) {
                $this->components->error("[{$fullRepoName}] {$e->getMessage()}");

                return self::FAILURE;
            }
        }

        $this->newLine();

        return self::SUCCESS;
    }
}

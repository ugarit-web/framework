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
                    {slug? : The slug of the artifact to publish (e.g. i18n, users)}
                    {--all : Publish all monorepo artifacts in topological dependency order}
                    {--org= : Override the target GitHub organization for artifacts}
                    {--prefix= : Override the repository name prefix}
                    {--public : Create newly provisioned artifact repositories as public}
                    {--private : Create newly provisioned artifact repositories as private}
                    {--no-tag : Push the split branch without creating or pushing the vX.YY.ZZ tag}
                    {--packagist : Synchronize public artifact repositories with Packagist API}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Split and publish monorepo Artifacts to their standalone GitHub organization repositories';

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
            $this->components->error('Specify an artifact slug (e.g. [php scribe artifact:publish i18n]) or pass [--all].');

            return self::FAILURE;
        }

        $discovered = $subtree->discoverMonorepoArtifacts($basePath);

        if ($discovered === []) {
            $this->components->warn('No modular artifacts found in [artifacts/].');

            return self::FAILURE;
        }

        // Filter target artifacts while preserving topological dependency order.
        if ($publishAll) {
            $targets = array_values($discovered);
        } else {
            $matched = null;
            foreach ($discovered as $art) {
                if ($art['id'] === $slugArg || strtolower($art['slug']) === $slugArg) {
                    $matched = $art;
                    break;
                }
            }
            if ($matched === null) {
                $this->components->error("Artifact [{$slugArg}] was not found in [artifacts/].");

                return self::FAILURE;
            }
            $targets = [$matched];
        }

        $detectedOrg = $subtree->detectOriginOrganization($basePath) ?: '';
        $artifactsOrg = (string) ($this->option('org')
            ?: config('artifacts.git.artifacts_organization')
            ?: config('artifacts.git.organization')
            ?: $detectedOrg);

        $creds = $credentialStore->resolveCredentials($artifactsOrg !== '' ? $artifactsOrg : null);

        if ($creds === null) {
            $this->components->error('No GitHub organization credentials found. Run [php scribe git:auth] first.');

            return self::FAILURE;
        }

        if ($artifactsOrg === '') {
            $artifactsOrg = $creds['artifacts_organization'];
        }

        $repoPrefix = $this->option('prefix') !== null
            ? (string) $this->option('prefix')
            : (string) config('artifacts.git.repo_prefix', '');

        $defaultVis = (string) config('artifacts.git.visibility', 'private');
        $isPrivate = $this->option('public') ? false : ($this->option('private') ? true : ($defaultVis !== 'public'));
        $pushTag = ! $this->option('no-tag');
        $syncPackagist = (bool) $this->option('packagist');

        $this->newLine();
        $this->components->info(sprintf('Publishing [%d] artifact(s) to GitHub organization [%s]...', count($targets), $artifactsOrg));

        foreach ($targets as $art) {
            $repoName = $subtree->formatRepositoryName($art['slug'], $repoPrefix);
            $fullRepoName = "{$artifactsOrg}/{$repoName}";

            try {
                // 1. Validate version law before touching remote APIs.
                $subtree->validateVersion($art['version']);

                // 2. Ensure target repository exists on GitHub organization.
                $repoMeta = $github->ensureRepository(
                    $artifactsOrg,
                    $repoName,
                    $creds['token'],
                    $creds['username'],
                    $art['description'] !== '' ? $art['description'] : "{$art['name']} for the Ugarit Ecosystem",
                    $isPrivate
                );

                // 3. Split subtree and push branch + immutable tag safely.
                $result = $subtree->publishSubtree(
                    $basePath,
                    $art['rel_path'],
                    $repoMeta['clone_url'],
                    $art['version'],
                    $pushTag,
                    ['username' => $creds['username'], 'token' => $creds['token']]
                );

                $tagBadge = $result['tag_pushed']
                    ? "tag {$result['tag']} PUSHED"
                    : ($pushTag ? "tag {$result['tag']} EXISTS" : 'no-tag');

                $this->components->twoColumnDetail(
                    $fullRepoName,
                    sprintf('<fg=green;options=bold>PUBLISHED</> (%s, %s)', substr($result['commit_sha'], 0, 7), $tagBadge)
                );

                // 4. Trigger Packagist API sync when requested for public repositories.
                if ($syncPackagist && ! $repoMeta['private']) {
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

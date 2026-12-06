<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Git\ArtifactSubtreeManager;
use Heritage\Foundation\Git\GitCredentialStore;
use Heritage\Foundation\Git\GitHubOrganizationClient;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class GitInitCommand
 *
 * Initializes the main Ugarit monorepo Git repository locally (if not yet initialized),
 * ensures its remote repository exists under the configured GitHub organization, binds
 * a clean token-free HTTPS `origin` URL, and optionally pushes the `main` branch.
 */
#[AsCommand(name: 'git:init')]
class GitInitCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'git:init
                    {repo? : Target repository name on the organization (defaults to project folder name)}
                    {--org= : Override the target GitHub organization slug}
                    {--description= : Repository description when creating on GitHub}
                    {--public : Create the main project repository as public}
                    {--private : Create the main project repository as private}
                    {--push : Commit (if needed) and push the main branch immediately}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Initialize and link the main monorepo project to its GitHub organization repository';

    /**
     * Execute the console command.
     *
     * @param  \Heritage\Foundation\Git\GitCredentialStore  $credentialStore
     * @param  \Heritage\Foundation\Git\GitHubOrganizationClient  $github
     * @param  \Heritage\Foundation\Git\ArtifactSubtreeManager  $subtree
     * @return int
     */
    public function handle(
        GitCredentialStore $credentialStore,
        GitHubOrganizationClient $github,
        ArtifactSubtreeManager $subtree
    ): int {
        $basePath = $this->ugarit->basePath();
        $configuredOrg = (string) ($this->option('org') ?: config('artifacts.git.organization', ''));
        $creds = $credentialStore->resolveCredentials($configuredOrg !== '' ? $configuredOrg : null);

        if ($creds === null) {
            $this->components->error('No GitHub organization credentials found. Run [php scribe git:auth] first.');

            return self::FAILURE;
        }

        $org = $configuredOrg !== '' ? $configuredOrg : $creds['organization'];
        $repoName = (string) ($this->argument('repo') ?: basename($basePath));
        $defaultVis = (string) config('artifacts.git.visibility', 'private');
        $isPrivate = $this->option('public') ? false : ($this->option('private') ? true : ($defaultVis !== 'public'));
        $description = (string) ($this->option('description') ?: "Ugarit application monorepo ({$repoName})");

        // 1. Initialize local Git repository on branch `main` if `.git` is absent.
        if (! is_dir($basePath.DIRECTORY_SEPARATOR.'.git')) {
            $subtree->runGit($basePath, ['init', '-b', 'main']);
            $this->components->twoColumnDetail('Local Git Repository', 'Initialized on [main]');
        }

        // 2. Ensure remote repository exists on the organization via GitHub REST API.
        try {
            $repoInfo = $github->ensureRepository(
                $org,
                $repoName,
                $creds['token'],
                $creds['username'],
                $description,
                $isPrivate
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $cleanRemoteUrl = $repoInfo['clone_url'];

        // 3. Configure `origin` to the clean HTTPS URL (never embedding tokens in .git/config).
        $existingOrigin = $subtree->detectOriginOrganization($basePath);
        if ($existingOrigin !== null) {
            $subtree->runGit($basePath, ['remote', 'set-url', 'origin', $cleanRemoteUrl]);
        } else {
            $subtree->runGit($basePath, ['remote', 'add', 'origin', $cleanRemoteUrl]);
        }

        $this->components->twoColumnDetail(
            'GitHub Repository',
            sprintf('%s (%s)', $repoInfo['html_url'], $repoInfo['created'] ? 'CREATED' : 'LINKED')
        );

        // 4. Optionally create an initial commit (if empty) and push `main` using ephemeral HTTP auth.
        if ($this->option('push')) {
            $hasCommits = true;
            try {
                $subtree->runGit($basePath, ['rev-parse', '--verify', 'HEAD']);
            } catch (\Throwable) {
                $hasCommits = false;
            }

            if (! $hasCommits) {
                $subtree->runGit($basePath, ['add', '-A']);
                $subtree->runGit($basePath, ['commit', '-m', 'chore: initial Ugarit monorepo commit']);
            }

            $subtree->runGit(
                $basePath,
                ['push', '-u', 'origin', 'main'],
                ['username' => $creds['username'], 'token' => $creds['token']]
            );

            $this->components->twoColumnDetail('Remote Push', 'Pushed [main] -> origin/main');
        }

        $this->newLine();

        return self::SUCCESS;
    }
}

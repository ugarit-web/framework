<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Git\ArtifactSubtreeManager;
use Heritage\Foundation\Git\GitCredentialStore;
use Heritage\Foundation\Git\GitHubOrganizationClient;
use Symfony\Component\Console\Attribute\AsCommand;

use function Ugarit\Prompts\confirm;
use function Ugarit\Prompts\password;
use function Ugarit\Prompts\select;
use function Ugarit\Prompts\text;

/**
 * Class GitAuthCommand
 *
 * Interactive and scriptable Scribe command that authenticates a developer or pipeline
 * against a GitHub organization, verifies token scopes and organization access live via
 * the GitHub REST API, stores the secret token securely outside Git (`~/.ugarit/git-credentials.json`
 * or `.gitignore`-protected `.env`), and updates non-secret organization metadata in `config/artifacts.php`.
 */
#[AsCommand(name: 'git:auth')]
class GitAuthCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'git:auth
                    {--username= : GitHub username associated with the organization token}
                    {--org= : Primary GitHub organization slug for the main project}
                    {--artifacts-org= : GitHub organization slug for standalone artifact repositories (defaults to --org)}
                    {--prefix= : Optional repository name prefix for artifacts (e.g. artifact-)}
                    {--visibility= : Default repository visibility for newly published artifacts (private or public)}
                    {--token= : GitHub Personal Access Token or Fine-Grained Organization Token}
                    {--browser : Authenticate interactively via GitHub OAuth Device Flow in the browser}
                    {--client-id= : GitHub OAuth App Client ID for browser Device Flow (overrides UGARIT_GITHUB_CLIENT_ID)}
                    {--packagist-user= : Optional Packagist username for public artifact sync}
                    {--packagist-token= : Optional Packagist API token for public artifact sync}
                    {--store=global : Where to store secret credentials (global or env)}
                    {--skip-verify : Skip live GitHub REST API verification}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Configure GitHub organization credentials and monorepo artifact Git settings';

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
        $detectedOrg = $subtree->detectOriginOrganization($basePath)
            ?: (string) config('artifacts.git.organization', '');
        $existingCreds = $credentialStore->resolveCredentials($detectedOrg ?: null);

        // 1. Collect GitHub username (optional upfront when using browser Device Flow).
        $username = (string) ($this->option('username') ?: '');
        $useBrowserOption = (bool) $this->option('browser');
        if ($username === '' && ! $useBrowserOption) {
            $defaultUser = $existingCreds['username'] ?? '';
            $username = $this->input->isInteractive()
                ? text(
                    label: 'GitHub Username (leave blank if signing in via browser)',
                    placeholder: 'e.g. muathrabuouda',
                    default: $defaultUser,
                    required: false
                )
                : $defaultUser;
        }

        // 2. Collect primary organization slug.
        $organization = (string) ($this->option('org') ?: '');
        if ($organization === '') {
            $defaultOrg = $detectedOrg !== '' ? $detectedOrg : ($existingCreds['organization'] ?? $username);
            $organization = $this->input->isInteractive()
                ? text(
                    label: 'GitHub Organization Slug (Main Project)',
                    placeholder: 'e.g. ugarit-web or your-company-org',
                    default: $defaultOrg,
                    required: true
                )
                : $defaultOrg;
        }

        // 3. Collect target organization slug for standalone artifact repositories.
        $artifactsOrg = (string) ($this->option('artifacts-org') ?: '');
        if ($artifactsOrg === '') {
            $configuredArtifactsOrg = (string) config('artifacts.git.artifacts_organization', '');
            if ($this->input->isInteractive()) {
                $sameOrg = confirm(
                    label: "Publish standalone artifact repositories under the same organization [{$organization}]?",
                    default: $configuredArtifactsOrg === '' || $configuredArtifactsOrg === $organization
                );
                $artifactsOrg = $sameOrg
                    ? $organization
                    : text(
                        label: 'GitHub Organization Slug for Artifacts',
                        placeholder: 'e.g. ugarit-artifacts',
                        default: $configuredArtifactsOrg ?: "{$organization}-artifacts",
                        required: true
                    );
            } else {
                $artifactsOrg = $configuredArtifactsOrg !== '' ? $configuredArtifactsOrg : $organization;
            }
        }

        // 4. Collect optional repository prefix and visibility.
        $repoPrefix = $this->option('prefix');
        if ($repoPrefix === null) {
            $defaultPrefix = (string) config('artifacts.git.repo_prefix', '');
            $repoPrefix = $this->input->isInteractive()
                ? text(
                    label: 'Optional Artifact Repository Prefix (leave blank for none)',
                    placeholder: 'e.g. artifact-',
                    default: $defaultPrefix
                )
                : $defaultPrefix;
        }

        $visibility = (string) ($this->option('visibility') ?: '');
        if (! in_array($visibility, ['private', 'public'], true)) {
            $defaultVis = (string) config('artifacts.git.visibility', 'private');
            $visibility = $this->input->isInteractive()
                ? (string) select(
                    label: 'Default visibility for newly created artifact repositories',
                    options: [
                        'private' => 'Private (Enterprise / Internal Organization)',
                        'public' => 'Public (Open-Source / Packagist)',
                    ],
                    default: in_array($defaultVis, ['private', 'public'], true) ? $defaultVis : 'private'
                )
                : (in_array($defaultVis, ['private', 'public'], true) ? $defaultVis : 'private');
        }

        // 5. Authenticate via GitHub browser Device Flow or Personal Access Token.
        $token = (string) ($this->option('token') ?: '');
        $clientId = trim((string) ($this->option('client-id') ?: env('UGARIT_GITHUB_CLIENT_ID', GitHubOrganizationClient::DEFAULT_OAUTH_CLIENT_ID)));

        if ($token === '' && $this->input->isInteractive()) {
            $authMethod = $useBrowserOption ? 'browser' : 'token';

            // Offer browser sign-in when an OAuth Client ID is configured or explicitly requested.
            if (! $useBrowserOption && $clientId !== '') {
                $authMethod = (string) select(
                    label: "How would you like to authenticate with GitHub for [{$organization}]?",
                    options: [
                        'browser' => 'Browser sign-in (GitHub OAuth Device Flow — recommended)',
                        'token' => 'Personal Access Token (PAT / Fine-Grained Token)',
                    ],
                    default: 'browser'
                );
            }

            if ($authMethod === 'browser') {
                if ($clientId === '') {
                    $clientId = trim((string) text(
                        label: 'GitHub OAuth App Client ID (Device Flow enabled)',
                        placeholder: 'Ov23li...',
                        required: true
                    ));
                }

                try {
                    $token = $this->authenticateViaBrowser($github, $clientId);
                } catch (\Throwable $e) {
                    $this->components->error($e->getMessage());

                    return self::FAILURE;
                }
            } else {
                $token = password(
                    label: "GitHub Token for [{$organization}] (repo & org access)",
                    required: ($existingCreds['token'] ?? '') === ''
                );
            }
        }

        if ($token === '' && ($existingCreds['token'] ?? '') !== '') {
            $token = $existingCreds['token'];
        }

        if ($organization === '' || $token === '') {
            $this->components->error('GitHub organization and authentication token are required.');

            return self::FAILURE;
        }

        // 6. Verify token and organization access live against GitHub REST API unless skipped.
        if (! $this->option('skip-verify')) {
            try {
                $profile = $github->verifyToken($token);
                if ($username === '') {
                    $username = $profile['login'];
                }
                $orgInfo = $github->verifyOrganization($organization, $token);

                if ($artifactsOrg !== $organization) {
                    $github->verifyOrganization($artifactsOrg, $token);
                }

                $this->components->info(
                    sprintf('Verified GitHub identity [%s] with access to %s [%s].', $profile['login'], $orgInfo['type'], $orgInfo['login'])
                );
            } catch (\Throwable $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }
        }

        if ($username === '') {
            $this->components->error('GitHub username is required when --skip-verify is enabled.');

            return self::FAILURE;
        }

        // 7. Persist secret credentials outside version control.
        $packagistUser = (string) ($this->option('packagist-user') ?: ($existingCreds['packagist_username'] ?? ''));
        $packagistToken = (string) ($this->option('packagist-token') ?: ($existingCreds['packagist_token'] ?? ''));
        $storeMode = strtolower((string) $this->option('store'));

        if ($storeMode === 'env') {
            $envVars = [
                'UGARIT_GIT_USERNAME' => $username,
                'UGARIT_GIT_ORG' => $organization,
                'UGARIT_GIT_ARTIFACTS_ORG' => $artifactsOrg,
                'UGARIT_GIT_TOKEN' => $token,
            ];
            if ($packagistUser !== '') {
                $envVars['PACKAGIST_USERNAME'] = $packagistUser;
            }
            if ($packagistToken !== '') {
                $envVars['PACKAGIST_API_TOKEN'] = $packagistToken;
            }
            $credentialStore->writeProjectEnv($basePath, $envVars);
            $this->components->twoColumnDetail('Credential Storage', '.env (protected by .gitignore)');
        } else {
            $extra = ['artifacts_organization' => $artifactsOrg];
            if ($packagistUser !== '') {
                $extra['packagist_username'] = $packagistUser;
            }
            if ($packagistToken !== '') {
                $extra['packagist_token'] = $packagistToken;
            }
            $savedPath = $credentialStore->saveGlobalCredentials($organization, $username, $token, $extra);

            if ($artifactsOrg !== $organization) {
                $credentialStore->saveGlobalCredentials($artifactsOrg, $username, $token, $extra);
            }

            $this->components->twoColumnDetail('Credential Storage', $savedPath);
        }

        // 8. Synchronize non-secret Git organization metadata in config/artifacts.php if present.
        $this->updateArtifactsConfig($basePath, $organization, $artifactsOrg, (string) $repoPrefix, $visibility);

        $this->components->twoColumnDetail('Main Organization', $organization);
        $this->components->twoColumnDetail('Artifacts Organization', $artifactsOrg);
        $this->components->twoColumnDetail('Repository Prefix', $repoPrefix !== '' ? (string) $repoPrefix : '(none)');
        $this->components->twoColumnDetail('Default Visibility', $visibility);
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Run the GitHub OAuth Device Flow, open the user's browser, and poll for an access token.
     *
     * @param  \Heritage\Foundation\Git\GitHubOrganizationClient  $github
     * @param  string  $clientId
     * @return string Issued GitHub OAuth access token.
     */
    protected function authenticateViaBrowser(GitHubOrganizationClient $github, string $clientId): string
    {
        $device = $github->requestDeviceCode($clientId, 'repo read:org workflow');

        $this->newLine();
        $this->components->info('One-time GitHub browser authorization:');
        $this->components->twoColumnDetail('Verification URL', $device['verification_uri']);
        $this->components->twoColumnDetail('One-Time Code', $device['user_code']);
        $this->newLine();

        // Attempt to open the verification URL in the user's default system browser.
        $this->openBrowser($device['verification_uri']);

        $this->components->info('Waiting for you to authorize Ugarit in your browser...');

        return $github->pollDeviceAccessToken(
            $clientId,
            $device['device_code'],
            $device['interval'],
            $device['expires_in']
        );
    }

    /**
     * Open a URL in the operating system's default web browser (best-effort, non-blocking).
     *
     * @param  string  $url
     * @return void
     */
    protected function openBrowser(string $url): void
    {
        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return;
        }

        $escaped = escapeshellarg($url);

        if (PHP_OS_FAMILY === 'Windows') {
            @pclose(@popen("start \"\" {$escaped}", 'r'));
        } elseif (PHP_OS_FAMILY === 'Darwin') {
            @pclose(@popen("open {$escaped} >/dev/null 2>&1 &", 'r'));
        } else {
            @pclose(@popen("xdg-open {$escaped} >/dev/null 2>&1 &", 'r'));
        }
    }

    /**
     * Update non-secret Git metadata keys inside config/artifacts.php when the file exists.
     *
     * @param  string  $basePath
     * @param  string  $organization
     * @param  string  $artifactsOrg
     * @param  string  $repoPrefix
     * @param  string  $visibility
     * @return void
     */
    protected function updateArtifactsConfig(
        string $basePath,
        string $organization,
        string $artifactsOrg,
        string $repoPrefix,
        string $visibility
    ): void {
        $configFile = rtrim($basePath, '/\\').DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'artifacts.php';

        if (! is_file($configFile)) {
            return;
        }

        $contents = (string) file_get_contents($configFile);

        // Update existing git keys if the 'git' block already exists in config/artifacts.php.
        if (str_contains($contents, "'git' =>")) {
            $replacements = [
                "/('organization'\s*=>\s*env\('UGARIT_GIT_ORG',\s*)'[^']*'\)/" => "$1'{$organization}')",
                "/('artifacts_organization'\s*=>\s*env\('UGARIT_GIT_ARTIFACTS_ORG',\s*)'[^']*'\)/" => "$1'{$artifactsOrg}')",
                "/('artifacts_organization'\s*=>\s*env\('UGARIT_GIT_ARTIFACTS_ORG',\s*env\('UGARIT_GIT_ORG',\s*)'[^']*'\)\)/" => "$1'{$artifactsOrg}'))",
                "/('repo_prefix'\s*=>\s*env\('UGARIT_GIT_REPO_PREFIX',\s*)'[^']*'\)/" => "$1'{$repoPrefix}')",
                "/('visibility'\s*=>\s*env\('UGARIT_GIT_VISIBILITY',\s*)'[^']*'\)/" => "$1'{$visibility}')",
            ];

            foreach ($replacements as $pattern => $replacement) {
                $contents = (string) preg_replace($pattern, $replacement, $contents);
            }

            file_put_contents($configFile, $contents);
        }
    }
}

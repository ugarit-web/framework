<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspaceTagCommand
 *
 * Release Tagging operation only: creates and pushes an immutable `vX.YY.ZZ` annotated
 * tag onto a mapped remote repository. Strictly separated from Development Push and Packagist.
 */
#[AsCommand(name: 'workspace:tag')]
class WorkspaceTagCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:tag
                    {prefix : The workspace prefix to tag (e.g. packages/framework)}
                    {version : Release version following X.YY.ZZ (e.g. 1.06.00)}
                    {--dry-run : Preview tag creation without pushing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create and push an immutable vX.YY.ZZ release tag on a mapped repository';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $manager = new WorkspaceManager($this->ugarit->basePath());

        try {
            $res = $manager->sync()->tag(
                $this->ugarit->basePath(),
                $manager->config(),
                (string) $this->argument('prefix'),
                (string) $this->argument('version'),
                (bool) $this->option('dry-run')
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($res['dry_run']) {
            $this->components->warn("[DRY-RUN] Would create and push tag [{$res['tag']}] on [{$res['repo']}].");

            return self::SUCCESS;
        }

        $this->components->info(sprintf(
            'Created and pushed immutable tag [%s] on [%s] (%s).',
            $res['tag'],
            $res['repo'],
            substr((string) $res['target_sha'], 0, 7)
        ));

        return self::SUCCESS;
    }
}

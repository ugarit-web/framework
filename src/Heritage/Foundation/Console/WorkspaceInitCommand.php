<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspaceInitCommand
 *
 * Thin CLI wrapper delegating central umbrella monorepo initialization to WorkspaceManager.
 */
#[AsCommand(name: 'workspace:init')]
class WorkspaceInitCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:init
                    {--org=ugarit-lab : Name of the GitHub organization owning the central monorepo}
                    {--project=ugarit-workspace : Repository name of the central monorepo}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Initialize workspace.json and .ugarit/ state metadata for the central monorepo';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $manager = new WorkspaceManager($this->ugarit->basePath());

        try {
            $path = $manager->init(
                (string) $this->option('org'),
                (string) $this->option('project')
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("Workspace initialized at [{$path}].");
        $this->components->twoColumnDetail('State Store', '.ugarit/workspace-state.json');
        $this->components->twoColumnDetail('Lock File', '.ugarit/workspace.lock (gitignored)');

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspacePullCommand
 *
 * Thin CLI wrapper pulling upstream repository updates into the central monorepo via `git subtree`.
 */
#[AsCommand(name: 'workspace:pull')]
class WorkspacePullCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:pull
                    {prefix? : Single workspace prefix to import or pull}
                    {--all : Import or pull all mapped repositories in workspace.json}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Pull upstream commits into the central monorepo via git subtree';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $prefix = $this->argument('prefix') ? (string) $this->argument('prefix') : null;
        $all = (bool) $this->option('all');

        if ($prefix === null && ! $all) {
            $this->components->error('Specify a prefix or pass [--all].');

            return self::FAILURE;
        }

        $manager = new WorkspaceManager($this->ugarit->basePath());

        try {
            $results = $manager->sync()->pull(
                $this->ugarit->basePath(),
                $manager->config(),
                $all ? null : $prefix
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($results as $r) {
            $this->components->twoColumnDetail($r['prefix'], sprintf('<fg=green;options=bold>%s</> (%s)', $r['action'], substr($r['tree_sha'], 0, 7)));
        }

        return self::SUCCESS;
    }
}

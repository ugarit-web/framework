<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspaceStatusCommand
 *
 * Thin CLI wrapper displaying subtree sync state across all repositories in `workspace.json`.
 */
#[AsCommand(name: 'workspace:status')]
class WorkspaceStatusCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:status
                    {--json : Output workspace synchronization status as JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show synchronization status for all repositories in workspace.json';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $manager = new WorkspaceManager($this->ugarit->basePath());

        try {
            $rows = $manager->status();
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($rows === []) {
            $this->components->warn('No repository mappings defined in workspace.json.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info(sprintf('Workspace Synchronization Status (%d mapped repositories)', count($rows)));
        $this->table(
            ['Prefix', 'Type', 'Target Repo', 'Last Tree', 'Current Tree', 'Status'],
            array_map(static fn (array $r): array => [
                $r['prefix'],
                $r['type'],
                $r['repo'],
                $r['last_tree_sha'],
                $r['current_tree_sha'],
                $r['status'],
            ], $rows)
        );
        $this->newLine();

        return self::SUCCESS;
    }
}

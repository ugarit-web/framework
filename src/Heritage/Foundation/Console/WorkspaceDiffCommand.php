<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspaceDiffCommand
 *
 * Thin CLI wrapper showing tree-based file diffs (`A`, `M`, `D`, `R`) for mapped prefixes.
 */
#[AsCommand(name: 'workspace:diff')]
class WorkspaceDiffCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:diff
                    {prefix? : Optional single workspace prefix to inspect}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show file additions, edits, deletions, and renames since last sync';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $manager = new WorkspaceManager($this->ugarit->basePath());
        $prefix = $this->argument('prefix') ? (string) $this->argument('prefix') : null;

        try {
            $diffs = $manager->diff($prefix);
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($diffs as $key => $lines) {
            if ($lines === []) {
                $this->components->twoColumnDetail($key, 'UNCHANGED');

                continue;
            }

            $this->components->info(sprintf('[%s] %d changed file(s):', $key, count($lines)));
            foreach ($lines as $line) {
                $this->line('  '.$line);
            }
        }

        return self::SUCCESS;
    }
}

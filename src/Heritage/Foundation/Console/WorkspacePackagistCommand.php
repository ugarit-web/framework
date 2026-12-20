<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspacePackagistCommand
 *
 * Packagist Publishing operation only: triggers metadata synchronization on Packagist
 * for public mapped repositories. Strictly separated from Development Push and Tagging.
 */
#[AsCommand(name: 'workspace:packagist')]
class WorkspacePackagistCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:packagist
                    {prefix? : Optional single workspace prefix to sync with Packagist}
                    {--all : Sync all public repositories that declare a packagist slug}
                    {--dry-run : Preview Packagist sync operations without making API requests}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchronize public mapped repositories with the Packagist API';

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
            $results = $manager->sync()->syncPackagist(
                $manager->config(),
                $all ? null : $prefix,
                (bool) $this->option('dry-run')
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($results as $r) {
            $this->components->twoColumnDetail("{$r['prefix']} ({$r['packagist']})", $r['status']);
        }

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceConfig;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspaceValidateCommand
 *
 * Thin CLI wrapper validating `workspace.json` schema, prefix isolation, and repository URLs.
 */
#[AsCommand(name: 'workspace:validate')]
class WorkspaceValidateCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:validate';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Validate workspace.json schema, prefixes, and repository mappings';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        try {
            $config = WorkspaceConfig::load($this->ugarit->basePath());
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'workspace.json is valid (%s/%s, %d mapping(s)).',
            $config->motherOrg,
            $config->project,
            count($config->mappings)
        ));

        return self::SUCCESS;
    }
}

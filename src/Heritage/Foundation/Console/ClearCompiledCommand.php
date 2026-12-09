<?php

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'clear-compiled')]
class ClearCompiledCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clear-compiled';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remove the compiled class file';

    /**
     * Execute the console command.
     *
     * @return void
     */
    public function handle()
    {
        if (is_file($servicesPath = $this->ugarit->getCachedServicesPath())) {
            @unlink($servicesPath);
        }

        if (is_file($packagesPath = $this->ugarit->getCachedPackagesPath())) {
            @unlink($packagesPath);
        }

        if (is_file($artifactsPath = $this->ugarit->getCachedArtifactsPath())) {
            @unlink($artifactsPath);
        }

        $this->components->info('Compiled services, packages, and artifacts files removed successfully.');
    }
}

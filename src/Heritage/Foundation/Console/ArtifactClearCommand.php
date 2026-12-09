<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Console command that removes the cached modular artifacts manifest
 * (`bootstrap/cache/artifacts.php`).
 */
#[AsCommand(name: 'artifact:clear')]
class ArtifactClearCommand extends Command
{
    /**
     * The console command signature.
     *
     * @var string
     */
    protected $signature = 'artifact:clear';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remove the cached modular artifacts manifest file';

    /**
     * Execute the console command.
     *
     * @return int  Exit status code.
     */
    public function handle(): int
    {
        $path = $this->ugarit->getCachedArtifactsPath();

        if (is_file($path)) {
            @unlink($path);
        }

        $this->components->info('Artifact cache cleared successfully.');

        return self::SUCCESS;
    }
}

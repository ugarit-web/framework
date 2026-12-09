<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\ArtifactManifest;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Console command that builds and persists the cached modular artifacts manifest
 * (`bootstrap/cache/artifacts.php`) so HTTP requests and CLI commands skip live
 * filesystem scanning and resource discovery.
 */
#[AsCommand(name: 'artifact:cache')]
class ArtifactCacheCommand extends Command
{
    /**
     * The console command signature.
     *
     * @var string
     */
    protected $signature = 'artifact:cache';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a cache file for faster modular artifact discovery';

    /**
     * Execute the console command.
     *
     * @param  \Heritage\Foundation\ArtifactManifest  $manifest  The artifact manifest service.
     * @return int  Exit status code.
     */
    public function handle(ArtifactManifest $manifest): int
    {
        $payload = $manifest->build();
        $count = count($payload['artifacts'] ?? []);

        $this->components->info("Artifacts cached successfully ({$count} discovered).");

        return self::SUCCESS;
    }
}

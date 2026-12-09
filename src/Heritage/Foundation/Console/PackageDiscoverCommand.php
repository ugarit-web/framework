<?php

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\ArtifactManifest;
use Heritage\Foundation\PackageManifest;
use Heritage\Support\Collection;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'package:discover')]
class PackageDiscoverCommand extends Command
{
    /**
     * The console command signature.
     *
     * @var string
     */
    protected $signature = 'package:discover';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Rebuild the cached package and artifact manifests';

    /**
     * Execute the console command.
     *
     * @param  \Heritage\Foundation\PackageManifest  $manifest
     * @param  \Heritage\Foundation\ArtifactManifest  $artifacts
     * @return void
     */
    public function handle(PackageManifest $manifest, ArtifactManifest $artifacts)
    {
        $this->components->info('Discovering packages');

        $manifest->build();

        (new Collection($manifest->manifest))
            ->keys()
            ->each(fn ($description) => $this->components->task($description))
            ->whenNotEmpty(fn () => $this->newLine());

        // Also rebuild the cached modular artifacts manifest so CLI and HTTP boots skip scanning.
        $artifacts->build();
    }
}

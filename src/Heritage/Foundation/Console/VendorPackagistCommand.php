<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\VendorRepoScanner;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class VendorPackagistCommand
 *
 * Packagist Publishing only for linked Ugarit repositories under `vendor/`.
 */
#[AsCommand(name: 'vendor:packagist')]
class VendorPackagistCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vendor:packagist
                    {package? : Optional vendor package name or short slug}
                    {--all : Sync all discovered vendor repositories with Packagist}
                    {--dry-run : Preview Packagist API sync operations without sending requests}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchronize linked Ugarit vendor/ repositories with the Packagist API';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $pkg = $this->argument('package') ? (string) $this->argument('package') : null;
        $all = (bool) $this->option('all');

        if ($pkg === null && ! $all) {
            $this->components->error('Specify a package name or pass [--all].');

            return self::FAILURE;
        }

        $scanner = new VendorRepoScanner;

        try {
            $results = $scanner->syncPackagist($this->ugarit->basePath(), $all ? null : $pkg, (bool) $this->option('dry-run'));
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($results as $r) {
            $this->components->twoColumnDetail($r['package'], $r['status']);
        }

        return self::SUCCESS;
    }
}

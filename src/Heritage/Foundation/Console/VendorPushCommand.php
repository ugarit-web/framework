<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\VendorRepoScanner;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class VendorPushCommand
 *
 * Development Push only for Git-backed Ugarit repositories discovered under `vendor/`.
 * Never creates tags and never publishes to Packagist.
 */
#[AsCommand(name: 'vendor:push')]
class VendorPushCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vendor:push
                    {package? : Optional vendor package name or short slug}
                    {--changed : Inspect/push only repositories with changes or ahead commits}
                    {--dry-run : Preview push operations without touching remotes}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Push ahead commits for linked Ugarit vendor/ repositories (code only)';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $pkg = $this->argument('package') ? (string) $this->argument('package') : null;
        $changed = (bool) $this->option('changed');
        $dryRun = (bool) $this->option('dry-run');

        if ($pkg === null && ! $changed) {
            $this->components->error('Specify a package name or pass [--changed].');

            return self::FAILURE;
        }

        $scanner = new VendorRepoScanner;

        try {
            $results = $scanner->push($this->ugarit->basePath(), $pkg, $changed, $dryRun);
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->components->warn('[DRY-RUN] No commits will be pushed. No remote mutations will occur.');
        }

        if ($results === []) {
            $this->components->info('All discovered vendor repositories are clean and up to date.');

            return self::SUCCESS;
        }

        $this->table(
            ['Package', 'Branch', 'Ahead', 'Action', 'Detail'],
            array_map(static fn (array $r): array => [
                $r['package'],
                $r['branch'],
                (string) $r['ahead'],
                $r['action'],
                $r['detail'],
            ], $results)
        );

        return self::SUCCESS;
    }
}

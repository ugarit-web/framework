<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\VendorRepoScanner;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class VendorStatusCommand
 *
 * Automatically scans all Git-backed Ugarit packages and artifacts under `vendor/`
 * (resolving symlinks and Windows junctions) without requiring any manual list.
 */
#[AsCommand(name: 'vendor:status')]
class VendorStatusCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vendor:status
                    {--changed : Show only repositories with uncommitted edits or ahead commits}
                    {--json : Output discovered vendor repository statuses as JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Automatically scan Git status of Ugarit packages and artifacts in vendor/';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $scanner = new VendorRepoScanner;
        $repos = $scanner->discover($this->ugarit->basePath());

        if ($this->option('changed')) {
            $repos = array_values(array_filter(
                $repos,
                static fn (array $r): bool => $r['dirty'] || $r['ahead'] > 0 || ! $r['token_free']
            ));
        }

        if ($this->option('json')) {
            $this->output->writeln((string) json_encode($repos, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($repos === []) {
            $this->components->info('No matching Git-backed Ugarit repositories found (or all are clean).');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->components->info(sprintf('Discovered [%d] Git-backed Ugarit vendor repository(ies)', count($repos)));
        $this->table(
            ['Package', 'Link', 'Branch', 'Ahead', 'Status', 'Real Path'],
            array_map(static fn (array $r): array => [
                $r['package'],
                $r['is_symlink'] ? 'symlink' : 'source',
                $r['branch'],
                (string) $r['ahead'],
                $r['status'],
                $r['real_path'],
            ], $repos)
        );
        $this->newLine();

        return self::SUCCESS;
    }
}

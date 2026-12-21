<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\VendorRepoScanner;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class VendorDiffCommand
 *
 * Displays `git status --short` and `git diff` for any Ugarit repository under `vendor/`.
 */
#[AsCommand(name: 'vendor:diff')]
class VendorDiffCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vendor:diff
                    {package : Vendor package name (e.g. ugarit/framework) or short slug (e.g. framework)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Show uncommitted Git diff for a linked Ugarit package or artifact in vendor/';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $scanner = new VendorRepoScanner;

        try {
            $res = $scanner->diff($this->ugarit->basePath(), (string) $this->argument('package'));
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$res['package']} ({$res['real_path']})");

        if ($res['status'] === '' && trim($res['diff']) === '') {
            $this->line('  Clean (no uncommitted changes).');

            return self::SUCCESS;
        }

        if ($res['status'] !== '') {
            $this->line($res['status']);
        }
        if (trim($res['diff']) !== '') {
            $this->newLine();
            $this->line($res['diff']);
        }

        return self::SUCCESS;
    }
}

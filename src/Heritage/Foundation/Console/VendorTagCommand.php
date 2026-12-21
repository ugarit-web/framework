<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\VendorRepoScanner;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class VendorTagCommand
 *
 * Release Tagging only for a linked Ugarit repository under `vendor/`.
 * Creates and pushes an immutable `vX.YY.ZZ` annotated tag.
 */
#[AsCommand(name: 'vendor:tag')]
class VendorTagCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'vendor:tag
                    {package : Vendor package name or short slug}
                    {version : Release version following X.YY.ZZ (e.g. 1.06.01)}
                    {--dry-run : Preview tag creation without pushing}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create and push an immutable vX.YY.ZZ release tag for a vendor/ repository';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $scanner = new VendorRepoScanner;

        try {
            $res = $scanner->tag(
                $this->ugarit->basePath(),
                (string) $this->argument('package'),
                (string) $this->argument('version'),
                (bool) $this->option('dry-run')
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->twoColumnDetail($res['package'], "{$res['action']} ({$res['tag']})");

        return self::SUCCESS;
    }
}

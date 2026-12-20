<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspacePushCommand
 *
 * Development Push command only: synchronizes branch commits for changed (or selected)
 * monorepo prefixes to their target GitHub repositories. Supports `--dry-run` simulation
 * and `--resume` recovery. Never creates release tags and never publishes to Packagist.
 */
#[AsCommand(name: 'workspace:push')]
class WorkspacePushCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:push
                    {prefix? : Optional single workspace prefix to push}
                    {--changed : Push only prefixes whose subtree tree SHA changed since last sync}
                    {--dry-run : Preview affected repositories and diffs without mutating remotes or state}
                    {--resume : Resume an interrupted batch skipping already-completed repositories}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Push changed monorepo prefixes to target Git repositories (code only, no tags/Packagist)';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $manager = new WorkspaceManager($this->ugarit->basePath());
        $prefix = $this->argument('prefix') ? (string) $this->argument('prefix') : null;
        $changed = (bool) $this->option('changed');
        $dryRun = (bool) $this->option('dry-run');
        $resume = (bool) $this->option('resume');

        if ($prefix === null && ! $changed && ! $resume) {
            $this->components->error('Specify a prefix, pass [--changed], or pass [--resume].');

            return self::FAILURE;
        }

        try {
            $outcome = $manager->sync()->push(
                $this->ugarit->basePath(),
                $manager->config(),
                $prefix,
                $changed,
                $dryRun,
                $resume
            );
        } catch (\Throwable $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($outcome['dry_run']) {
            $this->components->warn('[DRY-RUN] No commits will be pushed. No remote mutations will occur.');
        }

        $this->table(
            ['Prefix', 'Last Tree', 'New Tree', 'Changed Files', 'Target Remote', 'Action'],
            array_map(static fn (array $r): array => [
                $r['prefix'],
                isset($r['last_tree_sha']) ? substr((string) $r['last_tree_sha'], 0, 7) : '-',
                isset($r['new_tree_sha']) ? substr((string) $r['new_tree_sha'], 0, 7) : '-',
                (string) ($r['diff_count'] ?? 0),
                $r['repo'],
                $r['action'],
            ], $outcome['results'])
        );

        return self::SUCCESS;
    }
}

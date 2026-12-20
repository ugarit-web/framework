<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console;

use Heritage\Console\Command;
use Heritage\Foundation\Workspace\WorkspaceManager;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Class WorkspaceDoctorCommand
 *
 * Thin CLI wrapper running health, lock, secret-hygiene, and remote reachability diagnostics.
 */
#[AsCommand(name: 'workspace:doctor')]
class WorkspaceDoctorCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'workspace:doctor
                    {--offline : Skip live remote repository reachability checks}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Diagnose Git hygiene, locks, pending resume batches, and remote access';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $manager = new WorkspaceManager($this->ugarit->basePath());
        $checks = $manager->doctor(! (bool) $this->option('offline'));
        $allPassed = true;

        $this->newLine();
        foreach ($checks as $check) {
            $badge = $check['ok']
                ? '<fg=green;options=bold>PASS</>'
                : '<fg=red;options=bold>FAIL</>';
            $this->components->twoColumnDetail($check['check'], "{$badge} — {$check['detail']}");
            if (! $check['ok']) {
                $allPassed = false;
            }
        }
        $this->newLine();

        return $allPassed ? self::SUCCESS : self::FAILURE;
    }
}

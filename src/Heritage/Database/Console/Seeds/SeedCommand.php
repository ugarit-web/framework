<?php

namespace Heritage\Database\Console\Seeds;

use Heritage\Console\Command;
use Heritage\Console\ConfirmableTrait;
use Heritage\Console\Prohibitable;
use Heritage\Database\ConnectionResolverInterface as Resolver;
use Heritage\Database\Eloquent\Model;
use Heritage\Support\Artifact;
use Heritage\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'db:seed')]
class SeedCommand extends Command
{
    use ConfirmableTrait, Prohibitable;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'db:seed
                    {class? : The class name of the root seeder}
                    {--class=Database\\Seeders\\DatabaseSeeder : The class name of the root seeder}
                    {--artifact= : The specific domain artifact to seed}
                    {--database= : The database connection to seed}
                    {--force : Force the operation to run when in production}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Seed the database with records';

    /**
     * The connection resolver instance.
     *
     * @var \Heritage\Database\ConnectionResolverInterface
     */
    protected $resolver;

    /**
     * Create a new database seed command instance.
     *
     * @param  \Heritage\Database\ConnectionResolverInterface  $resolver
     */
    public function __construct(Resolver $resolver)
    {
        parent::__construct();

        $this->resolver = $resolver;
    }

    /**
     * Execute the console command.
     *
     * Runs either a specific artifact seeder, an explicit seeder class, the legacy
     * root DatabaseSeeder when present, or automatically discovers and executes
     * all enabled modular artifact seeders in topological dependency order.
     *
     * @return int
     */
    public function handle()
    {
        if ($this->isProhibited() || ! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->components->info('Seeding database.');

        $previousConnection = $this->resolver->getDefaultConnection();

        $this->resolver->setDefaultConnection($this->getDatabase());

        try {
            // When no explicit --artifact or custom seeder class is requested and no root
            // DatabaseSeeder exists, automatically seed all enabled artifacts topologically.
            if ($this->shouldAutoDiscoverArtifactSeeders()) {
                $this->seedDiscoveredArtifacts();

                return self::SUCCESS;
            }

            $seeder = $this->getSeeder();

            $requestedClass = $this->input->getArgument('class') ?? $this->input->getOption('class');

            $shouldReportProgress = ! in_array($requestedClass, [
                'Database\\Seeders\\DatabaseSeeder', 'DatabaseSeeder',
            ]);

            $this->runSeederInstance($seeder, $shouldReportProgress);
        } finally {
            if ($previousConnection) {
                $this->resolver->setDefaultConnection($previousConnection);
            }
        }

        return self::SUCCESS;
    }

    /**
     * Determine whether the command should auto-discover and run artifact seeders.
     *
     * Returns true when the caller did not specify --artifact or a custom class,
     * and neither Database\Seeders\DatabaseSeeder nor DatabaseSeeder exists.
     *
     * @return bool
     */
    protected function shouldAutoDiscoverArtifactSeeders(): bool
    {
        if ($this->input->getOption('artifact')) {
            return false;
        }

        $requestedClass = $this->input->getArgument('class') ?? $this->input->getOption('class');

        $isDefaultRootSeeder = in_array($requestedClass, [
            'Database\\Seeders\\DatabaseSeeder',
            'DatabaseSeeder',
            null,
            '',
        ], true);

        if (! $isDefaultRootSeeder) {
            return false;
        }

        return ! class_exists('Database\\Seeders\\DatabaseSeeder')
            && ! class_exists('DatabaseSeeder');
    }

    /**
     * Discover all enabled modular artifacts, topologically sort them by art.php $requires,
     * and execute each artifact's primary seeder class if present.
     *
     * @return void
     */
    protected function seedDiscoveredArtifacts(): void
    {
        $seeders = $this->resolveTopologicalArtifactSeeders();

        if (empty($seeders)) {
            $this->components->warn('No enabled artifact seeders were discovered.');

            return;
        }

        foreach ($seeders as $seederClass) {
            $seeder = $this->ugarit->make($seederClass)
                ->setContainer($this->ugarit)
                ->setCommand($this);

            $this->runSeederInstance($seeder, true);
        }
    }

    /**
     * Execute a single seeder instance inside Model::unguarded with optional progress output.
     *
     * @param  \Heritage\Database\Seeder  $seeder
     * @param  bool  $shouldReportProgress
     * @return void
     */
    protected function runSeederInstance($seeder, bool $shouldReportProgress): void
    {
        if ($shouldReportProgress) {
            $this->components->twoColumnDetail(
                get_class($seeder), '<fg=yellow;options=bold>RUNNING</>'
            );
        }

        $startTime = microtime(true);

        Model::unguarded(function () use ($seeder) {
            $seeder->__invoke();
        });

        if ($shouldReportProgress) {
            $runTime = number_format((microtime(true) - $startTime) * 1000);

            $this->components->twoColumnDetail(
                get_class($seeder), "<fg=gray>$runTime ms</> <fg=green;options=bold>DONE</>"
            );

            $this->newLine();
        }
    }

    /**
     * Resolve enabled artifact seeder classes sorted topologically by art.php $requires.
     *
     * @return array<int, class-string<\Heritage\Database\Seeder>>
     */
    protected function resolveTopologicalArtifactSeeders(): array
    {
        $config = $this->ugarit->bound('config') ? $this->ugarit->make('config') : null;

        if ($config && ! $config->get('artifacts.enabled', true)) {
            return [];
        }

        $roots = method_exists($this->ugarit, 'artifactSearchRoots')
            ? $this->ugarit->artifactSearchRoots()
            : [];

        if ($roots === []) {
            $artifactsPath = $config
                ? (string) $config->get('artifacts.path', $this->ugarit->basePath('artifacts'))
                : $this->ugarit->basePath('artifacts');
            if (is_dir($artifactsPath)) {
                $roots[] = ['path' => $artifactsPath, 'source' => 'monorepo'];
            }
        }

        if ($roots === []) {
            return [];
        }

        $toggles = $config ? (array) $config->get('artifacts.artifacts', []) : [];
        $manifests = [];

        // Scan vendor and local artifact roots in order so local monorepo artifacts override vendor entries.
        foreach ($roots as $rootInfo) {
            $entries = scandir($rootInfo['path']) ?: [];
            sort($entries);

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                    continue;
                }

                $dir = $rootInfo['path'].DIRECTORY_SEPARATOR.$entry;

                if (! is_dir($dir)) {
                    continue;
                }

                $manifestPath = $dir.DIRECTORY_SEPARATOR.'art.php';

                if (! is_file($manifestPath)) {
                    continue;
                }

                $manifest = require $manifestPath;

                if (! $manifest instanceof Artifact) {
                    continue;
                }

                $slug = $manifest->id ?: $entry;

                // Respect explicit artifact disable flags in config/artifacts.php.
                if (array_key_exists($slug, $toggles) && $toggles[$slug] === false) {
                    unset($manifests[$slug]);
                    continue;
                }

                if (array_key_exists($entry, $toggles) && $toggles[$entry] === false) {
                    unset($manifests[$slug]);
                    continue;
                }

                // Extract dependency artifact slugs from capability requirements (e.g. "i18n.languages" -> "i18n").
                $dependencies = [];
                foreach ($manifest->requires as $requirement) {
                    $depSlug = Str::before((string) $requirement, '.');
                    if ($depSlug !== '' && $depSlug !== $slug) {
                        $dependencies[] = $depSlug;
                    }
                }

                $manifests[$slug] = array_values(array_unique($dependencies));
            }
        }

        // Topologically sort artifact slugs using depth-first traversal with cycle protection.
        $sortedSlugs = [];
        $visited = [];
        $visiting = [];

        $visit = function (string $slug) use (&$visit, &$manifests, &$sortedSlugs, &$visited, &$visiting): void {
            if (isset($visited[$slug]) || isset($visiting[$slug])) {
                return;
            }

            $visiting[$slug] = true;

            foreach ($manifests[$slug] ?? [] as $dependency) {
                if (isset($manifests[$dependency])) {
                    $visit($dependency);
                }
            }

            unset($visiting[$slug]);
            $visited[$slug] = true;
            $sortedSlugs[] = $slug;
        };

        foreach (array_keys($manifests) as $slug) {
            $visit($slug);
        }

        // Map each sorted artifact slug to its primary seeder class when one exists.
        $seeders = [];
        foreach ($sortedSlugs as $slug) {
            $seederClass = $this->resolveArtifactSeederClass($slug);

            if ($seederClass !== null) {
                $seeders[] = $seederClass;
            }
        }

        return $seeders;
    }

    /**
     * Resolve the primary seeder class name for a given artifact slug if it exists.
     *
     * @param  string  $artifact
     * @return class-string<\Heritage\Database\Seeder>|null
     */
    protected function resolveArtifactSeederClass(string $artifact): ?string
    {
        $studlyName = Str::studly($artifact);
        $candidates = [
            "Ugarit\\Artifacts\\{$studlyName}\\Database\\Seeders\\{$studlyName}DatabaseSeeder",
            "Ugarit\\Artifacts\\{$studlyName}\\Database\\Seeders\\DatabaseSeeder",
            "Ugarit\\Artifacts\\{$studlyName}\\Database\\Seeders\\{$studlyName}Seeder",
        ];

        foreach ($candidates as $candidate) {
            if (class_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Get a seeder instance from the container.
     *
     * @return \Heritage\Database\Seeder
     */
    protected function getSeeder()
    {
        if ($artifact = $this->input->getOption('artifact')) {
            $resolved = $this->resolveArtifactSeederClass($artifact);
            $studlyName = Str::studly($artifact);
            $class = $resolved ?? "Ugarit\\Artifacts\\{$studlyName}\\Database\\Seeders\\{$studlyName}Seeder";
        } else {
            $class = $this->input->getArgument('class') ?? $this->input->getOption('class');

            if (! str_contains($class, '\\')) {
                $class = 'Database\\Seeders\\'.$class;
            }

            if ($class === 'Database\\Seeders\\DatabaseSeeder' &&
                ! class_exists($class)) {
                $class = 'DatabaseSeeder';
            }
        }

        return $this->ugarit->make($class)
            ->setContainer($this->ugarit)
            ->setCommand($this);
    }

    /**
     * Get the name of the database connection to use.
     *
     * @return string
     */
    protected function getDatabase()
    {
        $database = $this->input->getOption('database');

        return $database ?: $this->ugarit['config']['database.default'];
    }
}

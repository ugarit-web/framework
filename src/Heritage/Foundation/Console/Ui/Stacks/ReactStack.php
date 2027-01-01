<?php

declare(strict_types=1);

namespace Heritage\Foundation\Console\Ui\Stacks;

use Heritage\Foundation\Console\Ui\Blueprint;
use Heritage\Support\Str;

/**
 * The React panel stack: generates modular, decoupled TSX components, dialogs, summaries,
 * and typed tables under `resources/js/artifacts/{artifact}`, matching VueStack's exact
 * visual design, 70-20-10 color tokens, RTL/LTR behavior, and Wayfinder routes.
 */
class ReactStack extends VueStack
{
    /**
     * {@inheritdoc}
     */
    public function name(): string
    {
        return 'react';
    }

    /**
     * {@inheritdoc}
     */
    public function detects(array $dependencies): bool
    {
        return isset($dependencies['react']) || isset($dependencies['@inertiajs/react']);
    }

    /**
     * {@inheritdoc}
     */
    public function iconPackage(): string
    {
        return 'lucide-react';
    }

    /**
     * {@inheritdoc}
     */
    public function panelFiles(string $artifact, string $icon): array
    {
        $replace = [...$this->panelReplacements($artifact), '[[ icon ]]' => $icon];

        return array_map(fn (array $file) => [...$file, 'replace' => $replace], [
            ['path' => 'navigation.ts', 'stub' => 'react/panel/navigation.ts'],
            ['path' => 'layouts/'.Str::studly($artifact).'Layout.tsx', 'stub' => 'react/panel/Layout.tsx'],
            ['path' => 'layouts/index.ts', 'stub' => 'react/panel/layouts.index.ts'],
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function summaryFiles(string $artifact): array
    {
        $replace = $this->panelReplacements($artifact);

        return array_map(fn (array $file) => [...$file, 'replace' => $replace], [
            // Keep the artifact summary page under apps/panel/pages/{artifact} per the Frontend Artifact Law.
            ['path' => "pages/{$artifact}/artifact/Show.tsx", 'stub' => 'react/panel/Show.tsx', 'root' => 'panel'],
            ['path' => 'types/artifact/summary.d.ts', 'stub' => 'react/panel/summary.d.ts'],
        ]);
    }

    /**
     * {@inheritdoc}
     */
    public function panelRegistrations(string $artifact, string $icon, string $group): array
    {
        // React's NavDrilldown and registry handle discovery cleanly without fragile Vue-specific edits.
        return [];
    }

    /**
     * {@inheritdoc}
     */
    public function pageFiles(Blueprint $blueprint, array $operations): array
    {
        $model = Str::kebab($blueprint->model);
        $Model = Str::studly($blueprint->model);
        $has = fn (string $op) => in_array($op, $operations, true);

        $files = [
            ['path' => "types/{$model}/{$model}.d.ts", 'stub' => 'react/pages/types.d.ts'],
            ['path' => "layouts/{$Model}Layout.tsx", 'stub' => 'react/pages/Layout.tsx'],
            // Keep reusable partials decoupled under resources/js/artifacts/{artifact}/partials/{model}.
            ['path' => "partials/{$model}/index.ts", 'stub' => 'react/pages/partials.index.ts'],
        ];

        $map = [
            'index' => ["pages/{$blueprint->artifact}/{$model}/Index.tsx", 'react/pages/Index.tsx'],
            'show' => ["pages/{$blueprint->artifact}/{$model}/Show.tsx", 'react/pages/Show.tsx'],
            'create' => ["pages/{$blueprint->artifact}/{$model}/Create.tsx", 'react/pages/Create.tsx'],
            'edit' => ["pages/{$blueprint->artifact}/{$model}/Edit.tsx", 'react/pages/Edit.tsx'],
        ];

        foreach ($map as $op => [$path, $stub]) {
            if ($has($op)) {
                // Emit Inertia pages under apps/panel/pages/{artifact} instead of inside the artifact kit.
                $files[] = ['path' => $path, 'stub' => $stub, 'root' => 'panel'];
            }
        }

        // Core partials for each enabled operation
        $partials = [
            'index/Index.tsx' => 'index',
            'index/columns.tsx' => 'index',
            'store/Dialog.tsx' => 'create',
            'update/Dialog.tsx' => 'edit',
            'destroy/Dialog.tsx' => 'destroy',
            'show/Dialog.tsx' => 'show',
            'summary/Summary.tsx' => 'show',
        ];

        foreach ($partials as $file => $op) {
            if ($has($op)) {
                $files[] = [
                    'path' => "partials/{$model}/{$file}",
                    'stub' => "react/pages/partials/{$file}",
                ];
            }
        }

        return $files;
    }

    /**
     * {@inheritdoc}
     */
    public function pageReplacements(Blueprint $blueprint, array $operations): array
    {
        $has = fn (string $op) => in_array($op, $operations, true);
        $base = parent::pageReplacements($blueprint, $operations);

        $exports = [];
        $indexPartials = [];

        if ($has('index')) {
            $exports[] = "export { default as Read } from './index/Index';";
            $indexPartials[] = 'Read';
        }
        if ($has('create')) {
            $exports[] = "export { default as StoreDialog } from './store/Dialog';";
            $indexPartials[] = 'StoreDialog';
        }
        if ($has('edit')) {
            $exports[] = "export { default as UpdateDialog } from './update/Dialog';";
        }
        if ($has('destroy')) {
            $exports[] = "export { default as DestroyDialog } from './destroy/Dialog';";
        }
        if ($has('show')) {
            $exports[] = "export { default as ShowDialog } from './show/Dialog';";
            $exports[] = "export { default as Summary } from './summary/Summary';";
        }

        $isTranslatable = $blueprint->isTranslatable();
        $modelKebab = Str::kebab($blueprint->model);
        $plainFields = $this->formatFieldDefinitions($blueprint->editable($blueprint->plain()));
        $translatableFields = $this->formatFieldDefinitions($blueprint->translatable());
        $summaryFields = $this->formatFieldDefinitions($blueprint->editable());

        $storeFeatureImport = $isTranslatable
            ? "import { store as storeFeature } from '@/routes/{$modelKebab}-feature';"
            : "import { store as storeFeature } from '@/routes/{$modelKebab}';";

        return [
            ...$base,
            '[[ partialExports ]]' => implode("\n", $exports),
            '[[ indexPartials ]]' => implode(', ', $indexPartials),
            '[[ plainFields ]]' => $plainFields,
            '[[ translatableFields ]]' => $translatableFields,
            '[[ summaryFields ]]' => $summaryFields,
            '[[ isTranslatable ]]' => $isTranslatable ? 'true' : 'false',
            '[[ storeFeatureImport ]]' => $storeFeatureImport,
        ];
    }

    /**
     * Serialize Blueprint field definitions into a TypeScript array literal for React forms.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return string
     */
    protected function formatFieldDefinitions(array $fields): string
    {
        if ($fields === []) {
            return '[]';
        }

        $items = [];

        foreach ($fields as $field) {
            $props = [
                "name: '".addslashes((string) $field['name'])."'",
                "kind: '".addslashes((string) $field['kind'])."'",
                'required: '.($field['required'] ? 'true' : 'false'),
            ];

            if (! empty($field['nullable'])) {
                $props[] = 'nullable: true';
            }

            if (! empty($field['related'])) {
                $props[] = "related: '".addslashes((string) $field['related'])."'";
            }

            $items[] = '    { '.implode(', ', $props).' }';
        }

        return "[\n".implode(",\n", $items).",\n]";
    }

    /**
     * {@inheritdoc}
     */
    public function navigationEdit(Blueprint $blueprint, string $icon): array
    {
        $modelKebab = Str::kebab($blueprint->model);
        $modelPlural = Str::pluralStudly($blueprint->model);
        $alias = Str::camel($blueprint->model).'Index';

        $item = <<<TS
        {
                title: '{$modelPlural}',
                href: {$alias}().url,
                icon: {$icon},
            }
        TS;

        return [
            'path' => "resources/js/artifacts/{$blueprint->artifact}/navigation.ts",
            'opening' => "/export const {$this->artifactCamel($blueprint->artifact)}Entities = \\(\\): [\\w]+\\[\\] => \\[/",
            'key' => "href: {$alias}()",
            'item' => $item,
            'place' => 'end',
            'trailingComma' => true,
            'icons' => [$icon],
            'imports' => [
                "from '@/routes/{$modelKebab}'" => "import { index as {$alias} } from '@/routes/{$modelKebab}';",
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    public function componentFiles(string $type, string $path, string $importPath, ?Blueprint $blueprint): array
    {
        $replace = [
            '[[ name ]]' => Str::studly(basename($path)),
            '[[ importPath ]]' => $importPath,
        ];

        $stub = match ($type) {
            'dialog' => 'react/components/Dialog.tsx',
            default => 'react/components/Blank.tsx',
        };

        return [['path' => "{$path}.tsx", 'stub' => $stub, 'replace' => $replace]];
    }

    /**
     * Return camelCase name of an artifact slug.
     *
     * @param  string  $artifact
     * @return string
     */
    protected function artifactCamel(string $artifact): string
    {
        return Str::camel($artifact);
    }
}

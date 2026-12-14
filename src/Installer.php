<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use RuntimeException;

final readonly class Installer
{
    public function __construct(private Project $project) {}

    public function binary(): string
    {
        return ($this->project->manifest()['name'] ?? null) === 'aiarmada/dune'
            ? 'bin/dune'
            : 'vendor/bin/dune';
    }

    /** @return array<string, string> */
    public function managedFiles(): array
    {
        $sources = $this->project->sources();
        $coordinates = $this->project->memberCoordinates($this->project->memberDirectories());
        $contexts = new WorkspaceContexts($this->project, $sources, $coordinates);

        return ['.dune/phpstan.neon' => $this->analysisProfile('.', $contexts->observed['.'])];
    }

    /**
     * @param  list<string>  $members
     * @param  array{stubFiles: list<string>, scanFiles: list<string>, paths: list<string>, excludePaths?: list<string>}|null  $evidence
     */
    public function analysisProfile(string $member, array $members, bool $temporary = false, ?array $evidence = null): string
    {
        $manifestPath = $member === '.' ? 'composer.json' : $member.'/composer.json';
        $manifest = $this->project->manifest($manifestPath);
        $requirements = $manifest['require'] ?? [];
        $dev = $manifest['require-dev'] ?? [];
        $laravel = in_array($member, $this->project->applicationDirectories(), true)
            || (is_array($dev) && isset($dev['orchestra/testbench']))
            || (is_array($requirements) && isset($requirements['laravel/framework']));
        $vendor = ComposerInstallation::vendorDirectory($manifest);
        $directory = $member === '.' ? $this->project->root : $this->project->root.'/'.$member;
        $vendorPath = $vendor === null ? null : $directory.'/'.$vendor;
        $automatic = $laravel && $vendorPath !== null && $this->larastanAutomaticallyIncluded($vendorPath);
        $larastan = $laravel && $vendorPath !== null && ($automatic || is_file($vendorPath.'/larastan/larastan/extension.neon'));
        $root = '%currentWorkingDirectory%'.($member === '.' ? '' : str_repeat('/..', count(explode('/', $member))));
        $stan = $larastan && ! $automatic
            ? "includes:\n    - ".json_encode(($temporary ? $vendorPath : '../'.$vendor).'/larastan/larastan/extension.neon', JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n\n"
            : '';
        $stan .= "parameters:\n    customRulesetUsed: true\n    level: 8\n    ignoreErrors:\n        -\n            identifier: 'missingType.generics'\n            reportUnmatched: false\n";
        if ($temporary) {
            $stan .= "    tmpDir: scratch\n    resultCachePath: %tmpDir%/../cache/resultCache.php\n";
        }
        if ($larastan) {
            $configDirectories = $this->configurationDirectories($this->project->qualityPaths(), $members);
            if ($configDirectories !== []) {
                $stan .= "    configDirectories:\n";
                foreach ($configDirectories as $path) {
                    $stan .= '        - '.json_encode($root.'/'.$path, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
                }
            }
        }
        $evidence ??= new AnalysisEvidence($this->project)->collect($member, $members);
        foreach (['stubFiles', 'scanFiles'] as $key) {
            if ($evidence[$key] === []) {
                continue;
            }
            $stan .= '    '.$key.":\n";
            foreach ($evidence[$key] as $path) {
                $stan .= '        - '.json_encode($root.'/'.$path, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            }
        }
        if (($evidence['excludePaths'] ?? []) !== []) {
            $stan .= "    excludePaths:\n        analyseAndScan:\n";
            foreach ($evidence['excludePaths'] as $pattern) {
                $stan .= '            - '.json_encode($root.'/'.$pattern, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            }
        }
        $scope = json_encode($members, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $stan .= "\nservices:\n    -\n        class: AIArmada\\Dune\\OwnershipRule\n        arguments:\n            projectRoot: ".$root."\n        tags:\n            - phpstan.rules.rule\n";
        $stan .= "    -\n        class: AIArmada\\Dune\\OwnershipCacheMeta\n        arguments:\n            projectRoot: ".$root."\n            contextMembers: ".$scope."\n        tags:\n            - phpstan.resultCacheMetaExtension\n";

        return $stan."    errorFormatter.dune:\n        class: AIArmada\\Dune\\AnalysisErrorFormatter\n";
    }

    /**
     * @param  list<string>  $projectPaths
     * @param  list<string>  $members
     * @return list<string>
     */
    private function configurationDirectories(array $projectPaths, array $members): array
    {
        $allMembers = $this->project->memberDirectories();
        $directories = array_values(array_filter($projectPaths, fn (string $path): bool => in_array(Project::memberForPath($path, $allMembers), $members, true) && preg_match('~^config$~D', $this->project->auxiliaryPath($path)) === 1));
        foreach ($this->project->sources() as $source) {
            if (! in_array(Project::memberForPath($source['path'], $allMembers), $members, true)) {
                continue;
            }
            $featuresRoot = $this->project->root.'/'.$source['path'].'/Features';
            if (! is_dir($featuresRoot)) {
                continue;
            }
            $entries = scandir($featuresRoot);
            if ($entries === false) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || preg_match('/^[A-Z][A-Za-z0-9]*$/D', $entry) !== 1) {
                    continue;
                }
                $featureDir = $featuresRoot.'/'.$entry;
                if (is_dir($featureDir.'/Config') && is_file($featureDir.'/feature.json')) {
                    $directories[] = $source['path'].'/Features/'.$entry.'/Config';
                }
            }
        }
        $directories = array_values(array_unique($directories));
        sort($directories, SORT_STRING);
        foreach ($directories as $directory) {
            if ($this->project->hasSymlink($directory) || preg_match('~^[A-Za-z0-9_./-]+$~D', $directory) !== 1) {
                throw new RuntimeException('Unsafe Larastan configuration directory: '.$directory);
            }
        }

        return $directories;
    }

    private function larastanAutomaticallyIncluded(string $vendor): bool
    {
        $file = $vendor.'/phpstan/extension-installer/src/GeneratedConfig.php';
        if (! is_file($file)) {
            return false;
        }
        $contents = file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('Cannot read PHPStan extension-installer metadata.');
        }
        $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($contents) ?? [];
        foreach (new NodeFinder()->findInstanceOf($ast, Node\Stmt\ClassConst::class) as $declaration) {
            foreach ($declaration->consts as $constant) {
                if ($constant->name->toString() !== 'EXTENSIONS' || ! $constant->value instanceof Node\Expr\Array_) {
                    continue;
                }
                foreach ($constant->value->items as $item) {
                    if ($item->key instanceof Node\Scalar\String_ && $item->key->value === 'larastan/larastan') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return array<string, string|null> */
    private function plannedFiles(): array
    {
        $errors = $this->project->developmentDependencyErrors();
        if ($errors !== []) {
            throw new RuntimeException(implode(PHP_EOL, $errors));
        }
        $files = [...$this->managedFiles(), ...new AgentResources($this->project)->plannedFiles()];
        $this->validateDestinations(array_keys($files));

        return $files;
    }

    /** @param list<string> $paths */
    private function validateDestinations(array $paths): void
    {
        foreach ($paths as $path) {
            if ($this->project->hasSymlink($path)) {
                throw new RuntimeException('Refusing to modify symlinked managed file: '.$path);
            }
            for ($parent = dirname($path); $parent !== '.'; $parent = dirname($parent)) {
                $directory = $this->project->root.'/'.$parent;
                if (file_exists($directory) && ! is_dir($directory)) {
                    throw new RuntimeException('Managed parent is not a directory: '.$parent);
                }
            }
            $file = $this->project->root.'/'.$path;
            if (file_exists($file) && ! is_file($file)) {
                throw new RuntimeException('Managed path is not a regular file: '.$path);
            }
        }
    }

    private function skillDirectory(string $path): ?string
    {
        return str_ends_with($path, '/dune-development/SKILL.md') ? dirname($this->project->root.'/'.$path) : null;
    }

    private function status(string $path, ?string $content): ?string
    {
        $file = $this->project->root.'/'.$path;
        if ($content === null) {
            $directory = $this->skillDirectory($path);

            return is_file($file) || ($directory !== null && is_dir($directory)) ? 'delete' : null;
        }
        if (! is_file($file)) {
            return 'create';
        }

        return file_get_contents($file) === $content ? null : 'update';
    }

    /** @return array<string, string> */
    public function changes(): array
    {
        $changes = [];
        foreach ($this->plannedFiles() as $path => $content) {
            $status = $this->status($path, $content);
            if ($status !== null) {
                $changes[$path] = $status;
            }
        }

        return $changes;
    }

    public function install(): void
    {
        foreach ($this->plannedFiles() as $path => $content) {
            if ($this->status($path, $content) === null) {
                continue;
            }
            if ($content === null) {
                $this->remove($path);
            } else {
                $this->write($path, $content);
            }
        }
    }

    private function remove(string $path): void
    {
        $file = $this->project->root.'/'.$path;
        if (is_file($file) && ! unlink($file)) {
            throw new RuntimeException('Cannot remove stale managed file: '.$path);
        }
        if (preg_match('~/dune-development/references/[^/]+$~D', $path) === 1) {
            $referencesDir = dirname($file);
            if (is_dir($referencesDir) && scandir($referencesDir) === ['.', '..'] && ! rmdir($referencesDir)) {
                throw new RuntimeException('Cannot remove stale managed skill directory: '.$referencesDir);
            }
        }
        $directory = $this->skillDirectory($path);
        if ($directory !== null) {
            $referencesDir = $directory.'/references';
            if (is_dir($referencesDir) && scandir($referencesDir) === ['.', '..'] && ! rmdir($referencesDir)) {
                throw new RuntimeException('Cannot remove stale managed skill directory: '.$referencesDir);
            }
            if (is_dir($directory) && ! rmdir($directory)) {
                throw new RuntimeException('Cannot remove stale managed skill directory: '.$directory);
            }
        }
    }

    /** @return list<string> */
    public function drift(): array
    {
        $errors = $this->project->developmentDependencyErrors();
        $agentResources = new AgentResources($this->project);
        $files = [...$this->managedFiles(), ...$agentResources->plannedFiles()];
        $this->validateDestinations(array_keys($files));
        $boostDrift = $agentResources->boostGuidelineDrift();
        $reportedBoost = [];
        foreach ($files as $path => $content) {
            if ($this->status($path, $content) === null) {
                continue;
            }
            if (isset($boostDrift[$path])) {
                $errors[] = $boostDrift[$path];
                $reportedBoost[$path] = true;
            } elseif ($agentResources->boostGuidelinesManaged() && in_array($path, ['AGENTS.md', 'CLAUDE.md'], true)) {
                $errors[] = $path.': stale standalone Dune guideline block outside the Boost guidelines block; run dune sync and review the diff.';
            } else {
                $errors[] = $path.': missing or modified managed configuration; run dune sync and review the diff.';
            }
        }
        foreach ($boostDrift as $path => $message) {
            if (! isset($reportedBoost[$path])) {
                $errors[] = $message;
            }
        }

        return $errors;
    }

    private function write(string $path, string $content): void
    {
        $file = $this->project->root.'/'.$path;
        if (! is_dir(dirname($file)) && ! mkdir(dirname($file), 0775, true) && ! is_dir(dirname($file))) {
            throw new RuntimeException('Cannot create directory for '.$path);
        }
        if (file_put_contents($file, $content) === false) {
            throw new RuntimeException('Cannot write '.$path);
        }
    }
}

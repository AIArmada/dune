<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Illuminate\Database\Eloquent\Model;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

final readonly class Catalog
{
    /** @var array<string, string> */
    public array $owners;

    /** @var array<string, list<string>> */
    public array $writers;

    /** @var list<string> */
    public array $features;

    /** @var array<string, true> */
    public array $exports;

    /** @var array<string, list<string>> */
    public array $nativeLifecycleWriters;

    /** @param array{namespace: string, path: string, application: bool} $source */
    public function __construct(Project $project, public array $source)
    {
        $owners = [];
        $writers = [];
        $features = [];
        $exports = [];
        $validated = [];
        $lifecycleTables = [];
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $featuresRoot = $project->root.'/'.$source['path'].'/Features';
        if ($project->hasSymlink($source['path'].'/Features')) {
            throw new RuntimeException('Feature files must reside inside the project: '.$source['path'].'/Features');
        }
        $directories = [];
        if (is_dir($featuresRoot)) {
            $entries = scandir($featuresRoot);
            if ($entries === false) {
                throw new RuntimeException('Cannot scan feature directory: '.$featuresRoot);
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $candidate = $featuresRoot.'/'.$entry;
                if (is_dir($candidate) || is_link($candidate)) {
                    $directories[] = $candidate;
                }
            }
        }
        sort($directories, SORT_STRING);
        foreach ($directories as $directory) {
            $name = basename($directory);
            $features[] = $name;
            $prefix = $source['namespace'].'\\Features\\'.$name.'\\';
            $featureRelative = $source['path'].'/Features/'.$name;
            $manifest = $featureRelative.'/feature.json';
            $module = $source['application'] ? 'FeatureServiceProvider.php' : 'FeatureModule.php';
            if (! preg_match('/^[A-Z][A-Za-z0-9]*$/D', $name) || ! is_file($project->root.'/'.$manifest) || ! is_file($directory.'/'.$module)) {
                throw new RuntimeException('Invalid feature directory, missing manifest or module: '.$directory);
            }
            $realFolder = realpath($directory);
            $realFolder = $realFolder === false ? false : str_replace('\\', '/', $realFolder);
            if ($realFolder === false || ! str_starts_with($realFolder, $project->root.'/') || $project->hasSymlink($featureRelative) || $project->hasSymlink($manifest) || $project->hasSymlink($featureRelative.'/'.$module)) {
                throw new RuntimeException('Feature files must reside inside the project: '.$manifest);
            }
            self::assertClass($parser, $directory.'/'.$module, $prefix.substr($module, 0, -4));
            $data = $project->manifest($manifest);
            $owns = $data['owns'] ?? null;
            if (array_diff(array_keys($data), ['schema', 'name', 'owns', 'extensions', 'exports']) !== [] || ($data['schema'] ?? null) !== 1 || ($data['name'] ?? null) !== $name || ! is_array($owns)) {
                throw new RuntimeException('Invalid feature manifest: '.$manifest);
            }
            $document = $project->manifestObject($manifest);
            $declaredExports = property_exists($document, 'exports') ? $document->exports : [];
            if (! is_array($declaredExports) || ! array_is_list($declaredExports)) {
                throw new RuntimeException('Feature exports must be a list: '.$manifest);
            }
            foreach ($declaredExports as $export) {
                if (! is_string($export) || preg_match('~^(?:[A-Za-z_][A-Za-z0-9_]*/)*[A-Za-z_][A-Za-z0-9_]*\.php$~D', $export) !== 1) {
                    throw new RuntimeException('Invalid feature export path: '.$manifest);
                }
                $class = $prefix.str_replace('/', '\\', substr($export, 0, -4));
                if (isset($exports[$class])) {
                    throw new RuntimeException('Duplicate feature export: '.$manifest.' '.$export);
                }
                self::assertExport($parser, $project, $featureRelative, $export, $class);
                $exports[$class] = true;
            }
            foreach ($owns as $resource => $classes) {
                if (! is_string($resource) || ! preg_match('/^(table|store):[A-Za-z0-9_.:-]+$/D', $resource) || isset($owners[$resource]) || ! is_array($classes) || ! array_is_list($classes) || $classes === []) {
                    throw new RuntimeException('Invalid or duplicate resource in '.$manifest);
                }
                $owners[$resource] = $name;
                $seen = [];
                foreach ($classes as $class) {
                    if (! is_string($class) || isset($seen[$class]) || ! str_starts_with($class, $prefix) || ! preg_match('/^(Actions|Persistence|Models)\\\\[A-Za-z_][A-Za-z0-9_\\\\]*$/D', substr($class, strlen($prefix)))) {
                        throw new RuntimeException('Invalid declared writer in '.$manifest.' for '.$resource);
                    }
                    $classRelative = str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                    $writerRelative = $featureRelative.'/'.$classRelative;
                    if (! is_file($directory.'/'.$classRelative) || $project->hasSymlink($writerRelative)) {
                        throw new RuntimeException('Invalid declared writer in '.$manifest.' for '.$resource);
                    }
                    $writerFile = realpath($directory.'/'.$classRelative);
                    if ($writerFile === false || ! str_starts_with(str_replace('\\', '/', $writerFile), $realFolder.'/')) {
                        throw new RuntimeException('Writer escapes the owning feature: '.$class);
                    }
                    $validated[$class] ??= self::assertClass($parser, $writerFile, $class);
                    if (str_starts_with(substr($class, strlen($prefix)), 'Models\\')) {
                        $tables = $lifecycleTables[$class] ??= self::nativeLifecycleTables($validated[$class], $source['application']);
                        if (! in_array($resource, $tables, true)) {
                            throw new RuntimeException('Invalid native model lifecycle writer in '.$manifest.' for '.$resource.': '.$class);
                        }
                    }
                    $seen[$class] = true;
                    $writers[$class][] = $resource;
                }
            }
            $extensions = $data['extensions'] ?? [];
            if (! is_array($extensions)) {
                throw new RuntimeException('Invalid extensions in '.$manifest);
            }
            foreach ($extensions as $slot => $classes) {
                if (! is_string($slot) || ! preg_match('/^[a-z0-9][a-z0-9._-]*$/D', $slot) || ! is_array($classes) || ! array_is_list($classes)) {
                    throw new RuntimeException('Invalid extension slot in '.$manifest);
                }
                $seen = [];
                foreach ($classes as $class) {
                    if (! is_string($class) || isset($seen[$class]) || ! str_starts_with($class, $prefix.'Extensions\\')) {
                        throw new RuntimeException('Invalid extension class in '.$manifest);
                    }
                    $classRelative = str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                    $extensionRelative = $featureRelative.'/'.$classRelative;
                    if (! is_file($directory.'/'.$classRelative) || $project->hasSymlink($extensionRelative)) {
                        throw new RuntimeException('Invalid extension class in '.$manifest);
                    }
                    $extensionFile = realpath($directory.'/'.$classRelative);
                    if ($extensionFile === false || ! str_starts_with(str_replace('\\', '/', $extensionFile), $realFolder.'/')) {
                        throw new RuntimeException('Extension escapes the owning feature: '.$class);
                    }
                    $validated[$class] ??= self::assertClass($parser, $extensionFile, $class);
                    $seen[$class] = true;
                }
            }
        }
        foreach ($lifecycleTables as $class => $tables) {
            if (array_diff($tables, $writers[$class]) !== []) {
                throw new RuntimeException('Native model lifecycle writer must declare all possible model tables: '.$class);
            }
        }
        $this->owners = $owners;
        $this->writers = $writers;
        $this->features = $features;
        $this->exports = $exports;
        $this->nativeLifecycleWriters = $lifecycleTables;
    }

    private static function assertExport(Parser $parser, Project $project, string $feature, string $export, string $expected): void
    {
        $relative = $feature.'/'.$export;
        $path = $project->root.'/'.$relative;
        if ($project->hasSymlink($relative) || ! is_file($path)) {
            throw new RuntimeException('Missing or symlinked feature export: '.$relative);
        }
        $directory = $project->root.'/'.$feature;
        foreach (explode('/', $export) as $segment) {
            $entries = scandir($directory);
            if ($entries === false || ! in_array($segment, $entries, true)) {
                throw new RuntimeException('Feature export path must match exact case: '.$relative);
            }
            $directory .= '/'.$segment;
        }
        $ast = $parser->parse((string) file_get_contents($path)) ?? [];
        $ast = new NodeTraverser(new NameResolver)->traverse($ast);
        foreach (new NodeFinder()->findInstanceOf($ast, Node\Stmt\ClassLike::class) as $class) {
            if ($class->name !== null && isset($class->namespacedName) && $class->namespacedName->toString() === $expected) {
                return;
            }
        }
        throw new RuntimeException('Feature export class must match its path: '.$relative.' ('.$expected.').');
    }

    private static function assertClass(Parser $parser, string $file, string $expected): Node\Stmt\Class_
    {
        $ast = $parser->parse((string) file_get_contents($file)) ?? [];
        $ast = new NodeTraverser(new NameResolver)->traverse($ast);
        foreach (new NodeFinder()->findInstanceOf($ast, Node\Stmt\Class_::class) as $class) {
            if ($class->name !== null && isset($class->namespacedName) && $class->namespacedName->toString() === $expected && ! $class->isAbstract()) {
                return $class;
            }
        }
        throw new RuntimeException('Manifest class is missing or abstract: '.$expected.' in '.$file);
    }

    /** @return list<string> */
    private static function nativeLifecycleTables(Node\Stmt\Class_ $class, bool $application): array
    {
        if (! $class->isFinal() || $class->extends?->toString() !== Model::class || $class->getMethod('setTable') !== null || ! NativeLifecycle::declaresLifecycle($class)) {
            return [];
        }
        $getter = $class->getMethod('getTable');
        if ($getter !== null) {
            return $application ? [] : ConfiguredTable::resources($getter);
        }
        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ($property->isProtected() && $prop->name->toString() === 'table' && $prop->default instanceof Node\Scalar\String_) {
                    return ['table:'.$prop->default->value];
                }
            }
        }

        return [];
    }

    public function feature(string $relative): ?string
    {
        return preg_match('~^Features/([^/]+)/~', $relative, $match) === 1 ? $match[1] : null;
    }

    public function modular(): bool
    {
        return $this->source['application'] || $this->features !== [];
    }
}

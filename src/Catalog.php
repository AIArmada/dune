<?php

declare(strict_types=1);

namespace AIArmada\Dune;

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

    /** @param array{namespace: string, path: string, application: bool} $source */
    public function __construct(Project $project, public array $source)
    {
        $owners = [];
        $writers = [];
        $features = [];
        $validated = [];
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
            if (array_diff(array_keys($data), ['schema', 'name', 'owns', 'extensions']) !== [] || ($data['schema'] ?? null) !== 1 || ($data['name'] ?? null) !== $name || ! is_array($owns)) {
                throw new RuntimeException('Invalid feature manifest: '.$manifest);
            }
            foreach ($owns as $resource => $classes) {
                if (! is_string($resource) || ! preg_match('/^(table|store):[A-Za-z0-9_.:-]+$/D', $resource) || isset($owners[$resource]) || ! is_array($classes) || ! array_is_list($classes) || $classes === []) {
                    throw new RuntimeException('Invalid or duplicate resource in '.$manifest);
                }
                $owners[$resource] = $name;
                $seen = [];
                foreach ($classes as $class) {
                    if (! is_string($class) || isset($seen[$class]) || ! str_starts_with($class, $prefix) || ! preg_match('/^(Actions|Persistence)\\\\[A-Za-z_][A-Za-z0-9_\\\\]*$/D', substr($class, strlen($prefix)))) {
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
                    if (! isset($validated[$class])) {
                        self::assertClass($parser, $writerFile, $class);
                        $validated[$class] = true;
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
                    if (! isset($validated[$class])) {
                        self::assertClass($parser, $extensionFile, $class);
                        $validated[$class] = true;
                    }
                    $seen[$class] = true;
                }
            }
        }
        $this->owners = $owners;
        $this->writers = $writers;
        $this->features = $features;
    }

    private static function assertClass(Parser $parser, string $file, string $expected): void
    {
        $ast = $parser->parse((string) file_get_contents($file)) ?? [];
        $ast = new NodeTraverser(new NameResolver)->traverse($ast);
        $classes = new NodeFinder()->findInstanceOf($ast, Node\Stmt\Class_::class);
        if (! array_any($classes, static fn (Node\Stmt\Class_ $class): bool => $class->name !== null && isset($class->namespacedName) && $class->namespacedName->toString() === $expected && ! $class->isAbstract())) {
            throw new RuntimeException('Manifest class is missing or abstract: '.$expected.' in '.$file);
        }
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

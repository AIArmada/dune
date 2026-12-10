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

    /** @var list<string> */
    public array $features;

    /** @var array<string, true> */
    public array $exports;

    public ?string $rootFeature;

    /** @param array{namespace: string, path: string, application: bool} $source */
    public function __construct(Project $project, public array $source)
    {
        $owners = [];
        $features = [];
        $exports = [];
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $sourceRoot = $source['path'];
        $featuresRoot = $project->root.'/'.$sourceRoot.'/Features';
        if ($project->hasSymlink($sourceRoot.'/Features')) {
            throw new RuntimeException('Feature files must reside inside the project: '.$sourceRoot.'/Features');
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
                    $directories[] = $sourceRoot.'/Features/'.$entry;
                }
            }
        }
        sort($directories, SORT_STRING);
        $rootManifest = $sourceRoot.'/feature.json';
        $rootFeature = null;
        if (is_file($project->root.'/'.$rootManifest) || $project->hasSymlink($rootManifest)) {
            if ($directories !== []) {
                throw new RuntimeException('Focused root and nested features cannot overlap: '.$sourceRoot);
            }
            $directories[] = $sourceRoot;
        }
        foreach ($directories as $directory) {
            $manifest = $directory.'/feature.json';
            if ($project->hasSymlink($directory) || $project->hasSymlink($manifest) || ! is_file($project->root.'/'.$manifest)) {
                throw new RuntimeException('Invalid feature directory or missing manifest: '.$directory);
            }
            $document = $project->manifestObject($manifest);
            $name = $document->name ?? null;
            if (! is_string($name) || preg_match('/^[A-Z][A-Za-z0-9]*$/D', $name) !== 1 || ($directory !== $sourceRoot && $name !== basename($directory)) || array_diff(array_keys(get_object_vars($document)), ['schema', 'name', 'owns', 'exports']) !== [] || ($document->schema ?? null) !== 1 || ! is_array($document->owns ?? null) || ! array_is_list($document->owns)) {
                throw new RuntimeException('Invalid feature manifest: '.$manifest);
            }
            if ($directory === $sourceRoot) {
                $rootFeature = $name;
            }
            $features[] = $name;
            $prefix = $source['namespace'].($directory === $sourceRoot ? '\\' : '\\Features\\'.$name.'\\');
            foreach ($document->owns as $resource) {
                if (! is_string($resource) || preg_match('/^(table|store):[A-Za-z0-9_.:-]+$/D', $resource) !== 1 || isset($owners[$resource])) {
                    throw new RuntimeException('Invalid or duplicate resource in '.$manifest);
                }
                $owners[$resource] = $name;
            }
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
                self::assertExport($parser, $project, $directory, $export, $class);
                $exports[$class] = true;
            }
        }
        foreach ($project->phpFiles($sourceRoot) as $file) {
            $relative = substr($file, strlen($sourceRoot) + 1);
            if (preg_match('~(?:^|/)Features/[^/]+/Features/[^/]+/~', $relative) === 1) {
                throw new RuntimeException('Nested feature ownership is not supported: '.$file);
            }
        }
        $this->owners = $owners;
        $this->features = $features;
        $this->exports = $exports;
        $this->rootFeature = $rootFeature;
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

    public function feature(string $relative): ?string
    {
        return $this->rootFeature ?? (preg_match('~^Features/([^/]+)/~', $relative, $match) === 1 ? $match[1] : null);
    }

    public function featurePath(string $feature): string
    {
        return $this->source['path'].($this->rootFeature === $feature ? '' : '/Features/'.$feature);
    }

    public function featureNamespace(string $feature): string
    {
        return $this->source['namespace'].($this->rootFeature === $feature ? '' : '\\Features\\'.$feature);
    }

    public function modular(): bool
    {
        return $this->rootFeature === null && $this->features !== [];
    }
}

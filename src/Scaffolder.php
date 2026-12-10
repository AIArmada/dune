<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;

final readonly class Scaffolder
{
    public function __construct(private Project $project) {}

    /** @return array<string, string> */
    public function focusedPackage(string $sourcePath, string $name): array
    {
        $source = $this->source($sourcePath);
        if ($source['application'] || ! preg_match('/^[A-Z][A-Za-z0-9]*$/D', $name)) {
            throw new RuntimeException('Focused package scaffolding requires a package root and PascalCase provider name.');
        }
        $class = $name.'ServiceProvider';
        $contents = "<?php\n\ndeclare(strict_types=1);\n\nnamespace ".$source['namespace'].";\n\nuse Illuminate\\Support\\ServiceProvider;\n\nfinal class ".$class." extends ServiceProvider {}\n";

        return [$source['path'].'/'.$class.'.php' => $contents];
    }

    /** @return array<string, string> */
    public function feature(string $sourcePath, string $name): array
    {
        $source = $this->source($sourcePath);
        if (! preg_match('/^[A-Z][A-Za-z0-9]*$/D', $name)) {
            throw new RuntimeException('Feature names must be PascalCase.');
        }
        $namespace = $source['namespace'].'\\Features\\'.$name;
        $directory = $source['path'].'/Features/'.$name;
        $provider = "<?php\n\ndeclare(strict_types=1);\n\nnamespace ".$namespace.";\n\nuse Illuminate\\Support\\ServiceProvider;\n\nfinal class FeatureServiceProvider extends ServiceProvider {}\n";

        return [
            $directory.'/feature.json' => json_encode(['schema' => 1, 'name' => $name, 'owns' => (object) [], 'exports' => ['FeatureServiceProvider.php']], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
            $directory.'/FeatureServiceProvider.php' => $provider,
        ];
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    public function plan(array $files, bool $apply): array
    {
        $changes = [];
        foreach ($files as $path => $content) {
            if (preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_.-]+)+$~D', $path) !== 1 || preg_match('~(^|/)\.{1,2}(/|$)~D', $path) === 1) {
                throw new RuntimeException('Unsafe scaffold path: '.$path);
            }
            $target = $this->project->root.'/'.$path;
            if ($this->project->hasSymlink($path)) {
                throw new RuntimeException('Refusing symlinked scaffold path: '.$path);
            }
            if (file_exists($target)) {
                if (! is_file($target)) {
                    throw new RuntimeException('Scaffold collision: '.$path);
                }
                if (file_get_contents($target) === $content) {
                    continue;
                }
                throw new RuntimeException('Scaffold collision: '.$path.'. Review the existing implementation explicitly.');
            }
            for ($parent = dirname($target); $parent !== $this->project->root; $parent = dirname($parent)) {
                if (file_exists($parent) && ! is_dir($parent)) {
                    throw new RuntimeException('Scaffold parent is not a directory: '.$parent);
                }
            }
            $changes[$path] = 'create';
        }
        if ($apply) {
            foreach (array_keys($changes) as $path) {
                $target = $this->project->root.'/'.$path;
                $parent = dirname($target);
                if (! is_dir($parent) && ! mkdir($parent, 0775, true)) {
                    throw new RuntimeException('Cannot create scaffold directory: '.$parent);
                }
                $handle = fopen($target, 'x');
                if ($handle === false) {
                    throw new RuntimeException('Cannot create scaffold file: '.$path);
                }
                try {
                    if (fwrite($handle, $files[$path]) !== strlen($files[$path])) {
                        throw new RuntimeException('Cannot write complete scaffold file: '.$path);
                    }
                } finally {
                    fclose($handle);
                }
            }
        }

        return $changes;
    }

    /** @return array{namespace: string, path: string, application: bool} */
    private function source(string $path): array
    {
        $normalized = trim($path, '/');
        foreach ($this->project->sources() as $source) {
            if ($source['path'] === $normalized) {
                return $source;
            }
        }

        throw new RuntimeException('Unknown production source root: '.$path);
    }
}

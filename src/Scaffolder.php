<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Illuminate\Contracts\Foundation\Application;
use RuntimeException;

final readonly class Scaffolder
{
    public function __construct(private Project $project) {}

    /** @return array<string, string> */
    public function platform(string $sourcePath, ?bool $application = null): array
    {
        $source = $this->source($sourcePath);
        if ($application !== null && $application !== $source['application']) {
            throw new RuntimeException('Scaffold kind does not match the selected source root.');
        }
        $kind = $source['application'] ? 'app' : 'package';
        $templates = ['FeatureCatalog.php', 'FeatureModule.php', 'ExtensionRegistry.php', 'CatalogScanner.php'];
        if ($source['application']) {
            array_push($templates, 'PlatformServiceProvider.php', 'Console/CacheCommand.php', 'Console/ClearCommand.php');
        }
        $files = [];
        foreach ($templates as $template) {
            $templateKind = in_array($template, ['ExtensionRegistry.php', 'CatalogScanner.php'], true) ? 'common' : $kind;
            $contents = file_get_contents(dirname(__DIR__).'/resources/scaffold/'.$templateKind.'/'.$template.'.stub');
            if ($contents === false) {
                throw new RuntimeException('Missing Dune scaffold template: '.$template);
            }
            $files[$source['path'].'/Platform/'.$template] = str_replace('__PACKAGE_NAMESPACE__', $source['namespace'], $contents);
        }

        return $files;
    }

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
        $contract = $source['namespace'].'\\Platform\\FeatureModule';
        $header = "<?php\n\ndeclare(strict_types=1);\n\nnamespace ".$namespace.";\n\n";
        if ($source['application']) {
            $module = $header.'use '.$contract.";\n\nfinal class FeatureServiceProvider extends FeatureModule {}\n";
            $file = 'FeatureServiceProvider.php';
        } else {
            $imports = [
                $contract.' as FeatureModuleContract',
                Application::class,
            ];
            usort($imports, strcasecmp(...));
            $module = $header.'use '.implode(";\nuse ", $imports).";\n\nfinal class FeatureModule implements FeatureModuleContract\n{\n    public function register(Application \$app): void {}\n\n    public function boot(Application \$app): void {}\n}\n";
            $file = 'FeatureModule.php';
        }

        return [
            $directory.'/feature.json' => json_encode(['schema' => 1, 'name' => $name, 'owns' => (object) [], 'extensions' => (object) []], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n",
            $directory.'/'.$file => $module,
        ];
    }

    /**
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    public function plan(array $files, bool $apply, bool $replace = false): array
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
                if (! $replace) {
                    throw new RuntimeException('Scaffold collision: '.$path.'. Review the existing implementation explicitly.');
                }
                $changes[$path] = 'replace';

                continue;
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
                if ($changes[$path] === 'replace') {
                    $temporary = $target.'.'.bin2hex(random_bytes(16)).'.tmp';
                    try {
                        if (file_put_contents($temporary, $files[$path], LOCK_EX) !== strlen($files[$path]) || ! rename($temporary, $target)) {
                            throw new RuntimeException('Cannot replace scaffold file: '.$path);
                        }
                    } finally {
                        if (is_file($temporary)) {
                            unlink($temporary);
                        }
                    }

                    continue;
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

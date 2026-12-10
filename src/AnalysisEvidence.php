<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use Nette\Neon\Neon;
use RuntimeException;

final readonly class AnalysisEvidence
{
    /** @var list<string> */
    private array $workspaceMembers;

    public function __construct(private Project $project)
    {
        $this->workspaceMembers = $project->memberDirectories();
    }

    /**
     * @param  list<string>  $members
     * @return array{stubFiles: list<string>, scanFiles: list<string>, paths: list<string>}
     */
    public function collect(string $member, array $members): array
    {
        $directory = $member === '.' ? $this->project->root : $this->project->root.'/'.$member;
        $result = ['stubFiles' => [], 'scanFiles' => [], 'paths' => []];
        $visited = [];
        foreach (['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'] as $name) {
            $file = $directory.'/'.$name;
            if (is_file($file) || is_link($file)) {
                $this->read($file, $directory, $members, $visited, $result);

                break;
            }
        }
        foreach ($result as &$paths) {
            $paths = array_values(array_unique($paths));
        }
        unset($paths);

        return $result;
    }

    /**
     * @param  list<string>  $members
     * @param  array<string, true>  $visited
     * @param  array{stubFiles: list<string>, scanFiles: list<string>, paths: list<string>}  $result
     */
    private function read(string $file, string $directory, array $members, array &$visited, array &$result): void
    {
        $relative = $this->localFile($file, $members);
        if ($relative === null) {
            throw new RuntimeException('Unsafe PHPStan type-evidence configuration: '.$file);
        }
        if (isset($visited[$relative])) {
            return;
        }
        $visited[$relative] = true;
        $config = Neon::decodeFile($this->project->root.'/'.$relative);
        if (! is_array($config)) {
            return;
        }
        $includes = $config['includes'] ?? [];
        if (is_array($includes)) {
            foreach ($includes as $include) {
                if (! is_string($include) || ! preg_match('/\.neon(?:\.dist)?$/D', $include)) {
                    continue;
                }
                $path = $this->resolve($include, dirname($file), $directory);
                if ($path === null || ! str_starts_with($path, $this->project->root.'/')) {
                    continue;
                }
                $candidate = substr($path, strlen($this->project->root) + 1);
                if (preg_match('~(?:^|/)(?:vendor|node_modules|\.git)(?:/|$)~', $candidate)) {
                    continue;
                }
                if ($this->localFile($path, $members) === null) {
                    throw new RuntimeException('Invalid local PHPStan evidence include: '.$candidate);
                }
                $this->read($path, $directory, $members, $visited, $result);
            }
        }
        $parameters = $config['parameters'] ?? [];
        if (! is_array($parameters)) {
            return;
        }
        foreach (array_keys($result) as $key) {
            $entries = $parameters[$key] ?? [];
            if (! is_array($entries) || ! array_is_list($entries)) {
                throw new RuntimeException('Expected a list for PHPStan '.$key.' in '.$relative);
            }
            foreach ($entries as $entry) {
                if ($key === 'paths' && (! is_string($entry) || ! str_ends_with($entry, '.php'))) {
                    continue;
                }
                $path = is_string($entry) ? $this->resolve($entry, dirname($file), $directory) : null;
                $evidence = $path === null ? null : $this->localFile($path, $members);
                if ($evidence === null) {
                    throw new RuntimeException('Invalid local PHPStan '.$key.' evidence in '.$relative);
                }
                if ($key === 'paths' && preg_match('~(?:^|/)(?:vendor|node_modules|\.git)(?:/|$)~', $evidence)) {
                    continue;
                }
                $result[$key][] = $evidence;
            }
        }
    }

    private function resolve(string $path, string $base, string $directory): ?string
    {
        $path = str_replace('%currentWorkingDirectory%', $directory, $path);
        if ($path === '' || preg_match('~[%\x00-\x1f\x7f]~', $path) || str_contains($path, '://')) {
            return null;
        }

        return str_starts_with($path, '/') ? $path : $base.'/'.$path;
    }

    /** @param list<string> $members */
    private function localFile(string $path, array $members): ?string
    {
        $prefix = $this->project->root.'/';
        if (! str_starts_with($path, $prefix) || $this->project->hasSymlink(substr($path, strlen($prefix)))) {
            return null;
        }
        $real = realpath($path);
        if ($real === false || ! str_starts_with($real, $prefix) || ! is_file($real)) {
            return null;
        }
        $relative = substr($real, strlen($prefix));

        return in_array(Project::memberForPath($relative, $this->workspaceMembers), $members, true) ? $relative : null;
    }
}

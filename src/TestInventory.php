<?php

declare(strict_types=1);

namespace AIArmada\Dune;

final readonly class TestInventory
{
    public function __construct(private Project $project) {}

    /** @return list<string> */
    public function missing(string $discovery): array
    {
        $discovered = [];
        foreach (preg_split('/\R/', $discovery) ?: [] as $line) {
            $candidate = trim($line);
            if (str_starts_with($candidate, '- ')) {
                $candidate = substr($candidate, 2);
            }
            if (! str_ends_with($candidate, 'Test.php')) {
                continue;
            }
            $absolute = str_starts_with($candidate, '/') ? $candidate : $this->project->root.'/'.$candidate;
            $real = realpath($absolute);
            if ($real !== false) {
                $discovered[$real] = true;
            }
        }

        $missing = [];
        foreach ($this->project->paths() as $path) {
            if (! preg_match('~(^|/)tests$~D', $path)) {
                continue;
            }
            foreach ($this->project->phpFiles($path) as $file) {
                if (str_ends_with($file, 'Test.php') && ! isset($discovered[$this->project->root.'/'.$file])) {
                    $missing[] = $file;
                }
            }
        }
        sort($missing);

        return $missing;
    }
}

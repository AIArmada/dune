<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use DOMDocument;
use RuntimeException;

final readonly class TestInventory
{
    public function __construct(private Project $project) {}

    /**
     * @param  array<string, mixed>  $pestFiles
     * @return list<string>
     */
    public function missing(string $discovery, array $pestFiles): array
    {
        $document = new DOMDocument;
        if (! $document->loadXML($discovery, LIBXML_NONET) || $document->documentElement?->localName !== 'testSuite') {
            throw new RuntimeException('Invalid PHPUnit test discovery document.');
        }
        $discovered = [];
        foreach ($document->getElementsByTagName('testClass') as $test) {
            $candidate = $pestFiles[$test->getAttribute('name')] ?? $test->getAttribute('file');
            if (! is_string($candidate) || ! str_ends_with($candidate, 'Test.php') || $test->getElementsByTagName('testMethod')->length === 0) {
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

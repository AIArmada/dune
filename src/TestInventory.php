<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use DOMDocument;
use DOMElement;
use PHPUnit\Util\Sanitizer;
use RuntimeException;

final readonly class TestInventory
{
    public function __construct(private Project $project) {}

    /** @return array{file: string, root: DOMElement}|null */
    private function configuration(): ?array
    {
        foreach (['phpunit.xml', 'phpunit.xml.dist'] as $file) {
            $path = $this->project->root.'/'.$file;
            if ($this->project->hasSymlink($file)) {
                throw new RuntimeException('Symlinked PHPUnit configuration: '.$file);
            }
            if (! is_file($path)) {
                continue;
            }
            $document = new DOMDocument;
            if (! $document->load($path, LIBXML_NONET) || $document->documentElement?->localName !== 'phpunit' || $document->doctype !== null) {
                throw new RuntimeException('Invalid PHPUnit configuration: '.$file);
            }

            return ['file' => $file, 'root' => $document->documentElement];
        }

        return null;
    }

    /** @return list<string> */
    public function configurationErrors(): array
    {
        $configuration = $this->configuration();
        if ($configuration === null) {
            return [];
        }
        ['file' => $file, 'root' => $root] = $configuration;
        $errors = [];
        if ($root->getAttribute('defaultTestSuite') !== '') {
            $errors[] = $file.': [test-selection] Do not restrict the mandatory run with defaultTestSuite.';
        }
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === 'groups' && $child->getElementsByTagName('group')->length > 0) {
                $errors[] = $file.': [test-selection] Do not filter the mandatory run using PHPUnit groups.';
            }
        }

        return $errors;
    }

    public function ciDatabase(): string
    {
        $configuration = $this->configuration();
        if ($configuration === null) {
            return 'dune';
        }
        $databases = [];
        foreach ($configuration['root']->childNodes as $php) {
            if (! $php instanceof DOMElement || $php->localName !== 'php') {
                continue;
            }
            foreach ($php->childNodes as $entry) {
                if (! $entry instanceof DOMElement || ! in_array($entry->localName, ['env', 'server'], true)) {
                    continue;
                }
                $name = $entry->getAttribute('name');
                $value = $entry->getAttribute('value');
                if ($name === 'DB_CONNECTION' && $value !== 'pgsql') {
                    throw new RuntimeException('Generated Laravel CI requires DB_CONNECTION=pgsql in '.$configuration['file'].'.');
                }
                if ($name === 'DB_URL' && $value !== '') {
                    throw new RuntimeException('Generated Laravel CI requires an empty DB_URL in '.$configuration['file'].'; use the disposable service connection.');
                }
                $serviceValues = [
                    'DB_HOST' => ['127.0.0.1', 'localhost'],
                    'DB_PORT' => ['5432'],
                    'DB_USERNAME' => ['dune'],
                    'DB_PASSWORD' => ['dune-test'],
                ];
                $overrides = $entry->localName === 'server' || in_array($entry->getAttribute('force'), ['true', '1'], true);
                if ($overrides && isset($serviceValues[$name]) && ! in_array($value, $serviceValues[$name], true)) {
                    throw new RuntimeException('Forced '.$name.' conflicts with the disposable PostgreSQL CI service in '.$configuration['file'].'. Remove the override and use the workflow environment.');
                }
                if ($name === 'DB_DATABASE') {
                    $databases[] = $value;
                }
            }
        }
        $databases = array_values(array_unique($databases));
        if (count($databases) > 1) {
            throw new RuntimeException('Conflicting DB_DATABASE declarations in '.$configuration['file'].'.');
        }
        $database = $databases[0] ?? 'dune';
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D', $database) !== 1 || in_array(strtolower($database), ['postgres', 'template0', 'template1'], true)) {
            throw new RuntimeException('Use a dedicated PostgreSQL CI database with a safe identifier in '.$configuration['file'].'.');
        }

        return $database;
    }

    /**
     * @param  array<string, mixed>  $pestFiles
     * @return list<string>
     */
    public function missing(string $discovery, array $pestFiles): array
    {
        $document = new DOMDocument;
        if (! $document->loadXML($discovery, LIBXML_NONET) || $document->documentElement?->localName !== 'testSuite' || $document->doctype !== null) {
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

    /** @return list<string> */
    public function executionErrors(string $discovery, string $execution): array
    {
        $selected = new DOMDocument;
        $executed = new DOMDocument;
        if (! $selected->loadXML($discovery, LIBXML_NONET) || $selected->documentElement?->localName !== 'testSuite' || $selected->doctype !== null) {
            throw new RuntimeException('Invalid PHPUnit test discovery document.');
        }
        if (! $executed->loadXML($execution, LIBXML_NONET) || ! in_array($executed->documentElement?->localName, ['testsuites', 'testsuite'], true) || $executed->doctype !== null) {
            throw new RuntimeException('Invalid PHPUnit execution report.');
        }

        $expected = [];
        foreach ($selected->getElementsByTagName('testMethod') as $method) {
            $id = $method->getAttribute('id');
            $name = $method->getAttribute('name');
            $parent = $method->parentNode;
            if (! $parent instanceof DOMElement || $name === '') {
                throw new RuntimeException('Invalid discovered test identity.');
            }
            $base = $parent->getAttribute('name').'::'.$name;
            if ($id !== $base && ! str_starts_with($id, $base.'#') && ! str_starts_with($id, $base.' (repetition ')) {
                throw new RuntimeException('Invalid discovered test identity: '.$id);
            }
            $suffix = substr($id, strlen($base));
            if (str_starts_with($suffix, '#')) {
                $dataset = substr($suffix, 1);
                $repetition = '';
                if (preg_match('/^(.*)( \(repetition \d+ of \d+\))$/sD', $dataset, $match)) {
                    $dataset = $match[1];
                    $repetition = $match[2];
                }
                $suffix = ' with data set '.(preg_match('/^-?(?:0|[1-9]\d*)$/D', $dataset) ? '#'.$dataset : '"'.Sanitizer::sanitizeControlCharacters($dataset).'"').$repetition;
            }
            $key = $base.$suffix;
            $expected[$key] = ($expected[$key] ?? 0) + 1;
        }
        foreach ($selected->getElementsByTagName('phpt') as $test) {
            $key = $test->getAttribute('file');
            $key = 'phpt:'.(realpath($key) ?: $key);
            $expected[$key] = ($expected[$key] ?? 0) + 1;
        }

        $actual = [];
        foreach ($executed->getElementsByTagName('testcase') as $case) {
            $class = $case->getAttribute('class');
            $file = $case->getAttribute('file');
            $key = $class === '' ? 'phpt:'.(realpath($file) ?: $file) : $class.'::'.$case->getAttribute('name');
            $actual[$key] = ($actual[$key] ?? 0) + 1;
        }

        $errors = [];
        if ($expected === []) {
            $errors[] = '[test-execution] Discovery selected no test identities.';
        }
        foreach ($expected as $key => $count) {
            if (($actual[$key] ?? 0) !== $count) {
                $errors[] = '[test-execution] Expected '.$count.' execution(s) of '.$key.', observed '.($actual[$key] ?? 0).'.';
            }
        }
        foreach (array_diff_key($actual, $expected) as $key => $count) {
            $errors[] = '[test-execution] Unexpected execution of '.$key.' ('.$count.').';
        }

        return $errors;
    }
}

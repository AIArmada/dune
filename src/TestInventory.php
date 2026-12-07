<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use DOMDocument;
use DOMElement;
use PhpParser\Node;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

final readonly class TestInventory
{
    private Parser $parser;

    public function __construct(private Project $project)
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
    }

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
    public function missing(string $discovery, array $pestFiles, ?string $discoveryRoot = null): array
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
            $relative = $this->normalizeRelativePath($candidate, $discoveryRoot);
            if ($relative !== null) {
                $discovered[$relative] = true;
            }
        }

        $missing = [];
        foreach ($this->project->paths() as $path) {
            if (! preg_match('~(^|/)tests$~D', $path)) {
                continue;
            }
            foreach ($this->project->phpFiles($path) as $file) {
                if (! str_ends_with($file, 'Test.php')) {
                    continue;
                }
                if (! isset($discovered[$file]) && ! $this->isAbstractTestBaseFile($file)) {
                    $missing[] = $file;
                }
            }
        }
        sort($missing);

        return $missing;
    }

    /**
     * @param  array<string, mixed>  $identities
     * @return list<string>
     */
    public function discoveryErrors(string $discovery, array $identities): array
    {
        $selected = new DOMDocument;
        if (! $selected->loadXML($discovery, LIBXML_NONET) || $selected->documentElement?->localName !== 'testSuite' || $selected->doctype !== null) {
            throw new RuntimeException('Invalid PHPUnit test discovery document.');
        }
        $selectedIds = [];
        $errors = [];
        $count = 0;
        foreach ($selected->getElementsByTagName('testMethod') as $method) {
            $id = $method->getAttribute('id');
            $key = $identities[$id] ?? null;
            if ($id === '' || ! is_string($key) || $key === '') {
                $errors[] = '[test-discovery] Missing execution identity for discovered test: '.$id.'.';

                continue;
            }
            $selectedIds[$id] = true;
            $count++;
        }
        $count += $selected->getElementsByTagName('phpt')->length;
        foreach (array_diff_key($identities, $selectedIds) as $id => $key) {
            $errors[] = '[test-discovery] Loaded test omitted during discovery: '.$id.'.';
        }
        if ($count === 0) {
            $errors[] = '[test-discovery] Discovery selected no test identities.';
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $identities
     * @param  array<string, mixed>|null  $pestFiles
     * @return list<string>
     */
    public function executionErrors(string $discovery, string $execution, array $identities, ?string $discoveryRoot = null, ?string $discoveryPestRoot = null, ?array $pestFiles = null): array
    {
        return $this->distributedExecutionErrors($discovery, [$execution], $identities, $discoveryRoot, null, $discoveryPestRoot, null, $pestFiles);
    }

    /**
     * @param  list<string>  $executions
     * @param  array<string, mixed>  $identities
     * @param  list<?string>|null  $executionRoots
     * @param  list<?string>|null  $executionPestRoots
     * @param  array<string, mixed>|null  $pestFiles
     * @return list<string>
     */
    public function distributedExecutionErrors(string $discovery, array $executions, array $identities, ?string $discoveryRoot = null, ?array $executionRoots = null, ?string $discoveryPestRoot = null, ?array $executionPestRoots = null, ?array $pestFiles = null): array
    {
        $selected = new DOMDocument;
        if (! $selected->loadXML($discovery, LIBXML_NONET) || $selected->documentElement?->localName !== 'testSuite' || $selected->doctype !== null) {
            throw new RuntimeException('Invalid PHPUnit test discovery document.');
        }
        $expected = [];
        $selectedIds = [];
        $expectedPestClasses = [];
        $expectedNativeClasses = [];
        $expectedPestKeys = [];
        $expectedNativeKeys = [];
        $expectedPestFilesByClass = [];
        $expectedNativeFilesByClass = [];
        foreach ($selected->getElementsByTagName('testMethod') as $method) {
            $id = $method->getAttribute('id');
            $key = $identities[$id] ?? null;
            if ($id === '' || ! is_string($key) || $key === '') {
                throw new RuntimeException('Missing execution identity for discovered test: '.$id);
            }
            $selectedIds[$id] = true;
            $rawClass = explode('::', $id, 2)[0];
            $isPest = $pestFiles !== null
                ? array_key_exists($rawClass, $pestFiles)
                : str_starts_with($id, 'P\\');
            $normalizedKey = $isPest
                ? self::normalizeExecutionIdentity($key, $discoveryRoot, $discoveryPestRoot)
                : $key;
            $classPart = explode('::', $normalizedKey, 2)[0];
            $parentFile = $method->parentNode instanceof DOMElement ? $method->parentNode->getAttribute('file') : '';
            $pestRawFile = $pestFiles !== null && is_string($pestFiles[$rawClass] ?? null) ? $pestFiles[$rawClass] : $parentFile;
            $rawFile = $isPest ? $pestRawFile : $parentFile;
            $normalizedMethodFile = $rawFile !== '' ? $this->normalizeRelativePath($rawFile, $discoveryRoot) : null;
            if ($isPest) {
                $expectedPestClasses[$classPart] = true;
                $expectedPestKeys[$normalizedKey] = true;
                if ($normalizedMethodFile !== null) {
                    $expectedPestFilesByClass[$classPart][$normalizedMethodFile] = true;
                }
            } else {
                $expectedNativeClasses[$classPart] = true;
                $expectedNativeKeys[$normalizedKey] = true;
                if ($normalizedMethodFile !== null) {
                    $expectedNativeFilesByClass[$classPart][$normalizedMethodFile] = true;
                }
            }
            $expected[$normalizedKey] = ($expected[$normalizedKey] ?? 0) + 1;
        }
        foreach ($selected->getElementsByTagName('phpt') as $test) {
            $raw = $test->getAttribute('file');
            $normalized = $this->normalizeRelativePath($raw, $discoveryRoot) ?? (realpath($raw) ?: $raw);
            $key = 'phpt:'.$normalized;
            $expected[$key] = ($expected[$key] ?? 0) + 1;
        }

        $actual = [];
        $errors = [];
        if ($executions === []) {
            $errors[] = '[test-execution] No execution reports supplied.';
        }
        foreach ($executions as $index => $execution) {
            $executed = new DOMDocument;
            if (! $executed->loadXML($execution, LIBXML_NONET) || ! in_array($executed->documentElement?->localName, ['testsuites', 'testsuite'], true) || $executed->doctype !== null) {
                throw new RuntimeException('Invalid PHPUnit execution report.');
            }
            $shardRoot = $executionRoots[$index] ?? $discoveryRoot;
            $shardPestRoot = $executionPestRoots !== null && array_key_exists($index, $executionPestRoots) ? $executionPestRoots[$index] : $discoveryPestRoot;
            foreach ($executed->getElementsByTagName('testcase') as $case) {
                $class = $case->getAttribute('class');
                $name = $case->getAttribute('name');
                $file = $case->getAttribute('file');
                $normalizedFile = $this->normalizeRelativePath($file, $shardRoot) ?? (realpath($file) ?: $file);
                if ($class === '') {
                    $normalizedClass = '';
                } else {
                    $caseFile = $name !== '' && str_ends_with($file, '::'.$name)
                        ? substr($file, 0, -strlen('::'.$name))
                        : $file;
                    $caseRelFile = $caseFile !== '' ? $this->normalizeRelativePath($caseFile, $shardRoot) : null;
                    if ($caseRelFile === null && $case->parentNode instanceof DOMElement) {
                        $suiteFile = $case->parentNode->getAttribute('file');
                        $caseRelFile = $suiteFile !== '' ? $this->normalizeRelativePath($suiteFile, $shardRoot) : null;
                    }
                    $normalizedCandidate = self::normalizePestClassName($class, $shardRoot, $shardPestRoot);
                    $useNormalized = false;
                    if ($normalizedCandidate !== $class && isset($expectedPestClasses[$normalizedCandidate])) {
                        if (! isset($expectedNativeClasses[$class])) {
                            $useNormalized = true;
                        } elseif ($caseRelFile !== null && isset($expectedPestFilesByClass[$normalizedCandidate][$caseRelFile])) {
                            $useNormalized = true;
                        } elseif ($caseRelFile !== null && isset($expectedNativeFilesByClass[$class][$caseRelFile])) {
                            $useNormalized = false;
                        } elseif (isset($expectedPestKeys[$normalizedCandidate.'::'.$name]) && ! isset($expectedNativeKeys[$class.'::'.$name])) {
                            $useNormalized = true;
                        }
                    }
                    $normalizedClass = $useNormalized ? $normalizedCandidate : $class;
                }
                $key = $class === '' ? 'phpt:'.$normalizedFile : $normalizedClass.'::'.$name;
                $actual[$key] = ($actual[$key] ?? 0) + 1;
                foreach (['failure', 'error', 'skipped', 'incomplete', 'risky'] as $status) {
                    if ($case->getElementsByTagName($status)->length > 0) {
                        $errors[] = '[test-execution] Report '.($index + 1).' contains '.$status.' test: '.$key.'.';
                    }
                }
            }
        }

        foreach (array_diff_key($identities, $selectedIds) as $id => $key) {
            $errors[] = '[test-execution] Loaded test omitted during discovery: '.$id.'.';
        }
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

    private static function normalizeExecutionIdentity(string $identity, ?string $checkoutRoot, ?string $pestRoot): string
    {
        $parts = explode('::', $identity, 2);
        if (count($parts) !== 2) {
            return $identity;
        }

        return self::normalizePestClassName($parts[0], $checkoutRoot, $pestRoot).'::'.$parts[1];
    }

    private static function normalizePestClassName(string $class, ?string $checkoutRoot, ?string $pestRoot = null): string
    {
        if ($checkoutRoot === null || $checkoutRoot === '') {
            return $class;
        }
        $resolvedCheckout = realpath($checkoutRoot);
        $checkout = rtrim(str_replace('\\', '/', $resolvedCheckout !== false ? $resolvedCheckout : $checkoutRoot), '/');
        if ($checkout === '') {
            return $class;
        }
        if ($pestRoot !== null && $pestRoot !== '') {
            $resolvedPest = realpath($pestRoot);
            $pest = rtrim(str_replace('\\', '/', $resolvedPest !== false ? $resolvedPest : $pestRoot), '/');
            if ($checkout === $pest) {
                return $class;
            }
            $extraPath = str_starts_with($checkout, $pest.'/')
                ? substr($checkout, strlen($pest) + 1)
                : ltrim($checkout, '/');
        } else {
            $extraPath = ltrim($checkout, '/');
        }
        if ($extraPath === '') {
            return $class;
        }
        $prefix = str_replace('/', '\\', ucfirst($extraPath));
        $prefix = (string) preg_replace('|%[a-fA-F0-9][a-fA-F0-9]|', '', $prefix);
        $prefix = str_replace(["\\'", '\\"'], '', $prefix);
        $prefix = (string) preg_replace('/[^\p{L}\p{N}\\\\]/u', '', $prefix);
        if ($prefix !== '' && str_starts_with($class, $prefix.'\\')) {
            return ucfirst(substr($class, strlen($prefix) + 1));
        }

        return $class;
    }

    private function normalizeRelativePath(string $candidate, ?string $alternateRoot = null): ?string
    {
        $normalized = str_replace('\\', '/', $candidate);
        if ($normalized === '' || preg_match('~(^|/)\.{1,2}(/|$)~D', $normalized) === 1) {
            return null;
        }
        if (str_starts_with($normalized, '/')) {
            $relative = $this->stripRootPrefix($normalized, $alternateRoot);
            if ($relative === null && str_starts_with($normalized, $this->project->root.'/')) {
                $relative = substr($normalized, strlen($this->project->root) + 1);
            }
            if ($relative === null) {
                $real = realpath($normalized);
                if ($real === false) {
                    return null;
                }
                $realNormalized = str_replace('\\', '/', $real);
                $relative = $this->stripRootPrefix($realNormalized, $alternateRoot);
                if ($relative === null && str_starts_with($realNormalized, $this->project->root.'/')) {
                    $relative = substr($realNormalized, strlen($this->project->root) + 1);
                }
            }
            if ($relative === null) {
                return null;
            }
        } else {
            $relative = ltrim($normalized, './');
        }

        if ($relative === '' || preg_match('~(^|/)\.{1,2}(/|$)~D', $relative) === 1) {
            return null;
        }
        $target = $this->project->root.'/'.$relative;
        if (file_exists($target)) {
            $real = realpath($target);
            if ($real === false) {
                return null;
            }
            $realNormalized = str_replace('\\', '/', $real);
            if (! str_starts_with($realNormalized, $this->project->root.'/')) {
                return null;
            }

            return substr($realNormalized, strlen($this->project->root) + 1);
        }

        return $relative;
    }

    private function stripRootPrefix(string $path, ?string $alternateRoot): ?string
    {
        if ($alternateRoot === null || $alternateRoot === '') {
            return null;
        }
        $candidates = [rtrim(str_replace('\\', '/', $alternateRoot), '/')];
        $resolved = realpath($alternateRoot);
        if ($resolved !== false) {
            $candidates[] = rtrim(str_replace('\\', '/', $resolved), '/');
        }
        foreach (array_unique($candidates) as $rootPrefix) {
            if ($rootPrefix !== '' && str_starts_with($path, $rootPrefix.'/')) {
                return substr($path, strlen($rootPrefix) + 1);
            }
        }

        return null;
    }

    private function isAbstractTestBaseFile(string $relative): bool
    {
        $code = file_get_contents($this->project->root.'/'.$relative);
        if ($code === false) {
            return false;
        }
        $ast = $this->parser->parse($code) ?? [];
        $hasAbstract = false;
        foreach ($ast as $stmt) {
            if ($stmt instanceof Node\Stmt\Namespace_) {
                foreach ($stmt->stmts as $inner) {
                    if ($inner instanceof Node\Stmt\Class_) {
                        if (! $inner->isAbstract()) {
                            return false;
                        }
                        $hasAbstract = true;

                        continue;
                    }
                    if (! $inner instanceof Node\Stmt\Use_ && ! $inner instanceof Node\Stmt\GroupUse && ! $inner instanceof Node\Stmt\Nop && ! $inner instanceof Node\Stmt\Interface_ && ! $inner instanceof Node\Stmt\Trait_ && ! $inner instanceof Node\Stmt\Enum_) {
                        return false;
                    }
                }

                continue;
            }
            if ($stmt instanceof Node\Stmt\Class_) {
                if (! $stmt->isAbstract()) {
                    return false;
                }
                $hasAbstract = true;

                continue;
            }
            if (! $stmt instanceof Node\Stmt\Declare_ && ! $stmt instanceof Node\Stmt\Use_ && ! $stmt instanceof Node\Stmt\GroupUse && ! $stmt instanceof Node\Stmt\Nop && ! $stmt instanceof Node\Stmt\Interface_ && ! $stmt instanceof Node\Stmt\Trait_ && ! $stmt instanceof Node\Stmt\Enum_) {
                return false;
            }
        }

        return $hasAbstract;
    }
}

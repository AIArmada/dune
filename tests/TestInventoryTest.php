<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Drivers\ProcessRunner;
use AIArmada\Dune\Project;
use AIArmada\Dune\Runner;
use AIArmada\Dune\TestInventory;

it('detects undiscovered monorepo tests and resolves Pest evaluated classes without counting helpers', function (): void {
    duneFixture(duneApp([
        'tests/RootTest.php' => '<?php declare(strict_types=1);',
        'tests/Pest.php' => '<?php declare(strict_types=1);',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; final class Thing {}',
        'packages/ledger/tests/WriteTest.php' => '<?php declare(strict_types=1);',
    ]), function (Project $project): void {
        $inventory = new TestInventory($project);
        $root = '<testClass name="P\\Tests\\RootTest" file="vendor/pest/TestCaseFactory.php(1) : eval() code"><testMethod id="one"/></testClass>';
        $package = '<testClass name="Tests\\WriteTest" file="packages/ledger/tests/WriteTest.php"><testMethod id="two"/></testClass>';
        $wrap = static fn (string $content): string => '<testSuite xmlns="https://xml.phpunit.de/testSuite"><tests>'.$content.'</tests></testSuite>';
        $map = ['P\\Tests\\RootTest' => $project->root.'/tests/RootTest.php'];
        expect($inventory->missing($wrap($root), $map))->toBe(['packages/ledger/tests/WriteTest.php'])
            ->and($inventory->missing($wrap($root.$package), $map))->toBe([])
            ->and($inventory->missing($wrap(''), $map))->toBe(['packages/ledger/tests/WriteTest.php', 'tests/RootTest.php'])
            ->and($inventory->missing($wrap($package), $map))->toBe(['tests/RootTest.php'])
            ->and(fn () => $inventory->missing('<!DOCTYPE testSuite>'.$wrap($root.$package), $map))->toThrow(RuntimeException::class, 'Invalid PHPUnit test discovery document');
    });
});

it('rejects default suite and group filters while allowing ordinary test suite definitions', function (): void {
    duneFixture(duneApp([
        'phpunit.xml.dist' => '<phpunit defaultTestSuite="Unit"><groups><exclude><group>slow</group></exclude></groups></phpunit>',
    ]), function (Project $project): void {
        $inventory = new TestInventory($project);
        expect($inventory->configurationErrors())->toHaveCount(2)
            ->and(implode("\n", $inventory->configurationErrors()))->toContain('defaultTestSuite', 'PHPUnit groups');
        file_put_contents($project->root.'/phpunit.xml', '<phpunit><testsuites><testsuite name="Unit"><directory>tests</directory></testsuite></testsuites></phpunit>');
        expect($inventory->configurationErrors())->toBe([]);
        file_put_contents($project->root.'/phpunit.xml', '<phpunit><groups><include><group>fast</group></include></groups></phpunit>');
        expect($inventory->configurationErrors())->toHaveCount(1);
    });
});

it('uses the active PHPUnit database declaration and rejects conflicting or unsafe CI targets', function (): void {
    duneFixture(duneApp([
        'phpunit.xml.dist' => '<phpunit><php><env name="DB_DATABASE" value="commerce_test"/></php></phpunit>',
    ]), function (Project $project): void {
        $inventory = new TestInventory($project);
        expect($inventory->ciDatabase())->toBe('commerce_test');
        $file = $project->root.'/phpunit.xml';
        file_put_contents($file, '<phpunit><php><env name="DB_DATABASE" value="ilmu360_test" force="true"/><server name="DB_DATABASE" value="ilmu360_test"/><env name="DB_CONNECTION" value="pgsql"/><env name="DB_URL" value=""/></php></phpunit>');
        expect($inventory->ciDatabase())->toBe('ilmu360_test');
        foreach ([
            '<env name="DB_DATABASE" value="one"/><server name="DB_DATABASE" value="two"/>' => 'Conflicting DB_DATABASE',
            '<env name="DB_DATABASE" value="template1"/>' => 'dedicated PostgreSQL CI database',
            '<env name="DB_DATABASE" value="unsafe;name"/>' => 'safe identifier',
            '<env name="DB_CONNECTION" value="sqlite"/>' => 'requires DB_CONNECTION=pgsql',
            '<env name="DB_URL" value="pgsql://external/db"/>' => 'requires an empty DB_URL',
            '<server name="DB_HOST" value="external.example"/>' => 'Forced DB_HOST conflicts',
            '<env name="DB_PORT" value="5433" force="1"/>' => 'Forced DB_PORT conflicts',
            '<env name="DB_USERNAME" value="other" force="true"/>' => 'Forced DB_USERNAME conflicts',
            '<server name="DB_PASSWORD" value="not-the-ci-password"/>' => 'Forced DB_PASSWORD conflicts',
        ] as $php => $message) {
            file_put_contents($file, '<phpunit><php>'.$php.'</php></phpunit>');
            expect(fn () => $inventory->ciDatabase())->toThrow(RuntimeException::class, $message);
        }
        file_put_contents($file, '<phpunit><php><env name="DB_HOST" value="local-dev"/><env name="DB_PASSWORD" value="local-dev-password"/><server name="DB_HOST" value="localhost"/><env name="DB_PORT" value="5432" force="true"/><env name="DB_USERNAME" value="dune" force="true"/><env name="DB_PASSWORD" value="dune-test" force="true"/></php></phpunit>');
        expect($inventory->ciDatabase())->toBe('dune');
        file_put_contents($file, '<phpunit><php><env name="DB_PASSWORD" value="do-not-print-this-password" force="true"/></php></phpunit>');
        try {
            $inventory->ciDatabase();
            throw new LogicException('Expected an invalid password override to fail.');
        } catch (RuntimeException $exception) {
            expect($exception->getMessage())->toContain('Forced DB_PASSWORD conflicts')
                ->not->toContain('do-not-print-this-password');
        }
    });
});

it('reconciles exact discovered execution identities including named and numeric datasets', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $inventory = new TestInventory($project);
        $discovery = '<testSuite><tests><testClass name="P\\Tests\\Example" file="tests/ExampleTest.php"><testMethod id="P\\Tests\\Example::testOne" name="testOne"/><testMethod id="P\\Tests\\Example::testTwo#0" name="testTwo"/><testMethod id="P\\Tests\\Example::testTwo#named" name="testTwo"/></testClass></tests></testSuite>';
        $identities = [
            'P\\Tests\\Example::testOne' => 'Tests\\Example::it runs once',
            'P\\Tests\\Example::testTwo#0' => 'Tests\\Example::it runs with data set #0',
            'P\\Tests\\Example::testTwo#named' => 'Tests\\Example::it runs with data set "named"',
        ];
        $one = '<testcase class="Tests\\Example" name="it runs once"/>';
        $numeric = '<testcase class="Tests\\Example" name="it runs with data set #0"/>';
        $named = '<testcase class="Tests\\Example" name="it runs with data set &quot;named&quot;"/>';
        $wrap = static fn (string $body): string => '<testsuites><testsuite>'.$body.'</testsuite></testsuites>';
        expect($inventory->executionErrors($discovery, $wrap($one.$numeric.$named), $identities))->toBe([])
            ->and($inventory->executionErrors($discovery, $wrap($one.$numeric.$numeric), $identities))->toHaveCount(2)
            ->and($inventory->executionErrors($discovery, $wrap($one.$numeric), $identities))->toContain('[test-execution] Expected 1 execution(s) of Tests\\Example::it runs with data set "named", observed 0.')
            ->and($inventory->executionErrors($discovery, $wrap($one.$numeric.$named.'<testcase class="Tests\\Example" name="unexpected"/>'), $identities))->toHaveCount(1)
            ->and($inventory->executionErrors($discovery, $wrap($one.$numeric.$named), [...$identities, 'P\\Tests\\Example::omitted' => 'Tests\\Example::it was omitted']))->toContain('[test-execution] Loaded test omitted during discovery: P\\Tests\\Example::omitted.')
            ->and(fn () => $inventory->executionErrors($discovery, $wrap($one), []))->toThrow(RuntimeException::class, 'Missing execution identity')
            ->and(fn () => $inventory->executionErrors($discovery, '<!DOCTYPE testsuites>'.$wrap($one), $identities))->toThrow(RuntimeException::class, 'Invalid PHPUnit execution report');
    });
});

it('reconciles discovery paths through a symlinked workspace root', function (): void {
    duneFixture(duneApp(['tests/RootTest.php' => '<?php declare(strict_types=1);']), function (Project $project): void {
        $alias = $project->root.'-alias';
        symlink($project->root, $alias);
        try {
            $inventory = new TestInventory(new Project($alias));
            $xml = '<testSuite><tests><testClass name="P\\Tests\\RootTest"><testMethod id="one"/></testClass></tests></testSuite>';
            expect($inventory->missing($xml, ['P\\Tests\\RootTest' => $alias.'/tests/RootTest.php']))->toBe([]);
            symlink($project->root.'/tests/RootTest.php', $project->root.'/tests/AliasTest.php');
            expect(fn () => $inventory->missing($xml, ['P\\Tests\\RootTest' => $alias.'/tests/RootTest.php']))->toThrow(RuntimeException::class, 'Symlinked');
        } finally {
            unlink($alias);
        }
    });
});

it('reconciles distributed reports and rejects missing, duplicate and failed tests', function (): void {
    duneFixture(duneApp(), function (Project $project): void {
        $inventory = new TestInventory($project);
        $discovery = '<testSuite><testMethod id="one"/><testMethod id="two"/></testSuite>';
        $identities = ['one' => 'Example::one', 'two' => 'Example::two'];
        $one = '<testcase class="Example" name="one"/>';
        $two = '<testcase class="Example" name="two"/>';
        $wrap = static fn (string $body): string => '<testsuites><testsuite>'.$body.'</testsuite></testsuites>';
        expect($inventory->distributedExecutionErrors($discovery, [$wrap($one), $wrap($two)], $identities))->toBe([])
            ->and($inventory->distributedExecutionErrors($discovery, [$wrap($one)], $identities))->toContain('[test-execution] Expected 1 execution(s) of Example::two, observed 0.')
            ->and($inventory->distributedExecutionErrors($discovery, [$wrap($one), $wrap($one.$two)], $identities))->toContain('[test-execution] Expected 1 execution(s) of Example::one, observed 2.');
        foreach (['failure', 'error', 'skipped', 'incomplete', 'risky'] as $status) {
            $bad = '<testcase class="Example" name="two"><'.$status.'/></testcase>';
            expect($inventory->distributedExecutionErrors($discovery, [$wrap($one), $wrap($bad)], $identities))->toContain('[test-execution] Report 2 contains '.$status.' test: Example::two.');
        }
    });
});

it('writes a shard receipt even when Pest leaves empty or missing execution evidence', function (int $status, string $report): void {
    duneFixture(duneApp([
        'vendor/bin/pest' => '',
        'discovery/discovery.xml' => '<testSuite><testMethod id="one"/></testSuite>',
        'discovery/metadata.json' => '{"files":{},"identities":{"one":"Example::one"}}',
    ]), function (Project $project) use ($status, $report): void {
        $executor = new readonly class($status, $report) implements ProcessExecutor
        {
            public function __construct(private int $status, private string $report) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                $junit = array_last($command);
                if ($this->report === 'empty') {
                    file_put_contents($junit, '');
                } elseif ($this->report === 'symlink') {
                    symlink($directory.'/discovery/discovery.xml', $junit);
                }

                return $this->status;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                throw new LogicException('Unexpected capture.');
            }
        };
        $runner = new Runner($project->root, $executor);
        $args = ['tests:shard', $project->root.'/discovery', '1/1', $project->root.'/shard'];
        if ($status === 0) {
            expect(fn () => $runner->run($args))->toThrow(RuntimeException::class, 'required shard execution report');
        } else {
            expect($runner->run($args))->toBe($status);
        }
        $receipt = $project->manifest('shard/receipt.json');
        expect($receipt['status'])->toBe($status)
            ->and($receipt['junit'])->toBeNull();
    });
})->with([[1, 'empty'], [1, 'missing'], [1, 'symlink'], [0, 'empty'], [0, 'missing'], [0, 'symlink']]);

it('exempts declaration-only abstract test base classes without exempting concrete or Pest-call test files', function (): void {
    duneFixture(duneApp([
        'tests/BaseContractTest.php' => '<?php declare(strict_types=1); namespace Tests; use PHPUnit\Framework\TestCase; abstract class BaseContractTest extends TestCase {}',
        'tests/ConcreteTest.php' => '<?php declare(strict_types=1); namespace Tests; final class ConcreteTest extends BaseContractTest {}',
        'tests/PestCallsTest.php' => '<?php declare(strict_types=1); namespace Tests; abstract class Helper {} it("runs", function (): void {});',
    ]), function (Project $project): void {
        $inventory = new TestInventory($project);
        $wrap = static fn (string $content): string => '<testSuite><tests>'.$content.'</tests></testSuite>';
        $root = '<testClass name="P\Tests\ConcreteTest" file="tests/ConcreteTest.php"><testMethod id="one"/></testClass>';
        expect($inventory->missing($wrap(''), []))->toBe(['tests/ConcreteTest.php', 'tests/PestCallsTest.php'])
            ->and($inventory->missing($wrap($root.'<testClass name="P\Tests\PestCallsTest" file="tests/PestCallsTest.php"><testMethod id="two"/></testClass>'), []))->toBe([]);
    });
});

it('rejects empty test discovery suites cleanly before shard execution', function (): void {
    duneFixture(duneApp([
        'vendor/bin/pest' => '',
    ]), function (Project $project): void {
        $executor = new readonly class implements ProcessExecutor
        {
            public function execute(array $command, string $directory, array $environment): int
            {
                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                $args = array_values($command);
                $xmlIndex = array_search('--list-tests-xml', $args, true);
                if (is_int($xmlIndex) && isset($args[$xmlIndex + 1])) {
                    file_put_contents($args[$xmlIndex + 1], '<testSuite/>');
                }
                if (isset($environment['DUNE_TEST_DISCOVERY_MAP'])) {
                    file_put_contents($environment['DUNE_TEST_DISCOVERY_MAP'], json_encode([
                        'schema' => 1,
                        'root' => $directory,
                        'files' => [],
                        'identities' => [],
                    ], JSON_THROW_ON_ERROR));
                }

                return '';
            }
        };
        $inventory = new TestInventory($project);
        expect($inventory->discoveryErrors('<testSuite/>', []))->toContain('[test-discovery] Discovery selected no test identities.')
            ->and(new Runner($project->root, $executor)->run(['tests:discover', $project->root.'/discovery']))->toBe(1);
    });
});

it('reconciles relative discovery metadata and PHPT tests across separate checkout paths', function (): void {
    duneFixture(duneApp([
        'tests/Feature/SampleTest.php' => '<?php declare(strict_types=1);',
        'tests/SamplePhptTest.phpt' => "--TEST--\nsample\n--FILE--\n<?php echo 'ok';\n--EXPECT--\nok",
    ]), function (Project $reconcileProject): void {
        duneFixture(duneApp([
            'tests/Feature/SampleTest.php' => '<?php declare(strict_types=1);',
            'tests/SamplePhptTest.phpt' => "--TEST--\nsample\n--FILE--\n<?php echo 'ok';\n--EXPECT--\nok",
        ]), function (Project $discoveryProject) use ($reconcileProject): void {
            $inventory = new TestInventory($reconcileProject);
            $discovery = '<testSuite><tests>'
                .'<testClass name="P\Tests\Feature\SampleTest" file="'.$discoveryProject->root.'/tests/Feature/SampleTest.php">'
                .'<testMethod id="P\Tests\Feature\SampleTest::it passes" name="it passes"/>'
                .'</testClass>'
                .'<phpt file="'.$discoveryProject->root.'/tests/SamplePhptTest.phpt"/>'
                .'</tests></testSuite>';
            $files = ['P\Tests\Feature\SampleTest' => $discoveryProject->root.'/tests/Feature/SampleTest.php'];
            $identities = ['P\Tests\Feature\SampleTest::it passes' => 'Tests\Feature\SampleTest::it passes'];
            $shardOneRoot = $reconcileProject->root.'-shard-1';
            $shardTwoRoot = $reconcileProject->root.'-shard-2';
            $junitOne = '<testsuites><testsuite><testcase class="Tests\Feature\SampleTest" name="it passes" file="'.$shardOneRoot.'/tests/Feature/SampleTest.php"/></testsuite></testsuites>';
            $junitTwo = '<testsuites><testsuite><testcase class="" name="'.$shardTwoRoot.'/tests/SamplePhptTest.phpt" file="'.$shardTwoRoot.'/tests/SamplePhptTest.phpt"/></testsuite></testsuites>';
            expect($inventory->missing($discovery, $files, $discoveryProject->root))->toBe([])
                ->and($inventory->distributedExecutionErrors($discovery, [$junitOne, $junitTwo], $identities, $discoveryProject->root, [$shardOneRoot, $shardTwoRoot]))->toBe([]);
        });
    });
});

it('reconciles distributed Pest shards across separate checkouts sharing a symlinked vendor directory', function (): void {
    duneFixture(duneApp(), function (Project $base): void {
        $vendorTarget = dirname(__DIR__).'/vendor';
        $sharedPestRoot = dirname(__DIR__);
        $files = [
            'phpunit.xml' => '<phpunit bootstrap="vendor/autoload.php" colors="true"><testsuites><testsuite name="Suite"><directory>tests</directory></testsuite></testsuites></phpunit>',
            'tests/AlphaTest.php' => "<?php declare(strict_types=1);\nit('alpha', fn () => expect(true)->toBeTrue());\n",
            'tests/BetaTest.php' => "<?php declare(strict_types=1);\nit('beta', fn () => expect(true)->toBeTrue());\n",
            'tests/GammaTest.php' => "<?php declare(strict_types=1);\nit('gamma', fn () => expect(true)->toBeTrue());\n",
            'tests/DeltaTest.php' => "<?php declare(strict_types=1);\nit('delta', fn () => expect(true)->toBeTrue());\n",
            'tests/NativeTest.php' => "<?php declare(strict_types=1);\nnamespace Tests;\nuse PHPUnit\\Framework\\TestCase;\nfinal class NativeTest extends TestCase { public function testNative(): void { self::assertTrue(true); } }\n",
        ];

        $writeCheckout = static function (string $dir) use ($files, $vendorTarget): void {
            mkdir($dir.'/app', 0775, true);
            mkdir($dir.'/tests', 0775, true);
            foreach ($files as $relative => $content) {
                file_put_contents($dir.'/'.$relative, $content);
            }
            file_put_contents($dir.'/composer.json', '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"autoload-dev":{"psr-4":{"Tests\\\\":"tests/"}}}');
            symlink($vendorTarget, $dir.'/vendor');
        };

        $checkoutA = $base->root.'/checkout-a';
        $checkoutB = $base->root.'/checkout-b';
        $checkoutC = $base->root.'/checkout-c';
        $writeCheckout($checkoutA);
        $writeCheckout($checkoutB);
        $writeCheckout($checkoutC);

        $executor = new ProcessRunner;
        $discoveryDir = $base->root.'/discovery';
        $shard1Dir = $base->root.'/shard-1';
        $shard2Dir = $base->root.'/shard-2';

        expect(new Runner($checkoutA, $executor)->run(['tests:discover', $discoveryDir]))->toBe(0)
            ->and(new Runner($checkoutB, $executor)->run(['tests:shard', $discoveryDir, '1/2', $shard1Dir]))->toBe(0)
            ->and(new Runner($checkoutC, $executor)->run(['tests:shard', $discoveryDir, '2/2', $shard2Dir]))->toBe(0);

        $metadata = json_decode((string) file_get_contents($discoveryDir.'/metadata.json'), true, 512, JSON_THROW_ON_ERROR);
        expect($metadata['pestRoot'])->toBe($sharedPestRoot)
            ->and(new Runner($checkoutA, $executor)->run(['tests:reconcile', $discoveryDir, $shard1Dir, $shard2Dir]))->toBe(0);
    });
});

it('does not strip Pest root prefixes from native PHPUnit test classes during reconciliation', function (): void {
    duneFixture(duneApp([
        'tests/NativeTest.php' => '<?php declare(strict_types=1);',
        'tests/DatasetTest.php' => '<?php declare(strict_types=1);',
    ]), function (Project $project): void {
        $inventory = new TestInventory($project);
        $discoveryRoot = '/workspace/checkout-a';
        $shardRoot = '/workspace/Cases';
        $sharedPestRoot = '/workspace';

        $discovery = '<testSuite><tests>'
            .'<testClass name="Cases\NativeTest" file="'.$discoveryRoot.'/tests/NativeTest.php">'
            .'<testMethod id="Cases\NativeTest::testNative" name="testNative"/>'
            .'</testClass>'
            .'<testClass name="P\Tests\DatasetTest" file="'.$discoveryRoot.'/tests/DatasetTest.php">'
            .'<testMethod id="P\Tests\DatasetTest::it works" name="it works"/>'
            .'</testClass>'
            .'</tests></testSuite>';
        $identities = [
            'Cases\NativeTest::testNative' => 'Cases\NativeTest::testNative',
            'P\Tests\DatasetTest::it works' => 'Tests\DatasetTest::it works',
        ];
        $junit = '<testsuites><testsuite>'
            .'<testcase class="Cases\NativeTest" name="testNative" file="'.$shardRoot.'/tests/NativeTest.php"/>'
            .'<testcase class="Cases\Tests\DatasetTest" name="it works" file="'.$shardRoot.'/tests/DatasetTest.php"/>'
            .'</testsuite></testsuites>';

        expect($inventory->distributedExecutionErrors(
            $discovery,
            [$junit],
            $identities,
            $discoveryRoot,
            [$shardRoot],
            $sharedPestRoot,
            [$sharedPestRoot],
        ))->toBe([]);
    });
});

it('reconciles native PHPUnit classes inside P namespaces and nested discovery checkouts', function (): void {
    duneFixture(duneApp(), function (Project $base): void {
        $vendorTarget = dirname(__DIR__).'/vendor';
        $outer = $base->root.'/outer';
        $inner = $outer.'/inner';

        $resolvedOuter = str_replace('\\', '/', realpath($base->root) ?: $base->root).'/outer';
        $sanitizedInnerPath = (string) preg_replace('/[^\p{L}\p{N}\\\\]/u', '', str_replace('/', '\\', ucfirst(ltrim($resolvedOuter.'/inner', '/'))));
        $nativeNamespace = 'P\\'.$sanitizedInnerPath.'\\Tests';

        $writeSuite = static function (string $dir) use ($vendorTarget, $nativeNamespace): void {
            foreach (['app', 'tests'] as $sub) {
                if (! is_dir($dir.'/'.$sub)) {
                    mkdir($dir.'/'.$sub, 0775, true);
                }
            }
            file_put_contents($dir.'/composer.json', '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"autoload-dev":{"psr-4":{"Tests\\\\":"tests/"}}}');
            file_put_contents($dir.'/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php" colors="true"><testsuites><testsuite name="Suite"><directory>tests</directory></testsuite></testsuites></phpunit>');
            file_put_contents($dir.'/tests/PestOneTest.php', "<?php declare(strict_types=1);\nit('one', fn () => expect(true)->toBeTrue());\n");
            file_put_contents($dir.'/tests/PestTwoTest.php', "<?php declare(strict_types=1);\nit('two', fn (int \$v) => expect(\$v)->toBeInt())->with([1, 2]);\n");
            file_put_contents($dir.'/tests/NativeTest.php', "<?php declare(strict_types=1);\nnamespace {$nativeNamespace};\nuse PHPUnit\\Framework\\Attributes\\DataProvider;\nuse PHPUnit\\Framework\\TestCase;\nfinal class NativeTest extends TestCase {\n    public static function cases(): array { return [[1], [2]]; }\n    #[DataProvider('cases')]\n    public function testNative(int \$v): void { self::assertGreaterThan(0, \$v); }\n}\n");
            if (! file_exists($dir.'/vendor') && ! is_link($dir.'/vendor')) {
                symlink($vendorTarget, $dir.'/vendor');
            }
        };

        $sibling = $base->root.'/sibling';
        $writeSuite($inner);
        $writeSuite($sibling);
        foreach (['app', 'tests'] as $sub) {
            if (! is_dir($outer.'/'.$sub)) {
                mkdir($outer.'/'.$sub, 0775, true);
            }
        }
        file_put_contents($outer.'/composer.json', '{"name":"example/app","autoload":{"psr-4":{"App\\\\":"app/"}},"autoload-dev":{"psr-4":{"Tests\\\\":"tests/"}}}');
        file_put_contents($outer.'/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php" colors="true"><testsuites><testsuite name="Suite"><directory>inner/tests</directory></testsuite></testsuites></phpunit>');
        symlink($vendorTarget, $outer.'/vendor');

        $executor = new ProcessRunner;
        $discoveryDir = $base->root.'/discovery';
        $shard1Dir = $base->root.'/shard-1';
        $shard2Dir = $base->root.'/shard-2';

        expect(new Runner($inner, $executor)->run(['tests:discover', $discoveryDir]))->toBe(0)
            ->and(new Runner($sibling, $executor)->run(['tests:shard', $discoveryDir, '1/2', $shard1Dir]))->toBe(0)
            ->and(new Runner($sibling, $executor)->run(['tests:shard', $discoveryDir, '2/2', $shard2Dir]))->toBe(0)
            ->and(new Runner($inner, $executor)->run(['tests:reconcile', $discoveryDir, $shard1Dir, $shard2Dir]))->toBe(0);

        $nestedDiscovery = $base->root.'/nested-discovery';
        $nestedShard = $base->root.'/nested-shard';
        $writeSuite($outer);
        file_put_contents($outer.'/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php" colors="true"><testsuites><testsuite name="Suite"><directory>tests</directory></testsuite></testsuites></phpunit>');

        expect(new Runner($inner, $executor)->run(['tests:discover', $nestedDiscovery]))->toBe(0)
            ->and(new Runner($outer, $executor)->run(['tests:shard', $nestedDiscovery, '1/1', $nestedShard]))->toBe(0)
            ->and(new Runner($inner, $executor)->run(['tests:reconcile', $nestedDiscovery, $nestedShard]))->toBe(0);
    });
});

it('reconciles a generated Pest test class even when a native PHPUnit class shares its trimmed name', function (): void {
    duneFixture(duneApp(), function (Project $base): void {
        $vendorTarget = dirname(__DIR__).'/vendor';
        $child = $base->root.'/child';
        mkdir($child.'/app', 0775, true);
        mkdir($child.'/tests/Native', 0775, true);
        file_put_contents($child.'/composer.json', '{"name":"example/child","autoload":{"psr-4":{"App\\\\":"app/"}},"autoload-dev":{"psr-4":{"Tests\\\\":"tests/"}}}');
        file_put_contents($child.'/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php" colors="true"><testsuites><testsuite name="Suite"><directory>tests</directory></testsuite></testsuites></phpunit>');
        file_put_contents($child.'/tests/FooTest.php', "<?php declare(strict_types=1);\nit('works', fn () => expect(true)->toBeTrue());\n");
        file_put_contents($child.'/tests/Native/FooTest.php', "<?php declare(strict_types=1);\nnamespace Child\\tests;\nuse PHPUnit\\Framework\\TestCase;\nfinal class FooTest extends TestCase { public function testNative(): void { self::assertTrue(true); } }\n");
        symlink($vendorTarget, $child.'/vendor');

        $executor = new ProcessRunner;
        $discoveryDir = $base->root.'/discovery';
        $shard1Dir = $base->root.'/shard-1';

        expect(new Runner($child, $executor)->run(['tests']))->toBe(0)
            ->and(new Runner($child, $executor)->run(['tests:discover', $discoveryDir]))->toBe(0)
            ->and(new Runner($child, $executor)->run(['tests:shard', $discoveryDir, '1/1', $shard1Dir]))->toBe(0)
            ->and(new Runner($child, $executor)->run(['tests:reconcile', $discoveryDir, $shard1Dir]))->toBe(0);

        $inventory = new TestInventory(new Project($child));
        $discovery = '<testSuite><tests>'
            .'<testClass name="P\Child\tests\FooTest" file="'.$child.'/tests/FooTest.php">'
            .'<testMethod id="P\Child\tests\FooTest::testNative" name="testNative"/>'
            .'</testClass>'
            .'<testClass name="Child\tests\FooTest" file="'.$child.'/tests/Native/FooTest.php">'
            .'<testMethod id="Child\tests\FooTest::testNative" name="testNative"/>'
            .'</testClass>'
            .'</tests></testSuite>';
        $identities = [
            'P\Child\tests\FooTest::testNative' => 'Child\tests\FooTest::testNative',
            'Child\tests\FooTest::testNative' => 'Child\tests\FooTest::testNative',
        ];
        $pestFiles = ['P\Child\tests\FooTest' => $child.'/tests/FooTest.php'];
        $sharedPestRoot = $base->root;
        $junit = '<testsuites><testsuite>'
            .'<testcase class="Child\tests\FooTest" name="testNative" file="'.$child.'/tests/FooTest.php::testNative"/>'
            .'<testcase class="Child\tests\FooTest" name="testNative" file="Foo (Child\tests\Foo)::testNative"/>'
            .'</testsuite></testsuites>';

        expect($inventory->distributedExecutionErrors(
            $discovery,
            [$junit],
            $identities,
            $child,
            [$child],
            $sharedPestRoot,
            [$sharedPestRoot],
            $pestFiles,
        ))->toBe([]);
    });
});

it('lets consumers select parallel worker counts beyond the previous ceiling', function (): void {
    duneFixture(duneApp([
        'vendor/bin/pest' => '',
        'discovery/discovery.xml' => '<testSuite><testMethod id="one"/></testSuite>',
        'discovery/metadata.json' => '{"files":{},"identities":{"one":"Example::one"}}',
    ]), function (Project $project): void {
        $executor = new class implements ProcessExecutor
        {
            /** @var list<string> */
            public array $command = [];

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->command = $command;

                return 1;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                throw new LogicException('Unexpected capture.');
            }
        };
        $previous = getenv('DUNE_TEST_PROCESSES');
        try {
            putenv('DUNE_TEST_PROCESSES=128');
            $runner = new Runner($project->root, $executor);
            expect($runner->run(['tests:shard', $project->root.'/discovery', '1/1', $project->root.'/shard']))->toBe(1)
                ->and($executor->command)->toContain('--parallel', '--processes=128');

            foreach (['0', '-1', '1.5', '01', (string) PHP_INT_MAX.'0'] as $invalid) {
                putenv('DUNE_TEST_PROCESSES='.$invalid);
                expect(fn () => $runner->run(['tests:shard', $project->root.'/discovery', '1/1', $project->root.'/invalid-'.$invalid]))
                    ->toThrow(RuntimeException::class, 'DUNE_TEST_PROCESSES must be an integer');
            }
        } finally {
            putenv($previous === false ? 'DUNE_TEST_PROCESSES' : 'DUNE_TEST_PROCESSES='.$previous);
        }
    });
});

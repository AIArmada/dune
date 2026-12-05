<?php

declare(strict_types=1);

use AIArmada\Dune\Project;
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
            ->and($inventory->missing($wrap($package), $map))->toBe(['tests/RootTest.php']);
    });
});

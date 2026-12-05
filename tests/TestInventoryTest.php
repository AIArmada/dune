<?php

declare(strict_types=1);

use AIArmada\Dune\Project;
use AIArmada\Dune\TestInventory;

it('detects undiscovered monorepo tests without counting helpers', function (): void {
    duneFixture(duneApp([
        'tests/RootTest.php' => '<?php declare(strict_types=1);',
        'tests/Pest.php' => '<?php declare(strict_types=1);',
        'packages/ledger/composer.json' => '{"name":"example/ledger","autoload":{"psr-4":{"Example\\\\Ledger\\\\":"src/"}}}',
        'packages/ledger/src/Thing.php' => '<?php declare(strict_types=1); namespace Example\\Ledger; final class Thing {}',
        'packages/ledger/tests/WriteTest.php' => '<?php declare(strict_types=1);',
    ]), function (Project $project): void {
        $inventory = new TestInventory($project);
        $root = "Available test files:\n - ".$project->root."/tests/RootTest.php\n";
        expect($inventory->missing($root))->toBe(['packages/ledger/tests/WriteTest.php'])
            ->and($inventory->missing($root." - packages/ledger/tests/WriteTest.php\n"))->toBe([])
            ->and($inventory->missing(''))->toBe(['packages/ledger/tests/WriteTest.php', 'tests/RootTest.php']);
    });
});

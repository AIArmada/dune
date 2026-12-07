<?php

declare(strict_types=1);

use AIArmada\Dune\Contracts\ProcessExecutor;
use AIArmada\Dune\Project;
use AIArmada\Dune\VerificationHarness;

it('runs the project verification journey and preserves new evidence through cleanup', function (int $driveStatus, bool $removeEvidence): void {
    $manifest = '{"schema":1,"journeys":{"sample":{"launch":["launch"],"doctor":["doctor"],"drive":["drive"],"evidence":["evidence"],"cleanup":["cleanup"],"artifacts":["verify/evidence/sample/proof.json"]}}}';
    duneFixture(duneApp(['verify/harness.json' => $manifest]), function (Project $project) use ($driveStatus, $removeEvidence): void {
        $executor = new class($driveStatus, $removeEvidence) implements ProcessExecutor
        {
            public array $commands = [];

            public function __construct(private readonly int $driveStatus, private readonly bool $removeEvidence) {}

            public function execute(array $command, string $directory, array $environment): int
            {
                $step = $command[0];
                $this->commands[] = $step;
                $path = $directory.'/verify/evidence/sample/proof.json';
                if ($step === 'drive') {
                    return $this->driveStatus;
                }
                if ($step === 'evidence') {
                    mkdir(dirname($path), 0775, true);
                    file_put_contents($path, '{"observed":true}');
                }
                if ($step === 'cleanup' && $this->removeEvidence && is_file($path)) {
                    unlink($path);
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                throw new LogicException('Unexpected capture.');
            }
        };
        $harness = new VerificationHarness($project, $executor);
        expect($harness->plan('sample')['artifacts'])->toBe(['verify/evidence/sample/proof.json'])
            ->and($executor->commands)->toBe([]);
        if ($removeEvidence) {
            expect(fn () => $harness->run('sample'))->toThrow(RuntimeException::class, 'verification evidence');
        } else {
            expect($harness->run('sample'))->toBe($driveStatus);
        }
        expect($executor->commands)->toBe($driveStatus === 0 ? ['launch', 'doctor', 'drive', 'evidence', 'cleanup'] : ['launch', 'doctor', 'drive', 'cleanup']);
        if ($driveStatus === 0 && ! $removeEvidence) {
            expect(fn () => $harness->run('sample'))->toThrow(RuntimeException::class, 'Existing verification evidence');
        }
    });
})->with([[0, false], [1, false], [0, true]]);

it('preserves primary step exceptions even when cleanup also throws', function (): void {
    $manifest = '{"schema":1,"journeys":{"sample":{"launch":["launch"],"doctor":["doctor"],"drive":["drive"],"evidence":["evidence"],"cleanup":["cleanup"],"artifacts":["verify/evidence/sample/proof.json"]}}}';
    duneFixture(duneApp(['verify/harness.json' => $manifest]), function (Project $project): void {
        $executor = new class implements ProcessExecutor
        {
            public array $commands = [];

            public function execute(array $command, string $directory, array $environment): int
            {
                $this->commands[] = $command[0];
                if ($command[0] === 'drive') {
                    throw new RuntimeException('Primary drive failure.');
                }
                if ($command[0] === 'cleanup') {
                    throw new RuntimeException('Secondary cleanup failure.');
                }

                return 0;
            }

            public function capture(array $command, string $directory, array $environment): string
            {
                throw new LogicException('Unexpected capture.');
            }
        };
        $harness = new VerificationHarness($project, $executor);
        expect(fn () => $harness->run('sample'))->toThrow(RuntimeException::class, 'Primary drive failure.')
            ->and($executor->commands)->toBe(['launch', 'doctor', 'drive', 'cleanup']);
    });
});

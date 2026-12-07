<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use AIArmada\Dune\Contracts\ProcessExecutor;
use RuntimeException;
use Throwable;

final readonly class VerificationHarness
{
    private const array STEPS = ['launch', 'doctor', 'drive', 'evidence', 'cleanup'];

    public function __construct(private Project $project, private ProcessExecutor $executor) {}

    /**
     * @return array{steps: array<string, list<string>>, artifacts: list<string>}
     */
    public function plan(string $journey): array
    {
        if (preg_match('/^[a-z][a-z0-9_-]*$/D', $journey) !== 1) {
            throw new RuntimeException('Invalid verification journey name.');
        }
        $document = $this->project->manifest('verify/harness.json');
        $journeys = $document['journeys'] ?? null;
        $definition = is_array($journeys) ? ($journeys[$journey] ?? null) : null;
        if (($document['schema'] ?? null) !== 1 || ! is_array($definition)) {
            throw new RuntimeException('Missing verification journey: '.$journey);
        }
        $steps = [];
        foreach (self::STEPS as $step) {
            $command = $definition[$step] ?? null;
            if (! is_array($command) || ! array_is_list($command) || $command === [] || ! array_all($command, static fn (mixed $argument): bool => is_string($argument) && ! str_contains($argument, "\0")) || $command[0] === '') {
                throw new RuntimeException('Verification step requires a literal argv list: '.$step);
            }
            $steps[$step] = $command;
        }
        $artifacts = $definition['artifacts'] ?? null;
        if (! is_array($artifacts) || ! array_is_list($artifacts) || $artifacts === []) {
            throw new RuntimeException('Declare verification evidence artifacts.');
        }
        $prefix = 'verify/evidence/'.$journey.'/';
        $paths = [];
        foreach ($artifacts as $path) {
            if (! is_string($path) || ! str_starts_with($path, $prefix) || preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_.-]+)+$~D', $path) !== 1 || preg_match('~(^|/)\.{1,2}(/|$)~D', $path) === 1 || $this->project->hasSymlink($path) || in_array($path, $paths, true)) {
                throw new RuntimeException('Invalid, duplicate or symlinked verification artifact path.');
            }
            $paths[] = $path;
        }

        return ['steps' => $steps, 'artifacts' => $paths];
    }

    public function run(string $journey): int
    {
        $plan = $this->plan($journey);
        foreach ($plan['artifacts'] as $path) {
            if (file_exists($this->project->root.'/'.$path)) {
                throw new RuntimeException('Existing verification evidence; archive it before running: '.$path);
            }
        }
        $status = 0;
        $evidence = [];
        $primaryException = null;
        try {
            foreach (['launch', 'doctor', 'drive', 'evidence'] as $step) {
                $status = $this->executor->execute($plan['steps'][$step], $this->project->root, []);
                if ($status !== 0) {
                    break;
                }
            }
            if ($status === 0) {
                $evidence = $this->hashes($plan['artifacts']);
            }
        } catch (Throwable $exception) {
            $primaryException = $exception;
        } finally {
            try {
                $status = max($status, $this->executor->execute($plan['steps']['cleanup'], $this->project->root, []));
            } catch (Throwable $cleanupException) {
                if ($primaryException !== null) {
                    throw new RuntimeException($primaryException->getMessage().' Cleanup failed: '.$cleanupException->getMessage(), 0, $primaryException);
                }

                throw $cleanupException;
            }
        }
        if ($primaryException !== null) {
            if ($status !== 0) {
                throw new RuntimeException($primaryException->getMessage().' Cleanup exited with status '.$status.'.', 0, $primaryException);
            }

            throw $primaryException;
        }
        if ($evidence !== [] && $evidence !== $this->hashes($plan['artifacts'])) {
            throw new RuntimeException('Verification cleanup changed captured evidence.');
        }

        return $status;
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, string>
     */
    private function hashes(array $paths): array
    {
        $hashes = [];
        foreach ($paths as $path) {
            $file = $this->project->root.'/'.$path;
            if ($this->project->hasSymlink($path) || ! is_file($file) || filesize($file) === 0) {
                throw new RuntimeException('Missing, empty or symlinked verification evidence: '.$path);
            }
            $hash = hash_file('sha256', $file);
            if ($hash === false) {
                throw new RuntimeException('Cannot hash verification evidence: '.$path);
            }
            $hashes[$path] = $hash;
        }

        return $hashes;
    }
}

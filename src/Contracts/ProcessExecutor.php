<?php

declare(strict_types=1);

namespace AIArmada\Dune\Contracts;

interface ProcessExecutor
{
    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     */
    public function execute(array $command, string $directory, array $environment): int;

    /**
     * @param  list<string>  $command
     * @param  array<string, string|false>  $environment
     */
    public function capture(array $command, string $directory, array $environment): string;
}

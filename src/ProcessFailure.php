<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;
use Throwable;

final class ProcessFailure extends RuntimeException
{
    public function __construct(string $message, public readonly string $output, public readonly int $exitStatus, public readonly string $errorOutput, Throwable $previous)
    {
        parent::__construct($message, $exitStatus, $previous);
    }

    public function diagnosticDetail(): string
    {
        $detail = trim($this->errorOutput);
        if ($detail === '') {
            $detail = trim($this->getMessage());
        }

        return 'Process exited with status '.$this->exitStatus.': '.mb_convert_encoding(substr($detail, -4096), 'UTF-8', 'UTF-8');
    }
}

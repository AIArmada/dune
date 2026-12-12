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

        if (strlen($detail) > 4096) {
            $detail = substr($detail, 0, 2048)."\n[output truncated]\n".substr($detail, -2048);
        }

        return 'Process exited with status '.$this->exitStatus.': '.mb_convert_encoding($detail, 'UTF-8', 'UTF-8');
    }
}

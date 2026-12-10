<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use PHPStan\Command\AnalysisResult;
use PHPStan\Command\ErrorFormatter\ErrorFormatter;
use PHPStan\Command\Output;
use stdClass;

final class AnalysisErrorFormatter implements ErrorFormatter
{
    public function formatErrors(AnalysisResult $analysisResult, Output $output): int
    {
        $files = [];
        foreach ($analysisResult->getFileSpecificErrors() as $error) {
            $file = $error->getTraitFilePath() ?? $error->getFilePath();
            $files[$file] ??= ['errors' => 0, 'messages' => []];
            $files[$file]['errors']++;
            $message = [
                'message' => $error->getMessage(),
                'line' => $error->getLine(),
                'identifier' => $error->getIdentifier(),
                'metadata' => $error->getMetadata(),
            ];
            if ($error->getFilePath() !== $file || $error->getFile() !== $file) {
                $message['analysisFile'] = $error->getFilePath();
                $message['analysisDescription'] = $error->getFile();
            }
            if ($error->getTraitContexts() !== []) {
                $message['traitContexts'] = $error->getTraitContexts();
            }
            $files[$file]['messages'][] = $message;
        }
        $errors = $analysisResult->getNotFileSpecificErrors();
        $output->writeRaw(json_encode([
            'totals' => ['errors' => count($errors), 'file_errors' => count($analysisResult->getFileSpecificErrors())],
            'files' => $files === [] ? new stdClass : $files,
            'errors' => $errors,
        ], JSON_THROW_ON_ERROR));

        return $analysisResult->hasErrors() ? 1 : 0;
    }
}

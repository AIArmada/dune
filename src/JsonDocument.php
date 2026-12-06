<?php

declare(strict_types=1);

namespace AIArmada\Dune;

use RuntimeException;
use stdClass;

final class JsonDocument
{
    /** @return array<string, mixed> */
    public static function decode(string $json, string $file): array
    {
        self::decodeObject($json, $file);

        $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($value)) {
            throw new RuntimeException('Expected JSON object: '.$file);
        }

        return $value;
    }

    public static function decodeObject(string $json, string $file): stdClass
    {
        $value = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        if (! $value instanceof stdClass) {
            throw new RuntimeException('Expected JSON object: '.$file);
        }

        $stack = [];
        if (preg_match_all('~"(?:[^"\\\\]++|\\\\.)*+"|[{}\[\]:,]~s', $json, $matches) === false) {
            throw new RuntimeException('Cannot verify JSON keys in '.$file.': '.preg_last_error_msg());
        }
        $tokens = $matches[0];
        foreach ($tokens as $index => $token) {
            if ($token === '{' || $token === '[') {
                $stack[] = [];

                continue;
            }
            if ($token === '}' || $token === ']') {
                array_pop($stack);

                continue;
            }
            if (! str_starts_with($token, '"') || ($tokens[$index + 1] ?? null) !== ':') {
                continue;
            }
            $key = json_decode($token, true, 512, JSON_THROW_ON_ERROR);
            $depth = array_key_last($stack);
            if (! is_string($key) || $depth === null) {
                throw new RuntimeException('Invalid JSON key in '.$file);
            }
            if (isset($stack[$depth][$key])) {
                throw new RuntimeException('Duplicate JSON key '.$key.' in '.$file);
            }
            $stack[$depth][$key] = true;
        }

        return $value;
    }
}

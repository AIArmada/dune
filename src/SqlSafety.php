<?php

declare(strict_types=1);

namespace AIArmada\Dune;

final class SqlSafety
{
    private const array ALLOWED_READ_LEADING = ['SELECT', 'VALUES', 'SHOW', 'TABLE', 'WITH', 'EXPLAIN'];

    private const array FORBIDDEN_READ_KEYWORDS = [
        'INSERT',
        'DELETE',
        'MERGE',
        'REPLACE',
        'TRUNCATE',
        'CREATE',
        'ALTER',
        'DROP',
        'GRANT',
        'REVOKE',
        'COPY',
        'CALL',
        'DO',
        'LOCK',
        'VACUUM',
        'REINDEX',
        'CLUSTER',
        'REFRESH',
        'SET',
        'RESET',
        'DISCARD',
        'PREPARE',
        'EXECUTE',
        'DEALLOCATE',
        'ANALYZE',
        'ANALYSE',
        'INTO',
        'IMPORT',
        'ATTACH',
        'DETACH',
        'PRAGMA',
        'SAVEPOINT',
        'BEGIN',
        'COMMIT',
        'ROLLBACK',
        'UPSERT',
    ];

    private const array SCHEMA_LEADING = ['ALTER', 'DROP', 'CREATE', 'REINDEX', 'CLUSTER', 'VACUUM'];

    public static function isSchemaMutation(string $sql): bool
    {
        $tokens = self::tokenize($sql);
        if ($tokens === null) {
            return true;
        }
        $statementStart = true;
        foreach ($tokens as $index => $token) {
            if ($token['type'] === 'SEMI') {
                $statementStart = true;

                continue;
            }
            if (! $statementStart) {
                continue;
            }
            $statementStart = false;
            if ($token['type'] !== 'WORD') {
                continue;
            }
            if (in_array($token['value'], self::SCHEMA_LEADING, true)) {
                return true;
            }
            if ($token['value'] === 'COMMENT' && ($tokens[$index + 1]['type'] ?? null) === 'WORD' && $tokens[$index + 1]['value'] === 'ON') {
                return true;
            }
        }

        return false;
    }

    public static function isProvablyReadOnly(string $sql): bool
    {
        $tokens = self::tokenize($sql);
        if ($tokens === null || $tokens === []) {
            return false;
        }
        $last = count($tokens) - 1;
        if ($tokens[$last]['type'] === 'SEMI') {
            array_pop($tokens);
        }
        if ($tokens === []) {
            return false;
        }
        foreach ($tokens as $token) {
            if ($token['type'] === 'SEMI') {
                return false;
            }
        }
        if ($tokens[0]['type'] !== 'WORD' || ! in_array($tokens[0]['value'], self::ALLOWED_READ_LEADING, true)) {
            return false;
        }
        $hasQueryBody = false;
        foreach ($tokens as $index => $token) {
            if ($token['type'] !== 'WORD') {
                continue;
            }
            $word = $token['value'];
            if (in_array($word, ['SELECT', 'VALUES', 'TABLE'], true)) {
                $hasQueryBody = true;
            }
            if ($word === 'UPDATE') {
                $forUpdate = ($tokens[$index - 1]['type'] ?? null) === 'WORD' && $tokens[$index - 1]['value'] === 'FOR';
                $forNoKeyUpdate = ($tokens[$index - 3]['type'] ?? null) === 'WORD' && $tokens[$index - 3]['value'] === 'FOR'
                    && ($tokens[$index - 2]['type'] ?? null) === 'WORD' && $tokens[$index - 2]['value'] === 'NO'
                    && ($tokens[$index - 1]['type'] ?? null) === 'WORD' && $tokens[$index - 1]['value'] === 'KEY';
                if (! $forUpdate && ! $forNoKeyUpdate) {
                    return false;
                }

                continue;
            }
            if ($word === 'REPLACE') {
                $isFunctionCall = $index > 0 && ($tokens[$index + 1]['type'] ?? null) === 'OTHER' && $tokens[$index + 1]['value'] === '(';
                if (! $isFunctionCall) {
                    return false;
                }

                continue;
            }
            if ($word === 'COMMENT') {
                if (($tokens[$index + 1]['type'] ?? null) === 'WORD' && $tokens[$index + 1]['value'] === 'ON') {
                    return false;
                }

                continue;
            }
            if ($word === 'START') {
                if (($tokens[$index + 1]['type'] ?? null) === 'WORD' && $tokens[$index + 1]['value'] === 'TRANSACTION') {
                    return false;
                }

                continue;
            }
            if (in_array($word, self::FORBIDDEN_READ_KEYWORDS, true)) {
                return false;
            }
        }
        if ($tokens[0]['value'] === 'WITH' && ! $hasQueryBody) {
            return false;
        }

        return true;
    }

    /** @return list<array{type: string, value: string}>|null */
    private static function tokenize(string $sql): ?array
    {
        $length = strlen($sql);
        $index = 0;
        $tokens = [];

        while ($index < $length) {
            $char = $sql[$index];
            if (ctype_space($char)) {
                $index++;

                continue;
            }
            if ($char === '-' && ($sql[$index + 1] ?? '') === '-') {
                $newline = strpbrk(substr($sql, $index), "\r\n");
                $index = $newline === false ? $length : $length - strlen($newline);

                continue;
            }
            if ($char === '/' && ($sql[$index + 1] ?? '') === '*') {
                $depth = 1;
                $index += 2;
                while ($index < $length && $depth > 0) {
                    if ($sql[$index] === '/' && ($sql[$index + 1] ?? '') === '*') {
                        $depth++;
                        $index += 2;
                    } elseif ($sql[$index] === '*' && ($sql[$index + 1] ?? '') === '/') {
                        $depth--;
                        $index += 2;
                    } else {
                        $index++;
                    }
                }
                if ($depth > 0) {
                    return null;
                }

                continue;
            }
            if (($char === 'E' || $char === 'e') && ($sql[$index + 1] ?? '') === "'") {
                $index += 2;
                $closed = false;
                while ($index < $length) {
                    if ($sql[$index] === '\\') {
                        $index += 2;

                        continue;
                    }
                    if ($sql[$index] === "'") {
                        if (($sql[$index + 1] ?? '') === "'") {
                            $index += 2;

                            continue;
                        }
                        $index++;
                        $closed = true;

                        break;
                    }
                    $index++;
                }
                if (! $closed) {
                    return null;
                }
                $tokens[] = ['type' => 'LITERAL', 'value' => ''];

                continue;
            }
            if ($char === "'") {
                $index++;
                $closed = false;
                while ($index < $length) {
                    if ($sql[$index] === '\\' && ($sql[$index + 1] ?? '') === "'") {
                        return null;
                    }
                    if ($sql[$index] === "'") {
                        if (($sql[$index + 1] ?? '') === "'") {
                            $index += 2;

                            continue;
                        }
                        $index++;
                        $closed = true;

                        break;
                    }
                    $index++;
                }
                if (! $closed) {
                    return null;
                }
                $tokens[] = ['type' => 'LITERAL', 'value' => ''];

                continue;
            }
            if ($char === '"' || $char === '`') {
                $quote = $char;
                $index++;
                $closed = false;
                while ($index < $length) {
                    if ($sql[$index] === $quote) {
                        if (($sql[$index + 1] ?? '') === $quote) {
                            $index += 2;

                            continue;
                        }
                        $index++;
                        $closed = true;

                        break;
                    }
                    $index++;
                }
                if (! $closed) {
                    return null;
                }
                $tokens[] = ['type' => 'IDENT', 'value' => ''];

                continue;
            }
            if ($char === '$' && preg_match('/^\$(?:[A-Za-z_][A-Za-z0-9_]*)?\$/', substr($sql, $index), $tagMatch) === 1) {
                $tag = $tagMatch[0];
                $index += strlen($tag);
                $end = strpos($sql, $tag, $index);
                if ($end === false) {
                    return null;
                }
                $index = $end + strlen($tag);
                $tokens[] = ['type' => 'LITERAL', 'value' => ''];

                continue;
            }
            if ($char === ';') {
                $tokens[] = ['type' => 'SEMI', 'value' => ';'];
                $index++;

                continue;
            }
            if ($char === ':' && ($sql[$index + 1] ?? '') === ':') {
                $tokens[] = ['type' => 'OTHER', 'value' => '::'];
                $index += 2;

                continue;
            }
            if ($char === ':' && preg_match('/^:[A-Za-z_][A-Za-z0-9_]*/', substr($sql, $index), $paramMatch) === 1) {
                $tokens[] = ['type' => 'PARAM', 'value' => ''];
                $index += strlen($paramMatch[0]);

                continue;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($sql, $index), $wordMatch) === 1) {
                $tokens[] = ['type' => 'WORD', 'value' => strtoupper($wordMatch[0])];
                $index += strlen($wordMatch[0]);

                continue;
            }
            $tokens[] = ['type' => 'OTHER', 'value' => $char];
            $index++;
        }

        return $tokens;
    }
}

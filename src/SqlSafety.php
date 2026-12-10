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

    private const array FORBIDDEN_PG_MUTATING_FUNCTIONS = [
        'NEXTVAL',
        'SETVAL',
        'LO_CREAT',
        'LO_CREATE',
        'LO_UNLINK',
        'LO_IMPORT',
        'LO_EXPORT',
        'LO_OPEN',
        'LO_CLOSE',
        'LO_WRITE',
        'LOWRITE',
        'LO_READ',
        'LOREAD',
        'LO_TRUNCATE',
        'LO_TRUNCATE64',
        'LO_LSEEK',
        'LO_LSEEK64',
        'LO_PUT',
        'LO_FROM_BYTEA',
        'PG_WRITE_FILE',
        'PG_FILE_WRITE',
        'PG_FILE_RENAME',
        'PG_FILE_UNLINK',
        'PG_FILE_SYNC',
        'SET_CONFIG',
        'PG_NOTIFY',
        'PG_LOGICAL_EMIT_MESSAGE',
        'PG_BACKUP_START',
        'PG_BACKUP_STOP',
        'PG_ADVISORY_LOCK',
        'PG_ADVISORY_LOCK_SHARED',
        'PG_TRY_ADVISORY_LOCK',
        'PG_TRY_ADVISORY_LOCK_SHARED',
        'PG_ADVISORY_UNLOCK',
        'PG_ADVISORY_UNLOCK_SHARED',
        'PG_ADVISORY_UNLOCK_ALL',
        'PG_ADVISORY_XACT_LOCK',
        'PG_ADVISORY_XACT_LOCK_SHARED',
        'PG_TRY_ADVISORY_XACT_LOCK',
        'PG_TRY_ADVISORY_XACT_LOCK_SHARED',
        'PG_CANCEL_BACKEND',
        'PG_TERMINATE_BACKEND',
        'PG_RELOAD_CONF',
        'PG_ROTATE_LOGFILE',
        'PG_PROMOTE',
        'PG_CREATE_RESTORE_POINT',
        'PG_SWITCH_WAL',
        'PG_CREATE_PHYSICAL_REPLICATION_SLOT',
        'PG_CREATE_LOGICAL_REPLICATION_SLOT',
        'PG_DROP_REPLICATION_SLOT',
        'PG_REPLICATION_SLOT_ADVANCE',
        'PG_LOGICAL_SLOT_GET_CHANGES',
        'PG_LOGICAL_SLOT_GET_BINARY_CHANGES',
        'PG_REPLICATION_ORIGIN_CREATE',
        'PG_REPLICATION_ORIGIN_DROP',
        'PG_REPLICATION_ORIGIN_ADVANCE',
        'PG_REPLICATION_ORIGIN_SESSION_SETUP',
        'PG_REPLICATION_ORIGIN_SESSION_RESET',
        'PG_STAT_RESET',
        'PG_STAT_RESET_SHARED',
        'PG_STAT_RESET_SINGLE_TABLE_COUNTERS',
        'PG_STAT_RESET_SINGLE_FUNCTION_COUNTERS',
    ];

    private const array SCHEMA_LEADING = ['ALTER', 'DROP', 'CREATE', 'REINDEX', 'CLUSTER', 'VACUUM'];

    public static function isSchemaMutation(string $sql): bool
    {
        $tokens = self::tokenize($sql);
        if ($tokens === null) {
            return false;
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

    public static function literalMutationTable(string $sql): ?string
    {
        $tokens = self::tokenize($sql);
        if ($tokens === null || $tokens === [] || $tokens[0]['type'] !== 'WORD') {
            return null;
        }
        if ($tokens[array_key_last($tokens)]['type'] === 'SEMI') {
            array_pop($tokens);
        }
        if (array_any($tokens, static fn (array $token): bool => $token['type'] === 'SEMI')) {
            return null;
        }

        $operation = $tokens[0]['value'];
        $index = match ($operation) {
            'INSERT' => ($tokens[1]['value'] ?? null) === 'INTO' && ($tokens[1]['type'] ?? null) === 'WORD' ? 2 : null,
            'DELETE' => ($tokens[1]['value'] ?? null) === 'FROM' && ($tokens[1]['type'] ?? null) === 'WORD' ? 2 : null,
            'UPDATE' => 1,
            default => null,
        };
        if ($index === null) {
            return null;
        }
        $parts = [];
        do {
            $token = $tokens[$index] ?? null;
            if ($token === null || ! in_array($token['type'], ['WORD', 'IDENT'], true)) {
                return null;
            }
            if ($token['type'] === 'WORD' && in_array($token['value'], ['ONLY', 'SET', 'WHERE', 'FROM', 'INTO', 'VALUES', 'SELECT', 'DEFAULT', 'RETURNING', 'USING'], true)) {
                return null;
            }
            $identifier = $token['identifier'] ?? '';
            if ($token['type'] === 'WORD' && $identifier !== strtolower($identifier)) {
                return null;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
                return null;
            }
            $parts[] = $identifier;
            $index++;
            if (($tokens[$index]['type'] ?? null) !== 'OTHER' || $tokens[$index]['value'] !== '.') {
                break;
            }
            if (count($parts) === 2) {
                return null;
            }
            $index++;
        } while (true);

        $next = $tokens[$index] ?? null;
        $valid = match ($operation) {
            'INSERT' => $next !== null && (($next['type'] === 'OTHER' && $next['value'] === '(') || ($next['type'] === 'WORD' && in_array($next['value'], ['VALUES', 'DEFAULT', 'SELECT'], true))),
            'UPDATE' => $next !== null && $next['type'] === 'WORD' && $next['value'] === 'SET',
            'DELETE' => $next === null || ($next['type'] === 'WORD' && in_array($next['value'], ['WHERE', 'USING', 'RETURNING'], true)),
            default => false,
        };

        return $valid ? implode('.', $parts) : null;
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

        return self::hasSafeReadTokens($tokens) && ($tokens[0]['value'] !== 'WITH' || array_any($tokens, fn (array $token): bool => $token['type'] === 'WORD' && in_array($token['value'], ['SELECT', 'VALUES', 'TABLE'], true)));
    }

    public static function isSafeRawFragment(string $sql): bool
    {
        $tokens = self::tokenize($sql);

        return $tokens !== null && $tokens !== [] && ! array_any($tokens, fn (array $token): bool => $token['type'] === 'SEMI') && self::hasSafeReadTokens($tokens);
    }

    /** @param list<array{type: string, value: string, identifier?: string}> $tokens */
    private static function hasSafeReadTokens(array $tokens): bool
    {
        foreach ($tokens as $index => $token) {
            if (in_array($token['type'], ['WORD', 'IDENT'], true)
                && in_array($token['value'], self::FORBIDDEN_PG_MUTATING_FUNCTIONS, true)
                && ($tokens[$index + 1]['type'] ?? null) === 'OTHER'
                && $tokens[$index + 1]['value'] === '(') {
                return false;
            }
            if ($token['type'] !== 'WORD') {
                continue;
            }
            $word = $token['value'];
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

        return true;
    }

    /** @return list<array{type: string, value: string, identifier?: string}>|null */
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
            if (($char === 'U' || $char === 'u') && substr($sql, $index + 1, 2) === '&"') {
                return null;
            }
            if ($char === '"' || $char === '`') {
                $quote = $char;
                $index++;
                $closed = false;
                $identifier = '';
                while ($index < $length) {
                    if ($sql[$index] === $quote) {
                        if (($sql[$index + 1] ?? '') === $quote) {
                            $identifier .= $quote;
                            $index += 2;

                            continue;
                        }
                        $index++;
                        $closed = true;

                        break;
                    }
                    $identifier .= $sql[$index];
                    $index++;
                }
                if (! $closed) {
                    return null;
                }
                $tokens[] = ['type' => 'IDENT', 'value' => strtoupper($identifier), 'identifier' => $identifier];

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
                $tokens[] = ['type' => 'WORD', 'value' => strtoupper($wordMatch[0]), 'identifier' => $wordMatch[0]];
                $index += strlen($wordMatch[0]);

                continue;
            }
            $tokens[] = ['type' => 'OTHER', 'value' => $char];
            $index++;
        }

        return $tokens;
    }
}

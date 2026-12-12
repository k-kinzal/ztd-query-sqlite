<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Analysis;

use SqlParser\Lexer\Token;

/**
 * Decodes what a single SQLite token stands for, read from the token the grammar produced.
 *
 * SQL Semantics decodes the names it binds, but not the names of savepoints or the arguments of a virtual table
 * module, which it does not bind. Those are read here from one lexed token, never from statement text.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class TokenDecoder
{
    /**
     * Reads the name an identifier token stands for: quoting removed and doubled quotes unescaped.
     *
     * SQLite accepts `"..."`, `` `...` ``, `[...]` and, where a name is expected, `'...'` as quoted names.
     */
    public static function name(Token $token): string
    {
        $text = $token->text;
        $length = strlen($text);
        if ($length < 2) {
            return $text;
        }
        $first = $text[0];
        $last = $text[$length - 1];
        if ($first === '[' && $last === ']') {
            return substr($text, 1, -1);
        }
        if (($first === '"' || $first === '`' || $first === "'") && $last === $first) {
            return str_replace($first . $first, $first, substr($text, 1, -1));
        }

        return $text;
    }

    /**
     * Reads the value of a literal token: a string, an integer, a real, or null for NULL.
     *
     * Returns the token text unchanged for any other token.
     */
    public static function literal(Token $token): string|int|float|null
    {
        return match ($token->name) {
            'STRING' => self::name($token),
            'INTEGER' => self::integer($token->text),
            'FLOAT' => (float) str_replace('_', '', $token->text),
            'NULL' => null,
            default => $token->text,
        };
    }

    /**
     * Reads an integer literal, decimal or hexadecimal, with or without digit separators.
     */
    public static function integer(string $text): int|float
    {
        $digits = str_replace('_', '', $text);
        if (stripos($digits, '0x') === 0) {
            return (int) hexdec(substr($digits, 2));
        }
        $value = filter_var($digits, FILTER_VALIDATE_INT);

        return $value === false ? (float) $digits : $value;
    }
}

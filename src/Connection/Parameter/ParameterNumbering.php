<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Connection\Parameter;

/**
 * Numbers the parameters of one statement as SQLite does, in the order the lexer finds them.
 *
 * `?NNN` is parameter NNN, and `?` the one after the largest number before it. A PDO list binds parameter N from
 * index N - 1; a named parameter is bound from its name, with or without its prefix.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ParameterNumbering
{
    private int $next = 0;

    /**
     * Binds the keys of the supplied parameters.
     *
     * @param array<array-key, true> $keys
     */
    public function __construct(private readonly array $keys)
    {
    }

    /**
     * Returns the key the next parameter token is bound from, or null for a number SQLite rejects.
     */
    public function key(string $parameter): int|string|null
    {
        if ($parameter === '?') {
            return $this->next++;
        }
        if ($parameter[0] === '?') {
            $number = filter_var(substr($parameter, 1), FILTER_VALIDATE_INT);
            if ($number === false || $number < 1) {
                return null;
            }
            $this->next = max($this->next, $number);

            return $number - 1;
        }
        $name = substr($parameter, 1);

        return array_key_exists($name, $this->keys) ? $name : $parameter;
    }
}

<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Error;

use SqlParser\Lexer\LexicalException;
use SqlParser\Parser\SyntaxException;
use ZtdQuery\Exception\ColumnAlreadyExistsException;
use ZtdQuery\Exception\ColumnNotFoundException;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\Database\ErrorDialect;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;

/**
 * Words ZTD's refusals the way SQLite words its own errors.
 *
 * SQLite reports a broken constraint as its error 19 (SQLITE_CONSTRAINT), which PDO reports under SQLSTATE
 * 23000, and every other refusal as its error 1 (SQLITE_ERROR), under SQLSTATE HY000. The messages are those
 * of sqlite3.c: `UNIQUE constraint failed: t.a, t.b`, `NOT NULL constraint failed: t.c`,
 * `FOREIGN KEY constraint failed`, `near "X": syntax error`.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class SqliteErrors implements ErrorDialect
{
    /**
     * {@inheritDoc}
     */
    public function refusal(SimulationException $refusal): ?DatabaseError
    {
        return match (true) {
            $refusal instanceof DuplicateKeyException => self::constraint('UNIQUE constraint failed: ' . implode(', ', array_map(
                static fn (string $column): string => $refusal->getTableName() . '.' . $column,
                array_map('strval', array_keys($refusal->getKeyValues())),
            ))),
            $refusal instanceof NotNullViolationException => self::constraint(sprintf('NOT NULL constraint failed: %s.%s', $refusal->getTableName(), $refusal->getColumnName())),
            $refusal instanceof ForeignKeyViolationException => self::constraint('FOREIGN KEY constraint failed'),
            $refusal instanceof TableAlreadyExistsException => self::error(sprintf('table %s already exists', $refusal->getTableName())),
            $refusal instanceof ColumnAlreadyExistsException => self::error('duplicate column name: ' . $refusal->getColumnName()),
            $refusal instanceof ColumnNotFoundException => self::error(sprintf('no such column: "%s"', $refusal->getColumnName())),
            $refusal instanceof UnsupportedSqlException => self::syntax($refusal),
            default => null,
        };
    }

    /**
     * {@inheritDoc}
     *
     * ZTD makes SQLite fail a statement it refuses by asking for a JSON path that does not start with `$`;
     * SQLite quotes the path in its message, doubling each quote in it, and releases before 3.45 word the
     * message differently.
     */
    public function raisedRefusal(string $message): ?DatabaseError
    {
        $pattern = '/^(?:bad JSON path: \'|JSON path error near \')' . preg_quote(ColumnStorage::RAISED, '/') . '([0-9A-Z]{5})\/(\d+)\/(.*)\'$/s';
        if (preg_match($pattern, $message, $match) !== 1) {
            return null;
        }

        return new DatabaseError($match[1], (int) $match[2], str_replace("''", "'", $match[3]));
    }

    /**
     * Answers what SQLite reports for SQL it cannot parse, where the parser said where it stopped.
     *
     * The tokenizer gives up on a string or quoted name that is never closed at its opening quote, and SQLite
     * reports the rest of the statement as the token it does not recognize; any other character it does not
     * recognize is a token of its own.
     *
     * @param UnsupportedSqlException $refusal The refusal, whose cause says where the parser stopped
     */
    public static function syntax(UnsupportedSqlException $refusal): ?DatabaseError
    {
        $cause = $refusal->getPrevious();
        while ($cause !== null && !$cause instanceof SyntaxException && !$cause instanceof LexicalException) {
            $cause = $cause->getPrevious();
        }
        if ($cause instanceof SyntaxException) {
            return self::error($cause->token->text === '' ? 'incomplete input' : sprintf('near "%s": syntax error', $cause->token->text));
        }
        if (!$cause instanceof LexicalException) {
            return null;
        }
        $rest = substr($refusal->getSql(), $cause->offset);

        return self::error(sprintf('unrecognized token: "%s"', str_starts_with($cause->getMessage(), 'Unterminated') ? $rest : substr($rest, 0, 1)));
    }

    /**
     * Answers a broken constraint: SQLITE_CONSTRAINT, under SQLSTATE 23000.
     */
    public static function constraint(string $message): DatabaseError
    {
        return new DatabaseError('23000', 19, $message);
    }

    /**
     * Answers any other refusal: SQLITE_ERROR, under SQLSTATE HY000.
     */
    public static function error(string $message): DatabaseError
    {
        return new DatabaseError('HY000', 1, $message);
    }
}

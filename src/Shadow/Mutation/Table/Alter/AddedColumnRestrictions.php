<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter;

use SqlSemantics\Nullability;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\GeneratedStorage;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;

/**
 * The columns `ALTER TABLE ... ADD COLUMN` refuses to add, and the message SQLite refuses each with.
 *
 * SQLite never rewrites a table to add a column: it appends the column to the stored definition, and every
 * existing row reads the column's default. A column that would need more than that is refused. A PRIMARY KEY or a
 * UNIQUE column is refused outright. The others are refused only when the table holds a row, because only then
 * would a row read the default: a REFERENCES column with a default other than NULL (while the connection checks
 * foreign keys), a NOT NULL column whose default is NULL, a column whose default is not a constant, and a STORED
 * generated column. SQLite checks them in that order, and refuses with the first that applies. A default written as
 * the literal NULL, however parenthesized, counts as no default. Whether the connection checks foreign keys is known
 * only when the statement runs, so the REFERENCES column is refused by the statement itself
 * ({@see AddColumnResolver::checkedReference()}), before any of the others.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class AddedColumnRestrictions
{
    /**
     * Refuses a column SQLite refuses to add to any table.
     *
     * @throws InvalidStatementException When SQLite refuses to add it
     */
    public function assertAddable(ColumnDeclaration $column, string $sql): void
    {
        $refusal = $this->alwaysRefused($column);
        if ($refusal !== null) {
            throw new InvalidStatementException($sql, 'alter_add_column', $refusal, new DatabaseError('HY000', 1, $refusal));
        }
    }

    /**
     * Answers why SQLite refuses to add the column to any table, or null when it does not.
     */
    public function alwaysRefused(ColumnDeclaration $column): ?string
    {
        return match (true) {
            $column->primaryKey => 'Cannot add a PRIMARY KEY column',
            $column->unique => 'Cannot add a UNIQUE column',
            default => null,
        };
    }

    /**
     * Answers why SQLite refuses to add the column to a table that holds a row while the connection checks foreign
     * keys, or null when it does not.
     *
     * @param ColumnDeclaration $column The column the statement adds
     * @param bool $references Whether the column declares a foreign key
     */
    public function refusedWhenPopulatedAndChecked(ColumnDeclaration $column, bool $references): ?string
    {
        return $references && !$column->generated && $this->defaultOf($column) !== null
            ? 'Cannot add a REFERENCES column with non-NULL default value'
            : null;
    }

    /**
     * Answers why SQLite refuses to add the column to a table that holds a row, whatever the connection checks, or
     * null when it does not.
     *
     * @param ColumnDeclaration $column The column the statement adds
     */
    public function refusedWhenPopulated(ColumnDeclaration $column): ?string
    {
        if ($column->generated) {
            return $column->generatedStorage === GeneratedStorage::Stored ? 'cannot add a STORED column' : null;
        }
        $default = $this->defaultOf($column);

        return match (true) {
            $column->nullability === Nullability::NonNull && $default === null => 'Cannot add a NOT NULL column with default value NULL',
            $default !== null && !$this->isConstant($default) => 'Cannot add a column with non-constant default',
            default => null,
        };
    }

    /**
     * Answers the default the column is declared with, or null when it has none or it is the literal NULL.
     */
    public function defaultOf(ColumnDeclaration $column): ?string
    {
        $default = $column->hasDefault ? $column->defaultExpression : null;

        return $default !== null && $this->isNull($default) ? null : $default;
    }

    /**
     * Reports whether a default is the literal NULL, inside any number of parentheses.
     */
    public function isNull(string $default): bool
    {
        return strcasecmp($this->unwrapped($default), 'NULL') === 0;
    }

    /**
     * Reports whether a default is a constant SQLite can store as the value every existing row reads.
     *
     * A constant is a literal — a number, a string, a blob, NULL, TRUE or FALSE — under any number of parentheses
     * and signs, optionally with a COLLATE, or a bare name, which SQLite reads as a string. Anything else,
     * CURRENT_TIMESTAMP or an expression in parentheses, is evaluated when a row is written and is not a constant.
     */
    public function isConstant(string $default): bool
    {
        $name = '/^(?:[A-Za-z_][A-Za-z0-9_$]*|"(?:[^"]|"")*"|\[[^\]]*\]|`(?:[^`]|``)*`)$/';
        if (preg_match($name, trim($default, " \n\r\t\v\x00")) === 1) {
            return preg_match('/^CURRENT_(?:TIME|DATE|TIMESTAMP)$/i', trim($default, " \n\r\t\v\x00")) !== 1;
        }
        $literal = '(?:[0-9]+(?:\.[0-9]*)?(?:[eE][+-]?[0-9]+)?|\.[0-9]+(?:[eE][+-]?[0-9]+)?|0[xX][0-9a-fA-F]+'
            . "|'(?:[^']|'')*'|[xX]'[0-9a-fA-F]*'|NULL|TRUE|FALSE)";
        $value = preg_replace('/\s+COLLATE\s+\S+$/i', '', trim($default, " \n\r\t\v\x00")) ?? $default;
        do {
            $previous = $value;
            $value = ltrim($this->unwrapped($value), "+- \t\r\n");
        } while ($value !== $previous);

        return preg_match('/^' . $literal . '$/i', $value) === 1;
    }

    /**
     * Takes the parentheses that enclose the whole of an expression off it.
     */
    public function unwrapped(string $expression): string
    {
        $value = trim($expression, " \n\r\t\v\x00");
        while (str_starts_with($value, '(') && str_ends_with($value, ')') && $this->enclosesWhole($value)) {
            $value = trim(substr($value, 1, -1), " \n\r\t\v\x00");
        }

        return $value;
    }

    /**
     * Reports whether the parenthesis an expression opens with is the one it closes with.
     */
    public function enclosesWhole(string $expression): bool
    {
        $depth = 0;
        $length = strlen($expression);
        for ($i = 0; $i < $length; $i++) {
            $depth += match ($expression[$i]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return $i === $length - 1;
            }
        }

        return false;
    }
}

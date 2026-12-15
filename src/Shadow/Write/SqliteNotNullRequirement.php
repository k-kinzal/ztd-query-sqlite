<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Write;

use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\RowRequirement;

/**
 * Refuses a row that holds NULL in a NOT NULL column, whether the statement gives the NULL or leaves the column to a
 * default it does not have.
 *
 * Under the REPLACE conflict resolution SQLite first writes the column's default in place of the NULL
 * ({@see ReplaceDefaults}), so only a column without a default is left to refuse.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 *
 * @example
 *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteNotNullRequirement(new \ZtdQuery\Schema\TableDefinition(['id', 'name'], [], ['id'], ['name'], []), 'users', 'INSERT INTO users (id) VALUES (1)'))->refusal(new \ZtdQuery\Shadow\Write\ProposedRow(['id' => 1, 'name' => null]))?->getColumnName() // => 'name'
 */
final class SqliteNotNullRequirement implements RowRequirement
{
    /**
     * Binds the table the rows are written to and the statement that writes them.
     */
    public function __construct(
        private readonly TableDefinition $definition,
        private readonly string $tableName,
        private readonly string $sql,
    ) {
    }

    /**
     * Returns the refusal of the first NOT NULL column, in the order the table declares them, that the row holds NULL
     * in, or null when it holds none.
     *
     * @example
     *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteNotNullRequirement(new \ZtdQuery\Schema\TableDefinition(['id', 'name'], [], ['id'], ['name'], []), 't', 'SQL'))->refusal(new \ZtdQuery\Shadow\Write\ProposedRow(['id' => 1, 'name' => 'a'])) // => null
     */
    public function refusal(ProposedRow $row): ?NotNullViolationException
    {
        foreach ($this->definition->notNullColumns as $column) {
            if (array_key_exists($column, $row->values) && $row->values[$column] === null) {
                return new NotNullViolationException($this->sql, $this->tableName, $column, $row->values);
            }
        }

        return null;
    }
}

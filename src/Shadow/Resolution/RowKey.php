<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use ZtdQuery\Schema\TableDefinition;

/**
 * The columns that tell one row of a table from the others in the shadow.
 *
 * SQLite tells rows apart by their rowid, which the shadow does not hold. The primary key does it in its place
 * when it can never be NULL. Any other primary key column may hold NULL in several rows
 * (https://www.sqlite.org/lang_createtable.html, "The PRIMARY KEY"), and a table may have no primary key at all, so
 * then a row is told apart by all of its columns but the generated ones, which follow from the others: rows that
 * agree on all of them cannot be told apart by any statement that does not read the rowid, so which of them a
 * statement changes makes no difference.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class RowKey
{
    /**
     * Returns the columns that tell the rows of the table apart.
     *
     * @return list<string>
     */
    public function of(TableDefinition $definition): array
    {
        $primaryKeys = $definition->primaryKeys;
        if ($primaryKeys !== [] && array_diff($primaryKeys, $definition->notNullColumns) === []) {
            return $primaryKeys;
        }

        return array_values(array_diff($definition->columns, array_keys($definition->generatedExpressions)));
    }
}

<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Write;

use ZtdQuery\Exception\SimulationException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Write\ProposedRow;
use ZtdQuery\Shadow\Write\RowCounting;
use ZtdQuery\Shadow\Write\RowRequirement;
use ZtdQuery\Shadow\Write\WritePolicy;

/**
 * The rules SQLite decides the rows an INSERT, REPLACE or upsert writes by.
 *
 * A row that holds NULL in a NOT NULL column is refused ({@see SqliteNotNullRequirement}), after the result select
 * writes the defaults {@see ReplaceDefaults} says the REPLACE conflict resolution writes; `OR IGNORE` leaves such a
 * row out instead. The rows are counted as {@see SqliteRowCounting} says SQLite counts them.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 *
 * @example A policy that requires nothing counts an updated row once
 *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteWritePolicy([], new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting()))->counting()->updated(['id' => 1], ['id' => 1]) // => 1
 */
final class SqliteWritePolicy implements WritePolicy
{
    /**
     * Composes the rules.
     *
     * @param list<RowRequirement> $requirements Judge a row, in order
     */
    public function __construct(
        private readonly array $requirements,
        private readonly RowCounting $counting,
    ) {
    }

    /**
     * Returns the policy of a write to a table, or null when the table's definition is not known.
     *
     * @example
     *     \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteWritePolicy::of('t', null, 'SQL') // => null
     */
    public static function of(string $tableName, ?TableDefinition $definition, string $sql): ?self
    {
        if ($definition === null) {
            return null;
        }

        return new self([new SqliteNotNullRequirement($definition, $tableName, $sql)], new SqliteRowCounting());
    }

    /**
     * Returns the first refusal a requirement gives the row, or null when it keeps every requirement.
     */
    public function refusal(ProposedRow $row): ?SimulationException
    {
        foreach ($this->requirements as $requirement) {
            $refusal = $requirement->refusal($row);
            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * Returns how SQLite counts the rows of the write.
     */
    public function counting(): RowCounting
    {
        return $this->counting;
    }
}

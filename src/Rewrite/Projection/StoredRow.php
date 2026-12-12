<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\Sqlite\Sql\Value\LinkedSqlite;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;

/**
 * Turns the values a write SELECT computes into the values the table would store.
 *
 * The SELECT becomes a subquery, and each column that writes a value is read from it through the conversion its
 * table column applies on storage ({@see ColumnStorage}); the other columns are read as they are. Reading the value
 * from the subquery evaluates the written expression once, however often the conversion names it, and leaves the
 * statement's parameters where they were.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class StoredRow
{
    private const SOURCE = '__ztd_stored';

    private const GENERATED = '__ztd_generated';

    private SqliteIdentifierQuoter $quoter;

    /**
     * Binds the shadowed relations, which declare the columns written to, and what the linked SQLite does
     * ({@see LinkedSqlite::linked()} when not given).
     */
    public function __construct(private ShadowRelations $relations, private ?LinkedSqlite $sqlite = null)
    {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Wraps a write SELECT so that each column that writes a value holds the value its table column stores.
     *
     * The SELECT is returned as it is when no column it writes converts what is written to it.
     *
     * @param list<string> $columns The names of the SELECT's result columns, in order
     * @param array<string, string> $written Each result column that writes a value => the table column it writes
     */
    public function of(WriteSelect $select, string $table, array $columns, array $written): WriteSelect
    {
        $relation = $this->relations->get($table);
        if ($relation === null || isset($relation['viewSql']) || $written === [] || $columns === []) {
            return $select;
        }
        $held = $this->relations->name($table) ?? $table;
        $types = $relation['columnTypes'];
        $strategies = $relation['identityStrategies'] ?? [];
        $source = $this->quoter->quote(self::SOURCE);
        $storage = new ColumnStorage();
        $selects = [];
        $converts = false;
        foreach ($columns as $column) {
            $reference = $source . '.' . $this->quoter->quote($column);
            $target = $written[$column] ?? null;
            $expression = match (true) {
                $target === null => $reference,
                ($strategies[$target] ?? null) === IdentityGenerationStrategy::MaxValue => $storage->rowid('+' . $reference),
                default => $storage->of('+' . $reference, $types[$target] ?? null, $held, $target),
            };
            $converts = $converts || ($target !== null && $expression !== '+' . $reference);
            $selects[] = $expression . ' AS ' . $this->quoter->quote($column);
        }
        $stored = $converts
            ? new WriteSelect('SELECT ' . implode(', ', $selects) . ' FROM (' . $select->select . ') AS ' . $source, $select->ctes)
            : $select;

        return $this->generated($stored, $table, $columns);
    }

    /**
     * Computes the generated columns over the stored values, as SQLite computes them when it writes a row, and
     * converts each value by its column's affinity.
     *
     * A generated column of a STRICT table refuses a value its column cannot store and fails the write, STORED or
     * VIRTUAL, where the linked SQLite checks generated columns ({@see LinkedSqlite}). A generated column may read
     * another, so the columns are computed once for each generated column the SELECT writes, each time over the
     * values the time before computed: a chain of them is settled by the last time, which alone checks the values.
     *
     * @param list<string> $columns The names of the SELECT's result columns, in order
     */
    public function generated(WriteSelect $select, string $table, array $columns): WriteSelect
    {
        $relation = $this->relations->get($table);
        if ($relation === null || isset($relation['viewSql'])) {
            return $select;
        }
        $expressions = array_intersect_key($relation['generatedExpressions'] ?? [], array_flip($columns));
        if ($expressions === []) {
            return $select;
        }
        $held = $this->relations->name($table) ?? $table;
        $types = $relation['columnTypes'];
        $source = $this->quoter->quote(self::GENERATED);
        $checksGenerated = ($this->sqlite ?? LinkedSqlite::linked())->checksGenerated;
        $storage = new ColumnStorage();
        for ($remaining = count($expressions); $remaining > 0; $remaining--) {
            $selects = [];
            foreach ($columns as $column) {
                $quoted = $this->quoter->quote($column);
                $type = $types[$column] ?? null;
                $expression = isset($expressions[$column]) ? '+(' . $expressions[$column] . ')' : null;
                $selects[] = match (true) {
                    $expression === null => $source . '.' . $quoted,
                    $remaining === 1 && $checksGenerated => $storage->of($expression, $type, $held, $column),
                    default => $storage->converted($expression, Affinity::of($type)),
                } . ' AS ' . $quoted;
            }
            $select = new WriteSelect('SELECT ' . implode(', ', $selects) . ' FROM (' . $select->select . ') AS ' . $source, $select->ctes);
        }

        return $select;
    }
}

<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\Sqlite\Sql\Value\LinkedSqlite;

/**
 * Fails an upsert whose DO UPDATE leaves a generated column of a STRICT table with a value the column cannot store.
 *
 * SQLite computes the generated columns of the row a DO UPDATE leaves, and a STRICT table refuses a value that is
 * not of the declared type. The row is the existing row with the assigned columns replaced, which the SELECT of an
 * upsert does not hold: it holds the incoming row and the assigned values. So, for an incoming row that conflicts
 * with an existing one (and passes the DO UPDATE's WHERE), the row is put together from the two and the generated
 * columns computed over it; the check is read in the first assigned value, which it leaves as it is. The check is
 * left out where the linked SQLite does not check generated columns ({@see LinkedSqlite}).
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class UpsertGeneratedCheck
{
    /**
     * The name the SELECT of the upsert is read under, which the conflict condition names the incoming row by.
     */
    public const UPSERT = '__ztd_upsert_checked';

    /**
     * The name the conflict condition names the existing row by.
     */
    public const EXISTING = '__ztd_upsert_existing';

    private SqliteIdentifierQuoter $quoter;

    /**
     * Binds the shadowed relations, which declare the generated columns, and what the linked SQLite does
     * ({@see LinkedSqlite::linked()} when not given).
     */
    public function __construct(private ShadowRelations $relations, private ?LinkedSqlite $sqlite = null)
    {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Wraps the SELECT of an upsert so that the row its DO UPDATE leaves has its STRICT generated columns checked.
     *
     * Returns the SELECT as it is when the table has no generated column of a STRICT table, or the linked SQLite
     * does not check them.
     *
     * @param list<string> $results The names of the SELECT's result columns, in order
     * @param array<string, string> $written Each assigned value's result column => the table column it writes
     * @param string $conflict The condition under which the existing row {@see self::EXISTING} conflicts with the
     *     incoming row {@see self::UPSERT}
     * @param string|null $predicate The result column holding the DO UPDATE's WHERE, if it has one
     */
    public function of(WriteSelect $upsert, string $table, array $results, array $written, string $conflict, ?string $predicate): WriteSelect
    {
        $relation = $this->relations->get($table);
        $first = array_key_first($written);
        if ($relation === null || isset($relation['viewSql']) || $first === null || !($this->sqlite ?? LinkedSqlite::linked())->checksGenerated) {
            return $upsert;
        }
        $held = $this->relations->name($table) ?? $table;
        $types = $relation['columnTypes'];
        $expressions = $relation['generatedExpressions'] ?? [];
        $storage = new ColumnStorage();
        $checks = [];
        foreach ($expressions as $column => $expression) {
            $type = $types[$column] ?? null;
            if ($type !== null && $type->strict) {
                $checks[] = 'typeof(' . $storage->of('+(' . $expression . ')', $type, $held, $column) . ')';
            }
        }
        if ($checks === []) {
            return $upsert;
        }
        $source = $this->quoter->quote(self::UPSERT);
        $existing = ' FROM ' . $this->quoter->quote($table) . ' AS ' . $this->quoter->quote(self::EXISTING) . ' WHERE ' . $conflict;
        $assigned = array_flip($written);
        $row = [];
        foreach ($relation['columns'] as $column) {
            if (isset($expressions[$column])) {
                continue;
            }
            $quoted = $this->quoter->quote($column);
            $value = isset($assigned[$column])
                ? $source . '.' . $this->quoter->quote($assigned[$column])
                : '(SELECT ' . $this->quoter->quote(self::EXISTING) . '.' . $quoted . $existing . ' LIMIT 1)';
            $row[] = $storage->converted('+' . $value, Affinity::of($types[$column] ?? null)) . ' AS ' . $quoted;
        }
        $check = '(SELECT ' . implode(' || ', $checks) . ' FROM (SELECT ' . implode(', ', $row) . '))';
        $guard = 'EXISTS (SELECT 1' . $existing . ')' . ($predicate === null ? '' : ' AND ' . $source . '.' . $this->quoter->quote($predicate));
        $selects = [];
        foreach ($results as $column) {
            $reference = $source . '.' . $this->quoter->quote($column);
            $selects[] = ($column === $first ? "CASE WHEN $guard THEN CASE WHEN $check = '' THEN NULL ELSE $reference END ELSE $reference END" : $reference)
                . ' AS ' . $this->quoter->quote($column);
        }

        return new WriteSelect('SELECT ' . implode(', ', $selects) . ' FROM (' . $upsert->select . ') AS ' . $source, $upsert->ctes);
    }
}

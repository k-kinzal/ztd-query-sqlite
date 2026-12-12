<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;

/**
 * Gives each row of an INSERT that writes NULL to the rowid the rowid SQLite would choose.
 *
 * SQLite inserts the rows of a statement one at a time, and a row given NULL for its INTEGER PRIMARY KEY takes one
 * more than the largest rowid the table holds at that moment, counting the rows of the statement inserted before it
 * (https://www.sqlite.org/autoinc.html). Rows given a rowid keep it.
 *
 * The rows of the SELECT carry their position in the statement as `__ztd_row`. Once n rows given NULL have been
 * inserted, the largest rowid is `n + max(r - k)` over the rows inserted so far that were given a rowid r after k
 * rows given NULL, and over the rowid the table held before the statement, as if given before any row. That is a
 * running maximum, which SQLite computes as a window over the rows in their order.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class RowidSequence
{
    /**
     * The result column that carries each row's position among the rows of the statement.
     */
    public const POSITION = '__ztd_row';

    private const SOURCE = '__ztd_rowid';

    private SqliteIdentifierQuoter $quoter;

    /**
     * Prepares the identifier quoter.
     */
    public function __construct()
    {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Reads the rows of a SELECT that carry their position, with each rowid given NULL replaced by the next rowid.
     *
     * @param list<string> $columns The columns of the rows, in order, without the position
     * @param array<string, int> $last Each rowid column => the largest rowid the table held before the statement
     */
    public function of(WriteSelect $select, array $columns, array $last): WriteSelect
    {
        $position = $this->quoter->quote(self::POSITION);
        $order = 'ORDER BY ' . $position;
        $stored = new ColumnStorage();
        $inner = [];
        $selects = [];
        foreach ($columns as $column) {
            $quoted = $this->quoter->quote($column);
            if (!array_key_exists($column, $last)) {
                $selects[] = $quoted . ' AS ' . $quoted;
                continue;
            }
            $given = $this->quoter->quote(self::SOURCE . '_given_' . $column);
            $nulls = $this->quoter->quote(self::SOURCE . '_nulls_' . $column);
            $inner[] = $stored->numeric('+' . $quoted) . ' AS ' . $given;
            $inner[] = 'SUM(' . $quoted . ' IS NULL) OVER (' . $order . ') AS ' . $nulls;
            $before = (string) $last[$column];
            $largest = 'COALESCE(MAX(' . $given . ' - ' . $nulls . ') OVER (' . $order . ' ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), ' . $before . ')';
            $selects[] = 'COALESCE(' . $given . ', ' . $nulls . ' + MAX(' . $before . ', ' . $largest . ')) AS ' . $quoted;
        }
        if ($inner === []) {
            return $select;
        }

        return new WriteSelect(
            'SELECT ' . implode(', ', $selects) . ' FROM (SELECT *, ' . implode(', ', $inner) . ' FROM (' . $select->select . ')) ' . $order,
            $select->ctes,
        );
    }
}

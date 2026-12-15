<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Write;

use ZtdQuery\Shadow\Write\ReplaceCounting;

/**
 * How SQLite counts the rows an INSERT, REPLACE or upsert affects: `changes()` counts each row the statement inserts
 * or updates once.
 *
 * The rows the REPLACE conflict resolution deletes to make room for a row are not counted
 * (https://www.sqlite.org/c3ref/changes.html), and an upsert counts the row it updates even when the update leaves
 * it as it was.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 *
 * @example A REPLACE that deletes two rows counts the one row it writes
 *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting())->replaced(['id' => 1, 'u' => 2], [['id' => 1, 'u' => 1], ['id' => 2, 'u' => 2]]) // => 1
 */
final class SqliteRowCounting implements ReplaceCounting
{
    /**
     * Returns 1: SQLite counts each row it inserts once.
     *
     * @example
     *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting())->inserted(['id' => 1]) // => 1
     */
    public function inserted(array $row): int
    {
        return 1;
    }

    /**
     * Returns 1: SQLite counts the row a REPLACE writes, and none of the rows it deletes.
     *
     * @example
     *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting())->replaced(['id' => 1], [['id' => 1]]) // => 1
     */
    public function replaced(array $row, array $existingRows): int
    {
        return 1;
    }

    /**
     * Returns 1: SQLite counts each row an upsert updates once, changed or not.
     *
     * @example
     *     (new \ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting())->updated(['id' => 1], ['id' => 1]) // => 1
     */
    public function updated(array $before, array $after): int
    {
        return 1;
    }
}

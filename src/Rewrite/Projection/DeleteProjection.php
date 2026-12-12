<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use SqlSemantics\Clause\DeleteClause;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;

/**
 * The SELECT a DELETE is simulated by: every row it removes, as the table holds it.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class DeleteProjection
{
    private SqliteIdentifierQuoter $quoter;

    /**
     * Binds the shadowed relations.
     */
    public function __construct(private ShadowRelations $relations)
    {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Builds the SELECT for a DELETE clause.
     */
    public function of(DeleteClause $delete, SourceText $source): WriteSelect
    {
        $target = $delete->targets[0];
        $table = $this->relations->name($target->name->name) ?? $target->name->name;
        $quoted = $this->quoter->quote($table);
        $columns = $this->relations->columns($table) ?? [];
        $selects = array_map(
            fn (string $column): string => $quoted . '.' . $this->quoter->quote($column) . ' AS ' . $this->quoter->quote($column),
            $columns,
        );

        $select = 'SELECT ' . ($selects === [] ? $quoted . '.*' : implode(', ', $selects)) . ' FROM ' . $quoted
            . ($delete->whereSpan === null ? '' : ' WHERE ' . $source->slice($delete->whereSpan))
            . ($delete->orderBySpan === null ? '' : ' ORDER BY ' . $source->slice($delete->orderBySpan))
            . ($delete->limitSpan === null ? '' : ' LIMIT ' . $source->slice($delete->limitSpan));

        return new WriteSelect($select);
    }
}

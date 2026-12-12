<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use SqlSemantics\Clause\Assignment;
use SqlSemantics\Clause\UpdateClause;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Shadow\Mutation\MutationRowIdentity;

/**
 * The SELECT an UPDATE is simulated by: every row it changes, as it would leave it.
 *
 * Each assigned column takes the assigned expression, every other column keeps its value, and the primary key
 * is carried as it was so that the shadow can find the row again. The FROM and WHERE clauses are read as written.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class UpdateProjection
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
     * Builds the SELECT for an UPDATE clause.
     *
     * @throws UnsupportedSqlException When a row value is assigned to several columns at once.
     */
    public function of(UpdateClause $update, SourceText $source, string $sql): WriteSelect
    {
        $target = $update->targets[0];
        $table = $this->relations->name($target->name->name) ?? $target->name->name;
        $columns = $this->relations->columns($table) ?? [];
        $primaryKeys = $this->primaryKeys($table);
        $qualifier = $this->quoter->quote($target->alias ?? $table);
        $assigned = $this->assignments($update->assignments, $columns, $source, $sql);

        $selects = [];
        foreach ($assigned as $column => $expression) {
            $selects[] = $expression . ' AS ' . $this->quoter->quote($column);
        }
        foreach ($columns as $column) {
            if (!array_key_exists($column, $assigned)) {
                $selects[] = $qualifier . '.' . $this->quoter->quote($column);
            }
        }
        $identity = new MutationRowIdentity();
        foreach ($primaryKeys as $primaryKey) {
            $selects[] = $qualifier . '.' . $this->quoter->quote($primaryKey) . ' AS ' . $this->quoter->quote($identity->column($primaryKey));
        }
        if ($selects === []) {
            $selects[] = '*';
        }

        $select = 'SELECT ' . implode(', ', $selects) . ' FROM ' . $this->quoter->quote($table)
            . ($target->alias === null ? '' : ' AS ' . $this->quoter->quote($target->alias))
            . ($update->fromSpan === null ? '' : ', ' . $source->slice($update->fromSpan))
            . ($update->whereSpan === null ? '' : ' WHERE ' . $source->slice($update->whereSpan))
            . ($update->orderBySpan === null ? '' : ' ORDER BY ' . $source->slice($update->orderBySpan))
            . ($update->limitSpan === null ? '' : ' LIMIT ' . $source->slice($update->limitSpan));

        return new WriteSelect($select);
    }

    /**
     * Maps each assigned column, named as the table declares it, to its expression; the last assignment wins.
     *
     * @param list<Assignment> $assignments
     * @param list<string> $columns
     * @return array<string, string>
     * @throws UnsupportedSqlException
     */
    public function assignments(array $assignments, array $columns, SourceText $source, string $sql): array
    {
        $assigned = [];
        $values = [];
        foreach ($assignments as $assignment) {
            $key = $assignment->valueSpan->start . ':' . $assignment->valueSpan->end;
            if (isset($values[$key])) {
                throw new UnsupportedSqlException($sql, 'Row value assignment');
            }
            $values[$key] = true;
            $column = $assignment->column;
            foreach ($columns as $declared) {
                if (strcasecmp($declared, $column) === 0) {
                    $column = $declared;
                    break;
                }
            }
            unset($assigned[$column]);
            $assigned[$column] = $source->slice($assignment->valueSpan);
        }

        return $assigned;
    }

    /**
     * Returns the primary key columns of a shadowed table.
     *
     * @return list<string>
     */
    public function primaryKeys(string $table): array
    {
        $relation = $this->relations->get($table);

        return $relation === null || isset($relation['viewSql']) ? [] : array_values($relation['primaryKeys'] ?? []);
    }
}

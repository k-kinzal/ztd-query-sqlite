<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Projection;

use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Span;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Shadow\Write\ReplaceDefaults;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Rewrite\InsertRowProjectionPlanner;
use ZtdQuery\Rewrite\InsertSelectProjectionPlanner;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;

/**
 * The SELECT an INSERT or REPLACE is simulated by: every row it would insert, in the table's column order.
 *
 * A listed column takes the value written for it, an unlisted one its default or the next generated identity.
 * Values are read from the statement by position in the column list, not by where they stand in the text, so a
 * reordered column list keeps each value, and each parameter, with its column. Each value then becomes what its
 * column stores ({@see StoredRow}).
 *
 * A NULL written to the INTEGER PRIMARY KEY of a rowid table asks for a new rowid, as leaving the column out does
 * (https://www.sqlite.org/lang_createtable.html#rowid). Whether the value is NULL is only known as the row is
 * computed, so the rows carry their position and the rowid is chosen over them ({@see RowidSequence}).
 *
 * Under the REPLACE conflict resolution SQLite writes the default of a NOT NULL column in place of a NULL written to
 * it ({@see ReplaceDefaults}), so a value written to such a column is read through its default.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class InsertProjection
{
    private const SOURCE = '__ztd_insert_source';

    private SqliteIdentifierQuoter $quoter;

    /**
     * Binds the shadowed relations, the identity allocator, and the columns whose default the write writes in place of
     * a NULL.
     *
     * @param list<string> $defaultedOnNull NOT NULL columns with a default that the write fills in place of a NULL
     */
    public function __construct(
        private ShadowRelations $relations,
        private ShadowIdentityAllocator $identities,
        private array $defaultedOnNull = [],
    ) {
        $this->quoter = new SqliteIdentifierQuoter();
    }

    /**
     * Builds the SELECT for an INSERT clause.
     *
     * @throws UnsupportedSqlException When the columns of the target are unknown.
     * @throws InvalidStatementException When a row has more or fewer values than columns.
     */
    public function of(InsertClause $insert, SourceText $source, string $sql): WriteSelect
    {
        $table = $this->relations->name($insert->target->name->name) ?? $insert->target->name->name;
        $listed = $this->declaredNames($insert->targetColumns, $this->relations->columns($table) ?? []);
        $tableColumns = $this->relations->columns($table) ?? $listed;
        if ($tableColumns === []) {
            throw new UnsupportedSqlException($sql, 'Cannot determine columns');
        }
        $sourceColumns = $listed !== [] ? $listed : $tableColumns;

        $last = $insert->sourceKind === InsertSourceKind::DefaultValues ? [] : $this->lastRowids($table, $sourceColumns);
        $position = $last === [] ? '' : ', %d AS ' . $this->quoter->quote(RowidSequence::POSITION);
        $select = match ($insert->sourceKind) {
            InsertSourceKind::Query => $this->fromQuery($insert, $source, $table, $tableColumns, $sourceColumns, $sql),
            InsertSourceKind::DefaultValues => new WriteSelect($this->row([], $table, $tableColumns, [])),
            InsertSourceKind::Values => new WriteSelect(implode(' UNION ALL ', array_map(
                fn (int $index): string => $this->row($this->provided($insert->valueRows[$index]->valueSpans, $sourceColumns, $source, $table, $sql), $table, $tableColumns, $sourceColumns) . sprintf($position, $index),
                array_keys($insert->valueRows),
            ))),
            InsertSourceKind::Assignments => throw new UnsupportedSqlException($sql, 'Insert statement has no values to project'),
        };
        $select = (new RowidSequence())->of($select, $tableColumns, $last);

        return (new StoredRow($this->relations))->of($select, $table, $tableColumns, array_combine($tableColumns, $tableColumns));
    }

    /**
     * Maps each listed column to the value written for it.
     *
     * @param list<Span> $values
     * @param list<string> $columns
     * @return array<string, string>
     * @throws InvalidStatementException
     */
    public function provided(array $values, array $columns, SourceText $source, string $table, string $sql): array
    {
        if (count($values) !== count($columns)) {
            throw new InvalidStatementException($sql, 'column_count_mismatch', sprintf(
                '%d values for %d columns of %s.',
                count($values),
                count($columns),
                $table,
            ));
        }
        $provided = [];
        foreach ($columns as $index => $column) {
            $provided[$column] = $source->slice($values[$index]);
        }

        return $provided;
    }

    /**
     * Renders one inserted row as a SELECT of every table column.
     *
     * @param array<string, string> $provided
     * @param list<string> $tableColumns
     * @param list<string> $sourceColumns
     */
    public function row(array $provided, string $table, array $tableColumns, array $sourceColumns): string
    {
        $relation = $this->relations->get($table);
        $defaults = $relation === null || isset($relation['viewSql']) ? [] : ($relation['columnDefaults'] ?? []);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        $existing = $relation === null || isset($relation['viewSql']) ? [] : $relation['rows'];
        $generated = $this->identities->allocateMissing($table, $strategies, array_keys($provided), $existing);
        $selects = [];
        foreach ((new InsertRowProjectionPlanner())->plan($tableColumns, $provided, $defaults, $generated) as $projection) {
            $provided = $projection->providedExpression();
            $expression = ($provided === null ? null : $this->defaulted($projection->targetColumn(), $provided, $defaults))
                ?? $projection->defaultExpressionValue()
                ?? ($projection->generatedIdentityValue() !== null ? (string) $projection->generatedIdentityValue() : 'NULL');
            $selects[] = $expression . ' AS ' . $this->quoter->quote($projection->targetColumn());
        }

        return 'SELECT ' . implode(', ', $selects);
    }

    /**
     * Returns the expression a written value is stored as: the column's default in place of a NULL, for a column the
     * write fills, else the value.
     *
     * @param array<string, string> $defaults Column => its default expression
     *
     * @example
     *     (new \ZtdQuery\Platform\Sqlite\Rewrite\Projection\InsertProjection(new \ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations([]), new \ZtdQuery\Rewrite\ShadowIdentityAllocator(), ['d']))->defaulted('d', '?', ['d' => '7']) // => 'COALESCE(?, 7)'
     */
    public function defaulted(string $column, string $expression, array $defaults): string
    {
        $default = $defaults[$column] ?? null;

        return $default !== null && in_array($column, $this->defaultedOnNull, true) ? "COALESCE($expression, $default)" : $expression;
    }

    /**
     * Returns, for each listed INTEGER PRIMARY KEY of a rowid table, the largest rowid the table holds.
     *
     * @param list<string> $listed
     * @return array<string, int>
     */
    public function lastRowids(string $table, array $listed): array
    {
        $relation = $this->relations->get($table);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        $existing = $relation === null || isset($relation['viewSql']) ? [] : $relation['rows'];
        $last = [];
        foreach ($this->rowids($strategies, $listed) as $column => $strategy) {
            $last[$column] = $this->identities->nextValue($table, $column, $strategy, $existing) - 1;
        }

        return $last;
    }

    /**
     * Builds the SELECT for INSERT ... SELECT: the query becomes a CTE whose columns feed the listed columns.
     *
     * @param list<string> $tableColumns
     * @param list<string> $sourceColumns
     *
     * @throws UnsupportedSqlException When the INSERT holds no query.
     */
    public function fromQuery(InsertClause $insert, SourceText $source, string $table, array $tableColumns, array $sourceColumns, string $sql): WriteSelect
    {
        if ($insert->querySpan === null) {
            throw new UnsupportedSqlException($sql, 'Failed to extract SELECT from INSERT ... SELECT');
        }
        $relation = $this->relations->get($table);
        $defaults = $relation === null || isset($relation['viewSql']) ? [] : ($relation['columnDefaults'] ?? []);
        $strategies = $relation === null || isset($relation['viewSql']) ? [] : ($relation['identityStrategies'] ?? []);
        $existing = $relation === null || isset($relation['viewSql']) ? [] : $relation['rows'];
        $starts = $this->identities->allocateSelectStarts($table, $strategies, $sourceColumns, $existing);
        $sourceName = $this->quoter->quote(self::SOURCE);
        $selects = [];
        foreach ((new InsertSelectProjectionPlanner())->plan($tableColumns, $sourceColumns, $defaults, $starts) as $projection) {
            $index = $projection->sourceIndex();
            $start = $projection->generatedIdentityStart();
            $expression = match (true) {
                $index !== null => $this->defaulted($projection->targetColumn(), $this->quoter->quote('__ztd_insert_' . $index), $defaults),
                $start !== null => $start . ' + ROW_NUMBER() OVER () - 1',
                default => $projection->defaultExpressionValue() ?? 'NULL',
            };
            $selects[] = $expression . ' AS ' . $this->quoter->quote($projection->targetColumn());
        }
        if ($this->rowids($strategies, $sourceColumns) !== []) {
            $selects[] = 'ROW_NUMBER() OVER () AS ' . $this->quoter->quote(RowidSequence::POSITION);
        }
        $aliases = array_map(fn (int $index): string => $this->quoter->quote('__ztd_insert_' . $index), array_keys($sourceColumns));

        return new WriteSelect(
            'SELECT ' . implode(', ', $selects) . ' FROM ' . $sourceName,
            [$sourceName . ' (' . implode(', ', $aliases) . ') AS (' . $source->slice($insert->querySpan) . ')'],
        );
    }

    /**
     * Returns the listed columns that are the INTEGER PRIMARY KEY of a rowid table, with their identity strategy.
     *
     * @param array<string, IdentityGenerationStrategy> $strategies
     * @param list<string> $listed
     * @return array<string, IdentityGenerationStrategy>
     */
    public function rowids(array $strategies, array $listed): array
    {
        return array_filter(
            $strategies,
            static fn (IdentityGenerationStrategy $strategy, string $column): bool => $strategy === IdentityGenerationStrategy::MaxValue && in_array($column, $listed, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Names each listed column as the table declares it.
     *
     * @param list<string> $listed
     * @param list<string> $declared
     * @return list<string>
     */
    public function declaredNames(array $listed, array $declared): array
    {
        $names = [];
        foreach ($listed as $column) {
            $match = $column;
            foreach ($declared as $candidate) {
                if (strcasecmp($candidate, $column) === 0) {
                    $match = $candidate;
                    break;
                }
            }
            $names[] = $match;
        }

        return $names;
    }
}

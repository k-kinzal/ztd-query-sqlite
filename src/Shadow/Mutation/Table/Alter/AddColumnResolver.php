<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter;

use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;
use ZtdQuery\Exception\ColumnAlreadyExistsException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\SchemaParser;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;

/**
 * Builds a schema and row projection for adding a column.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class AddColumnResolver
{
    /**
     * Binds the collaborators used by this operation.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private SchemaParser $schemaParser
    ) {
    }

    /**
     * Builds a schema and row projection for adding a column.
     * @throws ColumnAlreadyExistsException
     * @throws UnsupportedSqlException
     */
    public function resolveAlterAddColumn(Statement $statement, string $sql, string $tableName): ShadowMutation
    {
        $existing = (new \ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup($this->registry))->definition($sql, $tableName);
        $columnName = ($statement->schemaEffects()[0] ?? null)?->addedColumns[0]->name ?? null;
        if ($columnName === null) {
            throw new UnsupportedSqlException($sql, 'Cannot parse ADD COLUMN');
        }
        if ((new AlteredTableProjection($this->registry))->existingColumn($existing, $columnName) !== null) {
            throw new ColumnAlreadyExistsException($sql, $tableName, $columnName);
        }
        $added = $this->addedColumn($statement, $existing, $columnName);
        if ($added === null) {
            throw new UnsupportedSqlException($sql, 'Cannot parse ADD COLUMN');
        }

        $foreignKeys = $existing->foreignKeys;
        foreach ($added->foreignKeys as $name => $foreignKey) {
            while (isset($foreignKeys[$name])) {
                $name .= '_added';
            }
            $foreignKeys[$name] = $foreignKey;
        }

        $definition = new TableDefinition(
            [...$existing->columns, $columnName],
            array_merge($existing->columnTypes, $added->columnTypes),
            $existing->primaryKeys,
            [...$existing->notNullColumns, ...$added->notNullColumns],
            $existing->uniqueConstraints,
            array_merge($existing->typedColumns, $added->typedColumns),
            array_merge($existing->columnDefaults, $added->columnDefaults),
            $existing->identityStrategies,
            array_merge($existing->generatedExpressions, $added->generatedExpressions),
            $foreignKeys,
        );
        $projection = (new AlteredTableProjection($this->registry))->quotedColumns($existing->columns);
        $projection[] = ($added->columnDefaults[$columnName] ?? 'NULL')
            . ' AS ' . (new AlteredTableProjection($this->registry))->quote($columnName);

        return (new AlteredTableProjection($this->registry))->alterMutation($sql, $tableName, $tableName, $definition, $projection);
    }

    /**
     * Reads the added column as SQLite would declare it after the table's existing columns.
     *
     * The column's definition is its own text in the statement. Its generated expression or CHECK may name the
     * existing columns, so they are declared before it; the definition kept holds the added column alone.
     */
    public function addedColumn(Statement $statement, TableDefinition $existing, string $columnName): ?TableDefinition
    {
        $tokens = new StatementTokens($statement);
        $name = $tokens->nodes('columnname')[0] ?? null;
        if ($name === null) {
            return null;
        }
        $end = StatementTokens::span($name)->end;
        foreach ($tokens->nodes('carglist') as $constraints) {
            $end = max($end, StatementTokens::span($constraints)->end);
        }
        $columns = (new AlteredTableProjection($this->registry))->quotedColumns($existing->columns);
        $columns[] = (new Span(StatementTokens::span($name)->start, $end))->slice($statement->toString());
        $table = $this->schemaParser->parse('CREATE TABLE "__ztd_alter" (' . implode(', ', $columns) . ')');
        if ($table === null || ($table->columns[count($existing->columns)] ?? null) !== $columnName) {
            return null;
        }
        $only = [$columnName => true];

        return new TableDefinition(
            [$columnName],
            array_intersect_key($table->columnTypes, $only),
            [],
            array_values(array_intersect($table->notNullColumns, [$columnName])),
            [],
            array_intersect_key($table->typedColumns, $only),
            array_intersect_key($table->columnDefaults, $only),
            [],
            array_intersect_key($table->generatedExpressions, $only),
            array_filter($table->foreignKeys, static fn ($foreignKey): bool => $foreignKey->columns === [$columnName]),
        );
    }
}

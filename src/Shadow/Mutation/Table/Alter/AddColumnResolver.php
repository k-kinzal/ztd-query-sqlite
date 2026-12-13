<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter;

use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Span;
use ZtdQuery\Exception\ColumnAlreadyExistsException;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\SchemaParser;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\Sqlite\Sql\Value\LinkedSqlite;
use ZtdQuery\Platform\Sqlite\Sql\Value\ValueLiteralRenderer;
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
        private SchemaParser $schemaParser,
        private ?LinkedSqlite $sqlite = null,
    ) {
    }

    /**
     * Builds a schema and row projection for adding a column.
     * @throws ColumnAlreadyExistsException
     * @throws InvalidStatementException When SQLite refuses to add the column to any table
     * @throws UnsupportedSqlException
     */
    public function resolveAlterAddColumn(Statement $statement, string $sql, string $tableName): ShadowMutation
    {
        $existing = (new \ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup($this->registry))->definition($sql, $tableName);
        $column = ($statement->schemaEffects()[0] ?? null)?->addedColumns[0] ?? null;
        if ($column === null) {
            throw new UnsupportedSqlException($sql, 'Cannot parse ADD COLUMN');
        }
        $columnName = $column->name;
        if ((new AlteredTableProjection($this->registry))->existingColumn($existing, $columnName) !== null) {
            throw new ColumnAlreadyExistsException($sql, $tableName, $columnName);
        }
        $added = $this->addedColumn($statement, $existing, $columnName);
        if ($added === null) {
            throw new UnsupportedSqlException($sql, 'Cannot parse ADD COLUMN');
        }
        $restrictions = new AddedColumnRestrictions();
        $restrictions->assertAddable($column, $sql);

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
            checkConstraints: [...$existing->checkConstraints, ...$added->checkConstraints],
        );
        $projection = (new AlteredTableProjection($this->registry))->quotedColumns($existing->columns);
        $projection[] = $this->checkedReference(
            $existing,
            $restrictions->refusedWhenPopulatedAndChecked($column, $added->foreignKeys !== []),
            $this->addedValue($existing, $added, $columnName),
        ) . ' AS ' . (new AlteredTableProjection($this->registry))->quote($columnName);

        $populatedRefusal = $restrictions->refusedWhenPopulated($column);

        return (new AlteredTableProjection($this->registry))->alterMutation($sql, $tableName, $tableName, $definition, $projection, $populatedRefusal);
    }

    /**
     * Renders the value of the added column so that a row refuses it while the connection checks foreign keys.
     *
     * SQLite refuses a REFERENCES column with a default other than NULL only while the connection checks foreign
     * keys, which it may stop or start doing between statements. The statement therefore asks the connection as it
     * runs, and each existing row fails it with the message SQLite refuses the column with.
     *
     * @param TableDefinition $existing The table the column is added to
     * @param string|null $refusal Why SQLite refuses the column while it checks foreign keys, or null when it does not
     * @param string $value The value each existing row takes in the column
     */
    public function checkedReference(TableDefinition $existing, ?string $refusal, string $value): string
    {
        $first = $existing->columns[0] ?? null;
        if ($refusal === null || $first === null) {
            return $value;
        }
        $row = ' || substr(typeof(' . (new AlteredTableProjection($this->registry))->quote($first) . '), 1, 0)';

        return '(CASE WHEN (SELECT foreign_keys FROM pragma_foreign_keys) THEN '
            . (new ColumnStorage())->raise((new ValueLiteralRenderer())->quoteValue($refusal) . $row, 'HY000', 1)
            . " ELSE $value END)";
    }

    /**
     * Renders the value each existing row takes in the added column: its default, or NULL.
     *
     * A column added to a STRICT table is checked against the rows the table holds, as SQLite checks it: a default
     * the column cannot store fails with `type mismatch on DEFAULT`, and a generated value it cannot store with the
     * message the linked SQLite gives for it ({@see LinkedSqlite}), which differs between releases. The check is read
     * off each row, so a table without rows takes any column.
     */
    public function addedValue(TableDefinition $existing, TableDefinition $added, string $columnName): string
    {
        $default = $added->columnDefaults[$columnName] ?? 'NULL';
        $type = $added->typedColumns[$columnName] ?? null;
        $first = $existing->columns[0] ?? null;
        if ($type === null || !$type->strict || $first === null) {
            return $default;
        }
        $storage = new ColumnStorage();
        $generated = $added->generatedExpressions[$columnName] ?? null;
        $value = $storage->converted('+(' . ($generated ?? $default) . ')', Affinity::of($type));
        $conforms = $storage->conforms($value, $type->nativeType);
        $sqlite = $this->sqlite ?? LinkedSqlite::linked();
        [$refusal, $sqlState, $code] = $generated === null
            ? ['type mismatch on DEFAULT', 'HY000', 1]
            : [$sqlite->addedGeneratedRefusal, $sqlite->addedGeneratedSqlState, $sqlite->addedGeneratedCode];
        if ($conforms === null || $refusal === null) {
            return $default;
        }
        $row = ' || substr(typeof(' . (new AlteredTableProjection($this->registry))->quote($first) . '), 1, 0)';

        return "CASE WHEN $conforms THEN " . ($generated === null ? $value : 'NULL') . ' ELSE '
            . $storage->raise((new ValueLiteralRenderer())->quoteValue($refusal) . $row, $sqlState, $code) . ' END';
    }

    /**
     * Reads the added column as SQLite would declare it after the table's existing columns.
     *
     * The column's definition is its own text in the statement. Its generated expression or CHECK may name the
     * existing columns, so they are declared before it; the definition kept holds the added column alone. A column
     * added to a STRICT table is declared in a STRICT table, so that it is strict too.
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
        $strict = array_filter($existing->typedColumns, static fn ($type): bool => $type->strict) !== [];
        $table = $this->schemaParser->parse('CREATE TABLE "__ztd_alter" (' . implode(', ', $columns) . ')' . ($strict ? ' STRICT' : ''));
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
            checkConstraints: $table->checkConstraints,
        );
    }
}

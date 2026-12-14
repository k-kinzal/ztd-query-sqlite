<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\SchemaParser;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AddColumnResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\DropColumnResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\RenameResolver;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Mutation\Table\CreateTableMutation;
use ZtdQuery\Shadow\Mutation\Table\DropTableMutation;

/**
 * Resolves the shadow mutation of CREATE TABLE, DROP TABLE and ALTER TABLE from their schema effects.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class TableMutationResolver
{
    /**
     * Binds the registry and the schema parser.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private SchemaParser $schemaParser
    ) {
    }

    /**
     * Resolves CREATE TABLE.
     *
     * A table needs at least one column that is not generated
     * (https://www.sqlite.org/gencol.html, "Every table must have at least one non-generated column"). The analysis
     * binds such a table without difficulty; whether SQLite builds it is ZTD's question, so ZTD refuses it here.
     *
     * Only the module of a virtual table knows its columns, and ZTD reads them only for FTS5. Any other virtual table,
     * of another module or with arguments ZTD cannot read, is refused as not simulated: registering nothing and
     * reporting success would leave a table the server would have created, or refused, missing from the session.
     *
     * @throws UnsupportedSqlException When the statement creates a virtual table ZTD cannot define.
     * @throws TableAlreadyExistsException When the table exists and the statement does not say IF NOT EXISTS.
     * @throws InvalidStatementException When every column of the table is generated.
     */
    public function resolveCreateTable(SchemaEffect $effect, string $sql): ShadowMutation
    {
        $definition = $this->schemaParser->parse($sql);
        if ($definition === null && $effect->declaration?->kind === RelationKind::VirtualTable) {
            throw UnsupportedSqlException::notSimulated($sql);
        }
        $columns = $effect->declaration->columns ?? [];
        if ($columns !== [] && array_filter($columns, static fn (ColumnDeclaration $column): bool => !$column->generated) === []) {
            throw new InvalidStatementException($sql, 'no_stored_column', 'A table needs at least one column that is not generated.', new DatabaseError('HY000', 1, 'must have at least one non-generated column'));
        }
        $tableName = (new MutationTableLookup($this->registry))->tableName($effect->target->name);
        if (!$effect->conditional && $this->registry->has($tableName)) {
            throw new TableAlreadyExistsException($sql, $tableName);
        }

        return new CreateTableMutation($tableName, $definition, $this->registry, $sql, $effect->conditional);
    }

    /**
     * Resolves DROP TABLE.
     *
     * @throws UnknownSchemaException When the table does not exist and the statement does not say IF EXISTS.
     * @throws UnsupportedSqlException When the table was dropped earlier and the statement does not say IF EXISTS.
     */
    public function resolveDropTable(SchemaEffect $effect, string $sql): ShadowMutation
    {
        $tableName = (new MutationTableLookup($this->registry))->tableName($effect->target->name);
        if ($this->registry->isRemoved($tableName)) {
            if ($effect->conditional) {
                return new DropTableMutation($tableName, $this->registry, $sql, true);
            }
            throw new UnsupportedSqlException($sql, 'Table was removed from the virtual schema');
        }
        if (!$effect->conditional && !$this->registry->has($tableName)) {
            throw new UnknownSchemaException($sql, $tableName, 'table');
        }

        return new DropTableMutation($tableName, $this->registry, $sql, $effect->conditional);
    }

    /**
     * Resolves ALTER TABLE: one of ADD COLUMN, DROP COLUMN, RENAME COLUMN and RENAME TO.
     *
     * @throws UnknownSchemaException When the table does not exist.
     * @throws UnsupportedSqlException When the table was dropped in this session.
     */
    public function resolveAlterTable(Statement $statement, SchemaEffect $effect, string $sql): ShadowMutation
    {
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($effect->target->name);
        $lookup->assertTableWasNotRemoved($sql, $tableName);
        if (!$this->registry->has($tableName)) {
            throw new UnknownSchemaException($sql, $tableName, 'table');
        }
        if ($effect->addedColumns !== []) {
            return (new AddColumnResolver($this->registry, $this->schemaParser))->resolveAlterAddColumn($statement, $sql, $tableName);
        }
        if ($effect->droppedColumns !== []) {
            return (new DropColumnResolver($this->registry))->resolveAlterDropColumn($sql, $tableName, $effect->droppedColumns[0]);
        }
        foreach ($effect->renamedColumns as $old => $new) {
            return (new RenameResolver($this->registry))->resolveAlterRenameColumn($sql, $tableName, $old, $new);
        }
        if ($effect->renamedTo !== null) {
            return (new RenameResolver($this->registry))->resolveAlterRenameTable($sql, $tableName, $effect->renamedTo->name);
        }

        throw new UnsupportedSqlException($sql, 'Unsupported ALTER TABLE operation');
    }
}

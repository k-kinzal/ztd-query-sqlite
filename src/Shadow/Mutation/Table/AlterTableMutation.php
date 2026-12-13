<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table;

use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Applies an ALTER TABLE schema and row projection to the shadow store.
 *
 * Some changes SQLite makes only to a table that holds no row; a statement making one to a table that does is
 * refused before anything is registered, and leaves the table as it was.
 */
final class AlterTableMutation implements ShadowMutation
{
    /**
     * Binds the dependencies used by this operation.
     *
     * @param string|null $populatedRefusal Why SQLite refuses the statement when the table holds a row, or null when it does not
     */
    public function __construct(
        private readonly string $sql,
        private readonly string $sourceTable,
        private readonly string $targetTable,
        private readonly TableDefinition $definition,
        private readonly TableDefinitionRegistry $registry,
        private readonly string $resultSelect,
        private readonly ?string $populatedRefusal = null,
    ) {
    }

    /**
     * @throws TableAlreadyExistsException
     * @throws InvalidStatementException When SQLite refuses the change to a table that holds a row
     * {@inheritDoc}
     */
    public function apply(ShadowStore $store, array $rows): void
    {
        if ($this->sourceTable !== $this->targetTable && $this->registry->has($this->targetTable)) {
            throw new TableAlreadyExistsException($this->sql, $this->targetTable);
        }
        if ($this->populatedRefusal !== null && $rows !== []) {
            throw new InvalidStatementException($this->sql, 'alter_populated_table', $this->populatedRefusal, new DatabaseError('HY000', 1, $this->populatedRefusal));
        }

        $this->registry->markRemoved($this->sourceTable);
        $this->registry->register($this->targetTable, $this->definition);
        if ($this->sourceTable !== $this->targetTable) {
            $store->remove($this->sourceTable);
        }
        $store->set($this->targetTable, $rows);
    }

    /**
     * Returns the SELECT used to project rows after the schema change.
     */
    public function resultSelect(): string
    {
        return $this->resultSelect;
    }

    /**
     * Returns the relation affected by this mutation.
     */
    public function tableName(): string
    {
        return $this->sourceTable;
    }
}

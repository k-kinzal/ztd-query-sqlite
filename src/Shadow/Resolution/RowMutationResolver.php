<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use SqlSemantics\Binding\TableReference;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

/**
 * Resolves the shadow mutation of an UPDATE or DELETE.
 *
 * Rows are found again by their row key ({@see RowKey}).
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class RowMutationResolver
{
    /**
     * Binds the registry and the shadow store.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore
    ) {
    }

    /**
     * Resolves the mutation of an UPDATE of the target.
     *
     * Every row is checked against the constraints the table declares as it is written, and a row the table would
     * not accept is dealt with as the statement's `OR` clause asks.
     *
     * @throws UnknownSchemaException When the session knows nothing of the target.
     * @throws UnsupportedSqlException When the target was dropped in this session.
     */
    public function resolveUpdate(TableReference $target, string $sql, UpdateConflictAction $onConflict = UpdateConflictAction::Abort): ShadowMutation
    {
        $tableName = $this->target($target, $sql);
        $definition = $this->registry->get($tableName);

        return new UpdateMutation($tableName, $definition === null ? [] : (new RowKey())->of($definition), $definition, $sql, true, $onConflict);
    }

    /**
     * Resolves the mutation of a DELETE from the target.
     *
     * @throws UnknownSchemaException When the session knows nothing of the target.
     * @throws UnsupportedSqlException When the target was dropped in this session.
     */
    public function resolveDelete(TableReference $target, string $sql): ShadowMutation
    {
        $tableName = $this->target($target, $sql);

        $definition = $this->registry->get($tableName);

        return new DeleteMutation($tableName, $definition === null ? [] : (new RowKey())->of($definition));
    }

    /**
     * Returns the name the session holds the target under, making sure the shadow holds the table.
     *
     * @throws UnknownSchemaException
     * @throws UnsupportedSqlException
     */
    public function target(TableReference $target, string $sql): string
    {
        $lookup = new MutationTableLookup($this->registry);
        $tableName = $lookup->tableName($target->name->name, array_map('strval', array_keys($this->shadowStore->getAll())));
        $lookup->assertTableWasNotRemoved($sql, $tableName);
        if (!$this->registry->has($tableName) && $this->shadowStore->state($tableName) !== ShadowTableState::Initialized) {
            throw new UnknownSchemaException($sql, $tableName, 'table');
        }
        $this->shadowStore->ensure($tableName);

        return $tableName;
    }
}

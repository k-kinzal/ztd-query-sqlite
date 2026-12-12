<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite\Analysis;

use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Refuses a statement naming a table the session dropped, as SQLite refuses a table that does not exist.
 *
 * After `DROP TABLE` the session holds no table of the name, so the statement would otherwise be passed to SQLite,
 * which reads or writes the physical table the session dropped, or read as an empty table. SQLite says
 * `no such table: <name>` (result code 1, SQLSTATE HY000), naming the table as the statement wrote it. Names are
 * compared as SQLite compares them, without regard to case; a table of an attached database other than `main` is
 * not the session's.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class RemovedTables
{
    /**
     * Binds the session state that says which tables were dropped and which are held again.
     */
    public function __construct(
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore,
        private ViewDefinitionSet $views,
    ) {
    }

    /**
     * Refuses the statement at the first table it names that the session dropped and holds no longer.
     *
     * A name a common table expression or a derived table answers to is not a table.
     *
     * @throws RemovedTableException When the statement names a dropped table.
     */
    public function assertNoneNamed(Statement $statement, string $sql): void
    {
        foreach ($statement->tableReferences() as $reference) {
            if ($this->names($reference)) {
                throw $this->refusal($sql, $reference->name->name, $reference->name->schema);
            }
        }
    }

    /**
     * Answers whether a table reference names a table the session dropped and holds no longer.
     */
    public function names(TableReference $reference): bool
    {
        if ($reference->resolution !== TableResolutionKind::Missing && $reference->resolution !== TableResolutionKind::Undeclared) {
            return false;
        }
        $schema = $reference->name->schema;
        if ($schema !== null && strcasecmp($schema, 'main') !== 0) {
            return false;
        }
        $name = $reference->name->name;
        foreach (array_keys($this->registry->getAllRemoved()) as $removed) {
            if (strcasecmp($removed, $name) === 0) {
                return !$this->registry->has($removed) && !$this->shadowStore->has($removed) && !$this->views->has($removed);
            }
        }

        return false;
    }

    /**
     * Returns SQLite's refusal of a table that does not exist.
     */
    public function refusal(string $sql, string $table, ?string $schema = null): RemovedTableException
    {
        $named = $schema === null ? $table : $schema . '.' . $table;

        return new RemovedTableException($sql, $table, 'no such table: ' . $named, 'HY000', 1);
    }
}

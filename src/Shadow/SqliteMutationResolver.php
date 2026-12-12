<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow;

use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\StatementKind;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\SchemaParser;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Row\UpdateConflictAction;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Resolves the ShadowMutation of an analyzed SQLite statement.
 */
final class SqliteMutationResolver
{
    /**
     * Binds the shadow store, the registry and the schema parser.
     */
    public function __construct(
        private ShadowStore $shadowStore,
        private TableDefinitionRegistry $registry,
        private SchemaParser $schemaParser,
        private SqliteStatementAnalyzer $analyzer = new SqliteStatementAnalyzer(),
    ) {
    }

    /**
     * Resolves the mutation of one SQL statement, or returns null when it neither writes rows nor changes a table,
     * or the text holds no statement.
     *
     * The kind is accepted for compatibility: the statement is classified from its own analysis.
     *
     * @throws UnknownSchemaException When the statement targets a table the session does not know.
     * @throws UnsupportedSqlException When the text is not one SQLite statement, or cannot be simulated.
     */
    public function resolve(string $sql, QueryKind $kind): ?ShadowMutation
    {
        $statement = $this->analyzer->analyze($sql);
        if ($statement === null && $this->analyzer->split($sql) === []) {
            return null;
        }
        if ($statement === null) {
            throw new UnsupportedSqlException($sql, 'Cannot analyze', $this->analyzer->failure($sql));
        }

        return $this->resolveStatement($statement, $sql);
    }

    /**
     * Resolves the mutation of an analyzed write or schema change, or returns null for any other statement.
     *
     * @throws UnknownSchemaException When the statement targets a table the session does not know.
     * @throws UnsupportedSqlException When the statement cannot be simulated.
     */
    public function resolveStatement(Statement $statement, string $sql): ?ShadowMutation
    {
        $write = $statement->writeClauses()[0] ?? null;
        $effect = $statement->schemaEffects()[0] ?? null;
        $tables = new Resolution\TableMutationResolver($this->registry, $this->schemaParser);

        return match (true) {
            $write instanceof InsertClause => (new Resolution\InsertMutationResolver($this->registry))->resolveInsert($statement, $write, $sql),
            $write instanceof UpdateClause => (new Resolution\RowMutationResolver($this->registry, $this->shadowStore))->resolveUpdate($write->targets[0], $sql, $this->conflictAction($statement)),
            $write instanceof DeleteClause => (new Resolution\RowMutationResolver($this->registry, $this->shadowStore))->resolveDelete($write->targets[0], $sql),
            $effect === null => null,
            $statement->kind() === StatementKind::CreateTable => $tables->resolveCreateTable($effect, $sql),
            $statement->kind() === StatementKind::DropTable => $tables->resolveDropTable($effect, $sql),
            $statement->kind() === StatementKind::AlterTable => $tables->resolveAlterTable($statement, $effect, $sql),
            default => null,
        };
    }

    /**
     * Reads what an `UPDATE OR ...` asks to be done with a row the table would not accept.
     *
     * `OR IGNORE` leaves the row as it was and `OR REPLACE` deletes the rows it collides with. `OR ABORT`, `OR FAIL`
     * and `OR ROLLBACK`, like no clause at all, refuse the statement; ZTD takes every such statement back whole,
     * though SQLite keeps the rows `OR FAIL` changed before the failing one and `OR ROLLBACK` ends the transaction.
     */
    public function conflictAction(Statement $statement): UpdateConflictAction
    {
        foreach ($statement->tree()->find('orconf') as $clause) {
            foreach ($clause->tokens() as $token) {
                $action = match (strtoupper($token->text)) {
                    'IGNORE' => UpdateConflictAction::Ignore,
                    'REPLACE' => UpdateConflictAction::Replace,
                    default => null,
                };
                if ($action !== null) {
                    return $action;
                }
            }
        }

        return UpdateConflictAction::Abort;
    }
}

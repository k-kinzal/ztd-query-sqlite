<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Rewrite;

use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\RemovedTables;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowCtes;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowEdits;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowedStatement;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\ConflictTargetKeys;
use ZtdQuery\Platform\Sqlite\Shadow\SqliteMutationResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Write\ReplaceDefaults;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Rewrite\AffectedRowsMode;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\UpsertMutationRow;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Builds the read projection and mutation plan for one SQLite statement.
 *
 * The statement is analyzed once, against the relations the session holds, and every step works from that
 * analysis: its kind, its diagnostics, the tables it reads and the spans of its clauses.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class StatementRewriter
{
    /**
     * Binds the session state and the collaborators of the rewrite.
     */
    public function __construct(
        private SqliteStatementAnalyzer $analyzer,
        private SqliteQueryGuard $guard,
        private SqliteMutationResolver $mutationResolver,
        private TableDefinitionRegistry $registry,
        private ShadowStore $shadowStore,
        private ViewDefinitionSet $views,
        private ShadowIdentityAllocator $identities,
        private CastRenderer $castRenderer,
    ) {
    }

    /**
     * Builds the read projection and mutation plan for one SQLite statement.
     *
     * @throws UnknownSchemaException When the statement names a table the session does not know.
     * @throws UnsupportedSqlException When the statement cannot be simulated.
     * @throws InvalidStatementException When ZTD refuses the statement as invalid against the session's relations.
     * @throws RemovedTableException When the statement reads or writes a table the session dropped.
     */
    public function rewriteStatement(string $stmtSql, string $originalSql): RewritePlan
    {
        $catalog = new SessionCatalog($this->analyzer, $this->registry, $this->shadowStore, $this->views);
        $statement = $this->analyzer->analyze($stmtSql, $catalog->context());
        if ($statement === null) {
            throw new UnsupportedSqlException($originalSql, 'Cannot analyze', $this->analyzer->failure($stmtSql, $catalog->context()));
        }
        $kind = $this->guard->kindOf($statement);
        $validator = new StatementValidator();
        if ($kind === null) {
            if ($catalog->knowsRelations()) {
                $validator->assertNoMissingTable($statement, $originalSql);
            }
            throw UnsupportedSqlException::notSimulated($originalSql);
        }
        if ($this->guard->runsAsWritten($statement)) {
            return new RewritePlan($stmtSql, QueryKind::READ);
        }
        if ($kind === QueryKind::READ || $kind === QueryKind::WRITE_SIMULATED) {
            (new RemovedTables($this->registry, $this->shadowStore, $this->views))->assertNoneNamed($statement, $originalSql);
        }
        if ($kind === QueryKind::READ) {
            if ($catalog->knowsRelations()) {
                $validator->assertKnownTables($statement, $originalSql);
            }

            return new RewritePlan($this->read($statement), QueryKind::READ);
        }
        if ($kind === QueryKind::DDL_SIMULATED) {
            $validator->assertValid($statement, $originalSql);

            return $this->schemaChange($statement, $stmtSql, $originalSql);
        }
        $validator->assertInsertable($statement, $originalSql, $catalog->knowsRelations());
        if ($catalog->knowsRelations()) {
            $validator->assertValid($statement, $originalSql);
        }

        return $this->write($statement, $stmtSql);
    }

    /**
     * Returns a read statement edited to read the shadow.
     */
    public function read(Statement $statement): string
    {
        [$relations, $shadowed] = $this->shadowed($statement);

        return $shadowed->read((new ShadowCtes($relations, $this->analyzer, $this->castRenderer))->for($statement, $shadowed->declaredNames()));
    }

    /**
     * Builds the plan of a simulated INSERT, REPLACE, UPDATE or DELETE.
     *
     * @throws UnsupportedSqlException
     * @throws UnknownSchemaException
     * @throws InvalidStatementException
     */
    public function write(Statement $statement, string $sql): RewritePlan
    {
        $mutation = $this->mutationResolver->resolveStatement($statement, $sql);
        [$relations, $shadowed, $source] = $this->shadowed($statement);
        $clause = $statement->writeClauses()[0] ?? null;
        $select = match (true) {
            $clause instanceof InsertClause => $this->insert($statement, $clause, $relations, $source, $sql),
            $clause instanceof UpdateClause => (new Projection\UpdateProjection($relations))->of($clause, $source, $sql),
            $clause instanceof DeleteClause => (new Projection\DeleteProjection($relations))->of($clause, $source),
            default => throw new UnsupportedSqlException($sql, 'Statement type not supported by transformer'),
        };
        $ctes = (new ShadowCtes($relations, $this->analyzer, $this->castRenderer))->for($statement, $shadowed->declaredNames());

        return new RewritePlan(
            $shadowed->select($ctes, $select->ctes, $select->select),
            QueryKind::WRITE_SIMULATED,
            $mutation,
            (new Projection\ReturningItems($statement))->of($clause->returningShape, $sql),
            AffectedRowsMode::Matched,
        );
    }

    /**
     * Builds the SELECT of an INSERT, wrapped with the DO UPDATE side of an upsert.
     *
     * @throws UnsupportedSqlException
     * @throws InvalidStatementException
     */
    public function insert(Statement $statement, InsertClause $insert, ShadowRelations $relations, SourceText $source, string $sql): WriteSelect
    {
        $this->identities->beginProjection();
        $target = $relations->name($insert->target->name->name) ?? $insert->target->name->name;
        $defaulted = (new ReplaceDefaults())->columns($this->registry->get($target), $insert->isReplace);
        $select = (new Projection\InsertProjection($relations, $this->identities, $defaulted))->of($insert, $source, $sql);
        if ($insert->upsert === null) {
            return $select;
        }
        $table = $relations->name($insert->target->name->name) ?? $insert->target->name->name;
        $relation = $relations->get($table);
        $declared = $relation === null || isset($relation['viewSql']) ? [] : ($relation['candidateKeys'] ?? []);
        $keys = array_values((new ConflictTargetKeys())->of($declared, $insert->upsert->conflictColumns));

        $columns = $relations->columns($table) ?? [];
        $upsertProjection = new Projection\UpsertProjection($statement, $source);
        $upsert = $upsertProjection->of(
            $select,
            $insert->upsert,
            $table,
            $insert->target->alias,
            $columns,
            array_map('array_values', $keys),
            $insert->scopeId(),
        );
        if ($upsert === $select) {
            return $select;
        }
        $codec = new UpsertMutationRow();
        $written = [];
        foreach ($insert->upsert->assignments as $index => $assignment) {
            $written[$codec->valueColumn($index)] = (new Projection\InsertProjection($relations, $this->identities))->declaredNames([$assignment->column], $columns)[0];
        }
        $results = [...$columns, ...array_keys($written)];
        if ($insert->upsert->whereSpan !== null) {
            $results[] = $codec->predicateColumn();
        }
        $quoter = new SqliteIdentifierQuoter();
        $upsert = (new Projection\UpsertGeneratedCheck($relations))->of(
            $upsert,
            $table,
            $results,
            $written,
            $upsertProjection->conflict(array_map('array_values', $keys), $quoter->quote(Projection\UpsertGeneratedCheck::EXISTING), $quoter->quote(Projection\UpsertGeneratedCheck::UPSERT)),
            $insert->upsert->whereSpan === null ? null : $codec->predicateColumn(),
        );

        return (new Projection\StoredRow($relations))->of($upsert, $table, $results, $written);
    }

    /**
     * Builds the plan of a simulated CREATE TABLE, DROP TABLE or ALTER TABLE.
     *
     * @throws UnsupportedSqlException
     * @throws UnknownSchemaException
     */
    public function schemaChange(Statement $statement, string $stmtSql, string $originalSql): RewritePlan
    {
        $declaration = $statement->declarations()[0] ?? null;
        if ($declaration?->querySpan !== null) {
            throw new UnsupportedSqlException($originalSql, 'CREATE TABLE ... AS SELECT');
        }
        $mutation = $this->mutationResolver->resolveStatement($statement, $stmtSql);
        if (!$mutation instanceof AlterTableMutation) {
            return new RewritePlan('SELECT 1 WHERE 0', QueryKind::DDL_SIMULATED, $mutation);
        }
        $select = $this->analyzer->analyze($mutation->resultSelect());
        if ($select === null) {
            throw new UnsupportedSqlException($originalSql, 'Unsupported ALTER TABLE operation');
        }

        return new RewritePlan($this->read($select), QueryKind::DDL_SIMULATED, $mutation, affectedRowsMode: AffectedRowsMode::None);
    }

    /**
     * Returns the shadowed relations, and the statement with its source edited to read them.
     *
     * @return array{ShadowRelations, ShadowedStatement, SourceText}
     */
    public function shadowed(Statement $statement): array
    {
        $relations = new ShadowRelations((new Context\TableContextBuilder($this->registry, $this->shadowStore->getAll(), $this->views))->buildTableContext());
        $source = SourceText::of($statement);
        $source = $source->withEdits((new ShadowEdits($relations))->of($statement, $source));

        return [$relations, new ShadowedStatement($statement, $source), $source];
    }
}

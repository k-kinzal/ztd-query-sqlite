<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Shadow\Resolution;

use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Upsert\UpsertExpressions;
use ZtdQuery\Schema\Key\CandidateKeySet;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\Mutation\UpsertExpression;
use ZtdQuery\Shadow\Mutation\UpsertMutation;

/**
 * Resolves the shadow mutation of an INSERT, REPLACE or upsert.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class InsertMutationResolver
{
    /**
     * Binds the registry of table definitions.
     */
    public function __construct(
        private TableDefinitionRegistry $registry
    ) {
    }

    /**
     * Resolves an INSERT clause into the mutation the shadow applies.
     *
     * @throws UnsupportedSqlException When the target was dropped in this session, or an upsert expression cannot be evaluated.
     */
    public function resolveInsert(Statement $statement, InsertClause $insert, string $sql): ShadowMutation
    {
        $tableName = (new MutationTableLookup($this->registry))->tableName($insert->target->name->name);
        (new MutationTableLookup($this->registry))->assertTableWasNotRemoved($sql, $tableName);
        $definition = $this->registry->get($tableName);
        $primaryKeys = $definition !== null ? $definition->primaryKeys : [];
        if ($insert->isReplace) {
            return new ReplaceMutation($tableName, $primaryKeys, $definition?->candidateKeys());
        }
        if ($insert->upsert !== null) {
            return $this->resolveUpsert($statement, $insert, $tableName, $sql);
        }

        return new InsertMutation(
            $tableName,
            $insert->ignore ? $primaryKeys : [],
            $insert->ignore,
            tableDefinition: $definition,
            sql: $sql,
            validateConstraints: !$insert->ignore,
            candidateKeys: $definition?->candidateKeys(),
        );
    }

    /**
     * Resolves ON CONFLICT DO NOTHING into an ignoring insert and DO UPDATE into an upsert.
     *
     * The database evaluates the DO UPDATE side whenever the table has a key to find the conflicting row by: the
     * keys the table declares, or the conflict target the statement names.
     *
     * @throws UnsupportedSqlException
     */
    public function resolveUpsert(Statement $statement, InsertClause $insert, string $tableName, string $sql): ShadowMutation
    {
        $upsert = $insert->upsert;
        $definition = $this->registry->get($tableName);
        $primaryKeys = $definition !== null ? $definition->primaryKeys : [];
        $candidateKeys = $this->candidateKeys($insert, $tableName);
        if ($upsert === null || $upsert->action === UpsertAction::DoNothing || $upsert->assignments === []) {
            return new InsertMutation($tableName, $primaryKeys, true, candidateKeys: $candidateKeys);
        }
        $databaseEvaluated = $candidateKeys !== null && $candidateKeys->keys() !== [];
        $expressions = new UpsertExpressions($statement, $tableName, $sql);
        $columns = [];
        $values = [];
        $sqlValues = [];
        foreach ($upsert->assignments as $assignment) {
            $column = $this->columnName($tableName, $assignment->column);
            $columns[] = $column;
            $sqlValues[$column] = $assignment->valueSpan->slice($statement->toString());
            $value = $this->read($expressions, $expressions->at($assignment->valueSpan), $databaseEvaluated, $sql);
            if ($value !== null) {
                $values[$column] = $value;
            }
        }
        $predicate = $upsert->whereSpan === null ? null : $upsert->whereSpan->slice($statement->toString());

        return new UpsertMutation(
            $tableName,
            $primaryKeys,
            $columns,
            $values,
            $candidateKeys,
            $upsert->whereSpan === null ? null : $this->read($expressions, $expressions->at($upsert->whereSpan), $databaseEvaluated, $sql),
            databaseEvaluated: $databaseEvaluated,
            updateSqlValues: $sqlValues,
            updateSqlPredicate: $predicate,
        );
    }

    /**
     * Returns the keys a conflict is found by: the table's, or else the conflict target of the statement.
     */
    public function candidateKeys(InsertClause $insert, string $tableName): ?CandidateKeySet
    {
        $declared = $this->registry->get($tableName)?->candidateKeys();
        if ($declared !== null && $declared->keys() !== []) {
            return $declared;
        }
        $target = $insert->upsert->conflictColumns ?? [];
        if ($target === []) {
            return $declared;
        }

        return CandidateKeySet::fromSchema(array_map(fn (string $column): string => $this->columnName($tableName, $column), $target));
    }

    /**
     * Requires an expression the shadow can evaluate unless the database evaluates it.
     *
     * @throws UnsupportedSqlException
     */
    public function read(UpsertExpressions $expressions, ?UpsertExpression $expression, bool $databaseEvaluated, string $sql): ?UpsertExpression
    {
        if ($expression === null && !$databaseEvaluated) {
            throw new UnsupportedSqlException($sql, 'Unsupported UPSERT expression');
        }

        return $expression;
    }

    /**
     * Returns the name a table declares a column under.
     */
    public function columnName(string $tableName, string $column): string
    {
        foreach ($this->registry->get($tableName)->columns ?? [] as $declared) {
            if (strcasecmp($declared, $column) === 0) {
                return $declared;
            }
        }

        return $column;
    }
}

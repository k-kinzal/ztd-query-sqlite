<?php

declare(strict_types=1);

namespace Tests\Fake;

use LogicException;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\InsertClause;
use SqlSemantics\Clause\UpdateClause;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\Schema\SchemaEffect;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\InsertMutationResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\RowMutationResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\TableMutationResolver;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\Mutation\ShadowMutation;
use ZtdQuery\Shadow\ShadowStore;

/**
 * Analyzes SQL the way ZTD does before it hands a statement to a resolver.
 */
final class AnalyzedSql
{
    /**
     * Returns the analysis of one statement.
     *
     * @throws LogicException When the SQL is not the statement this reads.
     */
    public static function statement(string $sql): Statement
    {
        return (new SqliteStatementAnalyzer())->analyze($sql) ?? throw new LogicException('Not one SQLite statement: ' . $sql);
    }

    /**
     * Returns the analysis of one statement against the tables a session declares.
     *
     * @throws LogicException When the SQL is not one SQLite statement.
     */
    public static function against(string $sql, TableDefinitionRegistry $registry): Statement
    {
        $analyzer = new SqliteStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet()))->context();

        return $analyzer->analyze($sql, $context) ?? throw new LogicException('Not one SQLite statement: ' . $sql);
    }

    /**
     * Returns the first schema effect of a DDL statement with the statement.
     *
     * @throws LogicException When the SQL is not one statement with a schema effect.
     * @return array{Statement, SchemaEffect}
     */
    public static function effect(string $sql): array
    {
        $statement = self::statement($sql);

        return [$statement, $statement->schemaEffects()[0] ?? throw new LogicException('No schema effect: ' . $sql)];
    }

    /**
     * Returns the table an UPDATE or DELETE writes.
     *
     * @throws LogicException When the SQL is not the statement this reads.
     */
    public static function target(string $sql): TableReference
    {
        $clause = self::statement($sql)->writeClauses()[0] ?? null;
        if (!$clause instanceof UpdateClause && !$clause instanceof DeleteClause) {
            throw new LogicException('Not an UPDATE or DELETE: ' . $sql);
        }

        return $clause->targets[0];
    }

    /**
     * Resolves an INSERT as the mutation resolver receives it.
     *
     * @throws LogicException When the SQL is not the statement this reads.
     */
    public static function resolveInsert(InsertMutationResolver $resolver, string $sql): ShadowMutation
    {
        $statement = self::statement($sql);
        $insert = $statement->writeClauses()[0] ?? null;
        if (!$insert instanceof InsertClause) {
            throw new LogicException('Not an INSERT: ' . $sql);
        }

        return $resolver->resolveInsert($statement, $insert, $sql);
    }

    /**
     * Resolves an UPDATE as the mutation resolver receives it.
     */
    public static function resolveUpdate(RowMutationResolver $resolver, string $sql): ShadowMutation
    {
        return $resolver->resolveUpdate(self::target($sql), $sql);
    }

    /**
     * Resolves a DELETE as the mutation resolver receives it.
     */
    public static function resolveDelete(RowMutationResolver $resolver, string $sql): ShadowMutation
    {
        return $resolver->resolveDelete(self::target($sql), $sql);
    }

    /**
     * Resolves a CREATE TABLE as the mutation resolver receives it.
     *
     * @throws InvalidStatementException When the resolver refuses the table.
     * @throws \ZtdQuery\Exception\UnsupportedSqlException When the resolver refuses a virtual table as not simulated.
     */
    public static function resolveCreateTable(TableMutationResolver $resolver, string $sql): ShadowMutation
    {
        return $resolver->resolveCreateTable(self::effect($sql)[1], $sql);
    }

    /**
     * Resolves a DROP TABLE as the mutation resolver receives it.
     */
    public static function resolveDropTable(TableMutationResolver $resolver, string $sql): ShadowMutation
    {
        return $resolver->resolveDropTable(self::effect($sql)[1], $sql);
    }

    /**
     * Resolves an ALTER TABLE as the mutation resolver receives it.
     */
    public static function resolveAlterTable(TableMutationResolver $resolver, string $sql): ShadowMutation
    {
        [$statement, $effect] = self::effect($sql);

        return $resolver->resolveAlterTable($statement, $effect, $sql);
    }
}

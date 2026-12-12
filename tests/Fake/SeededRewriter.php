<?php

declare(strict_types=1);

namespace Tests\Fake;

use LogicException;
use SqlSemantics\Platform\Sqlite\Statement;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard;
use ZtdQuery\Platform\Sqlite\Rewrite\StatementRewriter;
use ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser;
use ZtdQuery\Platform\Sqlite\Shadow\SqliteMutationResolver;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

/**
 * A statement rewriter over a session holding `users (id INTEGER PRIMARY KEY)` with the row `id = 7`.
 */
final class SeededRewriter
{
    /**
     * Returns the rewriter and the shadow store it writes.
     *
     * @return array{StatementRewriter, ShadowStore}
     */
    public static function withUsers(): array
    {
        [$registry, $store] = self::session();
        $analyzer = new SqliteStatementAnalyzer();

        return [new StatementRewriter(
            $analyzer,
            new SqliteQueryGuard($analyzer),
            new SqliteMutationResolver($store, $registry, new SqliteSchemaParser($analyzer), $analyzer),
            $registry,
            $store,
            new ViewDefinitionSet(),
            new ShadowIdentityAllocator(),
            new SqliteCastRenderer(),
        ), $store];
    }

    /**
     * Returns the session the rewriter works on: its table definitions and shadow rows.
     *
     * @return array{TableDefinitionRegistry, ShadowStore}
     */
    public static function session(): array
    {
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $store->set('users', [['id' => 7]]);

        return [$registry, $store];
    }

    /**
     * Analyzes one statement against the session, as the rewriter does before it rewrites it.
     *
     * @throws LogicException When the SQL is not one SQLite statement.
     */
    public static function statement(string $sql): Statement
    {
        [$registry, $store] = self::session();
        $analyzer = new SqliteStatementAnalyzer();
        $context = (new SessionCatalog($analyzer, $registry, $store, new ViewDefinitionSet()))->context();

        return $analyzer->analyze($sql, $context) ?? throw new LogicException('Not one SQLite statement: ' . $sql);
    }
}

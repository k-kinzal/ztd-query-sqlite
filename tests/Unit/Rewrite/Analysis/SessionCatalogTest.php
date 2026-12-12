<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\DiagnosticCode;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinition;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(SessionCatalog::class)]
#[UsesClass(SqliteStatementAnalyzer::class)]
#[UsesClass(TableDeclarations::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class SessionCatalogTest extends TestCase
{
    public function testKnowsRelationsAnswersWhetherTheSessionHoldsAnyRelation(): void
    {
        $analyzer = new SqliteStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $store = new ShadowStore();
        $views = new ViewDefinitionSet();
        $catalog = new SessionCatalog($analyzer, $registry, $store, $views);

        self::assertFalse($catalog->knowsRelations());
        $store->set('logs', [['id' => 1]]);
        self::assertTrue($catalog->knowsRelations());
    }

    public function testContextIsNullForAnEmptySession(): void
    {
        self::assertNull((new SessionCatalog(new SqliteStatementAnalyzer(), new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->context());
    }

    public function testContextDeclaresTablesShadowRowsViewsAndTheSchemaTables(): void
    {
        $analyzer = new SqliteStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $store = new ShadowStore();
        $store->set('logs', [['id' => 1], ['message' => 'x']]);
        $views = new ViewDefinitionSet();
        $views->register('names', new ViewDefinition('SELECT name FROM users', ['users']));
        $context = (new SessionCatalog($analyzer, $registry, $store, $views))->context();

        $known = $analyzer->analyze('SELECT u.name, l.message, n.name, s.sql FROM users u, logs l, names n, sqlite_master s', $context);
        $unknown = $analyzer->analyze('SELECT missing FROM users', $context);

        self::assertNotNull($known);
        self::assertFalse($known->hasErrors());
        self::assertNotNull($unknown);
        self::assertSame(DiagnosticCode::UnknownColumn, $unknown->diagnostics()[0]->code ?? null);
    }

    public function testViewDeclaresTheResultColumnsOfItsQuery(): void
    {
        $analyzer = new SqliteStatementAnalyzer();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $catalog = new SessionCatalog($analyzer, $registry, new ShadowStore(), new ViewDefinitionSet());
        $context = $catalog->context();
        self::assertNotNull($context);

        $view = $catalog->view(new TableDeclarations(), 'v', 'SELECT id AS key, name FROM users', $context);
        $broken = $catalog->view(new TableDeclarations(), 'w', 'SELECT FROM', $context);

        self::assertSame(['key', 'name'], array_map(static fn ($column): string => $column->name, $view->columns));
        self::assertTrue($view->complete);
        self::assertSame([], $broken->columns);
        self::assertFalse($broken->complete);
    }
}

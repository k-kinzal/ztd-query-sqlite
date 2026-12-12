<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Span;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\FullTextMatches;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowEdits;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(ShadowEdits::class)]
#[UsesClass(FullTextMatches::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class ShadowEditsTest extends TestCase
{
    public function testOfEditsAStatementToReadTheShadowRelations(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]);
        $sql = 'SELECT main.users.id FROM main.users INDEXED BY users_id WHERE id = ?';
        $statement = AnalyzedSql::against($sql, $registry);
        $source = SourceText::of($statement);

        $edited = $source->withEdits((new ShadowEdits($relations))->of($statement, $source))->slice(new Span(0, strlen($sql)));

        self::assertSame('SELECT users.id FROM users  WHERE id = ?1', $edited);
    }

    public function testShadowedReferencesListsTheReferencesToShadowedRelations(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]);
        $statement = AnalyzedSql::statement('WITH c AS (SELECT 1) SELECT * FROM Users, orders, c WHERE EXISTS (SELECT 1 FROM users u)');

        $references = (new ShadowEdits($relations))->shadowedReferences($statement);

        self::assertSame(['Users', 'users'], array_map(static fn ($reference): string => $reference->name->name, $references));
    }

    public function testUnqualifiedTableDropsTheSchemaOfATable(): void
    {
        $sql = 'SELECT * FROM "main" . users, orders';
        $statement = AnalyzedSql::statement($sql);
        $references = $statement->tableReferences();
        $edits = new ShadowEdits(new ShadowRelations([]));
        $tokens = new StatementTokens($statement);

        $edit = $edits->unqualifiedTable($references[0], $tokens);

        self::assertNotNull($edit);
        self::assertSame('"main" . ', $edit[0]->slice($sql));
        self::assertSame('', $edit[1]);
        self::assertNull($edits->unqualifiedTable($references[1], $tokens));
    }

    public function testUnqualifiedColumnDropsTheSchemaOfAColumnOfAShadowedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $registry->register('orders', new TableDefinition(['id'], [], ['id'], [], []));
        $sql = 'SELECT main.users.id, main.orders.id, users.id FROM users, orders';
        $statement = AnalyzedSql::against($sql, $registry);
        $columns = $statement->columnReferences();
        $edits = new ShadowEdits(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]));
        $tokens = new StatementTokens($statement);

        $edit = $edits->unqualifiedColumn($columns[0], $tokens);

        self::assertNotNull($edit);
        self::assertSame('main.', $edit[0]->slice($sql));
        self::assertNull($edits->unqualifiedColumn($columns[1], $tokens));
        self::assertNull($edits->unqualifiedColumn($columns[2], $tokens));
    }

    public function testDroppedIndexHintsDropsTheHintsOfShadowedTablesOnly(): void
    {
        $sql = 'SELECT * FROM users NOT INDEXED, orders INDEXED BY orders_id';
        $statement = AnalyzedSql::statement($sql);
        $edits = new ShadowEdits(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]));

        $dropped = $edits->droppedIndexHints($edits->shadowedReferences($statement), $statement, new StatementTokens($statement));

        self::assertCount(1, $dropped);
        self::assertSame('NOT INDEXED', $dropped[0][0]->slice($sql));
    }
}

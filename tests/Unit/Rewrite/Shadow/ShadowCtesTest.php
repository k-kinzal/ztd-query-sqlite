<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\FullTextMatches;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowCtes;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowEdits;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;

#[CoversClass(ShadowCtes::class)]
#[UsesClass(FullTextMatches::class)]
#[UsesClass(ShadowEdits::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(SqliteStatementAnalyzer::class)]
#[UsesClass(StatementText::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\GeneratedColumn\SqliteGeneratedColumnProjector::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Transformer\Select\ShadowCteRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\CastTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\Affinity::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\StoredRow::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\SqliteValueRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ValueLiteralRenderer::class)]
final class ShadowCtesTest extends TestCase
{
    public function testForRendersTheRelationsAStatementReadsAfterTheRelationsTheyRead(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations([
            'users' => ['rows' => [['id' => 1]], 'columns' => ['id'], 'columnTypes' => []],
            'active' => ['viewSql' => 'SELECT * FROM main.users WHERE id > 0'],
            'orders' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []],
        ]), new SqliteStatementAnalyzer());

        self::assertSame([
            '"users" AS (SELECT 1 AS "id")',
            '"active" AS (SELECT * FROM users WHERE id > 0)',
        ], $ctes->for(AnalyzedSql::statement('SELECT * FROM active, Users')));
    }

    public function testForLeavesRelationsTheStatementDeclaresAsCtes(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations(['users' => ['rows' => [['id' => 1]], 'columns' => ['id'], 'columnTypes' => []]]), new SqliteStatementAnalyzer());

        self::assertSame([], $ctes->for(AnalyzedSql::statement('WITH users AS (SELECT 2 AS id) SELECT * FROM users'), ['Users']));
    }

    public function testResolveAddsEachRelationOnceAfterItsDependencies(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations([
            'a' => ['viewSql' => 'SELECT * FROM b'],
            'b' => ['viewSql' => 'SELECT * FROM a'],
        ]), new SqliteStatementAnalyzer());
        $definitions = [];

        $ctes->resolve('A', $definitions);

        self::assertSame(['b' => '"b" AS (SELECT * FROM a)', 'a' => '"a" AS (SELECT * FROM b)'], $definitions);
    }

    public function testReferencedNamesListsTheShadowedRelationsAStatementReads(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), new SqliteStatementAnalyzer());

        self::assertSame(['users', 'USERS'], $ctes->referencedNames(AnalyzedSql::statement('SELECT * FROM users, orders WHERE id IN (SELECT id FROM USERS)')));
    }

    public function testDefinitionRendersATableFromItsRowsAndSkipsAnEmptyOne(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations([
            'logs' => ['rows' => [['message' => 'a']], 'columns' => [], 'columnTypes' => []],
            'empty' => ['rows' => [], 'columns' => [], 'columnTypes' => []],
        ]), new SqliteStatementAnalyzer());
        $pending = [];

        self::assertSame('"logs" AS (SELECT \'a\' AS "message")', $ctes->definition('LOGS', $pending));
        self::assertNull($ctes->definition('empty', $pending));
        self::assertNull($ctes->definition('missing', $pending));
        self::assertSame([], $pending);
    }

    public function testViewBodyEditsAViewToReadTheShadowAndQueuesWhatItReads(): void
    {
        $ctes = new ShadowCtes(new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]), new SqliteStatementAnalyzer());
        $pending = [];

        self::assertSame('SELECT * FROM users', $ctes->viewBody('SELECT * FROM main.users;', $pending));
        self::assertSame(['users'], $pending);
        self::assertSame('SELECT FROM', $ctes->viewBody('SELECT FROM', $pending));
    }
}

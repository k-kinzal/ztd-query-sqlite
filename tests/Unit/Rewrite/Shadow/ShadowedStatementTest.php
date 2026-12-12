<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowedStatement;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText;

#[CoversClass(ShadowedStatement::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class ShadowedStatementTest extends TestCase
{
    public function testDeclaredNamesListsTheTopLevelCtes(): void
    {
        $statement = AnalyzedSql::statement('WITH a AS (SELECT 1), b AS (WITH c AS (SELECT 2) SELECT * FROM c) SELECT * FROM a, b');

        self::assertSame(['a', 'b'], (new ShadowedStatement($statement, SourceText::of($statement)))->declaredNames());
    }

    public function testReadPrependsTheShadowCtes(): void
    {
        $plain = AnalyzedSql::statement('SELECT * FROM users;');
        $with = AnalyzedSql::statement('WITH a AS (SELECT 1) SELECT * FROM a, users');

        self::assertSame('SELECT * FROM users', (new ShadowedStatement($plain, SourceText::of($plain)))->read([]));
        self::assertSame("WITH \"users\" AS (SELECT 1),\n\"x\" AS (SELECT 2)\nSELECT * FROM users", (new ShadowedStatement($plain, SourceText::of($plain)))->read(['"users" AS (SELECT 1)', '"x" AS (SELECT 2)']));
        self::assertSame("WITH \"users\" AS (SELECT 1),\na AS (SELECT 1) SELECT * FROM a, users", (new ShadowedStatement($with, SourceText::of($with)))->read(['"users" AS (SELECT 1)']));
    }

    public function testSelectReadsTheShadowTheOwnAndTheAddedCtes(): void
    {
        $statement = AnalyzedSql::statement('WITH RECURSIVE n AS (SELECT 1) DELETE FROM users WHERE id IN n');
        $shadowed = new ShadowedStatement($statement, SourceText::of($statement));

        self::assertSame("WITH RECURSIVE \"users\" AS (SELECT 1),\nn AS (SELECT 1),\n\"s\" AS (SELECT 2)\nSELECT 3", $shadowed->select(['"users" AS (SELECT 1)'], ['"s" AS (SELECT 2)'], 'SELECT 3'));
        $plain = AnalyzedSql::statement('DELETE FROM users');
        self::assertSame('SELECT 3', (new ShadowedStatement($plain, SourceText::of($plain)))->select([], [], 'SELECT 3'));
    }

    public function testOwnCtesReturnsTheTextOfTheTopLevelCtes(): void
    {
        $statement = AnalyzedSql::statement('WITH a AS (SELECT ?), b(x) AS (SELECT ?) SELECT * FROM a, b');

        self::assertSame(['a AS (SELECT ?1)', 'b(x) AS (SELECT ?2)'], (new ShadowedStatement($statement, SourceText::of($statement)))->ownCtes());
    }

    public function testTopLevelWithReturnsTheWithClauseOfTheRootScope(): void
    {
        $nested = AnalyzedSql::statement('SELECT * FROM (WITH a AS (SELECT 1) SELECT * FROM a)');
        $top = AnalyzedSql::statement('WITH a AS (SELECT 1) SELECT * FROM a');

        self::assertNull(ShadowedStatement::topLevelWith($nested));
        self::assertSame(['a'], array_map(static fn ($cte): string => $cte->name, ShadowedStatement::topLevelWith($top)->ctes ?? []));
    }
}

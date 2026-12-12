<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\InsertProjection;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Rewrite\ShadowIdentityAllocator;

#[CoversClass(InsertProjection::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(SqliteCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class InsertProjectionTest extends TestCase
{
    public function testOfMapsEachValueToTheColumnItIsListedFor(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name', 'note'], 'columnTypes' => [], 'columnDefaults' => ['note' => "'none'"]]]);
        $sql = "INSERT INTO users (NAME, id) VALUES ('a', 1), (?, ?)";
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator(), new SqliteCastRenderer()))->of($insert, SourceText::of($statement), $sql);

        self::assertSame("SELECT 1 AS \"id\", 'a' AS \"name\", 'none' AS \"note\" UNION ALL SELECT ?2 AS \"id\", ?1 AS \"name\", 'none' AS \"note\"", $select->select);
    }

    public function testOfRejectsATableWithoutKnownColumns(): void
    {
        $sql = 'INSERT INTO logs VALUES (1)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $this->expectException(UnsupportedSqlException::class);

        (new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new SqliteCastRenderer()))->of($insert, SourceText::of($statement), $sql);
    }

    public function testProvidedRejectsARowWithMoreValuesThanColumns(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1, 2)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new SqliteCastRenderer());

        $this->expectException(InvalidStatementException::class);

        $projection->provided($insert->valueRows[0]->valueSpans, ['id'], SourceText::of($statement), 'users', $sql);
    }

    public function testRowFillsTheColumnsNotProvided(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => [], 'columnDefaults' => ['name' => "'x'"]]]);
        $projection = new InsertProjection($relations, new ShadowIdentityAllocator(), new SqliteCastRenderer());

        self::assertSame('SELECT 5 AS "id", \'x\' AS "name"', $projection->row(['id' => '5'], 'users', ['id', 'name'], ['id']));
    }

    public function testFromQueryReadsTheQueryAsASourceCte(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => []]]);
        $sql = 'INSERT INTO users (name) SELECT label FROM tags';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator(), new SqliteCastRenderer()))->fromQuery($insert, SourceText::of($statement), 'users', ['id', 'name'], ['name'], $sql);

        self::assertSame('SELECT NULL AS "id", "__ztd_insert_0" AS "name" FROM "__ztd_insert_source"', $select->select);
        self::assertSame(['"__ztd_insert_source" ("__ztd_insert_0") AS (SELECT label FROM tags)'], $select->ctes);
    }

    public function testFromQueryRejectsAnInsertWithoutAQuery(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $this->expectException(UnsupportedSqlException::class);

        (new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new SqliteCastRenderer()))->fromQuery($insert, SourceText::of($statement), 'users', ['id'], ['id'], $sql);
    }

    public function testDeclaredNamesNamesListedColumnsAsTheTableDeclaresThem(): void
    {
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), new SqliteCastRenderer());

        self::assertSame(['Name', 'id', 'extra'], $projection->declaredNames(['NAME', 'ID', 'extra'], ['id', 'Name']));
    }
}

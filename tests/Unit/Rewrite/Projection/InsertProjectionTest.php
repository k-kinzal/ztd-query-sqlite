<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PDO;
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
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;

#[CoversClass(InsertProjection::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(SqliteCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\RowidSequence::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\StoredRow::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\Affinity::class)]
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

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator()))->of($insert, SourceText::of($statement), $sql);

        self::assertSame("SELECT 1 AS \"id\", 'a' AS \"name\", 'none' AS \"note\" UNION ALL SELECT ?2 AS \"id\", ?1 AS \"name\", 'none' AS \"note\"", $select->select);
    }

    public function testOfRejectsATableWithoutKnownColumns(): void
    {
        $sql = 'INSERT INTO logs VALUES (1)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $this->expectException(UnsupportedSqlException::class);

        (new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator()))->of($insert, SourceText::of($statement), $sql);
    }

    public function testProvidedRejectsARowWithMoreValuesThanColumns(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1, 2)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator());

        $this->expectException(InvalidStatementException::class);

        $projection->provided($insert->valueRows[0]->valueSpans, ['id'], SourceText::of($statement), 'users', $sql);
    }

    public function testRowFillsTheColumnsNotProvided(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => [], 'columnDefaults' => ['name' => "'x'"]]]);
        $projection = new InsertProjection($relations, new ShadowIdentityAllocator());

        self::assertSame('SELECT 5 AS "id", \'x\' AS "name"', $projection->row(['id' => '5'], 'users', ['id', 'name'], ['id']));
    }

    public function testFromQueryReadsTheQueryAsASourceCte(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => []]]);
        $sql = 'INSERT INTO users (name) SELECT label FROM tags';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator()))->fromQuery($insert, SourceText::of($statement), 'users', ['id', 'name'], ['name'], $sql);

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

        (new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator()))->fromQuery($insert, SourceText::of($statement), 'users', ['id'], ['id'], $sql);
    }

    public function testDefaultedReadsAValueWrittenToAColumnTheWriteFillsThroughItsDefault(): void
    {
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator(), ['d']);

        self::assertSame(
            ['COALESCE(?, 7)', '?', '?'],
            [$projection->defaulted('d', '?', ['d' => '7']), $projection->defaulted('n', '?', ['n' => "'x'"]), $projection->defaulted('d', '?', [])],
        );
    }

    public function testDeclaredNamesNamesListedColumnsAsTheTableDeclaresThem(): void
    {
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator());

        self::assertSame(['Name', 'id', 'extra'], $projection->declaredNames(['NAME', 'ID', 'extra'], ['id', 'Name']));
    }

    public function testOfGivesEachRowidWrittenAsNullTheRowidSqliteGives(): void
    {
        $relations = new ShadowRelations(['users' => [
            'rows' => [['id' => 10, 'v' => 'x']],
            'columns' => ['id', 'v'],
            'columnTypes' => ['id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER')],
            'identityStrategies' => ['id' => IdentityGenerationStrategy::MaxValue],
        ]]);
        $sql = "INSERT INTO users VALUES (NULL, 'a'), (20, 'b'), (NULL, 'c'), ('5', 'd'), (NULL, 'e')";
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, v); INSERT INTO users VALUES (10, 'x'); $sql");
        $native = $pdo->query("SELECT id, v FROM users WHERE v <> 'x' ORDER BY v");
        self::assertNotFalse($native);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator()))->of($insert, SourceText::of($statement), $sql);
        $shadow = $pdo->query("SELECT id, v FROM ({$select->select}) ORDER BY v");
        self::assertNotFalse($shadow);

        self::assertSame([[11, 'a'], [20, 'b'], [21, 'c'], [5, 'd'], [22, 'e']], $native->fetchAll(PDO::FETCH_NUM));
        self::assertSame([[11, 'a'], [20, 'b'], [21, 'c'], [5, 'd'], [22, 'e']], $shadow->fetchAll(PDO::FETCH_NUM));
    }

    public function testFromQueryNumbersTheRowsWhenTheRowidIsSelected(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => [], 'identityStrategies' => ['id' => IdentityGenerationStrategy::MaxValue]]]);
        $sql = 'INSERT INTO users (id) SELECT NULL';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        $select = (new InsertProjection($relations, new ShadowIdentityAllocator()))->fromQuery($insert, SourceText::of($statement), 'users', ['id'], ['id'], $sql);

        self::assertSame('SELECT "__ztd_insert_0" AS "id", ROW_NUMBER() OVER () AS "__ztd_row" FROM "__ztd_insert_source"', $select->select);
    }

    public function testLastRowidsReadsTheLargestRowidOfEachListedRowid(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [['id' => 4], ['id' => 9]], 'columns' => ['id', 'v'], 'columnTypes' => [], 'identityStrategies' => ['id' => IdentityGenerationStrategy::MaxValue]]]);
        $projection = new InsertProjection($relations, new ShadowIdentityAllocator());

        self::assertSame(['id' => 9], $projection->lastRowids('users', ['v', 'id']));
        self::assertSame([], $projection->lastRowids('users', ['v']));
    }

    public function testRowidsKeepsTheListedIntegerPrimaryKeys(): void
    {
        $projection = new InsertProjection(new ShadowRelations([]), new ShadowIdentityAllocator());
        $strategies = ['id' => IdentityGenerationStrategy::MaxValue, 'seq' => IdentityGenerationStrategy::Sequence];

        self::assertSame(['id' => IdentityGenerationStrategy::MaxValue], $projection->rowids($strategies, ['id', 'seq', 'name']));
        self::assertSame([], $projection->rowids($strategies, ['name']));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Rewrite\QueryKind;

#[CoversClass(SqliteQueryGuard::class)]
#[UsesClass(SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder::class)]
final class SqliteQueryGuardTest extends \PHPUnit\Framework\TestCase
{
    public function testSelectClassifiesAsRead(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('SELECT * FROM users'));
    }

    public function testInsertClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("INSERT INTO users (name) VALUES ('Alice')"));
    }

    public function testUpdateClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("UPDATE users SET name = 'Bob' WHERE id = 1"));
    }

    public function testDeleteClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('DELETE FROM users WHERE id = 1'));
    }

    public function testCreateTableClassifiesAsDdlSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)'));
    }

    public function testDropTableClassifiesAsDdlSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('DROP TABLE users'));
    }

    public function testGarbageInputReturnsNull(): void
    {
        $guard = new SqliteQueryGuard();

        self::assertNull($guard->classify('NOT VALID SQL %%%'));
    }

    public function testReplaceClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("REPLACE INTO users (id, name) VALUES (1, 'Alice')"));
    }

    public function testInsertOrReplaceClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("INSERT OR REPLACE INTO users (id, name) VALUES (1, 'Alice')"));
    }

    public function testAlterTableClassifiesAsDdlSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::DDL_SIMULATED, $guard->classify('ALTER TABLE users ADD COLUMN email TEXT'));
    }

    public function testUnsupportedReturnsNull(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertNull($guard->classify('CREATE INDEX idx ON users (name)'));
    }

    public function testClassifiesReadOnlyExplainAsRead(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('EXPLAIN SELECT * FROM users'));
        self::assertSame(QueryKind::READ, $guard->classify('EXPLAIN QUERY PLAN SELECT * FROM users'));
        self::assertSame(QueryKind::READ, $guard->classify('EXPLAIN QUERY PLAN DELETE FROM users'));
        self::assertNull($guard->classify('EXPLAIN ANALYZE DELETE FROM users'));
    }

    public function testClassifiesOnlyInMemoryAttachAsRead(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify("ATTACH DATABASE ':memory:' AS db2"));
        self::assertNull($guard->classify("ATTACH 'test.sqlite' AS db2"));
    }

    public function testEmptyReturnsNull(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertNull($guard->classify(''));
    }

    public function testCteSelectClassifiesAsRead(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('WITH cte AS (SELECT 1) SELECT * FROM cte'));
    }

    public function testAssertAllowedDoesNotThrowForSelect(): void
    {
        $guard = new SqliteQueryGuard();
        $guard->assertAllowed('SELECT * FROM users');
        self::addToAssertionCount(1);
    }

    public function testAssertAllowedThrowsForUnsupported(): void
    {
        $guard = new SqliteQueryGuard();
        $this->expectException(RuntimeException::class);
        $guard->assertAllowed('GRANT ALL ON users TO admin');
    }

    public function testClassifyReturnsNullForEmptyString(): void
    {
        $guard = new SqliteQueryGuard();
        $result = $guard->classify('');
        self::assertNull($result);
    }

    public function testClassifyReturnsNullForCreateIndex(): void
    {
        $guard = new SqliteQueryGuard();
        $result = $guard->classify('CREATE INDEX idx_name ON users (name)');
        self::assertNull($result);
    }

    public function testSelectLowercaseClassifiesAsRead(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::READ, $guard->classify('select * from users'));
    }

    public function testInsertLowercaseClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("insert into users (name) values ('Alice')"));
    }

    public function testDeleteLowercaseClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify('delete from users where id = 1'));
    }

    public function testUpdateLowercaseClassifiesAsWriteSimulated(): void
    {
        $guard = new SqliteQueryGuard();
        self::assertSame(QueryKind::WRITE_SIMULATED, $guard->classify("update users set name = 'x'"));
    }

    public function testAssertAllowedForInsert(): void
    {
        $guard = new SqliteQueryGuard();
        $guard->assertAllowed('INSERT INTO t (id) VALUES (1)');
        self::addToAssertionCount(1);
    }

    public function testAssertAllowedForCreateTable(): void
    {
        $guard = new SqliteQueryGuard();
        $guard->assertAllowed('CREATE TABLE t (id INTEGER)');
        self::addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string, QueryKind|null}>
     */
    public static function providerKinds(): iterable
    {
        yield 'select' => ['SELECT 1', QueryKind::READ];
        yield 'standalone values' => ['VALUES (1)', QueryKind::READ];
        yield 'explain' => ['EXPLAIN SELECT 1', QueryKind::READ];
        yield 'replace' => ['REPLACE INTO t VALUES (1)', QueryKind::WRITE_SIMULATED];
        yield 'alter table' => ['ALTER TABLE t ADD COLUMN c', QueryKind::DDL_SIMULATED];
        yield 'attach an in-memory database' => ["ATTACH ':memory:' AS aux", QueryKind::READ];
        yield 'attach a file' => ["ATTACH 'aux.db' AS aux", null];
        yield 'create view' => ['CREATE VIEW v AS SELECT 1', null];
        yield 'create index' => ['CREATE INDEX i ON t (a)', null];
        yield 'transaction' => ['BEGIN', null];
        yield 'pragma' => ['PRAGMA user_version', null];
        yield 'reindex' => ['REINDEX', null];
    }

    #[DataProvider('providerKinds')]
    public function testKindOfClassifiesTheAnalyzedStatement(string $sql, ?QueryKind $expected): void
    {
        $statement = (new SqliteStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new SqliteQueryGuard())->kindOf($statement));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providerRunsAsWritten(): iterable
    {
        yield 'explain' => ['EXPLAIN SELECT 1', true];
        yield 'explain query plan' => ['EXPLAIN QUERY PLAN SELECT 1', true];
        yield 'attach an in-memory database' => ["ATTACH DATABASE ':memory:' AS aux", true];
        yield 'select' => ['SELECT 1', false];
        yield 'attach a file' => ["ATTACH 'aux.db' AS aux", false];
    }

    #[DataProvider('providerRunsAsWritten')]
    public function testRunsAsWrittenAnswersForStatementsPassedThroughUnchanged(string $sql, bool $expected): void
    {
        $statement = (new SqliteStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new SqliteQueryGuard())->runsAsWritten($statement));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providerAttachments(): iterable
    {
        yield 'in-memory database' => ["ATTACH ':memory:' AS aux", true];
        yield 'in-memory database with the DATABASE keyword' => ["ATTACH DATABASE ':memory:' AS aux", true];
        yield 'file' => ["ATTACH 'aux.db' AS aux", false];
        yield 'expression' => ["ATTACH ':memory:' || '' AS aux", false];
        yield 'parameter' => ['ATTACH ? AS aux', false];
        yield 'detach' => ['DETACH aux', false];
    }

    #[DataProvider('providerAttachments')]
    public function testAttachesMemoryRecognizesAttachingAnInMemoryDatabase(string $sql, bool $expected): void
    {
        $statement = (new SqliteStatementAnalyzer())->analyze($sql);
        self::assertNotNull($statement);

        self::assertSame($expected, (new SqliteQueryGuard())->attachesMemory($statement));
    }
}

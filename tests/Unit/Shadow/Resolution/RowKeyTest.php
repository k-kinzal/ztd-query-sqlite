<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\RowKey;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;

#[CoversClass(RowKey::class)]
#[UsesClass(DeclaredTable::class)]
#[UsesClass(SqliteColumnTypeMapper::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
final class RowKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerTables(): iterable
    {
        yield 'rowid alias' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, v)', ['id']];
        yield 'NOT NULL key' => ['CREATE TABLE t (k TEXT PRIMARY KEY NOT NULL, v)', ['k']];
        yield 'key of a WITHOUT ROWID table' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v) WITHOUT ROWID', ['k']];
        yield 'key of a STRICT table' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v ANY) STRICT', ['k']];
        yield 'key that may be NULL' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v)', ['k', 'v']];
        yield 'composite key that may be NULL' => ['CREATE TABLE t (a INT NOT NULL, b INT, v, PRIMARY KEY (a, b))', ['a', 'b', 'v']];
        yield 'no key, with a generated column' => ['CREATE TABLE t (a, g AS (a * 2), v)', ['a', 'v']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerTables')]
    public function testOfIsThePrimaryKeyWhenItIsNeverNullAndElseEveryStoredColumn(string $sql, array $expected): void
    {
        $statement = AnalyzedSql::statement($sql);
        $definition = (new DeclaredTable())->definition($statement->declarations()[0], $statement);
        self::assertNotNull($definition);

        self::assertSame($expected, (new RowKey())->of($definition));
    }
}

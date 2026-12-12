<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\RowidSequence;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;

#[CoversClass(RowidSequence::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(ColumnStorage::class)]
final class RowidSequenceTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>, string, int}>
     */
    public static function providerRows(): iterable
    {
        yield 'only NULL' => [['NULL', 'NULL', 'NULL'], '', 0];
        yield 'NULL after a larger rowid' => [['NULL', '20', 'NULL'], 'INSERT INTO t (id) VALUES (10);', 10];
        yield 'NULL after a smaller rowid' => [['NULL', '5', 'NULL'], 'INSERT INTO t (id) VALUES (10);', 10];
        yield 'rowids given as text and REAL' => [["'30'", 'NULL', '40.0', 'NULL', 'NULL'], 'INSERT INTO t (id) VALUES (3);', 3];
        yield 'given rowids only' => [['7', '2'], '', 0];
        yield 'NULL first and last' => [['NULL', '100', '50', 'NULL', '200', 'NULL'], 'INSERT INTO t (id) VALUES (1), (2);', 2];
    }

    /**
     * @param list<string> $rowids
     */
    #[DataProvider('providerRows')]
    public function testOfGivesEachRowTheRowidSqliteGives(array $rowids, string $existing, int $last): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $values = implode(', ', array_map(static fn (int $index, string $rowid): string => "($rowid, $index)", array_keys($rowids), $rowids));
        $pdo->exec("CREATE TABLE t (id INTEGER PRIMARY KEY, n); $existing INSERT INTO t VALUES $values");
        $native = $pdo->query('SELECT id, n FROM t WHERE n IS NOT NULL ORDER BY n');
        self::assertNotFalse($native);
        $rows = implode(' UNION ALL ', array_map(static fn (int $index, string $rowid): string => "SELECT $rowid AS \"id\", $index AS \"n\", $index AS \"__ztd_row\"", array_keys($rowids), $rowids));

        $select = (new RowidSequence())->of(new WriteSelect($rows), ['id', 'n'], ['id' => $last]);
        $shadow = $pdo->query("SELECT id, n FROM ({$select->select}) ORDER BY n");
        self::assertNotFalse($shadow);

        self::assertSame($native->fetchAll(PDO::FETCH_NUM), $shadow->fetchAll(PDO::FETCH_NUM));
    }

    public function testOfLeavesASelectWithoutARowidAsItIs(): void
    {
        $select = new WriteSelect('SELECT 1 AS "n"', ['"c" AS (SELECT 1)']);

        self::assertSame($select, (new RowidSequence())->of($select, ['n'], []));
    }

    public function testOfKeepsTheCtes(): void
    {
        self::assertSame(['"c" AS (SELECT 1)'], (new RowidSequence())->of(new WriteSelect('SELECT NULL AS "id", 0 AS "__ztd_row"', ['"c" AS (SELECT 1)']), ['id'], ['id' => 0])->ctes);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\UpsertGeneratedCheck;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Platform\Sqlite\Sql\Value\LinkedSqlite;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(UpsertGeneratedCheck::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(Affinity::class)]
#[UsesClass(ColumnStorage::class)]
final class UpsertGeneratedCheckTest extends TestCase
{
    public function testOfFailsAnUpdateThatLeavesAGeneratedValueTheStrictColumnRefusesWhenSqliteDoes(): void
    {
        $relations = new ShadowRelations(['t' => [
            'rows' => [],
            'columns' => ['id', 'a', 'g'],
            'columnTypes' => ['id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER', true), 'a' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT', true), 'g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true)],
            'generatedExpressions' => ['g' => "(a || '0')"],
        ]]);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, g); INSERT INTO t VALUES (1, '1', 10)");
        $upsert = new WriteSelect('SELECT 1 AS "id", \'2\' AS "a", NULL AS "g", \'y\' AS "__ztd_upsert_value_0"');
        $select = (new UpsertGeneratedCheck($relations))->of($upsert, 't', ['id', 'a', 'g', '__ztd_upsert_value_0'], ['__ztd_upsert_value_0' => 'a'], '("__ztd_upsert_existing"."id" = "__ztd_upsert_checked"."id")', null);
        $sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sqlite->exec("CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, g INT AS (a || '0')) STRICT; INSERT INTO t (id, a) VALUES (1, '1')");
        $native = 'stored';
        $shadow = 'stored';
        try {
            $sqlite->exec("INSERT INTO t (id, a) VALUES (1, '2') ON CONFLICT (id) DO UPDATE SET a = 'y'");
        } catch (PDOException $exception) {
            $native = $exception->errorInfo[2] ?? null;
        }
        try {
            $pdo->query($select->select);
        } catch (PDOException $exception) {
            $shadow = $exception->errorInfo[2] ?? null;
        }

        self::assertIsString($native);
        self::assertIsString($shadow);
        self::assertStringContainsString($native, $shadow);
        self::assertSame($native === 'stored', $shadow === 'stored');
    }

    public function testOfChecksOnlyTheUpdatesThatHappen(): void
    {
        $relations = new ShadowRelations(['t' => [
            'rows' => [],
            'columns' => ['id', 'a', 'g'],
            'columnTypes' => ['a' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT', true), 'g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true)],
            'generatedExpressions' => ['g' => "(a || '0')"],
        ]]);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE TABLE t (id INTEGER PRIMARY KEY, a TEXT, g); INSERT INTO t VALUES (1, '1', 10), (3, '1', 10)");
        $upsert = new WriteSelect('SELECT 1 AS "id", \'x\' AS "a", NULL AS "g", \'y\' AS "__ztd_upsert_value_0", 0 AS "__ztd_upsert_where" UNION ALL SELECT 2, \'3\', NULL, \'y\', 1 UNION ALL SELECT 3, \'3\', NULL, \'7\', 1');
        $select = (new UpsertGeneratedCheck($relations))->of($upsert, 't', ['id', 'a', 'g', '__ztd_upsert_value_0', '__ztd_upsert_where'], ['__ztd_upsert_value_0' => 'a'], '("__ztd_upsert_existing"."id" = "__ztd_upsert_checked"."id")', '__ztd_upsert_where');
        $shadow = $pdo->query($select->select);
        self::assertNotFalse($shadow);

        self::assertSame([[1, 'x', null, 'y', 0], [2, '3', null, 'y', 1], [3, '3', null, '7', 1]], $shadow->fetchAll(PDO::FETCH_NUM));
    }

    public function testOfLeavesAnUpsertAsItIsWhereSqliteDoesNotCheckGeneratedColumns(): void
    {
        $relations = new ShadowRelations(['t' => [
            'rows' => [],
            'columns' => ['id', 'a', 'g'],
            'columnTypes' => ['a' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT', true), 'g' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true)],
            'generatedExpressions' => ['g' => "(a || '0')"],
        ]]);
        $upsert = new WriteSelect('SELECT 1 AS "id", \'2\' AS "a", NULL AS "g", \'y\' AS "__ztd_upsert_value_0"');

        self::assertSame($upsert, (new UpsertGeneratedCheck($relations, new LinkedSqlite(false, null)))->of($upsert, 't', ['id', 'a', 'g', '__ztd_upsert_value_0'], ['__ztd_upsert_value_0' => 'a'], 'TRUE', null));
    }

    public function testOfLeavesAnUpsertWithoutStrictGeneratedColumnsAsItIs(): void
    {
        $relations = new ShadowRelations([
            't' => ['rows' => [], 'columns' => ['id', 'g'], 'columnTypes' => [], 'generatedExpressions' => ['g' => '(id * 2)']],
            'v' => ['viewSql' => 'SELECT 1'],
        ]);
        $upsert = new WriteSelect('SELECT 1 AS "id"');
        $check = new UpsertGeneratedCheck($relations);

        self::assertSame($upsert, $check->of($upsert, 't', ['id', '__ztd_upsert_value_0'], ['__ztd_upsert_value_0' => 'id'], 'FALSE', null));
        self::assertSame($upsert, $check->of($upsert, 't', ['id'], [], 'FALSE', null));
        self::assertSame($upsert, $check->of($upsert, 'v', ['id'], ['__ztd_upsert_value_0' => 'id'], 'FALSE', null));
    }
}

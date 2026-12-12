<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\GeneratedColumn;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Rewrite\GeneratedColumn\SqliteGeneratedColumnProjector;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(SqliteGeneratedColumnProjector::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\Affinity::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage::class)]
final class SqliteGeneratedColumnProjectorTest extends TestCase
{
    public function testReturnsSourceUnchangedWithoutGeneratedExpressions(): void
    {
        self::assertSame(
            'SELECT 1 AS "id"',
            (new SqliteGeneratedColumnProjector())->project('SELECT 1 AS "id"', ['id'], []),
        );
    }

    public function testProjectsGeneratedExpressionsOverBaseRows(): void
    {
        self::assertSame(
            'SELECT "__ztd_generated_source"."qty" AS "qty", '
            . '"__ztd_generated_source"."unit_price" AS "unit_price", '
            . '(qty * unit_price) AS "total" '
            . 'FROM (SELECT 5 AS "qty", 10 AS "unit_price", NULL AS "total") AS "__ztd_generated_source"',
            (new SqliteGeneratedColumnProjector())->project(
                'SELECT 5 AS "qty", 10 AS "unit_price", NULL AS "total"',
                ['qty', 'unit_price', 'total'],
                ['total' => '(qty * unit_price)'],
            ),
        );
    }

    public function testConvertsAGeneratedValueByItsColumnsAffinityAsSqliteDoes(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("CREATE TABLE g (a INTEGER, b INTEGER GENERATED ALWAYS AS (a || '0'), c TEXT GENERATED ALWAYS AS (a * 2) STORED)");
        $pdo->exec('INSERT INTO g (a) VALUES (4)');
        $native = $pdo->query('SELECT a, b, typeof(b), c, typeof(c) FROM g');
        self::assertNotFalse($native);
        $projected = (new SqliteGeneratedColumnProjector())->project(
            'SELECT 4 AS "a", NULL AS "b", NULL AS "c"',
            ['a', 'b', 'c'],
            ['b' => "(a || '0')", 'c' => '(a * 2)'],
            ['a' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER'), 'b' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER'), 'c' => new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT')],
        );

        $shadow = $pdo->query("SELECT a, b, typeof(b), c, typeof(c) FROM ($projected)");
        self::assertNotFalse($shadow);

        self::assertSame([[4, 40, 'integer', '8', 'text']], $native->fetchAll(PDO::FETCH_NUM));
        self::assertSame([[4, 40, 'integer', '8', 'text']], $shadow->fetchAll(PDO::FETCH_NUM));
    }
}

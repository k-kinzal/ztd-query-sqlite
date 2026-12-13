<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(ColumnStorage::class)]
#[UsesClass(Affinity::class)]
#[UsesClass(SqliteColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ValueLiteralRenderer::class)]
final class ColumnStorageTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerStoredValues(): iterable
    {
        $literals = [
            "'42'", "'42.0'", "'42.'", "'.5'", "'-.5'", "'+7'", "'-0'", "'-0.0'", "'00012'", "'3.0e+5'", "'3.0E5'", "'1e'",
            "'1e+'", "'e5'", "'42.75'", "' 42'", "'42 '", "' 4.5 '", "'0x10'", "'1_000'", "'1,5'", "'abc'", "'42abc'", "''",
            "' '", "'.'", "'+'", "'-'", "'1e400'", "'-1e400'", "'1e-400'", "'NaN'", "'inf'", "'9223372036854775807'",
            "'9223372036854775808'", "'-9223372036854775808'", "'-9223372036854775809'", "'2251799813685248.0'",
            "'4503599627370496.0'", "'9007199254740993'", "'9007199254740993.0'", "'9223372036854775807.0'",
            "'123456789012345678901234567890'", "'0.30000000000000004'", "'1.7976931348623157e308'", "'4.9e-324'", "'٣'",
            "'１２'", "'.e1'", "'5.e2'", "'-00.000e-0'", '42.0', '42.5', '-0.0', '0.0', '2251799813685248.0',
            '-2251799813685249.0', '4503599627370496.0', '9223372036854774784.0', '9223372036854775808.0',
            '-9223372036854775808.0', '1e20', '1e-5', '0.1', '1.7976931348623157e308', '0', '-1', '42',
            '9223372036854775807', '(-9223372036854775807 - 1)', "X'0102'", "X'3432'", "X''", 'NULL',
        ];
        $types = ['INTEGER', 'INT', 'BIGINT', 'NUMERIC', 'DECIMAL(10,2)', 'BOOLEAN', 'DATE', 'JSON', 'ANY', 'REAL', 'DOUBLE',
            'FLOAT', 'TEXT', 'VARCHAR(20)', 'CLOB', 'BLOB', '', 'STRING'];
        foreach ($types as $type) {
            foreach ($literals as $literal) {
                yield sprintf('%s %s', $type === '' ? 'untyped' : $type, $literal) => [$type, $literal];
            }
        }
    }

    #[DataProvider('providerStoredValues')]
    public function testOfStoresWhatTheColumnStores(string $type, string $literal): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $pdo->exec("CREATE TABLE t (c $type)");
        $pdo->exec("INSERT INTO t VALUES ($literal)");
        $stored = (new ColumnStorage())->of('+"v"', (new SqliteColumnTypeMapper())->map($type), 't', 'c');
        $native = $pdo->query('SELECT c, typeof(c) FROM t');
        $shadow = $pdo->query("SELECT x, typeof(x) FROM (SELECT $stored AS x FROM (SELECT $literal AS \"v\"))");
        self::assertNotFalse($native);
        self::assertNotFalse($shadow);

        self::assertSame(var_export($native->fetchAll(PDO::FETCH_NUM), true), var_export($shadow->fetchAll(PDO::FETCH_NUM), true));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerStrictValues(): iterable
    {
        foreach (['INT', 'INTEGER', 'REAL', 'TEXT', 'BLOB', 'ANY'] as $type) {
            foreach (["'42'", "'4.2e1'", "'abc'", "'000123'", '42', '42.0', '42.5', "X'3432'", 'NULL'] as $literal) {
                yield sprintf('%s %s', $type, $literal) => [$type, $literal];
            }
        }
    }

    #[DataProvider('providerStrictValues')]
    public function testOfStoresOrRefusesWhatAStrictColumnDoes(string $type, string $literal): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $pdo->exec("CREATE TABLE readings (value $type) STRICT");
        $stored = (new ColumnStorage())->of('+"v"', new ColumnDeclaration(ColumnTypeFamily::UNKNOWN, $type, true), 'readings', 'value');
        $native = 'stored';
        $shadow = 'stored';
        try {
            $pdo->exec("INSERT INTO readings VALUES ($literal)");
        } catch (PDOException $exception) {
            $native = $exception->errorInfo[2] ?? null;
        }
        try {
            $statement = $pdo->query("SELECT x, typeof(x) FROM (SELECT $stored AS x FROM (SELECT $literal AS \"v\"))");
            self::assertNotFalse($statement);
            $rows = $statement->fetchAll(PDO::FETCH_NUM);
        } catch (PDOException $exception) {
            $shadow = $exception->errorInfo[2] ?? null;
            $rows = [];
        }
        $statement = $pdo->query('SELECT value, typeof(value) FROM readings');
        self::assertNotFalse($statement);

        self::assertIsString($native);
        self::assertIsString($shadow);
        self::assertStringContainsString($native, $shadow);
        self::assertSame(var_export($statement->fetchAll(PDO::FETCH_NUM), true), var_export($rows, true));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerRowids(): iterable
    {
        foreach (["'42'", "'42.0'", "' 42 '", "'4.2e1'", '42.0', '-0.0', '42.5', "'abc'", "X'3432'", '9223372036854775807.0', '7'] as $literal) {
            yield $literal => [$literal];
        }
    }

    #[DataProvider('providerRowids')]
    public function testRowidStoresOrRefusesWhatAnIntegerPrimaryKeyDoes(string $literal): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $pdo->exec('CREATE TABLE r (id INTEGER PRIMARY KEY)');
        $native = 'stored';
        $shadow = 'stored';
        try {
            $pdo->exec("INSERT INTO r VALUES ($literal)");
        } catch (PDOException $exception) {
            $native = $exception->errorInfo[2] ?? null;
        }
        try {
            $statement = $pdo->query('SELECT ' . (new ColumnStorage())->rowid('+"v"') . " AS x FROM (SELECT $literal AS \"v\")");
            self::assertNotFalse($statement);
            $rows = $statement->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $exception) {
            $shadow = $exception->errorInfo[2] ?? null;
            $rows = [];
        }
        $statement = $pdo->query('SELECT id FROM r');
        self::assertNotFalse($statement);

        self::assertIsString($native);
        self::assertIsString($shadow);
        self::assertStringContainsString($native, $shadow);
        self::assertSame($statement->fetchAll(PDO::FETCH_COLUMN), $rows);
    }

    public function testRowidRefusesNull(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $this->expectExceptionMessage('datatype mismatch');

        $pdo->query('SELECT ' . (new ColumnStorage())->rowid('+"v"') . ' FROM (SELECT NULL AS "v")');
    }

    public function testConvertedAppliesTheAffinityAlone(): void
    {
        $stored = new ColumnStorage();

        self::assertSame('+"v"', $stored->converted('+"v"', Affinity::Blob));
        self::assertSame($stored->text('+"v"'), $stored->converted('+"v"', Affinity::Text));
        self::assertSame($stored->real('+"v"'), $stored->converted('+"v"', Affinity::Real));
        self::assertSame($stored->numeric('+"v"'), $stored->converted('+"v"', Affinity::Integer));
        self::assertSame($stored->numeric('+"v"'), $stored->converted('+"v"', Affinity::Numeric));
    }

    public function testIntegralKeepsAWholeRealAsAnInteger(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $statement = $pdo->query('SELECT ' . (new ColumnStorage())->integral('42.0') . ', ' . (new ColumnStorage())->integral('42.5'));
        self::assertNotFalse($statement);

        self::assertSame([[42, 42.5]], $statement->fetchAll(PDO::FETCH_NUM));
    }

    public function testStrictLeavesAnAnyColumnAlone(): void
    {
        self::assertSame('+"v"', (new ColumnStorage())->strict('+"v"', 'ANY', 't.c'));
    }

    public function testRaiseFailsTheStatementWithTheMessageAndWhatSqliteReportsForIt(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        $this->expectExceptionMessage(ColumnStorage::RAISED . '23000/19/cannot store TEXT value in INT column t.c');

        $pdo->query('SELECT ' . (new ColumnStorage())->raise("'cannot store TEXT value in INT column t.c' || substr(v, 1, 0)", '23000', 19) . " FROM (SELECT 'x' AS v)");
    }

    public function testNumericConvertsTextThatIsANumberAsANumericColumnDoes(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $storage = new ColumnStorage();
        $statement = $pdo->query('SELECT ' . $storage->numeric("'42.0'") . ', ' . $storage->numeric("'4.5'") . ', ' . $storage->numeric("'x'") . ', ' . $storage->numeric('2.0'));
        self::assertNotFalse($statement);

        self::assertSame([[42, 4.5, 'x', 2]], $statement->fetchAll(PDO::FETCH_NUM));
    }

    public function testRealConvertsNumbersAndTextThatIsANumberToReal(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $storage = new ColumnStorage();
        $statement = $pdo->query('SELECT ' . $storage->real('42') . ', ' . $storage->real("' 4.5'") . ', ' . $storage->real("'x'") . ', ' . $storage->real('-0.0'));
        self::assertNotFalse($statement);

        self::assertSame([[42.0, 4.5, 'x', 0.0]], $statement->fetchAll(PDO::FETCH_NUM));
    }

    public function testTextConvertsNumbersToText(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $storage = new ColumnStorage();
        $statement = $pdo->query('SELECT ' . $storage->text('42') . ', ' . $storage->text('4.5') . ', hex(' . $storage->text("x'00'") . '), ' . $storage->text('NULL'));
        self::assertNotFalse($statement);

        self::assertSame([['42', '4.5', '00', null]], $statement->fetchAll(PDO::FETCH_NUM));
    }

    public function testConformsAcceptsNullAndTheDeclaredTypeOnly(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $storage = new ColumnStorage();
        $statement = $pdo->query('SELECT ' . $storage->conforms('1', 'INT') . ', ' . $storage->conforms('NULL', 'int') . ', ' . $storage->conforms("'1'", 'INTEGER') . ', ' . $storage->conforms('1.5', 'REAL') . ', ' . $storage->conforms("x'00'", 'TEXT'));
        self::assertNotFalse($statement);

        self::assertSame([[1, 1, 0, 1, 0]], $statement->fetchAll(PDO::FETCH_NUM));
        self::assertNull($storage->conforms('1', 'ANY'));
    }
}

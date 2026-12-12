<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Stringable;
use ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteValueRenderer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(SqliteValueRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\CastTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\StoredRow::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ValueLiteralRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer::class)]
#[UsesClass(Affinity::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage::class)]
#[UsesClass(SqliteColumnTypeMapper::class)]
final class SqliteValueRendererTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int|float|string, string}>
     */
    public static function providerStoredValues(): iterable
    {
        $values = [
            ["'42'", '42'], ["'42.0'", '42.0'], ["'42.75'", '42.75'], ["'3.0e+5'", '3.0e+5'], ["' 42 '", ' 42 '],
            ["'0x10'", '0x10'], ["'unknown'", 'unknown'], ["''", ''], ["'-0'", '-0'], ["'1e400'", '1e400'],
            ["'9223372036854775808'", '9223372036854775808'], ["'4503599627370496.0'", '4503599627370496.0'],
            ["'000123'", '000123'], ['42', 42], ['-1', -1], ['9223372036854775807', PHP_INT_MAX], ['42.0', 42.0],
            ['42.75', 42.75], ['-0.0', -0.0], ['1.0E+20', 1.0E+20], ['4503599627370496.0', 4503599627370496.0],
            ['0.1', 0.1], ["X'0102'", "\x01\x02"], ["X'ff00'", "\xFF\x00"],
        ];
        foreach (['INTEGER', 'INT', 'NUMERIC', 'DECIMAL(10,2)', 'BOOLEAN', 'DATE', 'JSON', 'ANY', 'REAL', 'DOUBLE', 'TEXT', 'VARCHAR(10)', 'BLOB', ''] as $type) {
            foreach ($values as [$literal, $value]) {
                yield sprintf('%s %s', $type === '' ? 'untyped' : $type, $literal) => [$type, $value, $literal];
            }
        }
    }

    #[DataProvider('providerStoredValues')]
    public function testRenderValueWritesAValueAsTheColumnStoresIt(string $type, int|float|string $value, string $literal): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => false]);
        $pdo->exec("CREATE TABLE t (c $type)");
        $pdo->exec("INSERT INTO t VALUES ($literal)");
        $rendered = (new SqliteValueRenderer())->renderValue($value, (new SqliteColumnTypeMapper())->map($type));
        $native = $pdo->query('SELECT c, typeof(c) FROM t');
        $shadow = $pdo->query("SELECT $rendered, typeof($rendered)");
        self::assertNotFalse($native);
        self::assertNotFalse($shadow);

        self::assertSame(var_export($native->fetchAll(PDO::FETCH_NUM), true), var_export($shadow->fetchAll(PDO::FETCH_NUM), true));
    }

    public function testAShadowColumnOfStoredValuesComparesWithTheDeclaredAffinity(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE t (n INTEGER, s TEXT)');
        $pdo->exec("INSERT INTO t VALUES (42, '7'), (42.5, '8')");
        $type = new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER');
        $text = new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT');
        $renderer = new SqliteValueRenderer();
        $shadow = sprintf(
            'SELECT %s AS n, %s AS s UNION ALL SELECT %s, %s',
            $renderer->renderValue(42, $type),
            $renderer->renderValue('7', $text),
            $renderer->renderValue(42.5, $type),
            $renderer->renderValue('8', $text),
        );
        $native = $pdo->query("SELECT (SELECT count(*) FROM t WHERE n = '42'), (SELECT count(*) FROM t WHERE n = '42.5'), (SELECT count(*) FROM t WHERE s = 7)");
        $shadowed = $pdo->query("SELECT (SELECT count(*) FROM ($shadow) WHERE n = '42'), (SELECT count(*) FROM ($shadow) WHERE n = '42.5'), (SELECT count(*) FROM ($shadow) WHERE s = 7)");
        self::assertNotFalse($native);
        self::assertNotFalse($shadowed);

        self::assertSame([[1, 1, 1]], $native->fetchAll(PDO::FETCH_NUM));
        self::assertSame([[1, 1, 1]], $shadowed->fetchAll(PDO::FETCH_NUM));
    }

    public function testCastsAValueTheAffinityStoresAsItsOwnKind(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame('CAST(42 AS INTEGER)', $renderer->renderValue('42', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER')));
        self::assertSame('CAST(42.75 AS NUMERIC)', $renderer->renderValue(42.75, new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER')));
        self::assertSame('CAST(42 AS INTEGER)', $renderer->renderValue(42.0, new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER')));
        self::assertSame('CAST(2.718281828459045 AS REAL)', $renderer->renderValue(2.718281828459045, new ColumnDeclaration(ColumnTypeFamily::FLOAT, 'REAL')));
        self::assertSame("CAST('O''Reilly' AS TEXT)", $renderer->renderValue("O'Reilly", new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT')));
        self::assertSame('CAST(1 AS NUMERIC)', $renderer->renderValue(true, new ColumnDeclaration(ColumnTypeFamily::BOOLEAN, 'BOOLEAN')));
    }

    public function testLeavesBareAValueTheAffinityKeepsAsItWas(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame("'unknown'", $renderer->renderValue('unknown', new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INTEGER')));
        self::assertSame("X'0001ff'", $renderer->renderValue("\x00\x01\xFF", new ColumnDeclaration(ColumnTypeFamily::BINARY, 'BLOB')));
        self::assertSame("'42'", $renderer->renderValue('42', new ColumnDeclaration(ColumnTypeFamily::BINARY, 'BLOB')));
        self::assertSame("'000123'", $renderer->renderValue('000123', new ColumnDeclaration(ColumnTypeFamily::UNKNOWN, 'ANY', true)));
    }

    public function testNullKeepsTheDeclaredAffinity(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame('CAST(NULL AS TEXT)', $renderer->renderValue(null, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT')));
        self::assertSame('NULL', $renderer->renderValue(null));
    }

    public function testValuesOfAnUntypedColumnAreWrittenAsTheirOwnLiterals(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame('1', $renderer->renderValue(true));
        self::assertSame('2.718281828459045', $renderer->renderValue(2.718281828459045));
        self::assertSame('42', $renderer->renderValue(42));
        self::assertSame("'O''Reilly'", $renderer->renderValue("O'Reilly"));
        self::assertSame("X'0102'", $renderer->renderValue("\x01\x02"));
    }

    public function testInferredAndDeclaredStringableRemainDistinct(): void
    {
        $value = new class () implements Stringable {
            public function __toString(): string
            {
                return 'CURRENT_TIMESTAMP';
            }
        };
        $renderer = new SqliteValueRenderer();

        self::assertSame('CURRENT_TIMESTAMP', $renderer->renderValue($value));
        self::assertSame(
            "CAST('CURRENT_TIMESTAMP' AS TEXT)",
            $renderer->renderValue($value, new ColumnDeclaration(ColumnTypeFamily::TEXT, 'TEXT')),
        );
    }

    public function testUntypedArrayIsRejected(): void
    {
        $this->expectException(RuntimeException::class);

        (new SqliteValueRenderer())->renderValue(['value']);
    }

    public function testDeclaredNonScalarUsesSerializedRepresentation(): void
    {
        self::assertSame(
            "'a:1:{i:0;s:5:\"value\";}'",
            (new SqliteValueRenderer())->renderValue(['value'], new ColumnDeclaration(ColumnTypeFamily::JSON, 'JSON')),
        );
    }

    public function testBinaryStreamIsReadWithoutChangingItsPosition(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, 'abc');
        fseek($stream, 1);

        self::assertSame("X'616263'", (new SqliteValueRenderer())->renderValue($stream, new ColumnDeclaration(ColumnTypeFamily::BINARY, 'BLOB')));
        self::assertSame(1, ftell($stream));
        fclose($stream);
    }

    public function testScalarAppliesTheAffinity(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame('CAST(42 AS TEXT)', $renderer->scalar(42, Affinity::Text));
        self::assertSame('CAST(0.0 AS REAL)', $renderer->scalar(-0.0, Affinity::Real));
        self::assertSame('42', $renderer->scalar(42, Affinity::Blob));
    }

    public function testStringKeepsBytesAndTextThatIsNoNumber(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame("X'00'", $renderer->string("\x00", Affinity::Text));
        self::assertSame("'abc'", $renderer->string('abc', Affinity::Integer));
        self::assertSame("'4.5'", $renderer->string('4.5', Affinity::Blob));
        self::assertSame("CAST('4.5' AS TEXT)", $renderer->string('4.5', Affinity::Text));
    }

    public function testNumberCastsAWholeRealOfAnIntegerColumnToInteger(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame('CAST(4 AS INTEGER)', $renderer->number(4.0, Affinity::Integer));
        self::assertSame('CAST(4.5 AS NUMERIC)', $renderer->number(4.5, Affinity::Integer));
        self::assertSame('CAST(4 AS NUMERIC)', $renderer->number(4.0, Affinity::Numeric));
        self::assertSame('4.0', $renderer->number(4.0, Affinity::Blob));
    }

    public function testCastGoesThroughTheCastRenderer(): void
    {
        self::assertSame('CAST(1 AS NUMERIC)', (new SqliteValueRenderer())->cast('1', 'NUMERIC'));
    }

    public function testIsTextTellsTextFromBytes(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertTrue($renderer->isText("line\tone\r\n"));
        self::assertTrue($renderer->isText('日本語'));
        self::assertFalse($renderer->isText("\x00"));
        self::assertFalse($renderer->isText("\x01\x02"));
        self::assertFalse($renderer->isText("\xFF"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerTexts(): iterable
    {
        $texts = ['42', '+7', '-.5', '.5', '42.', '1e5', '1E+5', '1e', '1e+', 'e5', '.', '+', '-', '', ' ', ' 42 ', "\t4.5\r",
            "\x0B1\x0C", '0x10', '1_000', '1,5', 'abc', '42abc', 'NaN', 'inf', '1e400', '9223372036854775808', '٣', '１２', '.e1',
            '5.e2', '-00.000e-0', '1.5e1.5', '--1', '+-1', '1 2', "1\n"];
        foreach ($texts as $text) {
            yield var_export($text, true) => [$text];
        }
    }

    #[DataProvider('providerTexts')]
    public function testIsNumberAgreesWithSqlite(string $text): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $statement = $pdo->prepare('SELECT CAST(? AS NUMERIC) = ?');
        $statement->bindValue(1, $text, PDO::PARAM_STR);
        $statement->bindValue(2, $text, PDO::PARAM_STR);
        $statement->execute();

        self::assertSame((int) $statement->fetchColumn() === 1, (new SqliteValueRenderer())->isNumber($text));
    }

    public function testIsWholeFollowsSqliteIntegerAffinity(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertTrue($renderer->isWhole(42.0));
        self::assertTrue($renderer->isWhole(-0.0));
        self::assertTrue($renderer->isWhole(4503599627370496.0));
        self::assertFalse($renderer->isWhole(42.5));
        self::assertFalse($renderer->isWhole(9223372036854775808.0));
        self::assertFalse($renderer->isWhole(-9223372036854775808.0));
        self::assertFalse($renderer->isWhole(INF));
    }

    public function testRealLiteralReadsBackAsTheSameValue(): void
    {
        $renderer = new SqliteValueRenderer();

        self::assertSame('0.30000000000000004', $renderer->realLiteral(0.30000000000000004));
        self::assertSame('9e999', $renderer->realLiteral(INF));
        self::assertSame('-9e999', $renderer->realLiteral(-INF));
        self::assertSame('NULL', $renderer->realLiteral(NAN));
    }

    public function testBlobLiteralWritesHex(): void
    {
        self::assertSame("X'00ff'", (new SqliteValueRenderer())->blobLiteral("\x00\xFF"));
    }
}

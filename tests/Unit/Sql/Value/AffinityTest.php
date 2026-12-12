<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Sql\Value\Affinity;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(Affinity::class)]
final class AffinityTest extends TestCase
{
    /**
     * @return iterable<string, array{string, Affinity}>
     */
    public static function providerDeclaredTypes(): iterable
    {
        yield 'INT' => ['INT', Affinity::Integer];
        yield 'BIGINT' => ['BIGINT', Affinity::Integer];
        yield 'UNSIGNED BIG INT' => ['UNSIGNED BIG INT', Affinity::Integer];
        yield 'POINT is INTEGER by rule 1' => ['POINT', Affinity::Integer];
        yield 'CHARINT is INTEGER before TEXT' => ['CHARINT', Affinity::Integer];
        yield 'VARCHAR(255)' => ['VARCHAR(255)', Affinity::Text];
        yield 'CLOB' => ['CLOB', Affinity::Text];
        yield 'text' => ['text', Affinity::Text];
        yield 'BLOB' => ['BLOB', Affinity::Blob];
        yield 'no type' => ['', Affinity::Blob];
        yield 'REAL' => ['REAL', Affinity::Real];
        yield 'DOUBLE PRECISION' => ['DOUBLE PRECISION', Affinity::Real];
        yield 'FLOAT' => ['FLOAT', Affinity::Real];
        yield 'FLOATING POINT is INTEGER by rule 1' => ['FLOATING POINT', Affinity::Integer];
        yield 'NUMERIC' => ['NUMERIC', Affinity::Numeric];
        yield 'DECIMAL(10,5)' => ['DECIMAL(10,5)', Affinity::Numeric];
        yield 'BOOLEAN' => ['BOOLEAN', Affinity::Numeric];
        yield 'DATE' => ['DATE', Affinity::Numeric];
        yield 'DATETIME' => ['DATETIME', Affinity::Numeric];
        yield 'JSON' => ['JSON', Affinity::Numeric];
        yield 'ANY' => ['ANY', Affinity::Numeric];
        yield 'STRING' => ['STRING', Affinity::Numeric];
    }

    #[DataProvider('providerDeclaredTypes')]
    public function testOfDeclaredTypeFollowsTheRulesOfSqlite(string $type, Affinity $expected): void
    {
        self::assertSame($expected, Affinity::ofDeclaredType($type));
    }

    public function testOfReadsTheDeclarationAndAStrictAnyConvertsNothing(): void
    {
        self::assertSame(Affinity::Blob, Affinity::of(null));
        self::assertSame(Affinity::Numeric, Affinity::of(new ColumnDeclaration(ColumnTypeFamily::DECIMAL, 'ANY')));
        self::assertSame(Affinity::Blob, Affinity::of(new ColumnDeclaration(ColumnTypeFamily::DECIMAL, 'any', true)));
        self::assertSame(Affinity::Integer, Affinity::of(new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true)));
        self::assertSame(Affinity::Numeric, Affinity::of(new ColumnDeclaration(ColumnTypeFamily::BOOLEAN, 'BOOLEAN')));
    }

    public function testIsNumericForTheAffinitiesThatConvertNumbers(): void
    {
        self::assertTrue(Affinity::Integer->isNumeric());
        self::assertTrue(Affinity::Numeric->isNumeric());
        self::assertTrue(Affinity::Real->isNumeric());
        self::assertFalse(Affinity::Text->isNumeric());
        self::assertFalse(Affinity::Blob->isNumeric());
    }
}

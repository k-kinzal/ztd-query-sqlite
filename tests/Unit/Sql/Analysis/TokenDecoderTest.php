<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;

#[CoversClass(TokenDecoder::class)]
final class TokenDecoderTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerNames(): iterable
    {
        yield 'bare' => ['users', 'users'];
        yield 'double quoted with a doubled quote' => ['"a""b"', 'a"b'];
        yield 'backquoted with a doubled backquote' => ['`a``b`', 'a`b'];
        yield 'single quoted with a doubled quote' => ["'a''b'", "a'b"];
        yield 'bracketed keeps what is inside as written' => ['[a]]b]', 'a]]b'];
        yield 'a single character' => ['x', 'x'];
        yield 'unbalanced quotes are left alone' => ['"ab', '"ab'];
    }

    #[DataProvider('providerNames')]
    public function testNameRemovesQuotingAsSqliteDoes(string $text, string $expected): void
    {
        self::assertSame($expected, TokenDecoder::name(new Token(0, 'ID', $text, 0)));
    }

    /**
     * @return iterable<string, array{string, string, string|int|float|null}>
     */
    public static function providerLiterals(): iterable
    {
        yield 'string' => ['STRING', "'it''s'", "it's"];
        yield 'integer' => ['INTEGER', '42', 42];
        yield 'real with digit separators' => ['FLOAT', '1_000.5', 1000.5];
        yield 'null' => ['NULL', 'NULL', null];
        yield 'other tokens are kept as written' => ['ID', 'porter', 'porter'];
    }

    #[DataProvider('providerLiterals')]
    public function testLiteralReadsTheValueOfALiteralToken(string $name, string $text, string|int|float|null $expected): void
    {
        self::assertSame($expected, TokenDecoder::literal(new Token(0, $name, $text, 0)));
    }

    /**
     * @return iterable<string, array{string, int|float}>
     */
    public static function providerIntegers(): iterable
    {
        yield 'decimal' => ['123', 123];
        yield 'digit separators' => ['1_000', 1000];
        yield 'hexadecimal' => ['0x1F', 31];
        yield 'upper-case hexadecimal prefix' => ['0XfF', 255];
        yield 'too large for an integer' => ['99999999999999999999', 1.0E20];
    }

    #[DataProvider('providerIntegers')]
    public function testIntegerReadsDecimalAndHexadecimalLiterals(string $text, int|float $expected): void
    {
        self::assertSame($expected, TokenDecoder::integer($text));
    }
}

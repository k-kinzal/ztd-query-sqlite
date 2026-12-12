<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\CheckExpressions;
use ZtdQuery\Schema\CheckConstraint;

#[CoversClass(CheckExpressions::class)]
#[UsesClass(CheckConstraint::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
final class CheckExpressionsTest extends TestCase
{
    public function testOfReadsTheChecksInDeclarationOrderNamedAsSqliteNamesThem(): void
    {
        $statement = AnalyzedSql::statement('CREATE TABLE t (a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9), b INT CONSTRAINT bb NOT NULL, CHECK ( "b" > a ), CHECK (b < 100))');

        $checks = (new CheckExpressions())->of($statement->declarations()[0], $statement);

        self::assertSame(['x', 'x', 'bb', null], array_map(static fn (CheckConstraint $check): ?string => $check->name, $checks));
        self::assertSame(['a > 0', 'a < 9', '"b" > a', 'b < 100'], array_map(static fn (CheckConstraint $check): string => $check->expression, $checks));
    }

    public function testOfKeepsTheDeclaredNamesWithoutTheStatement(): void
    {
        $statement = AnalyzedSql::statement('CREATE TABLE t (a INT CONSTRAINT x CHECK (a > 0) CHECK (a < 9))');

        $checks = (new CheckExpressions())->of($statement->declarations()[0]);

        self::assertSame(['x', null], array_map(static fn (CheckConstraint $check): ?string => $check->name, $checks));
    }

    public function testNamesForgetsANameWhereAColumnBeginsAndAtACommaBetweenTableConstraints(): void
    {
        $statement = AnalyzedSql::statement('CREATE TABLE t (a INT CONSTRAINT x CHECK (a > 0), b INT CHECK (b > 0), CONSTRAINT y UNIQUE (a) CHECK (b > 1), CHECK (b < 100))');

        self::assertSame(['x', null, 'y', null], (new CheckExpressions())->names($statement->tree()));
    }

    public function testLabelIsTheNameOrTheDequotedCondition(): void
    {
        self::assertSame('x', CheckExpressions::label(new CheckConstraint('x', 'a > 0')));
        self::assertSame('a > 0', CheckExpressions::label(new CheckConstraint(null, 'a > 0')));
        self::assertSame('b', CheckExpressions::label(new CheckConstraint(null, '"b" > a')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providerDequoted(): iterable
    {
        yield 'bare text' => ['a > 0', 'a > 0'];
        yield 'double quotes up to the closing one' => ['"b" < 100', 'b'];
        yield 'doubled quote' => ['"a""b" > 0', 'a"b'];
        yield 'brackets' => ['[a b] > 0', 'a b'];
        yield 'backticks' => ['`a` > 0', 'a'];
        yield 'single quotes' => ["'x' = q", 'x'];
        yield 'empty' => ['', ''];
    }

    #[DataProvider('providerDequoted')]
    public function testDequotedDequotesAsSqliteDequotesAName(string $text, string $expected): void
    {
        self::assertSame($expected, CheckExpressions::dequoted($text));
    }

    public function testReferencesAnswersWhetherAConditionNamesAColumn(): void
    {
        $expressions = new CheckExpressions();

        self::assertTrue($expressions->references('"B" > a', 'b'));
        self::assertTrue($expressions->references('t.b > 0', 'b'));
        self::assertFalse($expressions->references('lower(x) = \'b\'', 'b'));
        self::assertFalse($expressions->references('b(1) > 0', 'b'));
    }

    public function testRenamedRewritesTheNamesOfAColumnAsSqliteDoes(): void
    {
        $expressions = new CheckExpressions();

        self::assertSame('c > a AND "c" < 100', $expressions->renamed('b > a AND "b" < 100', 'b', 'c'));
        self::assertSame('"a b" > 0', $expressions->renamed('a > 0', 'a', 'a b'));
        self::assertSame('x > 0', $expressions->renamed('x > 0', 'a', 'c'));
    }

    public function testQuotedQuotesANameWithDoubleQuotes(): void
    {
        self::assertSame('"a""b"', CheckExpressions::quoted('a"b'));
    }

    public function testColumnTokensAnswersTheNamesOfAColumnWithOffsetsIntoTheCondition(): void
    {
        $tokens = (new CheckExpressions())->columnTokens('b > [b]', 'b');

        self::assertSame([0, 4], array_map(static fn ($token): int => $token->offset, $tokens));
        self::assertSame(['b', '[b]'], array_map(static fn ($token): string => $token->text, $tokens));
    }

    public function testColumnTokensIsEmptyForAConditionItCannotRead(): void
    {
        self::assertSame([], (new CheckExpressions())->columnTokens('b >', 'b'));
    }
}

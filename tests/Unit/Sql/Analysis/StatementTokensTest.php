<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Span;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;

#[CoversClass(StatementTokens::class)]
#[UsesClass(Semantics::class)]
final class StatementTokensTest extends TestCase
{
    public function testWithinReturnsTheTokensInsideASpan(): void
    {
        $tokens = new StatementTokens((new Semantics())->inspect('SELECT a, b FROM t'));

        self::assertSame(['a', ',', 'b'], array_map(static fn (Token $token): string => $token->text, $tokens->within(new Span(7, 11))));
        self::assertSame([], $tokens->within(new Span(9, 10)));
    }

    public function testParenthesizedWidensASpanOverTheParenthesesAroundIt(): void
    {
        $sql = 'CREATE TABLE t (a INTEGER DEFAULT (1 + 2), b DEFAULT 3)';
        $tokens = new StatementTokens((new Semantics())->inspect($sql));

        self::assertSame('(1 + 2)', $tokens->parenthesized(new Span(35, 40))->slice($sql));
        self::assertSame('3', $tokens->parenthesized(new Span(53, 54))->slice($sql));
    }

    public function testNodesReturnsTheNodesOfASymbolThatCoverText(): void
    {
        $tokens = new StatementTokens((new Semantics())->inspect('CREATE TABLE t (a INTEGER, b)'));

        self::assertCount(2, $tokens->nodes('columnname'));
        self::assertSame([], $tokens->nodes('no_such_symbol'));
    }

    public function testSpanReturnsTheSpanOfANodeOrAToken(): void
    {
        $sql = 'CREATE TABLE t (a INTEGER, b)';
        $tokens = new StatementTokens((new Semantics())->inspect($sql));

        self::assertSame('a INTEGER', StatementTokens::span($tokens->nodes('columnname')[0])->slice($sql));
        self::assertSame('t', StatementTokens::span(new Token(0, 'ID', 't', 13))->slice($sql));
    }
}

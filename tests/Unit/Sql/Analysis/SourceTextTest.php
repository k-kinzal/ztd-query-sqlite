<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Span;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;

#[CoversClass(SourceText::class)]
#[UsesClass(Semantics::class)]
final class SourceTextTest extends TestCase
{
    public function testOfNumbersPositionalParameters(): void
    {
        $sql = 'SELECT ?, ?5, ? FROM t';
        $text = SourceText::of((new Semantics())->inspect($sql));

        self::assertSame('SELECT ?1, ?5, ?6 FROM t', $text->slice(new Span(0, strlen($sql))));
    }

    public function testOfLeavesNamedParametersAlone(): void
    {
        $sql = 'SELECT :a, ? FROM t';

        self::assertSame($sql, SourceText::of((new Semantics())->inspect($sql))->slice(new Span(0, strlen($sql))));
    }

    public function testWithEditsReplacesTheEditsInsideAnEditedSpan(): void
    {
        $sql = 'SELECT ? FROM t';
        $text = SourceText::of((new Semantics())->inspect($sql));
        $inner = $text->slice(new Span(7, 8));
        $edited = $text->withEdits([[new Span(7, 8), '(' . $inner . ')'], [new Span(14, 15), '"shadow"']]);

        self::assertSame('SELECT (?1) FROM "shadow"', $edited->slice(new Span(0, strlen($sql))));
        self::assertSame('SELECT ?1 FROM t', $text->slice(new Span(0, strlen($sql))));
    }

    public function testSliceAppliesOnlyTheEditsInsideTheSpan(): void
    {
        $sql = 'SELECT ?, ? FROM t';
        $text = SourceText::of((new Semantics())->inspect($sql));

        self::assertSame('?2 FROM t', $text->slice(new Span(10, strlen($sql))));
    }
}

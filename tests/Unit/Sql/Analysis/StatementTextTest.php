<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Semantics;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText;

#[CoversClass(StatementText::class)]
#[UsesClass(Semantics::class)]
final class StatementTextTest extends TestCase
{
    public function testBodyLeavesOutLeadingCommentsAndTheTerminator(): void
    {
        $sql = "-- note\n  SELECT 1 ; ";
        $body = (new StatementText((new Semantics())->inspect($sql)))->body();

        self::assertNotNull($body);
        self::assertSame('SELECT 1', $body->slice($sql));
    }

    public function testBodyIsNullForAStatementOfTerminatorsAlone(): void
    {
        self::assertNull((new StatementText((new Semantics())->inspect(';')))->body());
    }

    public function testWithoutTerminatorReturnsTheStatementText(): void
    {
        self::assertSame("SELECT ';' AS x", (new StatementText((new Semantics())->inspect("SELECT ';' AS x;")))->withoutTerminator());
        self::assertSame('', (new StatementText((new Semantics())->inspect(';')))->withoutTerminator());
    }
}

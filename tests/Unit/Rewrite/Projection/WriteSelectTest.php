<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;

#[CoversClass(WriteSelect::class)]
final class WriteSelectTest extends TestCase
{
    public function testSelectAndCtesAreKeptAsGiven(): void
    {
        $select = new WriteSelect('SELECT 1', ['"source" AS (SELECT 2)']);

        self::assertSame('SELECT 1', $select->select);
        self::assertSame(['"source" AS (SELECT 2)'], $select->ctes);
        self::assertSame([], (new WriteSelect('SELECT 1'))->ctes);
    }
}

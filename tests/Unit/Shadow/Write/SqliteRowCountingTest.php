<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting;

#[CoversClass(SqliteRowCounting::class)]
final class SqliteRowCountingTest extends TestCase
{
    public function testInsertedCountsTheRowOnce(): void
    {
        self::assertSame(1, (new SqliteRowCounting())->inserted(['id' => 1]));
    }

    public function testReplacedCountsTheRowItWritesAndNoneOfTheRowsItDeletes(): void
    {
        $counting = new SqliteRowCounting();

        self::assertSame([1, 1, 1], [
            $counting->replaced(['id' => 3], [['id' => 1]]),
            $counting->replaced(['id' => 1], [['id' => 1]]),
            $counting->replaced(['id' => 1, 'u' => 2], [['id' => 1, 'u' => 1], ['id' => 2, 'u' => 2]]),
        ]);
    }

    public function testUpdatedCountsTheRowOnceChangedOrNot(): void
    {
        $counting = new SqliteRowCounting();

        self::assertSame([1, 1], [$counting->updated(['id' => 1, 'v' => 'a'], ['id' => 1, 'v' => 'a']), $counting->updated(['id' => 1, 'v' => 'a'], ['id' => 1, 'v' => 'b'])]);
    }
}

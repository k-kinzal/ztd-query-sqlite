<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;

#[CoversClass(ShadowRelations::class)]
final class ShadowRelationsTest extends TestCase
{
    public function testHasComparesNamesAsSqliteDoes(): void
    {
        $relations = new ShadowRelations(['Users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]);

        self::assertTrue($relations->has('USERS'));
        self::assertFalse($relations->has('orders'));
    }

    public function testNameReturnsTheNameTheSessionHolds(): void
    {
        $relations = new ShadowRelations(['Users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]);

        self::assertSame('Users', $relations->name('users'));
        self::assertNull($relations->name('orders'));
    }

    public function testGetReturnsWhatTheShadowHolds(): void
    {
        $view = ['viewSql' => 'SELECT 1'];
        $relations = new ShadowRelations(['v' => $view]);

        self::assertSame($view, $relations->get('V'));
        self::assertNull($relations->get('w'));
    }

    public function testColumnsReturnsTheColumnsOfATableOnly(): void
    {
        $relations = new ShadowRelations([
            'users' => ['rows' => [], 'columns' => [2 => 'id', 5 => 'name'], 'columnTypes' => []],
            'v' => ['viewSql' => 'SELECT 1'],
        ]);

        self::assertSame(['id', 'name'], $relations->columns('users'));
        self::assertNull($relations->columns('v'));
        self::assertNull($relations->columns('missing'));
    }

    public function testRowColumnsCollectsColumnsInTheOrderTheyFirstAppear(): void
    {
        self::assertSame(['id', 'name', 'note'], ShadowRelations::rowColumns([['id' => 1, 'name' => 'a'], ['note' => null, 'id' => 2]]));
        self::assertSame([], ShadowRelations::rowColumns([]));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\ConflictTargetKeys;

#[CoversClass(ConflictTargetKeys::class)]
final class ConflictTargetKeysTest extends TestCase
{
    public function testOfWithoutATargetIsEveryDeclaredKey(): void
    {
        $declared = ['PRIMARY' => ['id'], 'code_UNIQUE' => ['code']];

        self::assertSame($declared, (new ConflictTargetKeys())->of($declared, []));
    }

    public function testOfIsTheKeyOverExactlyTheColumnsTheTargetNames(): void
    {
        $declared = ['PRIMARY' => ['id'], 'unique_0' => ['a', 'b'], 'unique_1' => ['a']];

        self::assertSame(['unique_0' => ['a', 'b']], (new ConflictTargetKeys())->of($declared, ['B', 'a']));
    }

    public function testOfTakesATargetNoDeclaredKeyMatchesAsTheKey(): void
    {
        self::assertSame(['conflict_target' => ['email']], (new ConflictTargetKeys())->of(['PRIMARY' => ['id']], ['email']));
    }

    public function testNormalizedComparesNamesInAnyOrderAndCase(): void
    {
        self::assertSame(['a', 'b'], ConflictTargetKeys::normalized([3 => 'B', 1 => 'a']));
    }
}

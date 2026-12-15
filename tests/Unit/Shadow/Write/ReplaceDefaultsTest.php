<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Shadow\Write\ReplaceDefaults;
use ZtdQuery\Schema\TableDefinition;

#[CoversClass(ReplaceDefaults::class)]
#[UsesClass(TableDefinition::class)]
final class ReplaceDefaultsTest extends TestCase
{
    public function testColumnsAreTheNotNullColumnsWithADefaultOfAWriteThatReplaces(): void
    {
        $definition = new TableDefinition(['id', 'n', 'd', 'k'], [], ['id'], ['n', 'd'], [], columnDefaults: ['d' => '7', 'k' => '1']);

        self::assertSame(['d'], (new ReplaceDefaults())->columns($definition, true));
    }

    public function testColumnsAreNoneForAWriteThatDoesNotReplaceOrATableTheSessionDoesNotKnow(): void
    {
        $definition = new TableDefinition(['d'], [], [], ['d'], [], columnDefaults: ['d' => '7']);

        self::assertSame([[], []], [(new ReplaceDefaults())->columns($definition, false), (new ReplaceDefaults())->columns(null, true)]);
    }
}

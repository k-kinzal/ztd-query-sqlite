<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteNotNullRequirement;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Write\ProposedRow;

#[CoversClass(SqliteNotNullRequirement::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(NotNullViolationException::class)]
final class SqliteNotNullRequirementTest extends TestCase
{
    public function testRefusalRefusesANullWhereverItComesFrom(): void
    {
        $requirement = new SqliteNotNullRequirement(new TableDefinition(['id', 'n'], [], ['id'], ['n'], []), 't', 'SQL');

        self::assertSame(
            ['n', 'n'],
            [$requirement->refusal(new ProposedRow(['id' => 1, 'n' => null]))?->getColumnName(), $requirement->refusal(ProposedRow::omitting(['id' => 1, 'n' => null], ['n']))?->getColumnName()],
        );
    }

    public function testRefusalTakesTheNotNullColumnsInTheOrderTheTableDeclaresThem(): void
    {
        $requirement = new SqliteNotNullRequirement(new TableDefinition(['a', 'b'], [], [], ['b', 'a'], []), 't', 'SQL');

        self::assertSame('b', $requirement->refusal(new ProposedRow(['a' => null, 'b' => null]))?->getColumnName());
    }

    public function testRefusalIsNullForARowWithoutANullInANotNullColumn(): void
    {
        $requirement = new SqliteNotNullRequirement(new TableDefinition(['a', 'b'], [], [], ['a'], []), 't', 'SQL');

        self::assertSame([null, null], [$requirement->refusal(new ProposedRow(['a' => 1, 'b' => null])), $requirement->refusal(new ProposedRow(['b' => 1]))]);
    }
}

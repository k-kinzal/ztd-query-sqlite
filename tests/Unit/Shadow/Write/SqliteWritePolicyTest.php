<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteNotNullRequirement;
use ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting;
use ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteWritePolicy;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Shadow\Write\ProposedRow;

#[CoversClass(SqliteWritePolicy::class)]
#[UsesClass(SqliteNotNullRequirement::class)]
#[UsesClass(SqliteRowCounting::class)]
#[UsesClass(TableDefinition::class)]
#[UsesClass(ProposedRow::class)]
#[UsesClass(NotNullViolationException::class)]
final class SqliteWritePolicyTest extends TestCase
{
    public function testOfRefusesANullInANotNullColumnAndCountsAsSqliteDoes(): void
    {
        $policy = SqliteWritePolicy::of('t', new TableDefinition(['id', 'n'], [], ['id'], ['n'], []), 'SQL');
        self::assertNotNull($policy);

        self::assertInstanceOf(NotNullViolationException::class, $policy->refusal(new ProposedRow(['id' => 1, 'n' => null])));
        self::assertInstanceOf(SqliteRowCounting::class, $policy->counting());
    }

    public function testOfIsNullForATableTheSessionDoesNotKnow(): void
    {
        self::assertNull(SqliteWritePolicy::of('t', null, 'SQL'));
    }

    public function testRefusalIsNullWhenEveryRequirementIsKept(): void
    {
        $policy = new SqliteWritePolicy([new SqliteNotNullRequirement(new TableDefinition(['id', 'n'], [], ['id'], ['n'], []), 't', 'SQL')], new SqliteRowCounting());

        self::assertNull($policy->refusal(new ProposedRow(['id' => 1, 'n' => 'a'])));
    }

    public function testCountingIsTheCountingItComposes(): void
    {
        $counting = new SqliteRowCounting();

        self::assertSame($counting, (new SqliteWritePolicy([], $counting))->counting());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table\Alter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\DropColumnResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(DropColumnResolver::class)]
#[UsesClass(AlterTableMutation::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AlteredTableProjection::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\ColumnDefinitionEditor::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\CheckExpressions::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Exception\InvalidStatementException::class)]
final class DropColumnResolverTest extends TestCase
{
    public function testResolveAlterDropColumnProjectsRemainingRows(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $mutation = (new DropColumnResolver($registry))->resolveAlterDropColumn('ALTER TABLE users DROP COLUMN NAME', 'users', 'NAME');
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertSame('SELECT "id" FROM "users"', $mutation->resultSelect());
        $mutation->apply($store, [['id' => 1]]);
        self::assertSame(['id'], $registry->get('users')?->columns);
        self::assertSame([['id' => 1]], $store->get('users'));
    }

    public function testResolveAlterDropColumnRejectsMissingColumn(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $this->expectException(\ZtdQuery\Exception\ColumnNotFoundException::class);
        (new DropColumnResolver($registry))->resolveAlterDropColumn('ALTER TABLE users DROP COLUMN missing', 'users', 'missing');
    }

    public function testDefinitionWithoutColumnRemovesAllDependentMetadata(): void
    {
        $definition = new TableDefinition(
            ['id', 'parent'],
            ['id' => 'INTEGER', 'parent' => 'INTEGER'],
            ['id'],
            ['parent'],
            ['parent_key' => ['parent'], 'composite' => ['id', 'parent']],
            ['parent' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INTEGER')],
            ['parent' => '0'],
            ['parent' => \ZtdQuery\Schema\Key\IdentityGenerationStrategy::MaxValue],
            ['parent' => '(id * 2)'],
            ['fk' => new ForeignKeyDefinition(['parent'], 'other', ['id'])],
        );
        $result = (new DropColumnResolver(new TableDefinitionRegistry()))->definitionWithoutColumn($definition, 'parent');
        self::assertSame(['id'], $result->columns);
        self::assertSame(['id' => 'INTEGER'], $result->columnTypes);
        self::assertSame(['id'], $result->primaryKeys);
        self::assertSame([], $result->notNullColumns);
        self::assertSame(['composite' => ['id']], $result->uniqueConstraints);
        self::assertSame([], $result->typedColumns);
        self::assertSame([], $result->columnDefaults);
        self::assertSame([], $result->identityStrategies);
        self::assertSame([], $result->generatedExpressions);
        self::assertSame([], $result->foreignKeys);
    }

    public function testResolveAlterDropColumnRefusesAColumnACheckReads(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['a', 'b'], [], [], [], [], checkConstraints: [new \ZtdQuery\Schema\CheckConstraint(null, '"A" > b')]));
        $this->expectException(\ZtdQuery\Exception\InvalidStatementException::class);
        $this->expectExceptionMessage('error in table t after drop column: no such column: a');
        (new DropColumnResolver($registry))->resolveAlterDropColumn('ALTER TABLE t DROP COLUMN a', 't', 'a');
    }

    public function testResolveAlterDropColumnKeepsTheChecksOfTheTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $check = new \ZtdQuery\Schema\CheckConstraint('positive', 'b > 0');
        $registry->register('t', new TableDefinition(['a', 'b'], [], [], [], [], checkConstraints: [$check]));
        (new DropColumnResolver($registry))->resolveAlterDropColumn('ALTER TABLE t DROP COLUMN a', 't', 'a')->apply(new ShadowStore(), []);
        self::assertSame([$check], $registry->get('t')?->checkConstraints);
    }
}

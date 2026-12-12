<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(AlterTableMutation::class)]
final class AlterTableMutationTest extends TestCase
{
    public function testTableNameResultSelectApplyReplacesDefinitionAndRowsAtSameName(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('people', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $definition = new TableDefinition(
            ['id', 'age'],
            ['id' => 'INTEGER', 'age' => 'INTEGER'],
            ['id'],
            [],
            [],
        );
        $store = new ShadowStore();
        $store->set('people', [['id' => 1]]);
        $mutation = new AlterTableMutation(
            'ALTER TABLE people ADD COLUMN age INTEGER',
            'people',
            'people',
            $definition,
            $registry,
            'SELECT "id", NULL AS "age" FROM "people"',
        );

        $mutation->apply($store, [['id' => 1, 'age' => null]]);

        self::assertSame($definition, $registry->get('people'));
        self::assertFalse($registry->isRemoved('people'));
        self::assertSame([['id' => 1, 'age' => null]], $store->get('people'));
        self::assertSame('people', $mutation->tableName());
        self::assertSame('SELECT "id", NULL AS "age" FROM "people"', $mutation->resultSelect());
    }

    public function testApplyRenameMovesRowsAndRetainsSourceTombstone(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []);
        $registry->register('source', $definition);
        $store = new ShadowStore();
        $store->set('source', [['id' => 1]]);
        $mutation = new AlterTableMutation(
            'ALTER TABLE source RENAME TO target',
            'source',
            'target',
            $definition,
            $registry,
            'SELECT "id" FROM "source"',
        );

        $mutation->apply($store, [['id' => 1]]);

        self::assertTrue($registry->isRemoved('source'));
        self::assertSame($definition, $registry->get('target'));
        self::assertSame([], $store->get('source'));
        self::assertSame([['id' => 1]], $store->get('target'));
    }

    public function testApplyRenameRejectsAnActiveTarget(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []);
        $registry->register('source', $definition);
        $registry->register('target', $definition);
        $mutation = new AlterTableMutation(
            'ALTER TABLE source RENAME TO target',
            'source',
            'target',
            $definition,
            $registry,
            'SELECT "id" FROM "source"',
        );

        $this->expectException(TableAlreadyExistsException::class);
        $mutation->apply(new ShadowStore(), []);
    }

    public function testResultSelectRetainsProjectionWithoutChangingSchema(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], [], [], [], []);
        $mutation = new AlterTableMutation('ALTER TABLE users RENAME TO people', 'users', 'people', $definition, $registry, 'SELECT "id" FROM "users"');
        self::assertSame('SELECT "id" FROM "users"', $mutation->resultSelect());
        self::assertFalse($registry->has('people'));
    }


    public function testApplyRefusesAChangeSqliteMakesOnlyToAnEmptyTableWhenTheTableHoldsARow(): void
    {
        $registry = new TableDefinitionRegistry();
        $before = new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []);
        $registry->register('people', $before);
        $store = new ShadowStore();
        $store->set('people', [['id' => 1]]);
        $mutation = new AlterTableMutation(
            'ALTER TABLE people ADD COLUMN age INTEGER NOT NULL',
            'people',
            'people',
            new TableDefinition(['id', 'age'], ['id' => 'INTEGER', 'age' => 'INTEGER'], ['id'], ['age'], []),
            $registry,
            'SELECT "id", NULL AS "age" FROM "people"',
            'Cannot add a NOT NULL column with default value NULL',
        );

        try {
            $mutation->apply($store, [['id' => 1, 'age' => null]]);
            self::fail('The change was accepted on a table that holds a row');
        } catch (InvalidStatementException $refusal) {
            self::assertSame('ZTD Invalid Statement: Cannot add a NOT NULL column with default value NULL', $refusal->getMessage());
        }

        self::assertSame($before, $registry->get('people'));
        self::assertSame([['id' => 1]], $store->get('people'));
    }

    public function testApplyMakesAChangeSqliteMakesOnlyToAnEmptyTableWhenTheTableHoldsNoRow(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('people', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $definition = new TableDefinition(['id', 'age'], ['id' => 'INTEGER', 'age' => 'INTEGER'], ['id'], ['age'], []);
        $store = new ShadowStore();
        $mutation = new AlterTableMutation(
            'ALTER TABLE people ADD COLUMN age INTEGER NOT NULL',
            'people',
            'people',
            $definition,
            $registry,
            'SELECT "id", NULL AS "age" FROM "people"',
            'Cannot add a NOT NULL column with default value NULL',
        );

        $mutation->apply($store, []);

        self::assertSame($definition, $registry->get('people'));
    }
}

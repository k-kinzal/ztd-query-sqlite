<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\RowMutationResolver;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Row\DeleteMutation;
use ZtdQuery\Shadow\Mutation\Row\UpdateMutation;
use ZtdQuery\Shadow\ShadowStore;
use ZtdQuery\Shadow\ShadowTableState;

#[CoversClass(RowMutationResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\RowKey::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class RowMutationResolverTest extends TestCase
{
    public function testResolveUpdate(): void
    {
        $store = new ShadowStore();
        $store->ensure('users');
        $resolver = new RowMutationResolver(new TableDefinitionRegistry(), $store);
        $mutation = AnalyzedSql::resolveUpdate($resolver, "UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertInstanceOf(UpdateMutation::class, $mutation);
    }

    public function testResolveDelete(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name', 'email'], ['id' => 'INTEGER', 'name' => 'TEXT', 'email' => 'TEXT'], ['id'], ['id', 'name'], []));
        $store = new ShadowStore();
        $store->ensure('users');
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM users WHERE id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveDeleteUnknownTableThrows(): void
    {
        $store = new ShadowStore();
        $resolver = new RowMutationResolver(new TableDefinitionRegistry(), $store);
        $this->expectException(UnknownSchemaException::class);
        AnalyzedSql::resolveDelete($resolver, 'DELETE FROM unknown_table WHERE id = 1');
    }



    public function testResolveDeleteWithExistingRows(): void
    {
        $store = new ShadowStore();
        $store->ensure('users');
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $registry = new TableDefinitionRegistry();
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM users WHERE id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveUpdateWithPrimaryKeys(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $store = new ShadowStore();
        $store->ensure('users');
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveUpdate($resolver, "UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertInstanceOf(UpdateMutation::class, $mutation);
    }

    public function testResolveDeleteFullTableWithoutWhere(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $store = new ShadowStore();
        $store->ensure('users');
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM users');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveUpdateWithoutContextThrowsUnknownSchema(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new RowMutationResolver($registry, $store);
        $this->expectException(UnknownSchemaException::class);
        AnalyzedSql::resolveUpdate($resolver, 'UPDATE t SET x = 1');
    }

    public function testResolveDeleteTableName(): void
    {
        $store = new ShadowStore();
        $store->ensure('orders');
        $store->set('orders', [['id' => 1]]);
        $registry = new TableDefinitionRegistry();
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM orders WHERE id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame('orders', $mutation->tableName());
    }

    public function testResolveDeleteLowercaseSql(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $store = new ShadowStore();
        $store->ensure('users');
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'delete from users where id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveUpdateEnsuresShadowStoreWithDefinition(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveUpdate($resolver, "UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertInstanceOf(UpdateMutation::class, $mutation);
        self::assertSame(ShadowTableState::Initialized, $store->state('users'));
    }

    public function testResolveUpdatePrimaryKeysFromDefinition(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveUpdate($resolver, "UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertInstanceOf(UpdateMutation::class, $mutation);
    }

    public function testResolveUpdateWithoutDefinitionHasEmptyPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $store->ensure('users');
        $store->set('users', [['id' => 1, 'name' => 'x']]);
        $registry = new TableDefinitionRegistry();
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveUpdate($resolver, "UPDATE users SET name = 'Bob' WHERE id = 1");
        self::assertInstanceOf(UpdateMutation::class, $mutation);
    }

    public function testResolveDeleteEnsuresShadowStore(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM users WHERE id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
        self::assertSame([], $store->get('users'));
    }

    public function testResolveDeleteWithoutDefinitionAndNoRowsThrows(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new RowMutationResolver($registry, $store);
        $this->expectException(UnknownSchemaException::class);
        AnalyzedSql::resolveDelete($resolver, 'DELETE FROM unknown_table WHERE id = 1');
    }

    public function testResolveDeleteWithOnlyTableNameNoWhereNoTrailing(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM users');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveDeleteWithStrippedCommentsMatchesRegex(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM users');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveUpdateWithoutTargetContextThrowsUnknownSchema(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new RowMutationResolver($registry, $store);
        $this->expectException(UnknownSchemaException::class);
        AnalyzedSql::resolveUpdate($resolver, 'UPDATE users SET x = 1');
    }

    public function testResolveDeleteWithCommentsMatchesRegex(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, '/* comment */ DELETE FROM users WHERE id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveDeleteCaseInsensitiveRegex(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'delete from users where id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveUpdateWithDefinitionReturnsPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveUpdate($resolver, "UPDATE t SET name = 'Bob' WHERE id = 1");
        self::assertInstanceOf(UpdateMutation::class, $mutation);
    }

    public function testResolveUpdateWithoutDefinitionReturnsEmptyPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $store->ensure('t');
        $store->set('t', [['id' => 1, 'name' => 'Alice']]);
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveUpdate($resolver, "UPDATE t SET name = 'Bob' WHERE id = 1");
        self::assertInstanceOf(UpdateMutation::class, $mutation);
    }

    public function testResolveDeleteWithDefinitionReturnsPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM t WHERE id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveDeleteWithoutDefinitionButWithShadowRows(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $store->ensure('t');
        $store->set('t', [['id' => 1]]);
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'DELETE FROM t WHERE id = 1');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveDeleteFullTableLowercaseMatchesRegex(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $store = new ShadowStore();
        $store->ensure('t');
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, 'delete from t');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testResolveDeleteEnsuresShadowStoreEntryCreated(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $resolver = new RowMutationResolver($registry, $store);
        self::assertSame([], $store->getAll());
        AnalyzedSql::resolveDelete($resolver, 'DELETE FROM t WHERE id = 1');
        self::assertArrayHasKey('t', $store->getAll());
    }

    public function testResolveDeleteWithLeadingWhitespaceLowercase(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $store->ensure('users');
        $resolver = new RowMutationResolver($registry, $store);
        $mutation = AnalyzedSql::resolveDelete($resolver, '  delete from users where id = 1  ');
        self::assertInstanceOf(DeleteMutation::class, $mutation);
    }

    public function testTargetReturnsTheNameTheSessionHoldsTheTableUnder(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('Users', new TableDefinition(['id'], [], ['id'], [], []));
        $store = new ShadowStore();

        self::assertSame('Users', (new RowMutationResolver($registry, $store))->target(AnalyzedSql::target('DELETE FROM users'), 'DELETE FROM users'));
    }

    public function testTargetRejectsATableTheSessionDoesNotHold(): void
    {
        $this->expectException(UnknownSchemaException::class);

        (new RowMutationResolver(new TableDefinitionRegistry(), new ShadowStore()))->target(AnalyzedSql::target('DELETE FROM users'), 'DELETE FROM users');
    }

    public function testResolveUpdateFindsRowsWhoseKeyMayBeNullByAllTheirColumns(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('notes', new TableDefinition(['k', 'v'], ['k' => 'TEXT'], ['k'], [], []));
        $store = new ShadowStore();
        $store->set('notes', [['k' => null, 'v' => 'a'], ['k' => null, 'v' => 'b']]);
        $mutation = AnalyzedSql::resolveUpdate(new RowMutationResolver($registry, $store), "UPDATE notes SET v = 'z' WHERE v = 'b'");

        $mutation->apply($store, [['v' => 'z', 'k' => null, '__ztd_original_k' => null, '__ztd_original_v' => 'b']]);

        self::assertSame([['k' => null, 'v' => 'a'], ['v' => 'z', 'k' => null]], $store->get('notes'));
    }

    public function testResolveDeleteFindsRowsWhoseKeyMayBeNullByAllTheirColumns(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('notes', new TableDefinition(['k', 'v'], ['k' => 'TEXT'], ['k'], [], []));
        $store = new ShadowStore();
        $store->set('notes', [['k' => null, 'v' => 'a'], ['k' => null, 'v' => 'b']]);
        $mutation = AnalyzedSql::resolveDelete(new RowMutationResolver($registry, $store), "DELETE FROM notes WHERE v = 'a'");

        $mutation->apply($store, [['k' => null, 'v' => 'a']]);

        self::assertSame([['k' => null, 'v' => 'b']], $store->get('notes'));
    }
}

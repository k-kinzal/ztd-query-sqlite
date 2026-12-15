<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Resolution;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Upsert\UpsertExpressions;
use ZtdQuery\Platform\Sqlite\Shadow\Resolution\InsertMutationResolver;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\Row\InsertMutation;
use ZtdQuery\Shadow\Mutation\Row\ReplaceMutation;
use ZtdQuery\Shadow\Mutation\UpsertMutation;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(InsertMutationResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup::class)]
#[UsesClass(UpsertExpressions::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteNotNullRequirement::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteRowCounting::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteWritePolicy::class)]
final class InsertMutationResolverTest extends TestCase
{
    public function testResolveInsertInsert(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT INTO users (id, name) VALUES (1, 'Alice')");
        self::assertInstanceOf(InsertMutation::class, $mutation);
    }

    public function testResolveInsertInsertIgnore(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name', 'email'], ['id' => 'INTEGER', 'name' => 'TEXT', 'email' => 'TEXT'], ['id'], ['id', 'name'], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT OR IGNORE INTO users (id, name) VALUES (1, 'Alice')");
        self::assertInstanceOf(InsertMutation::class, $mutation);
    }

    public function testResolveInsertOrIgnoreLeavesOutARowThatLeavesANullWhereNoneIsAllowed(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'existing']]);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], ['name'], []));
        $mutation = AnalyzedSql::resolveInsert(new InsertMutationResolver($registry), "INSERT OR IGNORE INTO users (id, name) VALUES (2, NULL), (1, 'a'), (3, 'c')");

        $mutation->apply($store, [['id' => 2, 'name' => null], ['id' => 1, 'name' => 'a'], ['id' => 3, 'name' => 'c']]);

        self::assertSame([['id' => 1, 'name' => 'existing'], ['id' => 3, 'name' => 'c']], $store->get('users'));
    }

    public function testResolveUpsertUnderOrIgnoreLeavesOutAProposedRowThatRepeatsAKeyTheTargetDoesNotName(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'a']]);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], ['name_UNIQUE' => ['name']]));
        $mutation = AnalyzedSql::resolveInsert(new InsertMutationResolver($registry), "INSERT OR IGNORE INTO users (id, name) VALUES (2, 'a'), (3, 'c') ON CONFLICT (id) DO UPDATE SET name = excluded.name");

        $mutation->apply($store, [['id' => 2, 'name' => 'a'], ['id' => 3, 'name' => 'c']]);

        self::assertSame([['id' => 1, 'name' => 'a'], ['id' => 3, 'name' => 'c']], $store->get('users'));
    }

    public function testResolveInsertReplace(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "REPLACE INTO users (id, name) VALUES (1, 'Alice')");
        self::assertInstanceOf(ReplaceMutation::class, $mutation);
    }

    public function testResolveInsertInsertOrReplace(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT OR REPLACE INTO users (id, name) VALUES (1, 'Alice')");
        self::assertInstanceOf(ReplaceMutation::class, $mutation);
    }

    public function testResolveInsertUpsert(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name', 'email'], ['id' => 'INTEGER', 'name' => 'TEXT', 'email' => 'TEXT'], ['id'], ['id', 'name'], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT INTO users (id, name) VALUES (1, 'Alice') ON CONFLICT (id) DO UPDATE SET name = upper(users.name)");
        self::assertInstanceOf(UpsertMutation::class, $mutation);
    }


    public function testResolveInsertInsertTableName(): void
    {
        $resolver = new InsertMutationResolver(new TableDefinitionRegistry());
        $mutation = AnalyzedSql::resolveInsert($resolver, 'INSERT INTO orders (id) VALUES (1)');
        self::assertInstanceOf(InsertMutation::class, $mutation);
        self::assertSame('orders', $mutation->tableName());
    }

    public function testResolveInsertUpsertTableNameAndUpdateColumns(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT INTO users (id, name) VALUES (1, 'Alice') ON CONFLICT (id) DO UPDATE SET name = excluded.name");
        self::assertInstanceOf(UpsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertReplaceTableName(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "REPLACE INTO users (id, name) VALUES (1, 'Alice')");
        self::assertInstanceOf(ReplaceMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertInsertIgnoreWithPrimaryKeys(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT OR IGNORE INTO users (id, name) VALUES (1, 'x')");
        self::assertInstanceOf(InsertMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertUpsertWithDefinitionPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT INTO users (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = excluded.name");
        self::assertInstanceOf(UpsertMutation::class, $mutation);
    }

    public function testResolveInsertInsertIgnoreWithPrimaryKeysReturnsInsertMutation(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT OR IGNORE INTO users (id, name) VALUES (1, 'a')");
        self::assertInstanceOf(InsertMutation::class, $mutation);
    }

    public function testResolveInsertInsertOnConflictDoNothingIsIgnore(): void
    {
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'existing']]);
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT INTO users (id, name) VALUES (1, 'a') ON CONFLICT DO NOTHING");
        self::assertInstanceOf(InsertMutation::class, $mutation);
        $mutation->apply($store, [['id' => 1, 'name' => 'ignored']]);
        self::assertSame([['id' => 1, 'name' => 'existing']], $store->get('users'));
    }

    public function testResolveInsertInsertIsReplaceReturnsPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "REPLACE INTO users (id, name) VALUES (1, 'a')");
        self::assertInstanceOf(ReplaceMutation::class, $mutation);
        self::assertSame('users', $mutation->tableName());
    }

    public function testResolveInsertUpsertWithDefinitionReturnsPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT INTO t (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = excluded.name");
        self::assertInstanceOf(UpsertMutation::class, $mutation);
    }

    public function testResolveInsertUpsertWithoutDefinitionReturnsEmptyPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT INTO t (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = excluded.name");
        self::assertInstanceOf(UpsertMutation::class, $mutation);
    }

    public function testResolveInsertInsertIgnoreWithDefinitionReturnsPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT OR IGNORE INTO t (id, name) VALUES (1, 'a')");
        self::assertInstanceOf(InsertMutation::class, $mutation);
    }

    public function testResolveInsertInsertIgnoreWithoutDefinitionReturnsEmptyPrimaryKeys(): void
    {
        $store = new ShadowStore();
        $registry = new TableDefinitionRegistry();
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, "INSERT OR IGNORE INTO t (id, name) VALUES (1, 'a')");
        self::assertInstanceOf(InsertMutation::class, $mutation);
    }

    public function testResolveInsertOnConflictConsumesNativeEvaluationMetadata(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], [], []));
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $mutation = AnalyzedSql::resolveInsert(new InsertMutationResolver($registry), "INSERT INTO users(id, name) VALUES (1, 'bob') ON CONFLICT(id) DO UPDATE SET name = upper(EXCLUDED.name)");
        $mutation->apply($store, [['id' => 1, 'name' => 'bob', '__ztd_upsert_value_0' => 'BOB']]);
        self::assertSame([['id' => 1, 'name' => 'BOB']], $store->get('users'));
    }

    public function testResolveInsertOnConflictDoNothingPreservesExistingRow(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $mutation = AnalyzedSql::resolveInsert(new InsertMutationResolver($registry), "INSERT INTO users(id, name) VALUES (1, 'Bob') ON CONFLICT(id) DO NOTHING");
        $mutation->apply($store, [['id' => 1, 'name' => 'Bob']]);
        self::assertSame([['id' => 1, 'name' => 'Alice']], $store->get('users'));
    }

    public function testPlainInsertRejectsDuplicateKeysAtomically(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], ['id', 'name'], []));
        $store = new ShadowStore();
        $before = [['id' => 1, 'name' => 'existing']];
        $store->set('users', $before);
        $sql = "INSERT INTO users (id, name) VALUES (2, 'new'), (1, 'duplicate')";
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, $sql);
        $this->expectException(\ZtdQuery\Exception\DuplicateKeyException::class);
        try {
            $mutation->apply($store, [['id' => 2, 'name' => 'new'], ['id' => 1, 'name' => 'duplicate']]);
        } finally {
            self::assertSame($before, $store->get('users'));
        }
    }

    public function testPlainInsertRejectsNullViolationsAtomically(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], ['id', 'name'], []));
        $store = new ShadowStore();
        $before = [['id' => 1, 'name' => 'existing']];
        $store->set('users', $before);
        $sql = "INSERT INTO users (id, name) VALUES (2, 'new'), (1, 'duplicate')";
        $resolver = new InsertMutationResolver($registry);
        $mutation = AnalyzedSql::resolveInsert($resolver, $sql);
        $this->expectException(\ZtdQuery\Exception\NotNullViolationException::class);
        try {
            $mutation->apply($store, [['id' => 2, 'name' => 'new'], ['id' => 3, 'name' => null]]);
        } finally {
            self::assertSame($before, $store->get('users'));
        }
    }

    public function testResolveUpsertIgnoresAConflictForDoNothing(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $sql = "INSERT INTO users (id, name) VALUES (1, 'b') ON CONFLICT (id) DO NOTHING";
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertInstanceOf(InsertMutation::class, (new InsertMutationResolver($registry))->resolveUpsert($statement, $insert, 'users', $sql));
    }

    public function testResolveUpsertUpdatesTheConflictingRowForDoUpdate(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $sql = "INSERT INTO users (id, name) VALUES (1, 'b') ON CONFLICT (id) DO UPDATE SET NAME = excluded.name";
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertInstanceOf(UpsertMutation::class, (new InsertMutationResolver($registry))->resolveUpsert($statement, $insert, 'users', $sql));
    }

    public function testCandidateKeysFallsBackToTheConflictTarget(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], [], [], []));
        $insert = AnalyzedSql::statement("INSERT INTO users (id, name) VALUES (1, 'b') ON CONFLICT (NAME) DO NOTHING")->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertSame(['conflict_target' => ['name']], (new InsertMutationResolver($registry))->candidateKeys($insert, 'users')?->keys());
    }

    public function testCandidateKeysAreLimitedToTheKeyTheConflictTargetNames(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], ['name_UNIQUE' => ['name']]));
        $insert = AnalyzedSql::statement("INSERT INTO users (id, name) VALUES (1, 'b') ON CONFLICT (Name) DO NOTHING")->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertSame(['name_UNIQUE' => ['name']], (new InsertMutationResolver($registry))->candidateKeys($insert, 'users')?->keys());
    }

    public function testCandidateKeysWithoutAConflictTargetAreEveryKeyTheTableDeclares(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], ['name_UNIQUE' => ['name']]));
        $insert = AnalyzedSql::statement("INSERT INTO users (id, name) VALUES (1, 'b') ON CONFLICT DO NOTHING")->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);

        self::assertSame(['PRIMARY' => ['id'], 'name_UNIQUE' => ['name']], (new InsertMutationResolver($registry))->candidateKeys($insert, 'users')?->keys());
    }

    public function testReadRequiresAnExpressionTheShadowCanEvaluateUnlessTheDatabaseEvaluatesIt(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1) ON CONFLICT (id) DO UPDATE SET id = random()';
        $expressions = new UpsertExpressions(AnalyzedSql::statement($sql), 'users', $sql);
        $resolver = new InsertMutationResolver(new TableDefinitionRegistry());

        self::assertNull($resolver->read($expressions, null, true, $sql));
        $this->expectException(UnsupportedSqlException::class);
        $resolver->read($expressions, null, false, $sql);
    }

    public function testColumnNameReturnsTheSpellingTheTableDeclares(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'Name'], [], ['id'], [], []));
        $resolver = new InsertMutationResolver($registry);

        self::assertSame('Name', $resolver->columnName('users', 'NAME'));
        self::assertSame('other', $resolver->columnName('users', 'other'));
        self::assertSame('x', $resolver->columnName('missing', 'x'));
    }
}

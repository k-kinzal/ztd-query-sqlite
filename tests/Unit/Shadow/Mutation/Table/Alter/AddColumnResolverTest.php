<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table\Alter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AddColumnResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(AddColumnResolver::class)]
#[UsesClass(AlterTableMutation::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AlteredTableProjection::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter::class)]
#[UsesClass(SqliteSchemaParser::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredTable::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AddedColumnRestrictions::class)]
final class AddColumnResolverTest extends TestCase
{
    public function testResolveAlterAddColumnProjectsDefaultAndRegistersNewSchema(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $mutation = (new AddColumnResolver($registry, new SqliteSchemaParser()))->resolveAlterAddColumn(AnalyzedSql::statement('ALTER TABLE users ADD score INTEGER DEFAULT 0'), 'ALTER TABLE users ADD score INTEGER DEFAULT 0', 'users');
        self::assertInstanceOf(AlterTableMutation::class, $mutation);
        self::assertSame('SELECT "id", "name", 0 AS "score" FROM "users"', $mutation->resultSelect());
        self::assertSame($definition, $registry->get('users'));
        $mutation->apply($store, [['id' => 1, 'name' => 'Alice', 'score' => 0]]);
        self::assertSame(['id', 'name', 'score'], $registry->get('users')->columns);
        self::assertSame([['id' => 1, 'name' => 'Alice', 'score' => 0]], $store->get('users'));
    }

    public function testResolveAlterAddColumnRejectsDuplicateColumnIgnoringCase(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id', 'name'], ['id' => 'INTEGER', 'name' => 'TEXT'], ['id'], ['id'], []);
        $registry->register('users', $definition);
        $store = new ShadowStore();
        $store->set('users', [['id' => 1, 'name' => 'Alice']]);
        $this->expectException(\ZtdQuery\Exception\ColumnAlreadyExistsException::class);
        (new AddColumnResolver($registry, new SqliteSchemaParser()))->resolveAlterAddColumn(AnalyzedSql::statement('ALTER TABLE users ADD NAME TEXT'), 'ALTER TABLE users ADD NAME TEXT', 'users');
    }

    public function testAddedColumnKeepsOnlyTheAddedColumnAndReadsExistingOnesInItsExpressions(): void
    {
        $registry = new TableDefinitionRegistry();
        $existing = new TableDefinition(['id', 'qty'], ['id' => 'INTEGER', 'qty' => 'INTEGER'], ['id'], ['id'], ['qty_UNIQUE' => ['qty']]);
        $sql = 'ALTER TABLE items ADD COLUMN total INTEGER NOT NULL GENERATED ALWAYS AS (qty * 2) VIRTUAL REFERENCES totals (value)';

        $added = (new AddColumnResolver($registry, new SqliteSchemaParser()))->addedColumn(AnalyzedSql::statement($sql), $existing, 'total');

        self::assertNotNull($added);
        self::assertSame(['total'], $added->columns);
        self::assertSame(['total' => 'INTEGER'], $added->columnTypes);
        self::assertSame(['total'], $added->notNullColumns);
        self::assertSame(['total' => '(qty * 2)'], $added->generatedExpressions);
        self::assertSame([], $added->uniqueConstraints);
        self::assertSame(['total'], array_values($added->foreignKeys)[0]->columns ?? null);
    }

    public function testResolveAlterAddColumnRefusesAUniqueColumnWhateverTheTableHolds(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], ['id'], []));

        $this->expectException(\ZtdQuery\Exception\InvalidStatementException::class);
        $this->expectExceptionMessage('ZTD Invalid Statement: Cannot add a UNIQUE column');

        (new AddColumnResolver($registry, new SqliteSchemaParser()))->resolveAlterAddColumn(AnalyzedSql::statement('ALTER TABLE users ADD code TEXT UNIQUE'), 'ALTER TABLE users ADD code TEXT UNIQUE', 'users');
    }

    public function testResolveAlterAddColumnRefusesANotNullColumnWithoutADefaultOnlyOnceTheTableHoldsARow(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], ['id'], []));
        $store = new ShadowStore();
        $store->set('users', [['id' => 1]]);
        $mutation = (new AddColumnResolver($registry, new SqliteSchemaParser()))->resolveAlterAddColumn(AnalyzedSql::statement('ALTER TABLE users ADD score INTEGER NOT NULL'), 'ALTER TABLE users ADD score INTEGER NOT NULL', 'users');

        $this->expectException(\ZtdQuery\Exception\InvalidStatementException::class);
        $this->expectExceptionMessage('ZTD Invalid Statement: Cannot add a NOT NULL column with default value NULL');

        $mutation->apply($store, [['id' => 1, 'score' => null]]);
    }
}

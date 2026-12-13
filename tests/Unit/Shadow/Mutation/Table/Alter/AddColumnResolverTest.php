<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table\Alter;

use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AddColumnResolver;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\AlterTableMutation;
use ZtdQuery\Platform\Sqlite\Sql\Value\LinkedSqlite;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(AddColumnResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\Affinity::class)]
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
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\CheckExpressions::class)]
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

    public function testAddedColumnOfAStrictTableIsStrict(): void
    {
        $registry = new TableDefinitionRegistry();
        $statement = AnalyzedSql::statement('ALTER TABLE t ADD COLUMN b INT');
        $strict = new TableDefinition(['a'], ['a' => 'INT'], [], [], [], ['a' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT', true)]);
        $loose = new TableDefinition(['a'], ['a' => 'INT'], [], [], [], ['a' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT')]);
        $resolver = new AddColumnResolver($registry, new SqliteSchemaParser());

        self::assertTrue($resolver->addedColumn($statement, $strict, 'b')?->typedColumns['b']->strict);
        self::assertFalse($resolver->addedColumn($statement, $loose, 'b')?->typedColumns['b']->strict);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerAddedColumns(): iterable
    {
        yield 'default the column stores' => ["ALTER TABLE t ADD COLUMN b INT DEFAULT '7'"];
        yield 'default the column refuses' => ["ALTER TABLE t ADD COLUMN b INT DEFAULT 'x'"];
        yield 'NULL default' => ['ALTER TABLE t ADD COLUMN b TEXT'];
        yield 'default of an ANY column' => ["ALTER TABLE t ADD COLUMN b ANY DEFAULT 'x'"];
        yield 'generated value the column stores' => ['ALTER TABLE t ADD COLUMN b INT AS (a * 2)'];
        yield 'generated value the column refuses' => ["ALTER TABLE t ADD COLUMN b INT AS (a || 'x')"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('providerAddedColumns')]
    public function testAddedValueChecksAColumnAddedToAStrictTableAgainstItsRowsAsSqliteDoes(string $sql): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE t (a INT) STRICT; INSERT INTO t VALUES (1)');
        $existing = new TableDefinition(['a'], ['a' => 'INT'], [], [], [], ['a' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT', true)]);
        $resolver = new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser());
        $added = $resolver->addedColumn(AnalyzedSql::statement($sql), $existing, 'b');
        self::assertNotNull($added);
        $native = 'stored';
        $shadow = 'stored';
        try {
            $pdo->exec($sql);
        } catch (PDOException $exception) {
            $native = $exception->errorInfo[2] ?? null;
        }
        try {
            $pdo->query('SELECT ' . $resolver->addedValue($existing, $added, 'b') . ' FROM (SELECT 1 AS "a")');
        } catch (PDOException $exception) {
            $shadow = $exception->errorInfo[2] ?? null;
        }

        self::assertIsString($native);
        self::assertIsString($shadow);
        self::assertStringContainsString($native, $shadow);
        self::assertSame($native === 'stored', $shadow === 'stored');
    }

    public function testAddedValueRefusesAGeneratedValueWithTheMessageTheLinkedSqliteGives(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $existing = new TableDefinition(['a'], ['a' => 'INT'], [], [], [], ['a' => new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::INTEGER, 'INT', true)]);
        $added = (new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser()))->addedColumn(AnalyzedSql::statement("ALTER TABLE t ADD COLUMN b INT AS (a || 'x')"), $existing, 'b');
        self::assertNotNull($added);
        $resolver = new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser(), new LinkedSqlite(false, 'refused by this release'));
        $accepts = new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser(), new LinkedSqlite(true, null));

        self::assertSame('NULL', $accepts->addedValue($existing, $added, 'b'));
        $this->expectExceptionMessage('refused by this release');

        $pdo->query('SELECT ' . $resolver->addedValue($existing, $added, 'b') . ' FROM (SELECT 1 AS "a")');
    }

    public function testCheckedReferenceRefusesARowWhileTheConnectionChecksForeignKeys(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $existing = new TableDefinition(['a'], ['a' => 'INT'], [], [], []);
        $value = (new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser()))
            ->checkedReference($existing, 'Cannot add a REFERENCES column with non-NULL default value', '7');

        $empty = $pdo->query("SELECT $value FROM (SELECT 1 AS \"a\") WHERE 0");
        self::assertNotFalse($empty);
        self::assertSame([], $empty->fetchAll(PDO::FETCH_NUM));
        $this->expectExceptionMessage('Cannot add a REFERENCES column with non-NULL default value');

        $pdo->query("SELECT $value FROM (SELECT 1 AS \"a\")");
    }

    public function testCheckedReferenceIsTheValueWhileTheConnectionDoesNotCheckForeignKeys(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $existing = new TableDefinition(['a'], ['a' => 'INT'], [], [], []);
        $value = (new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser()))
            ->checkedReference($existing, 'Cannot add a REFERENCES column with non-NULL default value', '7');

        $rows = $pdo->query("SELECT $value FROM (SELECT 1 AS \"a\")");
        self::assertNotFalse($rows);
        self::assertSame([[7]], $rows->fetchAll(PDO::FETCH_NUM));
    }

    public function testCheckedReferenceLeavesAValueNothingRefusesAsItIs(): void
    {
        $existing = new TableDefinition(['a'], ['a' => 'INT'], [], [], []);

        self::assertSame('7', (new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser()))->checkedReference($existing, null, '7'));
    }

    public function testAddedValueIsTheDefaultOfAColumnOfATableThatIsNotStrict(): void
    {
        $existing = new TableDefinition(['a'], ['a' => 'INT'], [], [], []);
        $resolver = new AddColumnResolver(new TableDefinitionRegistry(), new SqliteSchemaParser());
        $added = $resolver->addedColumn(AnalyzedSql::statement("ALTER TABLE t ADD COLUMN b INT DEFAULT 'x'"), $existing, 'b');
        self::assertNotNull($added);

        self::assertSame("'x'", $resolver->addedValue($existing, $added, 'b'));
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

    public function testResolveAlterAddColumnKeepsTheChecksOfTheTableAndAddsThoseOfTheColumn(): void
    {
        $registry = new TableDefinitionRegistry();
        $kept = new \ZtdQuery\Schema\CheckConstraint('positive', 'id > 0');
        $registry->register('items', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], ['id'], [], checkConstraints: [$kept]));
        $sql = 'ALTER TABLE items ADD COLUMN qty INTEGER DEFAULT 1 CONSTRAINT stocked CHECK (qty >= 0)';
        $mutation = (new AddColumnResolver($registry, new SqliteSchemaParser()))->resolveAlterAddColumn(AnalyzedSql::statement($sql), $sql, 'items');
        $mutation->apply(new ShadowStore(), []);
        $definition = $registry->get('items');
        self::assertNotNull($definition);
        $checks = $definition->checkConstraints;
        self::assertSame($kept, $checks[0]);
        self::assertSame('stocked', $checks[1]->name);
        self::assertSame('qty >= 0', $checks[1]->expression);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Create;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Schema\ReferentialAction as DeclaredAction;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\ReferentialAction;

#[CoversClass(DeclaredTable::class)]
#[UsesClass(SqliteColumnTypeMapper::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\CheckExpressions::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
final class DeclaredTableTest extends TestCase
{
    public function testDefinitionConvertsTheDeclarationOfACreateTable(): void
    {
        $statement = AnalyzedSql::statement("CREATE TABLE t (id INTEGER PRIMARY KEY, name varchar(10) NOT NULL DEFAULT ('x'), total AS (id * 2), note DEFAULT -1)");

        $definition = (new DeclaredTable())->definition($statement->declarations()[0], $statement);

        self::assertNotNull($definition);
        self::assertSame(['id', 'name', 'total', 'note'], $definition->columns);
        self::assertSame(['id' => 'INTEGER', 'name' => 'varchar(10)'], $definition->columnTypes);
        self::assertSame(['id', 'name'], $definition->notNullColumns);
        self::assertSame(['name' => "('x')", 'note' => '-1'], $definition->columnDefaults);
        self::assertSame(['total' => '(id * 2)'], $definition->generatedExpressions);
        self::assertSame(['id' => IdentityGenerationStrategy::MaxValue], $definition->identityStrategies);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providerPrimaryKeys(): iterable
    {
        yield 'text key of a rowid table' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v)', false];
        yield 'INT key of a rowid table' => ['CREATE TABLE t (k INT PRIMARY KEY, v)', false];
        yield 'table key of a rowid table' => ['CREATE TABLE t (k TEXT, v, PRIMARY KEY (k, v))', false];
        yield 'rowid alias' => ['CREATE TABLE t (k INTEGER PRIMARY KEY, v)', true];
        yield 'key of a WITHOUT ROWID table' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v) WITHOUT ROWID', true];
        yield 'key of a STRICT table' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v ANY) STRICT', true];
        yield 'key of a STRICT, WITHOUT ROWID table' => ['CREATE TABLE t (k TEXT PRIMARY KEY, v ANY) STRICT, WITHOUT ROWID', true];
        yield 'NOT NULL key' => ['CREATE TABLE t (k TEXT PRIMARY KEY NOT NULL, v)', true];
    }

    #[DataProvider('providerPrimaryKeys')]
    public function testAPrimaryKeyHoldsNullOnlyWhereSqliteStoresNull(string $sql, bool $neverNull): void
    {
        $statement = AnalyzedSql::statement($sql);
        $definition = (new DeclaredTable())->definition($statement->declarations()[0], $statement);
        self::assertNotNull($definition);
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec($sql);
        $pdo->exec('INSERT OR IGNORE INTO t (k, v) VALUES (NULL, 1)');
        $stored = $pdo->query('SELECT count(*) FROM t WHERE k IS NULL');
        self::assertNotFalse($stored);

        self::assertSame($neverNull, (int) $stored->fetchColumn() === 0);
        self::assertSame($neverNull, in_array('k', $definition->notNullColumns, true));
        self::assertNotContains('v', $definition->notNullColumns);
    }

    public function testAColumnOfAStrictTableIsDeclaredStrict(): void
    {
        $statement = AnalyzedSql::statement('CREATE TABLE t (a INT, b ANY) STRICT');
        $definition = (new DeclaredTable())->definition($statement->declarations()[0], $statement);
        self::assertNotNull($definition);

        self::assertEquals(new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true), $definition->typedColumns['a'] ?? null);
        self::assertTrue(($definition->typedColumns['b'] ?? null)?->strict);
    }

    public function testTypedDeclaresAColumnStrictOnlyInAStrictTable(): void
    {
        $table = new DeclaredTable();

        self::assertEquals(new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT', true), $table->typed('INT', true));
        self::assertFalse($table->typed('INT', false)->strict);
    }

    public function testDefinitionReadsTheCheckConstraints(): void
    {
        $statement = AnalyzedSql::statement('CREATE TABLE t (qty INT CHECK (qty >= 0), CONSTRAINT cap CHECK (qty < 100))');

        $definition = (new DeclaredTable())->definition($statement->declarations()[0], $statement);

        self::assertNotNull($definition);
        self::assertSame([null, 'cap'], array_map(static fn (\ZtdQuery\Schema\CheckConstraint $check): ?string => $check->name, $definition->checkConstraints));
        self::assertSame(['qty >= 0', 'qty < 100'], array_map(static fn (\ZtdQuery\Schema\CheckConstraint $check): string => $check->expression, $definition->checkConstraints));
    }

    public function testUniqueConstraintsNamesColumnAndTableConstraints(): void
    {
        $statement = AnalyzedSql::statement('CREATE TABLE t (id INTEGER PRIMARY KEY UNIQUE, email TEXT UNIQUE, a, b, UNIQUE (a, b), UNIQUE (b))');
        $declaration = $statement->declarations()[0];

        self::assertSame(
            ['email_UNIQUE' => ['email'], 'unique_0' => ['a', 'b'], 'unique_1' => ['b']],
            (new DeclaredTable())->uniqueConstraints($declaration, ['id' => true, 'email' => true]),
        );
    }

    /**
     * @return iterable<string, array{string, array<string, IdentityGenerationStrategy>}>
     */
    public static function providerIdentities(): iterable
    {
        yield 'rowid alias' => ['CREATE TABLE t (id integer PRIMARY KEY)', ['id' => IdentityGenerationStrategy::MaxValue]];
        yield 'not exactly INTEGER' => ['CREATE TABLE t (id INT PRIMARY KEY)', []];
        yield 'composite key' => ['CREATE TABLE t (a INT, b TEXT, PRIMARY KEY (a, b))', []];
        yield 'without rowid' => ['CREATE TABLE t (id INTEGER PRIMARY KEY) WITHOUT ROWID', []];
    }

    /**
     * @param array<string, IdentityGenerationStrategy> $expected
     */
    #[DataProvider('providerIdentities')]
    public function testIdentityStrategiesGivesTheRowidAliasTheNextValue(string $sql, array $expected): void
    {
        $statement = AnalyzedSql::statement($sql);
        $declaration = $statement->declarations()[0];
        $definition = (new DeclaredTable())->definition($declaration, $statement);
        self::assertNotNull($definition);

        self::assertSame($expected, (new DeclaredTable())->identityStrategies($declaration, $definition->columnTypes));
    }

    public function testForeignKeysConvertsAndNamesTheForeignKeys(): void
    {
        $statement = AnalyzedSql::statement('CREATE TABLE t (a REFERENCES p (id) ON DELETE CASCADE, b, CONSTRAINT fk_b FOREIGN KEY (b) REFERENCES q ON UPDATE SET NULL)');

        $foreignKeys = (new DeclaredTable())->foreignKeys($statement->declarations()[0]->foreignKeys);

        self::assertSame(['foreign_0', 'fk_b'], array_keys($foreignKeys));
        self::assertSame(['a'], $foreignKeys['foreign_0']->columns);
        self::assertSame('p', $foreignKeys['foreign_0']->referencedTable);
        self::assertSame(['id'], $foreignKeys['foreign_0']->referencedColumns);
        self::assertSame(ReferentialAction::Cascade, $foreignKeys['foreign_0']->onDelete);
        self::assertSame(ReferentialAction::SetNull, $foreignKeys['fk_b']->onUpdate);
        self::assertSame([], $foreignKeys['fk_b']->referencedColumns);
    }

    public function testActionConvertsAReferentialAction(): void
    {
        self::assertSame(ReferentialAction::Restrict, DeclaredTable::action(DeclaredAction::Restrict));
        self::assertSame(ReferentialAction::SetDefault, DeclaredTable::action(DeclaredAction::SetDefault));
        self::assertSame(ReferentialAction::NoAction, DeclaredTable::action(DeclaredAction::NoAction));
        self::assertSame(ReferentialAction::NoAction, DeclaredTable::action(null));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function providerPrimaryKeyNullability(): iterable
    {
        yield 'a rowid table takes null in its primary key' => ['CREATE TABLE t (id INT PRIMARY KEY, name TEXT)', []];
        yield 'a composite key of a rowid table takes null too' => ['CREATE TABLE t (a INT, b TEXT, PRIMARY KEY (a, b))', []];
        yield 'the rowid alias takes none' => ['CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)', ['id']];
        yield 'a WITHOUT ROWID table takes none' => ['CREATE TABLE t (id INT PRIMARY KEY, name TEXT) WITHOUT ROWID', ['id']];
        yield 'a STRICT table takes none' => ['CREATE TABLE t (id INT PRIMARY KEY, name TEXT) STRICT', ['id']];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerPrimaryKeyNullability')]
    public function testDefinitionLeavesAPrimaryKeyNullableWhereSqliteDoes(string $sql, array $expected): void
    {
        $statement = AnalyzedSql::statement($sql);

        self::assertSame($expected, (new DeclaredTable())->definition($statement->declarations()[0], $statement)?->notNullColumns);
    }

    public function testPrimaryKeyRejectsNullOnlyForTheRowidAliasStrictAndWithoutRowidTables(): void
    {
        $rowid = AnalyzedSql::statement('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)')->declarations()[0];
        $withoutRowid = AnalyzedSql::statement('CREATE TABLE t (id TEXT PRIMARY KEY, name TEXT) WITHOUT ROWID')->declarations()[0];
        $table = new DeclaredTable();

        self::assertTrue($table->primaryKeyRejectsNull($rowid, 'id', 'INTEGER'));
        self::assertFalse($table->primaryKeyRejectsNull($rowid, 'id', 'INT'));
        self::assertFalse($table->primaryKeyRejectsNull($rowid, 'name', 'TEXT'));
        self::assertTrue($table->primaryKeyRejectsNull($withoutRowid, 'id', 'TEXT'));
        self::assertTrue($table->primaryKeyRejectsNull($rowid, 'id', 'INT', true));
        self::assertFalse($table->primaryKeyRejectsNull($rowid, 'name', 'TEXT', true));
    }

    public function testIsStrictReadsTheStrictTableOption(): void
    {
        $table = new DeclaredTable();

        self::assertTrue($table->isStrict(AnalyzedSql::statement('CREATE TABLE t (id INT PRIMARY KEY) STRICT')));
        self::assertTrue($table->isStrict(AnalyzedSql::statement('CREATE TABLE t (id INT PRIMARY KEY) WITHOUT ROWID, strict')));
        self::assertFalse($table->isStrict(AnalyzedSql::statement('CREATE TABLE t (id INT PRIMARY KEY) WITHOUT ROWID')));
        self::assertFalse($table->isStrict(AnalyzedSql::statement('CREATE TABLE strict (id INT PRIMARY KEY)')));
    }
}

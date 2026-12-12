<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Create;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Schema\ReferentialAction as DeclaredAction;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\ReferentialAction;

#[CoversClass(DeclaredTable::class)]
#[UsesClass(SqliteColumnTypeMapper::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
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
        yield 'composite key' => ['CREATE TABLE t (a INTEGER, b INTEGER, PRIMARY KEY (a, b))', []];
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
}

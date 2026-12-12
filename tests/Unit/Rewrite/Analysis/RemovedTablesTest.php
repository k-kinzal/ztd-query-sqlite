<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\RemovedTableException;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\RemovedTables;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Schema\ViewDefinitionSet;
use ZtdQuery\Shadow\ShadowStore;

#[CoversClass(RemovedTables::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class RemovedTablesTest extends TestCase
{
    #[TestWith(['SELECT * FROM users', 'users', 'users'])]
    #[TestWith(['SELECT * FROM Users', 'Users', 'Users'])]
    #[TestWith(['SELECT * FROM main.users', 'users', 'main.users'])]
    #[TestWith(['SELECT * FROM orders WHERE id IN (SELECT id FROM users)', 'users', 'users'])]
    #[TestWith(['INSERT INTO users (id) VALUES (1)', 'users', 'users'])]
    #[TestWith(['UPDATE users SET id = 2', 'users', 'users'])]
    public function testAssertNoneNamedRefusesADroppedTable(string $sql, string $table, string $named): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $registry->register('orders', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $registry->markRemoved('users');
        $statement = AnalyzedSql::against($sql, $registry);

        $this->expectExceptionObject(new RemovedTableException($sql, $table, 'no such table: ' . $named, 'HY000', 1));

        (new RemovedTables($registry, new ShadowStore(), new ViewDefinitionSet()))->assertNoneNamed($statement, $sql);
    }

    #[TestWith(['SELECT * FROM orders'])]
    #[TestWith(['WITH users AS (SELECT 1 AS id) SELECT * FROM users'])]
    #[TestWith(['SELECT * FROM (SELECT 1 AS id) AS users'])]
    #[TestWith(['SELECT * FROM aux.users'])]
    public function testAssertNoneNamedAcceptsWhatIsNotTheDroppedTable(string $sql): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $registry->register('orders', new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []));
        $registry->markRemoved('users');
        $statement = AnalyzedSql::against($sql, $registry);

        (new RemovedTables($registry, new ShadowStore(), new ViewDefinitionSet()))->assertNoneNamed($statement, $sql);

        self::assertTrue($registry->isRemoved('users'));
    }

    public function testNamesIsFalseForATableCreatedAgain(): void
    {
        $registry = new TableDefinitionRegistry();
        $definition = new TableDefinition(['id'], ['id' => 'INTEGER'], ['id'], [], []);
        $registry->register('users', $definition);
        $registry->markRemoved('users');
        $registry->register('users', $definition);
        $statement = AnalyzedSql::against('SELECT * FROM users', $registry);

        self::assertFalse((new RemovedTables($registry, new ShadowStore(), new ViewDefinitionSet()))->names($statement->tableReferences()[0]));
    }

    public function testRefusalIsSqlitesNoSuchTable(): void
    {
        $refusal = (new RemovedTables(new TableDefinitionRegistry(), new ShadowStore(), new ViewDefinitionSet()))->refusal('SELECT * FROM users', 'users');

        self::assertSame('no such table: users', $refusal->getMessage());
        self::assertSame('HY000', $refusal->getSqlState());
        self::assertSame(1, $refusal->getDriverErrorCode());
    }
}

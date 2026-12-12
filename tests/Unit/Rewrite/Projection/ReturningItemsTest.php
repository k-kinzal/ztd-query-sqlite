<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\DeleteClause;
use SqlSemantics\Clause\UpdateClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\ReturningItems;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(ReturningItems::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class ReturningItemsTest extends TestCase
{
    public function testOfProjectsColumnsAliasesAndStars(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $sql = "UPDATE users SET name = 'x' RETURNING id, name AS label, *";
        $statement = AnalyzedSql::against($sql, $registry);
        $update = $statement->writeClauses()[0];
        self::assertInstanceOf(UpdateClause::class, $update);

        $projection = (new ReturningItems($statement))->of($update->returningShape, $sql);

        self::assertNotNull($projection);
        self::assertSame([
            ['source' => 'id', 'output' => 'id'],
            ['source' => 'name', 'output' => 'label'],
            ['source' => null, 'output' => null],
        ], $projection->items());
    }

    public function testOfReturnsNullWithoutReturning(): void
    {
        $statement = AnalyzedSql::statement('DELETE FROM users');

        self::assertNull((new ReturningItems($statement))->of(null, 'DELETE FROM users'));
    }

    public function testOfRejectsAnExpression(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $sql = 'DELETE FROM users RETURNING id + 1';
        $statement = AnalyzedSql::against($sql, $registry);
        $delete = $statement->writeClauses()[0];
        self::assertInstanceOf(DeleteClause::class, $delete);

        $this->expectException(UnsupportedSqlException::class);

        (new ReturningItems($statement))->of($delete->returningShape, $sql);
    }

    public function testSourceColumnReadsAColumnOptionallyAliased(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $statement = AnalyzedSql::against('DELETE FROM users RETURNING id, name label, id + 1 AS next', $registry);
        $delete = $statement->writeClauses()[0];
        self::assertInstanceOf(DeleteClause::class, $delete);
        $fields = $delete->returningShape->fields ?? [];
        $items = new ReturningItems($statement);
        $tokens = new StatementTokens($statement);

        self::assertCount(3, $fields);
        self::assertSame('id', $items->sourceColumn($fields[0], $tokens));
        self::assertSame('name', $items->sourceColumn($fields[1], $tokens));
        self::assertNull($items->sourceColumn($fields[2], $tokens));
    }
}

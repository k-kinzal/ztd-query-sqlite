<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Diagnostic\DiagnosticCode;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Platform\Sqlite\Rewrite\Analysis\StatementValidator;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(StatementValidator::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class StatementValidatorTest extends TestCase
{
    public function testAssertKnownTablesRejectsAReadOfAnUnknownTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $validator = new StatementValidator();

        $validator->assertKnownTables(AnalyzedSql::against('SELECT missing FROM users', $registry), 'sql');
        $this->expectException(UnknownSchemaException::class);
        $validator->assertKnownTables(AnalyzedSql::against('SELECT * FROM users, orders', $registry), 'sql');
    }

    public function testAssertValidRejectsAtTheFirstError(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $validator = new StatementValidator();

        $validator->assertValid(AnalyzedSql::against('UPDATE users SET id = 2', $registry), 'sql');
        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage('name');
        $validator->assertValid(AnalyzedSql::against('UPDATE users SET name = 1', $registry), 'sql');
    }

    public function testAssertValidReportsAnUnknownTableAsUnknownSchema(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));

        $this->expectException(UnknownSchemaException::class);

        (new StatementValidator())->assertValid(AnalyzedSql::against('DELETE FROM orders', $registry), 'sql');
    }

    public function testAssertNoMissingTableRejectsOnlyAnUnknownTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $validator = new StatementValidator();

        $validator->assertNoMissingTable(AnalyzedSql::against('CREATE INDEX i ON users (missing)', $registry), 'sql');
        $this->expectException(InvalidStatementException::class);
        $validator->assertNoMissingTable(AnalyzedSql::against('CREATE INDEX i ON orders (id)', $registry), 'sql');
    }

    public function testErrorsListsTheErrorDiagnosticsInOrder(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));

        $errors = (new StatementValidator())->errors(AnalyzedSql::against('SELECT a, b FROM users', $registry));

        self::assertSame([DiagnosticCode::UnknownColumn, DiagnosticCode::UnknownColumn], array_map(static fn ($error): DiagnosticCode => $error->code, $errors));
    }

    public function testMissingTableNamesTheFirstUnresolvedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $validator = new StatementValidator();

        self::assertSame('Orders', $validator->missingTable(AnalyzedSql::against('SELECT * FROM users, Orders, items', $registry)));
        self::assertSame('', $validator->missingTable(AnalyzedSql::against('SELECT * FROM users', $registry)));
    }

    public function testAssertInsertableRefusesAnInsertInASessionThatKnowsNoRelation(): void
    {
        $this->expectException(UnknownSchemaException::class);
        $this->expectExceptionMessage('Unknown table: nosuch');

        (new StatementValidator())->assertInsertable(AnalyzedSql::statement('INSERT INTO nosuch (id) VALUES (1)'), 'INSERT INTO nosuch (id) VALUES (1)', false);
    }

    public function testAssertInsertableLeavesAnInsertToAssertValidWhereTheSessionKnowsItsRelations(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id'], [], ['id'], [], []));
        $statement = AnalyzedSql::against('INSERT INTO users (id) VALUES (1)', $registry);

        (new StatementValidator())->assertInsertable($statement, 'INSERT INTO users (id) VALUES (1)', true);

        self::assertCount(1, $statement->writeClauses());
    }
}

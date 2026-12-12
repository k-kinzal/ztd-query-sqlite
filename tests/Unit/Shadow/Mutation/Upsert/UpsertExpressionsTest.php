<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Upsert;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use SqlSemantics\Clause\InsertClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Upsert\UpsertExpressions;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;
use ZtdQuery\Shadow\Mutation\UpsertColumnSource;
use ZtdQuery\Shadow\Mutation\UpsertExpression;

#[CoversClass(UpsertExpressions::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(TokenDecoder::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class UpsertExpressionsTest extends TestCase
{
    /**
     * @return iterable<string, array{string, int|float|string|bool|null}>
     */
    public static function providerExpressions(): iterable
    {
        yield 'arithmetic on both rows' => ['users.qty + excluded.qty * 2', 13];
        yield 'bare column of the existing row' => ['qty - 1', 2];
        yield 'parenthesized and negated' => ['-(qty)', -3];
        yield 'comparison' => ['excluded.qty > qty AND NOT FALSE', true];
        yield 'string literal' => ["'it''s'", "it's"];
        yield 'null' => ['NULL', null];
    }

    #[DataProvider('providerExpressions')]
    public function testAtReadsAnExpressionTheShadowCanEvaluate(string $expression, int|float|string|bool|null $expected): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'qty'], [], ['id'], [], []));
        $sql = 'INSERT INTO users (id, qty) VALUES (1, 5) ON CONFLICT (id) DO UPDATE SET qty = ' . $expression;
        $statement = AnalyzedSql::against($sql, $registry);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        $span = $insert->upsert?->assignments[0]->valueSpan;
        self::assertNotNull($span);

        $read = (new UpsertExpressions($statement, 'users', $sql))->at($span);

        self::assertNotNull($read);
        self::assertSame($expected, $read->evaluate(['id' => 1, 'qty' => 3], ['id' => 1, 'qty' => 5], 'users'));
    }

    public function testAtReturnsNullForAnExpressionTheShadowCannotEvaluate(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1) ON CONFLICT (id) DO UPDATE SET id = abs(id)';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        $span = $insert->upsert?->assignments[0]->valueSpan;
        self::assertNotNull($span);

        self::assertNull((new UpsertExpressions($statement, 'users', $sql))->at($span));
    }

    public function testExpressionRejectsAFunctionCall(): void
    {
        $statement = AnalyzedSql::statement('SELECT abs(1)');

        $this->expectException(UnsupportedSqlException::class);

        (new UpsertExpressions($statement, 'users', 'sql'))->expression((new StatementTokens($statement))->nodes('expr')[0]);
    }

    public function testLiteralReadsANumberStringOrNull(): void
    {
        $statement = AnalyzedSql::statement("SELECT 1.5, X'00'");
        $terms = (new StatementTokens($statement))->nodes('term');
        $expressions = new UpsertExpressions($statement, 'users', 'sql');

        self::assertEquals(UpsertExpression::literal(1.5), $expressions->literal($terms[0]));
        $this->expectException(UnsupportedSqlException::class);
        $expressions->literal($terms[1]);
    }

    public function testIdentifierReadsAColumnOrABoolean(): void
    {
        $statement = AnalyzedSql::statement('SELECT TRUE, flag');
        $nodes = (new StatementTokens($statement))->nodes('expr');
        $expressions = new UpsertExpressions($statement, 'users', 'sql');

        self::assertEquals(UpsertExpression::literal(true), $expressions->identifier($nodes[0], new Token(0, 'ID', 'TRUE', 7)));
        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Existing, 'flag'), $expressions->identifier($nodes[1], new Token(0, 'ID', 'flag', 13)));
    }

    public function testColumnReadsAnIncomingOrExistingQualifiedColumn(): void
    {
        $statement = AnalyzedSql::statement('SELECT excluded.a, Users.b, other.c FROM users, other');
        $nodes = (new StatementTokens($statement))->nodes('expr');
        $expressions = new UpsertExpressions($statement, 'users', 'sql');

        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Incoming, 'a'), $expressions->column($nodes[0]));
        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Existing, 'b'), $expressions->column($nodes[1]));
        $this->expectException(UnsupportedSqlException::class);
        $expressions->column($nodes[2]);
    }

    public function testUnsupportedDescribesTheRefusal(): void
    {
        self::assertStringContainsString('Unsupported UPSERT expression', (new UpsertExpressions(AnalyzedSql::statement('SELECT 1'), 'users', 'sql'))->unsupported()->getMessage());
    }

    public function testLeafReadsLiteralsIdentifiersAndColumnsOnly(): void
    {
        $statement = AnalyzedSql::statement('SELECT 1, flag, excluded.a, 1 + 2');
        $nodes = (new StatementTokens($statement))->nodes('expr');
        $expressions = new UpsertExpressions($statement, 'users', 'sql');

        self::assertEquals(UpsertExpression::literal(1), $expressions->leaf($nodes[0], $nodes[0]->children));
        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Existing, 'flag'), $expressions->leaf($nodes[1], $nodes[1]->children));
        self::assertEquals(UpsertExpression::column(UpsertColumnSource::Incoming, 'a'), $expressions->leaf($nodes[2], $nodes[2]->children));
        self::assertNull($expressions->leaf($nodes[3], $nodes[3]->children));
    }

    public function testCompositeReadsParenthesizedUnaryAndBinaryExpressionsOnly(): void
    {
        $statement = AnalyzedSql::statement('SELECT (1), -2, 3 * 4, abs(5)');
        $nodes = (new StatementTokens($statement))->nodes('expr');
        $expressions = new UpsertExpressions($statement, 'users', 'sql');

        self::assertSame(1, $expressions->composite($nodes[0]->children)?->evaluate([], [], 'users'));
        self::assertSame(-2, $expressions->composite($nodes[2]->children)?->evaluate([], [], 'users'));
        self::assertSame(12, $expressions->composite($nodes[4]->children)?->evaluate([], [], 'users'));
        self::assertNull($expressions->composite($nodes[7]->children));
    }
}

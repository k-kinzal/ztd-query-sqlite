<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\StatementKind;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;

#[CoversClass(SqliteStatementAnalyzer::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(StatementText::class)]
#[UsesClass(StatementTokens::class)]
final class SqliteStatementAnalyzerTest extends TestCase
{
    public function testSemanticsReturnsTheInjectedOrTheSharedSemantics(): void
    {
        $semantics = new Semantics();

        self::assertSame($semantics, (new SqliteStatementAnalyzer($semantics))->semantics());
        self::assertSame((new SqliteStatementAnalyzer())->semantics(), (new SqliteStatementAnalyzer())->semantics());
    }

    public function testAnalyzeReadsOneStatement(): void
    {
        $statement = (new SqliteStatementAnalyzer())->analyze('UPDATE t SET a = 1;');

        self::assertNotNull($statement);
        self::assertSame(StatementKind::Update, $statement->kind());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerNotOneStatement(): iterable
    {
        yield 'empty' => [''];
        yield 'comment only' => ['-- nothing'];
        yield 'terminator only' => [';'];
        yield 'two statements' => ['SELECT 1; SELECT 2'];
        yield 'a syntax error' => ['SELECT FROM WHERE'];
    }

    #[DataProvider('providerNotOneStatement')]
    public function testAnalyzeReturnsNullForTextThatIsNotOneStatement(string $sql): void
    {
        self::assertNull((new SqliteStatementAnalyzer())->analyze($sql));
    }

    public function testAnalyzeReadsATriggerBodyAsPartOfOneStatement(): void
    {
        $statement = (new SqliteStatementAnalyzer())->analyze('CREATE TRIGGER g AFTER INSERT ON t BEGIN DELETE FROM t; UPDATE t SET a = 1; END');

        self::assertNotNull($statement);
    }

    public function testSplitDropsTerminatorsAndEmptyStatements(): void
    {
        self::assertSame(["SELECT ';'", 'UPDATE t SET a = 1'], (new SqliteStatementAnalyzer())->split("SELECT ';'; ; -- note\nUPDATE t SET a = 1;"));
    }

    public function testSplitReturnsAScriptTheGrammarCannotSplitWhole(): void
    {
        self::assertSame(['SELECT 1; SELECT FROM WHERE;'], (new SqliteStatementAnalyzer())->split('SELECT 1; SELECT FROM WHERE;'));
    }

    public function testHasTokensAnswersWhetherAPieceHoldsAStatement(): void
    {
        $analyzer = new SqliteStatementAnalyzer();

        self::assertFalse($analyzer->hasTokens(" -- note\n;"));
        self::assertTrue($analyzer->hasTokens('SELECT 1'));
        self::assertTrue($analyzer->hasTokens('SELECT FROM WHERE'));
    }

    public function testFailureReturnsWhyTheAnalysisStopped(): void
    {
        $analyzer = new SqliteStatementAnalyzer();

        self::assertStringContainsString('second primary key', $analyzer->failure('CREATE TABLE t (a PRIMARY KEY, b PRIMARY KEY)')?->getMessage() ?? '');
        self::assertNull($analyzer->failure('SELECT 1'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Create;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Schema\Create\Fts5Table;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;

#[CoversClass(Fts5Table::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(TokenDecoder::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
final class Fts5TableTest extends TestCase
{
    public function testDefinitionDeclaresTheTextColumnsOfAnFts5Table(): void
    {
        $definition = (new Fts5Table())->definition(AnalyzedSql::statement("CREATE VIRTUAL TABLE docs USING FTS5(title, \"body\", id UNINDEXED, tokenize = 'porter')"));

        self::assertNotNull($definition);
        self::assertSame(['title', 'body', 'id'], $definition->columns);
        self::assertSame(['title' => 'TEXT', 'body' => 'TEXT', 'id' => 'TEXT'], $definition->columnTypes);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerOtherTables(): iterable
    {
        yield 'another module' => ['CREATE VIRTUAL TABLE t USING rtree(id, x0, x1)'];
        yield 'a column with a type' => ['CREATE VIRTUAL TABLE t USING fts5(title TEXT NOT NULL)'];
        yield 'options only' => ["CREATE VIRTUAL TABLE t USING fts5(tokenize = 'porter')"];
        yield 'no arguments' => ['CREATE VIRTUAL TABLE t USING fts5'];
        yield 'a base table' => ['CREATE TABLE t (a)'];
    }

    #[DataProvider('providerOtherTables')]
    public function testDefinitionReturnsNullForOtherTables(string $sql): void
    {
        self::assertNull((new Fts5Table())->definition(AnalyzedSql::statement($sql)));
    }

    public function testArgumentsFlattensTheArgumentList(): void
    {
        $tokens = new StatementTokens(AnalyzedSql::statement('CREATE VIRTUAL TABLE t USING fts5(a, b c, d)'));

        $arguments = (new Fts5Table())->arguments($tokens->nodes('vtabarglist')[0] ?? null);

        self::assertSame(['a', 'b c', 'd'], array_map(static fn ($argument): string => implode(' ', array_map(static fn ($token): string => $token->text, $argument->tokens())), $arguments));
        self::assertSame([], (new Fts5Table())->arguments(null));
    }
}

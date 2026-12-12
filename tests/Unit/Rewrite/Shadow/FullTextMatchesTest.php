<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Span;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\FullTextMatches;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowEdits;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(FullTextMatches::class)]
#[UsesClass(ShadowEdits::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(StatementTokens::class)]
#[UsesClass(TokenDecoder::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class FullTextMatchesTest extends TestCase
{
    public function testEditsReplaceMatchesOnAShadowedTableAndItsColumns(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('docs', new TableDefinition(['title', 'body'], [], [], [], []));
        $relations = new ShadowRelations(['docs' => ['rows' => [], 'columns' => ['title', 'body'], 'columnTypes' => []]]);
        $sql = "SELECT * FROM docs WHERE docs MATCH 'a' AND title MATCH ? AND docs = 'b'";
        $statement = AnalyzedSql::against($sql, $registry);
        $source = SourceText::of($statement);
        $tokens = new StatementTokens($statement);

        $edits = (new FullTextMatches($relations))->edits($statement, $source, (new ShadowEdits($relations))->shadowedReferences($statement), $tokens);
        $edited = $source->withEdits($edits)->slice(new Span(0, strlen($sql)));

        self::assertCount(3, $edits);
        self::assertSame(
            "SELECT * FROM docs WHERE (INSTR(LOWER(COALESCE(CAST(\"docs\".\"title\" AS TEXT), '') || ' ' || COALESCE(CAST(\"docs\".\"body\" AS TEXT), '')), LOWER(NULLIF(TRIM(CAST(('a') AS TEXT)), ''))) > 0)"
            . " AND (INSTR(LOWER(COALESCE(CAST(title AS TEXT), '')), LOWER(NULLIF(TRIM(CAST((?1) AS TEXT)), ''))) > 0)"
            . " AND (INSTR(LOWER(COALESCE(CAST(\"docs\".\"title\" AS TEXT), '') || ' ' || COALESCE(CAST(\"docs\".\"body\" AS TEXT), '')), LOWER(NULLIF(TRIM(CAST(('b') AS TEXT)), ''))) > 0)",
            $edited,
        );
    }

    public function testEditsLeaveAComparisonOfAColumnNamedLikeItsTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('t', new TableDefinition(['t'], [], [], [], []));
        $relations = new ShadowRelations(['t' => ['rows' => [], 'columns' => ['t'], 'columnTypes' => []]]);
        $statement = AnalyzedSql::against("SELECT * FROM t WHERE t = 'x'", $registry);

        $edits = (new FullTextMatches($relations))->edits($statement, SourceText::of($statement), (new ShadowEdits($relations))->shadowedReferences($statement), new StatementTokens($statement));

        self::assertSame([], $edits);
    }

    public function testOperandsReadsANameMatchedAgainstAStringOrParameter(): void
    {
        $matches = new FullTextMatches(new ShadowRelations([]));
        $match = (new StatementTokens(AnalyzedSql::statement("SELECT * FROM t WHERE docs MATCH 'a'")))->nodes('expr')[0];
        $equal = (new StatementTokens(AnalyzedSql::statement('SELECT * FROM t WHERE docs = ?')))->nodes('expr')[0];
        $other = (new StatementTokens(AnalyzedSql::statement('SELECT * FROM t WHERE docs = 1')))->nodes('expr')[0];

        self::assertTrue(($matches->operands($match) ?? [])[2] ?? false);
        self::assertFalse(($matches->operands($equal) ?? [])[2] ?? true);
        self::assertNull($matches->operands($other));
    }

    public function testTableDocumentJoinsTheColumnsOfTheNamedTable(): void
    {
        $relations = new ShadowRelations([
            'docs' => ['rows' => [], 'columns' => ['title'], 'columnTypes' => []],
            'empty' => ['rows' => [], 'columns' => [], 'columnTypes' => []],
        ]);
        $statement = AnalyzedSql::statement('SELECT * FROM docs AS d, empty');
        $shadowed = (new ShadowEdits($relations))->shadowedReferences($statement);
        $matches = new FullTextMatches($relations);

        self::assertSame("COALESCE(CAST(\"d\".\"title\" AS TEXT), '')", $matches->tableDocument('D', $shadowed));
        self::assertNull($matches->tableDocument('docs', $shadowed));
        self::assertNull($matches->tableDocument('empty', $shadowed));
    }

    public function testColumnDocumentReadsADeclaredColumnOfAShadowedTable(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('docs', new TableDefinition(['title'], [], [], [], []));
        $relations = new ShadowRelations(['docs' => ['rows' => [], 'columns' => ['title'], 'columnTypes' => []]]);
        $statement = AnalyzedSql::against('SELECT title, 1 FROM docs', $registry);
        $matches = new FullTextMatches($relations);

        self::assertSame("COALESCE(CAST(title AS TEXT), '')", $matches->columnDocument($statement, SourceText::of($statement), new Span(7, 12)));
        self::assertNull($matches->columnDocument($statement, SourceText::of($statement), new Span(14, 15)));
        self::assertNull((new FullTextMatches(new ShadowRelations([])))->columnDocument($statement, SourceText::of($statement), new Span(7, 12)));
    }
}

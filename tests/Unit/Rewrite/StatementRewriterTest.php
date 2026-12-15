<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\AnalysisException;
use SqlSemantics\Clause\InsertClause;
use Tests\Fake\SeededRewriter;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Exception\UnknownSchemaException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard;
use ZtdQuery\Platform\Sqlite\Rewrite\StatementRewriter;
use ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser;
use ZtdQuery\Platform\Sqlite\Shadow\SqliteMutationResolver;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Rewrite\AffectedRowsMode;
use ZtdQuery\Rewrite\QueryKind;

#[CoversClass(StatementRewriter::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\AlterTableMutation::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AddColumnResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AlteredTableProjection::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\ColumnDefinitionEditor::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\DropColumnResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\RenameResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\InsertMutationResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\MutationTableLookup::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\RowMutationResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Resolution\TableMutationResolver::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Context\TableContextBuilder::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\CastTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\Affinity::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\StoredRow::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\ValueLiteralRenderer::class)]
#[UsesClass(SqliteCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\GeneratedColumn\SqliteGeneratedColumnProjector::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter::class)]
#[UsesClass(SqliteMutationResolver::class)]
#[UsesClass(SqliteQueryGuard::class)]
#[UsesClass(SqliteSchemaParser::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\SqliteValueRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Transformer\SelectTransformer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Transformer\Select\ShadowCteRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\StatementValidator::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\ReturningItems::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\UpdateProjection::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\FullTextMatches::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowCtes::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowEdits::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowedStatement::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\InsertProjection::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Projection\UpsertProjection::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredTable::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Write\ReplaceDefaults::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteNotNullRequirement::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Shadow\Write\SqliteWritePolicy::class)]
final class StatementRewriterTest extends TestCase
{
    public function testRewriteStatementUsesShadowRowsForReads(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $plan = $rewriter->rewriteStatement('SELECT id FROM users', 'SELECT id FROM users');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertNull($plan->mutation());
        $result = (new PDO('sqlite::memory:'))->query($plan->sql());
        self::assertNotFalse($result);
        self::assertSame(7, $result->fetchColumn());
    }

    public function testRewriteStatementSimulatesWritesWithoutApplyingThem(): void
    {
        [$rewriter, $store] = SeededRewriter::withUsers();
        $plan = $rewriter->rewriteStatement('INSERT INTO users(id) VALUES (8)', 'INSERT INTO users(id) VALUES (8)');
        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertSame([['id' => 7]], $store->get('users'));
    }

    public function testRewriteStatementRejectsUnknownReadSources(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $this->expectException(UnknownSchemaException::class);
        $rewriter->rewriteStatement('SELECT * FROM missing', 'SELECT * FROM missing');
    }

    public function testRewriteStatementRejectsWritesTheDatabaseWouldReject(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        try {
            $rewriter->rewriteStatement('UPDATE users SET missing = 1', 'UPDATE users SET missing = 1');
            self::fail('The write names a column the table does not have.');
        } catch (InvalidStatementException $e) {
            self::assertSame('unknown_column', $e->getReason());
        }
    }

    public function testRewriteStatementRunsExplainAsWritten(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $plan = $rewriter->rewriteStatement('EXPLAIN QUERY PLAN SELECT 1', 'EXPLAIN QUERY PLAN SELECT 1');
        self::assertSame(QueryKind::READ, $plan->kind());
        self::assertSame('EXPLAIN QUERY PLAN SELECT 1', $plan->sql());
    }

    public function testRewriteStatementRefusesCreateTableAsSelect(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $this->expectException(UnsupportedSqlException::class);
        $rewriter->rewriteStatement('CREATE TABLE copy AS SELECT * FROM users', 'CREATE TABLE copy AS SELECT * FROM users');
    }

    public function testRewriteStatementRefusesAStatementOnAMissingTableAsTheDatabaseWould(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $this->expectException(InvalidStatementException::class);
        $rewriter->rewriteStatement('CREATE INDEX idx ON missing (id)', 'CREATE INDEX idx ON missing (id)');
    }

    public function testReadReturnsSqlReadingTheShadowRows(): void
    {
        [$rewriter] = SeededRewriter::withUsers();

        $sql = $rewriter->read(SeededRewriter::statement('SELECT id FROM users WHERE id > 0'));

        $result = (new PDO('sqlite::memory:'))->query($sql);
        self::assertNotFalse($result);
        self::assertSame([[7]], $result->fetchAll(PDO::FETCH_NUM));
    }

    public function testWriteReturnsTheRowsAnUpdateWouldWrite(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'UPDATE users SET id = id + 1 RETURNING id';

        $plan = $rewriter->write(SeededRewriter::statement($sql), $sql);

        self::assertSame(QueryKind::WRITE_SIMULATED, $plan->kind());
        self::assertNotNull($plan->mutation());
        self::assertNotNull($plan->returningProjection());
        self::assertSame(AffectedRowsMode::Matched, $plan->affectedRowsMode());
        $result = (new PDO('sqlite::memory:'))->query($plan->sql());
        self::assertNotFalse($result);
        self::assertSame([[8, 7]], $result->fetchAll(PDO::FETCH_NUM));
    }

    public function testInsertProjectsTheInsertedRowAndTheUpsertSide(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'INSERT INTO users (id) VALUES (7), (9) ON CONFLICT (id) DO NOTHING';
        $statement = SeededRewriter::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        [$relations, , $source] = $rewriter->shadowed($statement);

        $select = $rewriter->insert($statement, $insert, $relations, $source, $sql);

        self::assertStringContainsString('SELECT', $select->select);
    }

    public function testSchemaChangeRefusesCreateTableAsSelect(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'CREATE TABLE copy AS SELECT id FROM users';

        $this->expectException(UnsupportedSqlException::class);
        $this->expectExceptionMessage('CREATE TABLE ... AS SELECT');

        $rewriter->schemaChange(SeededRewriter::statement($sql), $sql, $sql);
    }

    public function testSchemaChangeReadsTheAlteredRowsFromTheShadow(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = "ALTER TABLE users ADD COLUMN name TEXT DEFAULT 'x'";

        $plan = $rewriter->schemaChange(SeededRewriter::statement($sql), $sql, $sql);

        self::assertSame(QueryKind::DDL_SIMULATED, $plan->kind());
        self::assertSame(AffectedRowsMode::None, $plan->affectedRowsMode());
        $result = (new PDO('sqlite::memory:'))->query($plan->sql());
        self::assertNotFalse($result);
        self::assertSame([[7, 'x']], $result->fetchAll(PDO::FETCH_NUM));
    }

    public function testShadowedEditsTheSourceToReadTheShadow(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $statement = SeededRewriter::statement('SELECT main.users.id FROM main.users');

        [$relations, $shadowed] = $rewriter->shadowed($statement);

        self::assertTrue($relations->has('USERS'));
        self::assertSame([], $shadowed->declaredNames());
        self::assertSame('SELECT users.id FROM users', $shadowed->read([]));
    }

    public function testRewriteStatementRefusesAStatementItCannotAnalyzeAndKeepsWhy(): void
    {
        [$rewriter] = SeededRewriter::withUsers();
        $sql = 'CREATE TABLE t (a PRIMARY KEY, b PRIMARY KEY)';

        try {
            $rewriter->rewriteStatement($sql, $sql);
            self::fail('A statement the analysis could not bind was rewritten.');
        } catch (UnsupportedSqlException $exception) {
            self::assertSame('Cannot analyze', $exception->getCategory());
            self::assertInstanceOf(AnalysisException::class, $exception->getPrevious());
        }
    }
}

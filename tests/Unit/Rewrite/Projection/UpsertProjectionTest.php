<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\InsertClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\UpsertProjection;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Schema\TableDefinition;
use ZtdQuery\Schema\TableDefinitionRegistry;

#[CoversClass(UpsertProjection::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class UpsertProjectionTest extends TestCase
{
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testOfSelectsWhatTheDoUpdateSideWouldWriteForEachIncomingRow(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $sql = "INSERT INTO users AS u (id, name) VALUES (1, 'a') ON CONFLICT (id) DO UPDATE SET name = excluded.name || u.name WHERE name <> 'z'";
        $statement = AnalyzedSql::against($sql, $registry);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertNotNull($insert->upsert);
        $incoming = new WriteSelect('SELECT 1 AS "id", \'a\' AS "name"');

        $select = (new UpsertProjection($statement, SourceText::of($statement)))->of($incoming, $insert->upsert, 'users', 'u', ['id', 'name'], [['id']], $insert->scopeId());
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec("CREATE TABLE users (id, name); INSERT INTO users VALUES (1, 'b')");

        $result = $pdo->query($select->select);

        self::assertNotFalse($result);
        self::assertSame([[1, 'a', 'ab', 1]], $result->fetchAll(PDO::FETCH_NUM));
    }

    public function testOfKeepsTheIncomingRowsWithoutAnUpdateOrAKey(): void
    {
        $sql = 'INSERT INTO users (id) VALUES (1) ON CONFLICT DO NOTHING';
        $statement = AnalyzedSql::statement($sql);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertNotNull($insert->upsert);
        $incoming = new WriteSelect('SELECT 1 AS "id"');

        self::assertSame($incoming, (new UpsertProjection($statement, SourceText::of($statement)))->of($incoming, $insert->upsert, 'users', null, ['id'], [['id']], $insert->scopeId()));
    }

    public function testBoundReadsTargetColumnsFromTheExistingRowAndExcludedFromTheIncomingOne(): void
    {
        $registry = new TableDefinitionRegistry();
        $registry->register('users', new TableDefinition(['id', 'name'], [], ['id'], [], []));
        $sql = 'INSERT INTO users (id, name) VALUES (1, 2) ON CONFLICT (id) DO UPDATE SET name = excluded.name + users.name + name';
        $statement = AnalyzedSql::against($sql, $registry);
        $insert = $statement->writeClauses()[0];
        self::assertInstanceOf(InsertClause::class, $insert);
        self::assertNotNull($insert->upsert);

        $bound = (new UpsertProjection($statement, SourceText::of($statement)))->bound($insert->upsert->assignments[0]->valueSpan, ['users', 'users'], $insert->scopeId());

        self::assertSame('("__ztd_incoming"."name" + "__ztd_existing"."name" + "__ztd_existing"."name")', $bound);
    }

    public function testConflictMatchesAnyCandidateKey(): void
    {
        $statement = AnalyzedSql::statement('SELECT 1');
        $projection = new UpsertProjection($statement, SourceText::of($statement));

        self::assertSame('((e."id" = i."id") OR (e."a" = i."a" AND e."b" = i."b"))', $projection->conflict([['id'], ['a', 'b']], 'e', 'i'));
        self::assertSame('FALSE', $projection->conflict([[]], 'e', 'i'));
    }
}

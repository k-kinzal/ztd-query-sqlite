<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\UpdateClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\UpdateProjection;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;

#[CoversClass(UpdateProjection::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class UpdateProjectionTest extends TestCase
{
    public function testOfSelectsTheRowsAnUpdateWritesWithTheirOriginalKeys(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => [], 'primaryKeys' => ['id']]]);
        $sql = "UPDATE users AS u SET NAME = 'x' WHERE u.id = 1";
        $statement = AnalyzedSql::statement($sql);
        $update = $statement->writeClauses()[0];
        self::assertInstanceOf(UpdateClause::class, $update);

        $select = (new UpdateProjection($relations))->of($update, SourceText::of($statement), $sql);

        self::assertSame('SELECT \'x\' AS "name", "u"."id", "u"."id" AS "__ztd_original_id" FROM "users" AS "u" WHERE u.id = 1', $select->select);
    }

    public function testAssignmentsNamesColumnsAsDeclaredAndKeepsTheLastAssignment(): void
    {
        $sql = 'UPDATE users SET NAME = 1, name = 2';
        $statement = AnalyzedSql::statement($sql);
        $update = $statement->writeClauses()[0];
        self::assertInstanceOf(UpdateClause::class, $update);

        $assigned = (new UpdateProjection(new ShadowRelations([])))->assignments($update->assignments, ['id', 'name'], SourceText::of($statement), $sql);

        self::assertSame(['name' => '2'], $assigned);
    }

    public function testAssignmentsRejectsARowValueAssignedToSeveralColumns(): void
    {
        $sql = 'UPDATE users SET (id, name) = (SELECT 1, 2)';
        $statement = AnalyzedSql::statement($sql);
        $update = $statement->writeClauses()[0];
        self::assertInstanceOf(UpdateClause::class, $update);

        $this->expectException(UnsupportedSqlException::class);

        (new UpdateProjection(new ShadowRelations([])))->assignments($update->assignments, ['id', 'name'], SourceText::of($statement), $sql);
    }

    public function testRowKeyReturnsTheRowKeyOrElseThePrimaryKeyOfAShadowedTable(): void
    {
        $relations = new ShadowRelations([
            'users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => [], 'primaryKeys' => ['id']],
            'notes' => ['rows' => [], 'columns' => ['k', 'v'], 'columnTypes' => [], 'primaryKeys' => ['k'], 'rowKey' => ['k', 'v']],
            'active' => ['viewSql' => 'SELECT * FROM users'],
        ]);

        self::assertSame(['id'], (new UpdateProjection($relations))->rowKey('USERS'));
        self::assertSame(['k', 'v'], (new UpdateProjection($relations))->rowKey('notes'));
        self::assertSame([], (new UpdateProjection($relations))->rowKey('active'));
        self::assertSame([], (new UpdateProjection($relations))->rowKey('missing'));
    }

    public function testOfCarriesEveryColumnOfARowKeyAsItWas(): void
    {
        $relations = new ShadowRelations(['notes' => ['rows' => [], 'columns' => ['k', 'v'], 'columnTypes' => [], 'primaryKeys' => ['k'], 'rowKey' => ['k', 'v']]]);
        $sql = "UPDATE notes SET v = 'x'";
        $statement = AnalyzedSql::statement($sql);
        $update = $statement->writeClauses()[0];
        self::assertInstanceOf(UpdateClause::class, $update);

        $select = (new UpdateProjection($relations))->of($update, SourceText::of($statement), $sql);

        self::assertSame('SELECT \'x\' AS "v", "notes"."k", "notes"."k" AS "__ztd_original_k", "notes"."v" AS "__ztd_original_v" FROM "notes"', $select->select);
    }
}

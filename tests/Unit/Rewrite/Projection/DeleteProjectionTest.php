<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Projection;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Clause\DeleteClause;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\DeleteProjection;
use ZtdQuery\Platform\Sqlite\Rewrite\Projection\WriteSelect;
use ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;

#[CoversClass(DeleteProjection::class)]
#[UsesClass(WriteSelect::class)]
#[UsesClass(ShadowRelations::class)]
#[UsesClass(SourceText::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class DeleteProjectionTest extends TestCase
{
    public function testOfSelectsTheRowsADeleteRemoves(): void
    {
        $relations = new ShadowRelations(['users' => ['rows' => [], 'columns' => ['id', 'name'], 'columnTypes' => []]]);
        $statement = AnalyzedSql::statement('DELETE FROM Users WHERE id = ?');
        $delete = $statement->writeClauses()[0];
        self::assertInstanceOf(DeleteClause::class, $delete);

        $select = (new DeleteProjection($relations))->of($delete, SourceText::of($statement));

        self::assertSame('SELECT "users"."id" AS "id", "users"."name" AS "name" FROM "users" WHERE id = ?1', $select->select);
        self::assertSame([], $select->ctes);
    }

    public function testOfSelectsEveryColumnOfATableWithoutKnownColumns(): void
    {
        $statement = AnalyzedSql::statement('DELETE FROM logs');
        $delete = $statement->writeClauses()[0];
        self::assertInstanceOf(DeleteClause::class, $delete);

        self::assertSame('SELECT "logs".* FROM "logs"', (new DeleteProjection(new ShadowRelations([])))->of($delete, SourceText::of($statement))->select);
    }
}

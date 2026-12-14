<?php

declare(strict_types=1);

namespace Tests\Unit;

use Fuzz\Target\BehaviorTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Config\ZtdConfig;
use ZtdQuery\Connection\ConnectionInterface;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Connection\StatementInterface;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Connection\Parameter\SqlitePdoParameterBindingCompiler;
use ZtdQuery\Platform\Sqlite\Connection\Result\SqlitePdoResultColumnTypeResolver;
use ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard;
use ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter;
use ZtdQuery\Platform\Sqlite\Rewrite\Transformer\SelectTransformer;
use ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser;
use ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaReflector;
use ZtdQuery\Platform\Sqlite\Shadow\SqliteMutationResolver;
use ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter;
use ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer;
use ZtdQuery\Platform\Sqlite\SqlitePlatform;

#[CoversClass(SqlitePlatform::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Connection\Parameter\ParameterReplacements::class)]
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
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\StatementRewriter::class)]
#[UsesClass(SqliteCastRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\GeneratedColumn\SqliteGeneratedColumnProjector::class)]
#[UsesClass(SqliteIdentifierQuoter::class)]
#[UsesClass(SqliteMutationResolver::class)]
#[UsesClass(SqlitePdoParameterBindingCompiler::class)]
#[UsesClass(SqlitePdoResultColumnTypeResolver::class)]
#[UsesClass(SqliteQueryGuard::class)]
#[UsesClass(SqliteRewriter::class)]
#[UsesClass(SqliteSchemaParser::class)]
#[UsesClass(SqliteSchemaReflector::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Transaction\SqliteTransactionStatementParser::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\SqliteValueRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Schema\View\SqliteViewDefinitionParser::class)]
#[UsesClass(SelectTransformer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Transformer\Select\ShadowCteRenderer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\SessionCatalog::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Analysis\StatementValidator::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\FullTextMatches::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowCtes::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowEdits::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowRelations::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Rewrite\Shadow\ShadowedStatement::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredTable::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SourceText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations::class)]
final class SqlitePlatformTest extends TestCase
{
    public function testReflectViewsRegistersReflectedViews(): void
    {
        $empty = self::createStub(StatementInterface::class);
        $empty->method('fetchAll')->willReturn([]);
        $views = self::createStub(StatementInterface::class);
        $views->method('fetchAll')->willReturn([
            ['name' => 'active_users', 'sql' => 'CREATE VIEW active_users AS SELECT 1 AS id'],
        ]);
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturnCallback(
            static fn (string $sql): StatementInterface => str_contains($sql, "type='view'") ? $views : $empty,
        );

        $executor = new \ZtdQuery\QueryExecutor($connection, new SqlitePlatform(), ZtdConfig::default());

        self::assertSame(
            "WITH \"active_users\" AS (SELECT 1 AS id)\nSELECT * FROM active_users",
            $executor->rewrite('SELECT * FROM active_users')->sql(),
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    #[\PHPUnit\Framework\Attributes\TestWith([[['foreign_keys' => 1]], true])]
    #[\PHPUnit\Framework\Attributes\TestWith([[['foreign_keys' => '1']], true])]
    #[\PHPUnit\Framework\Attributes\TestWith([[['foreign_keys' => 0]], false])]
    #[\PHPUnit\Framework\Attributes\TestWith([[], false])]
    public function testEnforcesForeignKeysAnswersWhatTheConnectionsPragmaSays(array $rows, bool $expected): void
    {
        $statement = self::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn($rows);
        $connection = self::createMock(ConnectionInterface::class);
        $connection->expects(self::once())->method('query')->with('PRAGMA foreign_keys')->willReturn($statement);

        self::assertSame($expected, (new SqlitePlatform())->enforcesForeignKeys($connection));
    }

    public function testEnforcesForeignKeysIsFalseWhenThePragmaCannotBeRead(): void
    {
        $connection = self::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn(false);

        self::assertFalse((new SqlitePlatform())->enforcesForeignKeys($connection));
    }

    public function testCreateRewriterProvidesIndependentSqlBehavior(): void
    {
        $statement = static::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([]);

        $connection = static::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn($statement);

        $config = new ZtdConfig();
        $platform = new SqlitePlatform();
        $executor = new \ZtdQuery\QueryExecutor($connection, $platform, $config);

        self::assertTrue($executor->session()->isEnabled());
        self::assertInstanceOf(SqlitePdoParameterBindingCompiler::class, $executor->platform()->parameterBindingCompiler());
        self::assertInstanceOf(SqlitePdoResultColumnTypeResolver::class, $executor->platform()->resultColumnTypeResolver());
    }

    public function testReflectSchemaWithExistingTablesRegistersDefinitions(): void
    {
        $statement = static::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([
            ['name' => 'users', 'sql' => 'CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)'],
        ]);

        $connection = static::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn($statement);

        $config = new ZtdConfig();
        $platform = new SqlitePlatform();
        $executor = new \ZtdQuery\QueryExecutor($connection, $platform, $config);

        self::assertTrue($executor->session()->isEnabled());

        $plan = $executor->rewrite('SELECT * FROM users');
        self::assertStringContainsString('WITH', $plan->sql());
    }

    public function testCreateWithUnparseableSchemaSkipsTable(): void
    {
        $statement = static::createStub(StatementInterface::class);
        $statement->method('fetchAll')->willReturn([
            ['name' => 'bad', 'sql' => 'not valid sql'],
            ['name' => 'good', 'sql' => 'CREATE TABLE good (id INTEGER PRIMARY KEY)'],
        ]);

        $connection = static::createStub(ConnectionInterface::class);
        $connection->method('query')->willReturn($statement);

        $config = new ZtdConfig();
        $platform = new SqlitePlatform();
        $executor = new \ZtdQuery\QueryExecutor($connection, $platform, $config);

        self::assertTrue($executor->session()->isEnabled());
    }

    public function testCopySupportDescribesTheDialect(): void
    {
        self::assertNull((new SqlitePlatform())->copySupport());
    }

    public function testParameterBindingCompilerDescribesTheDialect(): void
    {
        self::assertInstanceOf(SqlitePdoParameterBindingCompiler::class, (new SqlitePlatform())->parameterBindingCompiler());
    }

    public function testResultColumnTypeResolverDescribesTheDialect(): void
    {
        self::assertInstanceOf(SqlitePdoResultColumnTypeResolver::class, (new SqlitePlatform())->resultColumnTypeResolver());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerFuzzFindings(): iterable
    {
        yield 'standalone VALUES with an unbound parameter' => ['VALUES ( ?1 )'];
        yield 'CREATE TABLE of only generated columns' => ['CREATE TABLE g ( id GENERATED ALWAYS AS ( 1 ) )'];
        yield 'standalone VALUES with literals' => ["VALUES ( 1 , 'a' ) , ( 2 , NULL )"];
        yield 'standalone VALUES reading an unknown column' => ['VALUES ( id )'];
        yield 'compound VALUES' => ['VALUES ( label ) UNION VALUES ( label )'];
        yield 'VALUES after a common table expression' => ['WITH name AS ( VALUES ( id ) ) VALUES ( label )'];
        yield 'VALUES after a duplicate common table expression' => ['WITH name AS ( VALUES ( 1 ) ) , name AS ( VALUES ( 2 ) ) VALUES ( 3 )'];
        yield 'UPDATE of an unknown column' => ['UPDATE items SET name = label'];
        yield 'UPDATE OR IGNORE of an unknown column' => ['UPDATE OR IGNORE items SET name = id'];
        yield 'UPDATE of an unknown quoted column' => ['UPDATE items SET "a" = value'];
        yield 'UPDATE of an unknown column after a common table expression' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) UPDATE items SET name = id'];
        yield 'REPLACE reading an unknown column' => ['REPLACE INTO items VALUES ( id )'];
        yield 'INSERT reading an unknown column' => ['INSERT INTO items VALUES ( label )'];
        yield 'INSERT OR REPLACE reading an unknown column' => ['INSERT OR REPLACE INTO items VALUES ( value )'];
        yield 'REPLACE after a common table expression' => ['WITH name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];
        yield 'REPLACE after a duplicate common table expression' => ['WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];
        yield 'CREATE TRIGGER with a body' => ["CREATE TRIGGER 'text' DELETE ON 'text' WHEN ?1 BEGIN DELETE FROM 'text' ; END"];
        yield '#345 INSERT INTO "basic" ("id", "name", "email", "status") VALUES (2, \'krzj\', \'uqjq\', \'vzfa\')' => ['INSERT INTO "basic" ("id", "name", "email", "status") VALUES (2, \'krzj\', \'uqjq\', \'vzfa\')'];
        yield '#345 INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (2, 57, 818.2546, 15)' => ['INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (2, 57, 818.2546, 15)'];
        yield '#345 INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") VALUES (3, \'ictv\', \'poti\', \'nxrd\')' => ['INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") VALUES (3, \'ictv\', \'poti\', \'nxrd\')'];
        yield '#357 INSERT INTO "basic" ("id", "name", "email", "status") SELECT 1, \'geaw\', \'qjsn\', \'avpy\'' => ['INSERT INTO "basic" ("id", "name", "email", "status") SELECT 1, \'geaw\', \'qjsn\', \'avpy\''];
        yield '#357 INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (2, \'thvv\', 62, 751.2034)' => ['INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (2, \'thvv\', 62, 751.2034)'];
        yield '#357 INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (2, 77, 431.9952, 47)' => ['INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (2, 77, 431.9952, 47)'];
        yield '#357 INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") VALUES (3, \'cgdu\', \'msoj\', \'niwb\')' => ['INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") VALUES (3, \'cgdu\', \'msoj\', \'niwb\')'];
        yield '#396 INSERT INTO "basic" ("id", "name", "email", "status") SELECT 2, \'oosw\', \'xrcd\', \'ucmj\'' => ['INSERT INTO "basic" ("id", "name", "email", "status") SELECT 2, \'oosw\', \'xrcd\', \'ucmj\''];
        yield '#396 INSERT INTO "basic" ("id", "name", "email", "status") VALUES (2, \'czrt\', \'axok\', \'snkn\')' => ['INSERT INTO "basic" ("id", "name", "email", "status") VALUES (2, \'czrt\', \'axok\', \'snkn\')'];
        yield '#396 INSERT INTO "composite_pk" ("order_id", "product_id") VALUES (2, 20)' => ['INSERT INTO "composite_pk" ("order_id", "product_id") VALUES (2, 20)'];
        yield '#396 INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (1, 35, 919.8183, 8)' => ['INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (1, 35, 919.8183, 8)'];
        yield '#396 INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (3, 61, 931.4816, 11)' => ['INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (3, 61, 931.4816, 11)'];
        yield '#396 INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") SELECT 1, \'haaa\', \'hrya\', \'gffy\'' => ['INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") SELECT 1, \'haaa\', \'hrya\', \'gffy\''];
        yield '#413 INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (1, \'ukyy\', 51, 466.0261)' => ['INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (1, \'ukyy\', 51, 466.0261)'];
        yield '#413 INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") SELECT 1, \'ylpg\', \'lmcn\', \'gtpp\'' => ['INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") SELECT 1, \'ylpg\', \'lmcn\', \'gtpp\''];
        yield '#428 INSERT INTO "basic" ("id", "name", "email", "status") SELECT 1, \'kfzw\', \'wgrn\', \'etwx\'' => ['INSERT INTO "basic" ("id", "name", "email", "status") SELECT 1, \'kfzw\', \'wgrn\', \'etwx\''];
        yield '#428 INSERT INTO "basic" ("id", "name", "email", "status") VALUES (1, \'vkbv\', \'ysou\', \'nlud\')' => ['INSERT INTO "basic" ("id", "name", "email", "status") VALUES (1, \'vkbv\', \'ysou\', \'nlud\')'];
        yield '#428 INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (1, \'mqwk\', 98, -874.7033)' => ['INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (1, \'mqwk\', 98, -874.7033)'];
        yield '#428 INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (2, 91, -173.4974, 26)' => ['INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (2, 91, -173.4974, 26)'];
        yield '#428 INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (3, 85, 498.916, 3)' => ['INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (3, 85, 498.916, 3)'];
        yield '#428 INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") VALUES (2, \'xvgz\', \'xqrb\', \'ibho\')' => ['INSERT INTO "text_types" ("id", "col_text", "col_varchar", "col_blob") VALUES (2, \'xvgz\', \'xqrb\', \'ibho\')'];
        yield '#450 INSERT INTO "basic" ("id", "name", "email", "status") SELECT 3, \'lwww\', \'cxpe\', \'slkb\'' => ['INSERT INTO "basic" ("id", "name", "email", "status") SELECT 3, \'lwww\', \'cxpe\', \'slkb\''];
        yield '#450 INSERT INTO "basic" ("id", "name", "email", "status") VALUES (2, \'mbof\', \'jxyy\', \'uwpa\')' => ['INSERT INTO "basic" ("id", "name", "email", "status") VALUES (2, \'mbof\', \'jxyy\', \'uwpa\')'];
        yield '#450 INSERT INTO "basic" ("id", "name", "email", "status") VALUES (3, \'vfqu\', \'enxp\', \'lszb\')' => ['INSERT INTO "basic" ("id", "name", "email", "status") VALUES (3, \'vfqu\', \'enxp\', \'lszb\')'];
        yield '#450 INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (2, \'ovqo\', 64, -655.7361)' => ['INSERT INTO "nullable_heavy" ("id", "col_text", "col_int", "col_real") VALUES (2, \'ovqo\', 64, -655.7361)'];
        yield '#450 INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (1, 63, 627.6701, 43)' => ['INSERT INTO "numeric_types" ("id", "col_int", "col_real", "col_numeric") VALUES (1, 63, 627.6701, 43)'];
        yield '#504 UPDATE items SET name = id' => ['UPDATE items SET name = id'];
        yield '#504 VALUES ( value )' => ['VALUES ( value )'];
        yield '#532 VALUES ( label )' => ['VALUES ( label )'];
        yield '#532 WITH RECURSIVE name AS ( VALUES ( id ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) VALUES ( id )'];
        yield '#532 WITH RECURSIVE name AS ( VALUES ( value ) ) VALUES ( value )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) VALUES ( value )'];
        yield '#532 WITH name AS ( VALUES ( label ) ) UPDATE items SET name = id' => ['WITH name AS ( VALUES ( label ) ) UPDATE items SET name = id'];
        yield '#532 WITH name AS ( VALUES ( value ) ) VALUES ( label )' => ['WITH name AS ( VALUES ( value ) ) VALUES ( label )'];
        yield '#542 REPLACE INTO items VALUES ( value )' => ['REPLACE INTO items VALUES ( value )'];
        yield '#542 WITH RECURSIVE name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( value )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( value )'];
        yield '#542 WITH RECURSIVE name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];
        yield '#542 WITH RECURSIVE name AS ( VALUES ( value ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) VALUES ( id )'];
        yield '#542 WITH name AS ( VALUES ( id ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( id ) ) VALUES ( id )'];
        yield '#542 WITH name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )' => ['WITH name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )'];
        yield '#542 WITH name AS ( VALUES ( label ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( label ) ) VALUES ( id )'];
        yield '#555 INSERT OR IGNORE INTO items VALUES ( id )' => ['INSERT OR IGNORE INTO items VALUES ( id )'];
        yield '#555 UPDATE OR IGNORE items SET "a" = value' => ['UPDATE OR IGNORE items SET "a" = value'];
        yield '#555 UPDATE OR ROLLBACK items SET "a" = value' => ['UPDATE OR ROLLBACK items SET "a" = value'];
        yield '#555 VALUES ( label ) UNION VALUES ( id ) UNION VALUES ( value )' => ['VALUES ( label ) UNION VALUES ( id ) UNION VALUES ( value )'];
        yield '#555 WITH "a" AS ( VALUES ( id ) ) VALUES ( id )' => ['WITH "a" AS ( VALUES ( id ) ) VALUES ( id )'];
        yield '#555 WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( label ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( label ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];
        yield '#555 WITH RECURSIVE name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( label )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( label )'];
        yield '#555 WITH RECURSIVE name AS ( VALUES ( label ) ) UPDATE items SET name = id' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) UPDATE items SET name = id'];
        yield '#555 WITH RECURSIVE name AS ( VALUES ( label ) ) VALUES ( label )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) VALUES ( label )'];
        yield '#555 WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) VALUES ( id )'];
        yield '#555 WITH name AS ( VALUES ( label ) ) , name AS ( VALUES ( id ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( label ) ) , name AS ( VALUES ( id ) ) VALUES ( id )'];
        yield '#555 WITH name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )' => ['WITH name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];
        yield '#555 WITH name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( value )' => ['WITH name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( value )'];
        yield '#555 WITH name AS ( VALUES ( value ) ) UPDATE items SET name = id' => ['WITH name AS ( VALUES ( value ) ) UPDATE items SET name = id'];
        yield '#648 WITH RECURSIVE name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )'];
        yield '#648 WITH RECURSIVE name AS ( VALUES ( value ) ) UPDATE items SET name = id' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) UPDATE items SET name = id'];
        yield '#648 WITH name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( id )' => ['WITH name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( id )'];
        yield '#648 WITH name AS ( VALUES ( value ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( value ) ) VALUES ( id )'];
        yield '#693 WITH RECURSIVE name AS ( VALUES ( id ) ) VALUES ( label )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) VALUES ( label )'];
        yield '#693 WITH name AS ( VALUES ( id ) ) UPDATE items SET name = id' => ['WITH name AS ( VALUES ( id ) ) UPDATE items SET name = id'];
        yield '#693 WITH name AS ( VALUES ( label ) ) VALUES ( label )' => ['WITH name AS ( VALUES ( label ) ) VALUES ( label )'];
        yield '#725 UPDATE items SET name = value' => ['UPDATE items SET name = value'];
        yield '#773 WITH RECURSIVE name AS ( VALUES ( label ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) VALUES ( id )'];
        yield '#832 WITH RECURSIVE name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( id )'];
        yield '#854 WITH name AS ( VALUES ( id ) ) VALUES ( value )' => ['WITH name AS ( VALUES ( id ) ) VALUES ( value )'];
        yield '#867 WITH name AS ( VALUES ( value ) ) VALUES ( value )' => ['WITH name AS ( VALUES ( value ) ) VALUES ( value )'];
        yield '#892 REPLACE INTO items VALUES ( label )' => ['REPLACE INTO items VALUES ( label )'];
        yield '#892 WITH name AS ( VALUES ( label ) ) VALUES ( value )' => ['WITH name AS ( VALUES ( label ) ) VALUES ( value )'];
        yield '#979 WITH RECURSIVE name AS ( VALUES ( id ) ) VALUES ( value )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) VALUES ( value )'];
        yield '#1086 WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )'];
        yield '#1086 WITH name AS ( VALUES ( label ) ) , name AS ( VALUES ( value ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( label ) ) , name AS ( VALUES ( value ) ) VALUES ( id )'];
        yield '#1099 INSERT INTO items VALUES ( value )' => ['INSERT INTO items VALUES ( value )'];
        yield '#1099 WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( id ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( id ) ) VALUES ( id )'];
        yield '#1111 UPDATE OR IGNORE items SET name = value' => ['UPDATE OR IGNORE items SET name = value'];
        yield '#1111 VALUES ( id ) UNION VALUES ( value )' => ['VALUES ( id ) UNION VALUES ( value )'];
        yield '#1111 WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( value ) ) VALUES ( id )'];
        yield '#1111 WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( label ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( label ) ) VALUES ( id )'];
        yield '#1123 WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )'];
        yield '#1135 VALUES ( value ) UNION VALUES ( id )' => ['VALUES ( value ) UNION VALUES ( id )'];
        yield '#1135 WITH RECURSIVE name AS ( VALUES ( id ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )'];
        yield '#1135 WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) VALUES ( id )'];
        yield '#1147 WITH RECURSIVE name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) REPLACE INTO items VALUES ( id )'];
        yield '#1147 WITH RECURSIVE name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( id ) ) , name AS ( VALUES ( value ) ) VALUES ( id )'];
        yield '#1147 WITH RECURSIVE name AS ( VALUES ( label ) ) VALUES ( value )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) VALUES ( value )'];
        yield '#1147 WITH RECURSIVE name AS ( VALUES ( value ) ) VALUES ( label )' => ['WITH RECURSIVE name AS ( VALUES ( value ) ) VALUES ( label )'];
        yield '#1161 UPDATE OR IGNORE items SET name = label' => ['UPDATE OR IGNORE items SET name = label'];
        yield '#1161 WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( id ) ) VALUES ( id )' => ['WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( id ) ) VALUES ( id )'];
        yield '#1174 VALUES ( id ) UNION VALUES ( id )' => ['VALUES ( id ) UNION VALUES ( id )'];
        yield '#1174 VALUES ( label ) UNION VALUES ( value )' => ['VALUES ( label ) UNION VALUES ( value )'];
        yield '#1174 WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( label ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( label ) ) VALUES ( id )'];
        yield '#1174 WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )' => ['WITH name AS ( VALUES ( id ) ) , name AS ( VALUES ( label ) ) REPLACE INTO items VALUES ( id )'];
        yield '#1189 WITH name AS ( VALUES ( value ) ) , name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( id )' => ['WITH name AS ( VALUES ( value ) ) , name AS ( VALUES ( id ) ) REPLACE INTO items VALUES ( id )'];
        yield '#1500 WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( id ) ) VALUES ( id )' => ['WITH RECURSIVE name AS ( VALUES ( label ) ) , name AS ( VALUES ( id ) ) VALUES ( id )'];
        yield '#503 ATTACH refused for its kind where SQLite rejects the token' => ['ATTACH 1_0 AS ?1'];
        yield '#809 ATTACH refused for its kind where SQLite attaches' => ['ATTACH ?1 & ?1 AS ?1'];
        yield '#992 ANALYZE refused for its kind' => ['ANALYZE'];
        yield '#1188 CREATE VIEW refused for its kind' => ["CREATE VIEW 'text' AS WITH 'text' AS ( VALUES ( ?1 ) ) VALUES ( ?1 ) , ( ?1 )"];
    }

    #[DataProvider('providerFuzzFindings')]
    #[CoversNothing]
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testPlatformAgreesWithNativeSqliteOnFuzzFindings(string $sql): void
    {
        $scratch = sys_get_temp_dir() . '/ztd-sqlite-parity-' . getmypid();
        self::assertTrue(is_dir($scratch) || mkdir($scratch, 0777, true));

        (new BehaviorTarget($scratch))->verify($sql, '');
    }

    #[CoversNothing]
    public function testFuzzTargetNamesOnlyARefusalOfWhatZtdNeverSimulatesApart(): void
    {
        $target = new BehaviorTarget(sys_get_temp_dir());

        self::assertSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], $target->rejection(DatabaseException::refusing(UnsupportedSqlException::notSimulated('ANALYZE'))));
        self::assertNotSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], $target->rejection(DatabaseException::refusing(new UnsupportedSqlException('SELECT 1; SELECT 2', 'Multi-statement'))));
        self::assertNotSame(BehaviorTarget::REFUSED_NOT_SIMULATED[1], $target->rejection(DatabaseException::refusing(new UnsupportedSqlException('SELECT', 'Empty or unparseable'))));
    }
}

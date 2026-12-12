<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Transaction;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\AnalyzedSql;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TokenDecoder;
use ZtdQuery\Platform\Sqlite\Sql\Transaction\TransactionCommand;

#[CoversClass(TransactionCommand::class)]
#[UsesClass(TokenDecoder::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\SqliteStatementAnalyzer::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementText::class)]
#[UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Analysis\StatementTokens::class)]
final class TransactionCommandTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array{string|null, string|null}}>
     */
    public static function providerCommands(): iterable
    {
        yield 'begin' => ['BEGIN IMMEDIATE TRANSACTION', ['BEGIN', null]];
        yield 'end' => ['END', ['END', null]];
        yield 'rollback to a quoted savepoint' => ['ROLLBACK TRANSACTION TO SAVEPOINT "a""b"', ['ROLLBACK', 'a"b']];
        yield 'savepoint' => ['SAVEPOINT [s 1]', ['SAVEPOINT', 's 1']];
        yield 'release' => ['RELEASE s', ['RELEASE', 's']];
    }

    /**
     * @param array{string|null, string|null} $expected
     */
    #[DataProvider('providerCommands')]
    public function testReadReturnsTheKeywordAndTheSavepoint(string $sql, array $expected): void
    {
        $command = AnalyzedSql::statement($sql)->tree()->find('cmd')[0];

        self::assertSame($expected, TransactionCommand::read($command));
    }
}

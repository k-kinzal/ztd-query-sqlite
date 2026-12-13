<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Error;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\LexicalException;
use SqlParser\Lexer\Token;
use SqlParser\Parser\SyntaxException;
use ZtdQuery\Exception\ColumnAlreadyExistsException;
use ZtdQuery\Exception\ColumnNotFoundException;
use ZtdQuery\Exception\Database\DatabaseError;
use ZtdQuery\Exception\DuplicateKeyException;
use ZtdQuery\Exception\ForeignKeyViolationException;
use ZtdQuery\Exception\NotNullViolationException;
use ZtdQuery\Exception\TableAlreadyExistsException;
use ZtdQuery\Exception\UnsupportedSqlException;
use ZtdQuery\Platform\Sqlite\Rewrite\Error\SqliteErrors;
use ZtdQuery\Platform\Sqlite\Sql\Value\ColumnStorage;

#[CoversClass(SqliteErrors::class)]
#[UsesClass(ColumnAlreadyExistsException::class)]
#[UsesClass(ColumnNotFoundException::class)]
#[UsesClass(DatabaseError::class)]
#[UsesClass(DuplicateKeyException::class)]
#[UsesClass(ForeignKeyViolationException::class)]
#[UsesClass(NotNullViolationException::class)]
#[UsesClass(TableAlreadyExistsException::class)]
#[UsesClass(UnsupportedSqlException::class)]
final class SqliteErrorsTest extends TestCase
{
    public function testRefusalWordsBrokenConstraintsAsSqliteConstraint(): void
    {
        $errors = new SqliteErrors();

        self::assertEquals(new DatabaseError('23000', 19, 'UNIQUE constraint failed: t.a, t.b'), $errors->refusal(new DuplicateKeyException('INSERT', 't', 'unique_0', ['a' => 1, 'b' => 2])));
        self::assertEquals(new DatabaseError('23000', 19, 'NOT NULL constraint failed: t.c'), $errors->refusal(new NotNullViolationException('INSERT', 't', 'c')));
        self::assertEquals(new DatabaseError('23000', 19, 'FOREIGN KEY constraint failed'), $errors->refusal(ForeignKeyViolationException::of('INSERT', 'c', 'foreign_0', 'p', ['id'], [9])));
    }

    public function testRefusalWordsOtherRefusalsAsSqliteError(): void
    {
        $errors = new SqliteErrors();

        self::assertEquals(new DatabaseError('HY000', 1, 'table t already exists'), $errors->refusal(new TableAlreadyExistsException('CREATE', 't')));
        self::assertEquals(new DatabaseError('HY000', 1, 'duplicate column name: c'), $errors->refusal(new ColumnAlreadyExistsException('ALTER', 't', 'c')));
        self::assertEquals(new DatabaseError('HY000', 1, 'no such column: "c"'), $errors->refusal(new ColumnNotFoundException('ALTER', 't', 'c')));
    }

    public function testRefusalLeavesARefusalNoDatabaseReportsUnworded(): void
    {
        self::assertNull((new SqliteErrors())->refusal(new UnsupportedSqlException('ATTACH DATABASE x AS y')));
    }

    public function testRaisedRefusalReadsTheRefusalOutOfTheMessageOfABadJsonPath(): void
    {
        $message = "bad JSON path: '" . ColumnStorage::RAISED . "23000/19/cannot store TEXT value in INTEGER column t.a'";

        self::assertEquals(new DatabaseError('23000', 19, 'cannot store TEXT value in INTEGER column t.a'), (new SqliteErrors())->raisedRefusal($message));
    }

    public function testRaisedRefusalReadsTheMessageOfReleasesBefore345AndUndoublesQuotes(): void
    {
        $message = "JSON path error near '" . ColumnStorage::RAISED . "HY000/1/it''s'";

        self::assertEquals(new DatabaseError('HY000', 1, "it's"), (new SqliteErrors())->raisedRefusal($message));
    }

    public function testRaisedRefusalIsNullForAMessageOfSqlitesOwn(): void
    {
        self::assertNull((new SqliteErrors())->raisedRefusal("bad JSON path: 'x'"));
    }

    public function testSyntaxQuotesTheTokenTheParserStoppedAt(): void
    {
        $cause = new SyntaxException(new Token(1, 'ID', 'SELEC', 0), [], 'SELEC 1');

        self::assertEquals(new DatabaseError('HY000', 1, 'near "SELEC": syntax error'), SqliteErrors::syntax(new UnsupportedSqlException('SELEC 1', 'Cannot analyze', $cause)));
    }

    public function testSyntaxReportsIncompleteInputAtTheEnd(): void
    {
        $cause = new SyntaxException(new Token(0, '$end', '', 13), [], 'SELECT 1 FROM');

        self::assertSame('incomplete input', SqliteErrors::syntax(new UnsupportedSqlException('SELECT 1 FROM', 'Cannot analyze', $cause))?->message);
    }

    public function testSyntaxReportsAStringNeverClosedAsAnUnrecognizedToken(): void
    {
        $cause = LexicalException::unterminated('string', "SELECT 'abc", 7);

        self::assertSame('unrecognized token: "\'abc"', SqliteErrors::syntax(new UnsupportedSqlException("SELECT 'abc", 'Cannot analyze', $cause))?->message);
    }

    public function testSyntaxReportsAnUnexpectedCharacterAsAnUnrecognizedToken(): void
    {
        $cause = LexicalException::unexpectedCharacter('SELECT # 1', 7);

        self::assertSame('unrecognized token: "#"', SqliteErrors::syntax(new UnsupportedSqlException('SELECT # 1', 'Cannot analyze', $cause))?->message);
    }

    public function testSyntaxIsNullForARefusalTheParserDidNotCause(): void
    {
        self::assertNull(SqliteErrors::syntax(new UnsupportedSqlException('ATTACH DATABASE x AS y')));
    }

    public function testConstraintIsSqliteConstraint(): void
    {
        self::assertEquals(new DatabaseError('23000', 19, 'm'), SqliteErrors::constraint('m'));
    }

    public function testErrorIsSqliteError(): void
    {
        self::assertEquals(new DatabaseError('HY000', 1, 'm'), SqliteErrors::error('m'));
    }
}

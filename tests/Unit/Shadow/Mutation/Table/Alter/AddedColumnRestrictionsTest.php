<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table\Alter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Nullability;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;
use ZtdQuery\Exception\InvalidStatementException;
use ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\Alter\AddedColumnRestrictions;

#[CoversClass(AddedColumnRestrictions::class)]
#[UsesClass(InvalidStatementException::class)]
final class AddedColumnRestrictionsTest extends TestCase
{
    public function testAssertAddableRefusesAUniqueColumn(): void
    {
        $column = new ColumnDeclaration('v', new TypeHint(TypeCategory::Integer, 'INTEGER'), unique: true);

        $this->expectException(InvalidStatementException::class);
        $this->expectExceptionMessage('ZTD Invalid Statement: Cannot add a UNIQUE column');

        (new AddedColumnRestrictions())->assertAddable($column, 'ALTER TABLE t ADD COLUMN v INTEGER UNIQUE');
    }

    public function testAssertAddableAcceptsAPlainColumn(): void
    {
        $column = new ColumnDeclaration('v', new TypeHint(TypeCategory::Integer, 'INTEGER'));

        (new AddedColumnRestrictions())->assertAddable($column, 'ALTER TABLE t ADD COLUMN v INTEGER');

        $this->addToAssertionCount(1);
    }

    public function testAlwaysRefusedRefusesAPrimaryKeyColumn(): void
    {
        $column = new ColumnDeclaration('v', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull, primaryKey: true);

        self::assertSame('Cannot add a PRIMARY KEY column', (new AddedColumnRestrictions())->alwaysRefused($column));
    }

    public function testAlwaysRefusedRefusesAUniqueColumn(): void
    {
        $column = new ColumnDeclaration('v', new TypeHint(TypeCategory::Integer, 'INTEGER'), unique: true);

        self::assertSame('Cannot add a UNIQUE column', (new AddedColumnRestrictions())->alwaysRefused($column));
    }

    public function testAlwaysRefusedAcceptsAPlainColumn(): void
    {
        $column = new ColumnDeclaration('v', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull);

        self::assertNull((new AddedColumnRestrictions())->alwaysRefused($column));
    }

    #[TestWith([true, null, Nullability::Nullable, '1', 'Cannot add a REFERENCES column with non-NULL default value'])]
    #[TestWith([true, null, Nullability::NonNull, '1', 'Cannot add a REFERENCES column with non-NULL default value'])]
    #[TestWith([true, null, Nullability::Nullable, 'CURRENT_TIME', 'Cannot add a REFERENCES column with non-NULL default value'])]
    #[TestWith([true, null, Nullability::Nullable, 'NULL', null])]
    #[TestWith([true, null, Nullability::Nullable, null, null])]
    #[TestWith([true, GeneratedStorage::Virtual, Nullability::Nullable, null, null])]
    #[TestWith([false, null, Nullability::Nullable, '1', null])]
    public function testRefusedWhenPopulatedAndCheckedAnswersTheReferencesRestriction(
        bool $references,
        ?GeneratedStorage $storage,
        Nullability $nullability,
        ?string $default,
        ?string $expected,
    ): void {
        $column = new ColumnDeclaration(
            'v',
            new TypeHint(TypeCategory::Integer, 'INTEGER'),
            $nullability,
            hasDefault: $default !== null,
            generated: $storage !== null,
            defaultExpression: $default,
            generatedStorage: $storage,
        );

        self::assertSame($expected, (new AddedColumnRestrictions())->refusedWhenPopulatedAndChecked($column, $references));
    }

    #[TestWith([null, Nullability::NonNull, null, 'Cannot add a NOT NULL column with default value NULL'])]
    #[TestWith([null, Nullability::NonNull, '(NULL)', 'Cannot add a NOT NULL column with default value NULL'])]
    #[TestWith([null, Nullability::NonNull, 'CURRENT_TIME', 'Cannot add a column with non-constant default'])]
    #[TestWith([null, Nullability::Nullable, '1+1', 'Cannot add a column with non-constant default'])]
    #[TestWith([null, Nullability::NonNull, '7', null])]
    #[TestWith([null, Nullability::Nullable, '1', null])]
    #[TestWith([GeneratedStorage::Stored, Nullability::NonNull, null, 'cannot add a STORED column'])]
    #[TestWith([GeneratedStorage::Virtual, Nullability::NonNull, null, null])]
    public function testRefusedWhenPopulatedAnswersTheFirstRestrictionSqliteChecks(
        ?GeneratedStorage $storage,
        Nullability $nullability,
        ?string $default,
        ?string $expected,
    ): void {
        $column = new ColumnDeclaration(
            'v',
            new TypeHint(TypeCategory::Integer, 'INTEGER'),
            $nullability,
            hasDefault: $default !== null,
            generated: $storage !== null,
            defaultExpression: $default,
            generatedStorage: $storage,
        );

        self::assertSame($expected, (new AddedColumnRestrictions())->refusedWhenPopulated($column));
    }

    #[TestWith(['1', '1'])]
    #[TestWith(['(NULL)', null])]
    #[TestWith([null, null])]
    public function testDefaultOfAnswersTheDefaultUnlessItIsTheLiteralNull(?string $default, ?string $expected): void
    {
        $column = new ColumnDeclaration('v', new TypeHint(TypeCategory::Integer, 'INTEGER'), hasDefault: $default !== null, defaultExpression: $default);

        self::assertSame($expected, (new AddedColumnRestrictions())->defaultOf($column));
    }

    #[TestWith(['NULL', true])]
    #[TestWith(['null', true])]
    #[TestWith(['((NULL))', true])]
    #[TestWith(["'NULL'", false])]
    #[TestWith(['0', false])]
    public function testIsNullTellsTheLiteralNull(string $default, bool $expected): void
    {
        self::assertSame($expected, (new AddedColumnRestrictions())->isNull($default));
    }

    #[TestWith(['1', true])]
    #[TestWith(['-1', true])]
    #[TestWith(['+1', true])]
    #[TestWith(['1.5e3', true])]
    #[TestWith(['.5', true])]
    #[TestWith(['0x10', true])]
    #[TestWith(["'it''s'", true])]
    #[TestWith(["-'a'", true])]
    #[TestWith(["X'00'", true])]
    #[TestWith(['TRUE', true])]
    #[TestWith(['(-(1))', true])]
    #[TestWith(["'a' COLLATE NOCASE", true])]
    #[TestWith(['abc', true])]
    #[TestWith(['"abc"', true])]
    #[TestWith(['[abc]', true])]
    #[TestWith(['CURRENT_TIMESTAMP', false])]
    #[TestWith(['current_date', false])]
    #[TestWith(['(1)+1', false])]
    #[TestWith(['abs(1)', false])]
    public function testIsConstantTellsADefaultSqliteCanStore(string $default, bool $expected): void
    {
        self::assertSame($expected, (new AddedColumnRestrictions())->isConstant($default));
    }

    #[TestWith(['((1))', '1'])]
    #[TestWith([' ( 1 ) ', '1'])]
    #[TestWith(['(1)+(2)', '(1)+(2)'])]
    #[TestWith(['1', '1'])]
    public function testUnwrappedTakesOffOnlyParenthesesEnclosingTheWhole(string $expression, string $expected): void
    {
        self::assertSame($expected, (new AddedColumnRestrictions())->unwrapped($expression));
    }

    #[TestWith(['(1)', true])]
    #[TestWith(['((1)+1)', true])]
    #[TestWith(['(1)+(1)', false])]
    #[TestWith(['(1', false])]
    public function testEnclosesWholeTellsWhetherTheOpeningParenthesisClosesLast(string $expression, bool $expected): void
    {
        self::assertSame($expected, (new AddedColumnRestrictions())->enclosesWhole($expression));
    }
}

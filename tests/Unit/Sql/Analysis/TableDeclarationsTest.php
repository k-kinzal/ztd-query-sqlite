<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Nullability;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\TableDeclarations;
use ZtdQuery\Schema\TableDefinition;

#[CoversClass(TableDeclarations::class)]
final class TableDeclarationsTest extends TestCase
{
    public function testFromDefinitionDeclaresTheColumnsAndKeysTheSessionHolds(): void
    {
        $definition = new TableDefinition(
            ['id', 'email', 'total'],
            ['id' => 'INTEGER', 'email' => 'TEXT'],
            ['id'],
            ['email'],
            ['email_UNIQUE' => ['email']],
            [],
            ['email' => "''"],
            [],
            ['total' => '(id * 2)'],
        );

        $table = (new TableDeclarations())->fromDefinition('users', $definition);

        self::assertSame('users', $table->name->name);
        self::assertSame(RelationKind::BaseTable, $table->kind);
        self::assertTrue($table->complete);
        self::assertSame(['id', 'email', 'total'], array_map(static fn (ColumnDeclaration $column): string => $column->name, $table->columns));
        self::assertSame('INTEGER', $table->columns[0]->type->declaredType);
        self::assertTrue($table->columns[0]->primaryKey);
        self::assertSame(Nullability::NonNull, $table->columns[1]->nullability);
        self::assertTrue($table->columns[1]->hasDefault);
        self::assertTrue($table->columns[2]->generated);
        self::assertSame(['id'], $table->primaryKey);
        self::assertSame(['email'], $table->uniqueConstraints[0]->columns);
        self::assertSame(['rowid', '_rowid_', 'oid'], $table->implicitColumns);
    }

    public function testFromColumnsDeclaresAnIncompleteTable(): void
    {
        $table = (new TableDeclarations())->fromColumns('logs', ['id', 'message']);

        self::assertFalse($table->complete);
        self::assertSame(['id', 'message'], array_map(static fn (ColumnDeclaration $column): string => $column->name, $table->columns));
        self::assertSame(['rowid', '_rowid_', 'oid'], $table->implicitColumns);
    }

    public function testFromViewFieldsDeclaresAViewAndLeavesItOpenForUnnamedFields(): void
    {
        $fields = [
            new Field('id', new Span(0, 2), TypeHint::fromDeclaredType('INTEGER'), Nullability::NonNull),
            new Field(null, new Span(4, 9), TypeHint::unknown(), Nullability::Nullable),
        ];

        $named = (new TableDeclarations())->fromViewFields('v', [$fields[0]], true);
        $open = (new TableDeclarations())->fromViewFields('v', $fields, true);

        self::assertSame(RelationKind::View, $named->kind);
        self::assertTrue($named->complete);
        self::assertSame(Nullability::NonNull, $named->columns[0]->nullability);
        self::assertFalse($open->complete);
        self::assertCount(1, $open->columns);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Sql\Value\CastTypeMapper;

#[CoversClass(CastTypeMapper::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(\ZtdQuery\Platform\Sqlite\Sql\Value\Affinity::class)]
final class CastTypeMapperTest extends TestCase
{
    public function testMapToCastTypeFollowsTheDeclaredTypeNotThePortableFamily(): void
    {
        $mapper = new CastTypeMapper();
        self::assertSame('NUMERIC', $mapper->mapToCastType(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::BOOLEAN, 'BOOL')));
        self::assertSame('NUMERIC', $mapper->mapToCastType(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::DATE, 'DATE')));
        self::assertSame('BLOB', $mapper->mapToCastType(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::UNKNOWN, 'ANY', true)));
        self::assertSame('NUMERIC', $mapper->mapToCastType(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::DECIMAL, 'DECIMAL(8,2)')));
        self::assertSame('BLOB', $mapper->mapToCastType(new \ZtdQuery\Schema\ColumnDeclaration(\ZtdQuery\Schema\ColumnTypeFamily::UNKNOWN, 'BLOB')));
    }

    public function testMapNativeTypeToCastTypeRemovesPrecision(): void
    {
        $mapper = new CastTypeMapper();
        self::assertSame('INTEGER', $mapper->mapNativeTypeToCastType('int(11)'));
        self::assertSame('NUMERIC', $mapper->mapNativeTypeToCastType('decimal(10,2)'));
        self::assertSame('REAL', $mapper->mapNativeTypeToCastType('double'));
        self::assertSame('NUMERIC', $mapper->mapNativeTypeToCastType('uuid'));
        self::assertSame('TEXT', $mapper->mapNativeTypeToCastType('varchar(36)'));
    }

}

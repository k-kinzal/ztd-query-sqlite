<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Value;

use ZtdQuery\Schema\ColumnDeclaration;

/**
 * Maps column types to the SQLite CAST type that gives an expression the column's affinity.
 *
 * The affinity follows from the declared type alone (https://www.sqlite.org/datatype3.html, section 3.1), so the
 * portable family of a column plays no part: a BOOLEAN or DATE column has NUMERIC affinity, as SQLite gives it.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class CastTypeMapper
{
    /**
     * Returns the CAST type for a column type.
     */
    public function mapToCastType(ColumnDeclaration $type): string
    {
        return Affinity::of($type)->value;
    }

    /**
     * Returns the CAST type for a declared type name.
     */
    public function mapNativeTypeToCastType(string $nativeType): string
    {
        return Affinity::ofDeclaredType($nativeType)->value;
    }
}

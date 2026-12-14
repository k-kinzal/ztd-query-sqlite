<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Value;

use ZtdQuery\Schema\ColumnDeclaration;

/**
 * The type affinity of a SQLite column: what the column converts a value written to it into.
 *
 * The affinity follows from the declared type by the rules of https://www.sqlite.org/datatype3.html, section 3.1,
 * applied in order: a type containing "INT" has INTEGER affinity; one containing "CHAR", "CLOB" or "TEXT" has TEXT
 * affinity; one containing "BLOB", or no type, has BLOB affinity; one containing "REAL", "FLOA" or "DOUB" has REAL
 * affinity; any other type has NUMERIC affinity. A column of a STRICT table declared ANY converts nothing
 * (https://www.sqlite.org/stricttables.html), so it has BLOB affinity too.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
enum Affinity: string
{
    case Integer = 'INTEGER';
    case Text = 'TEXT';
    case Blob = 'BLOB';
    case Real = 'REAL';
    case Numeric = 'NUMERIC';

    /**
     * Returns the affinity of a column declared with the type, or BLOB affinity for a column declared without one.
     */
    public static function of(?ColumnDeclaration $type): self
    {
        if ($type === null) {
            return self::Blob;
        }
        if ($type->strict && strcasecmp(trim($type->nativeType, " \n\r\t\v\x00"), 'ANY') === 0) {
            return self::Blob;
        }

        return self::ofDeclaredType($type->nativeType);
    }

    /**
     * Returns the affinity SQLite gives a column declared with the type name.
     */
    public static function ofDeclaredType(string $declaredType): self
    {
        $type = strtoupper($declaredType);

        return match (true) {
            str_contains($type, 'INT') => self::Integer,
            str_contains($type, 'CHAR'), str_contains($type, 'CLOB'), str_contains($type, 'TEXT') => self::Text,
            str_contains($type, 'BLOB'), trim($type, " \n\r\t\v\x00") === '' => self::Blob,
            str_contains($type, 'REAL'), str_contains($type, 'FLOA'), str_contains($type, 'DOUB') => self::Real,
            default => self::Numeric,
        };
    }

    /**
     * Whether the affinity converts text that reads as a number into that number.
     */
    public function isNumeric(): bool
    {
        return $this === self::Integer || $this === self::Numeric || $this === self::Real;
    }
}

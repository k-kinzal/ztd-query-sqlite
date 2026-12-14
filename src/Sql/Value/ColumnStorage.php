<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Value;

use ZtdQuery\Schema\ColumnDeclaration;

/**
 * Renders the SQL that turns a value written to a column into the value the column stores.
 *
 * SQLite converts a value as it stores it, by the column's affinity (https://www.sqlite.org/datatype3.html,
 * section 3): a column of INTEGER or NUMERIC affinity turns text that reads as a number into that number and a
 * REAL that holds a whole number into an INTEGER; one of REAL affinity turns every number into a REAL; one of TEXT
 * affinity turns every number into text; anything else is kept as it was written. A STRICT table refuses what is
 * left of another type than its column's (https://www.sqlite.org/stricttables.html), and the INTEGER PRIMARY KEY
 * of a rowid table refuses anything but an integer (https://www.sqlite.org/lang_createtable.html#rowid).
 *
 * The server decides what each value becomes. Whether text reads as a number is the comparison of the text with
 * its CAST to NUMERIC: a comparison with an operand of NUMERIC affinity applies that affinity to the text, so the
 * two are equal exactly when the column would convert the text. A REAL becomes an INTEGER when it equals its CAST
 * to INTEGER and that integer is neither the smallest nor the largest 64-bit integer, the rule SQLite applies
 * (sqlite3VdbeIntegerAffinity).
 *
 * The value is named more than once, so it has to be an expression without affinity that is evaluated once, such
 * as `+"t"."c"` for a column of a subquery.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class ColumnStorage
{
    /**
     * What a message raised by raise() starts with, ahead of the SQLSTATE and the error code it stands for.
     *
     * A JSON path starts with `$`, so no path the application writes is refused with a message that starts so.
     */
    public const RAISED = 'ZTD-REFUSAL/';

    /**
     * Renders the value the column stores; a strict column fails the statement on a value it refuses.
     */
    public function of(string $value, ?ColumnDeclaration $type, string $table, string $column): string
    {
        $stored = $this->converted($value, Affinity::of($type));

        return $type !== null && $type->strict ? $this->strict($stored, $type->nativeType, $table . '.' . $column) : $stored;
    }

    /**
     * Renders the value a column of the affinity converts the value into.
     */
    public function converted(string $value, Affinity $affinity): string
    {
        return match ($affinity) {
            Affinity::Integer, Affinity::Numeric => $this->numeric($value),
            Affinity::Real => $this->real($value),
            Affinity::Text => $this->text($value),
            Affinity::Blob => $value,
        };
    }

    /**
     * Renders the value a column of INTEGER or NUMERIC affinity stores.
     */
    public function numeric(string $value): string
    {
        return "CASE WHEN typeof($value) = 'text' AND CAST($value AS NUMERIC) = $value THEN "
            . $this->integral("CAST($value AS NUMERIC)")
            . " WHEN typeof($value) = 'real' THEN " . $this->integral($value)
            . " ELSE $value END";
    }

    /**
     * Renders a number as an INTEGER when it is a REAL that holds a whole number SQLite keeps as an integer.
     */
    public function integral(string $number): string
    {
        $integer = "CAST($number AS INTEGER)";

        return "CASE WHEN typeof($number) = 'real' AND $number = $integer"
            . " AND $integer > -9223372036854775807 - 1 AND $integer < 9223372036854775807"
            . " THEN $integer ELSE $number END";
    }

    /**
     * Renders the value a column of REAL affinity stores.
     */
    public function real(string $value): string
    {
        return "CASE WHEN typeof($value) IN ('integer', 'real')"
            . " OR (typeof($value) = 'text' AND CAST($value AS NUMERIC) = $value)"
            . ' THEN CAST(' . $this->numeric($value) . " AS REAL) ELSE $value END";
    }

    /**
     * Renders the value a column of TEXT affinity stores.
     */
    public function text(string $value): string
    {
        return "CASE WHEN typeof($value) IN ('integer', 'real') THEN CAST($value AS TEXT) ELSE $value END";
    }

    /**
     * Renders a stored value of a STRICT table's column, failing the statement when it is of another type.
     *
     * @param string $declaredType The column's type, one of INT, INTEGER, REAL, TEXT, BLOB and ANY
     * @param string $name The table and column, as `table.column`
     */
    public function strict(string $stored, string $declaredType, string $name): string
    {
        $conforms = $this->conforms($stored, $declaredType);
        if ($conforms === null) {
            return $stored;
        }
        $type = strtoupper(trim($declaredType, " \n\r\t\v\x00"));
        $refused = "CASE typeof($stored) WHEN 'integer' THEN 'INT' ELSE upper(typeof($stored)) END";

        return "CASE WHEN $conforms THEN $stored ELSE "
            . $this->raise("'cannot store ' || $refused || " . (new ValueLiteralRenderer())->quoteValue(" value in $type column $name"), '23000', 19)
            . ' END';
    }

    /**
     * Renders whether a stored value is NULL or of the type a STRICT table's column declares.
     *
     * A column declared ANY, or with a type a STRICT table does not know, takes every value, so there is nothing to
     * render for it.
     *
     * @param string $declaredType The column's type, one of INT, INTEGER, REAL, TEXT, BLOB and ANY
     */
    public function conforms(string $stored, string $declaredType): ?string
    {
        $storage = match (strtoupper(trim($declaredType, " \n\r\t\v\x00"))) {
            'INT', 'INTEGER' => 'integer',
            'REAL' => 'real',
            'TEXT' => 'text',
            'BLOB' => 'blob',
            default => null,
        };

        return $storage === null ? null : "typeof($stored) IN ('null', '$storage')";
    }

    /**
     * Renders the value an INTEGER PRIMARY KEY of a rowid table stores, failing the statement unless it is an integer.
     */
    public function rowid(string $value): string
    {
        $number = $this->numeric($value);

        return "CASE WHEN typeof($number) = 'integer' THEN $number ELSE "
            . $this->raise("'datatype mismatch' || substr(typeof($number), 1, 0)", 'HY000', 20) . ' END';
    }

    /**
     * Renders an expression that fails the statement with the message when SQLite evaluates it.
     *
     * A SELECT cannot raise an error of its own, so the message is given as a JSON path, which SQLite refuses with
     * an error that quotes it. The message has to be computed from the row, or SQLite would evaluate the expression
     * once before the first row, and fail the statement whether or not a row reaches it.
     *
     * SQLite reports every such failure as its own error 1, so the path carries, after RAISED, the SQLSTATE and the
     * error code SQLite reports for the refusal it stands for, which is what the statement is refused with.
     *
     * @param string $message SQL computing the message SQLite words the refusal with
     * @param string $sqlState The SQLSTATE PDO reports for the refusal, such as `23000`
     * @param int $code The error code SQLite reports for it, such as 19
     */
    public function raise(string $message, string $sqlState, int $code): string
    {
        return sprintf("json_extract('{}', '%s%s/%d/' || %s)", self::RAISED, $sqlState, $code, $message);
    }
}

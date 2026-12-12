<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Value;

use RuntimeException;
use Stringable;
use ZtdQuery\Platform\CastRenderer;
use ZtdQuery\Platform\ValueRenderer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;

/**
 * Writes a shadow value as the value its column stores, keeping the column's affinity where the value allows.
 *
 * A value is written as the literal of its own storage class: an integer, a REAL, text, or a BLOB for a string
 * that is not text (see {@see self::isText()}). The column's affinity is then applied to it as SQLite applies it
 * on storage (https://www.sqlite.org/datatype3.html), so a REAL that holds a whole number becomes an INTEGER in a
 * column of INTEGER affinity, and an integer becomes text in a column of TEXT affinity.
 *
 * A shadow table is a CTE, and a column of a CTE compares with the affinity of the expression that computes it,
 * not of the column it stands for. A value the affinity stores as its own kind is therefore wrapped in a CAST to
 * the affinity, which changes nothing about the value and gives the CTE column the affinity the declared column
 * has. A value the affinity leaves as it was, such as text in a column of INTEGER affinity, cannot be wrapped,
 * since the CAST would convert it; it is written bare. A column holding such a value compares without affinity.
 */
final class SqliteValueRenderer implements ValueRenderer
{
    /**
     * Binds the dependencies used by this operation.
     */
    public function __construct(private readonly CastRenderer $castRenderer = new SqliteCastRenderer())
    {
    }

    /**
     * Returns render value.
     * @throws RuntimeException
     */
    public function renderValue(mixed $value, ?ColumnDeclaration $type = null): string
    {
        if ($value === null) {
            return $type === null ? 'NULL' : $this->castRenderer->renderNullCast($type);
        }
        if ($type === null && is_bool($value)) {
            return $value ? '1' : '0';
        }
        if ($type === null && is_float($value)) {
            return $this->realLiteral($value);
        }
        if ($type === null && $value instanceof Stringable) {
            return (string) $value;
        }
        if (is_resource($value) && get_resource_type($value) === 'stream') {
            return $this->blobLiteral((new ValueLiteralRenderer())->readStream($value));
        }
        if ($type === null && !is_scalar($value)) {
            throw new RuntimeException('Unsupported value type for CTE shadowing.');
        }
        $value = match (true) {
            is_bool($value) => (int) $value,
            is_scalar($value) => $value,
            $value instanceof Stringable => (string) $value,
            default => serialize($value),
        };

        return $this->scalar($value, Affinity::of($type));
    }

    /**
     * Writes an integer, a REAL or a string as the value a column of the affinity stores.
     *
     * Text that is an integer is written as that integer for a column of numeric affinity, which is what the
     * column converts it into.
     */
    public function scalar(int|float|string $value, Affinity $affinity): string
    {
        $integer = is_string($value) && $affinity->isNumeric() ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if (is_int($integer)) {
            return $this->number($integer, $affinity);
        }

        return is_string($value) ? $this->string($value, $affinity) : $this->number($value, $affinity);
    }

    /**
     * Writes a string as the value a column of the affinity stores.
     *
     * A string that is not text is a BLOB, which no affinity converts. Text that reads as a number is converted by
     * SQLite itself in a column of numeric affinity, and is kept as it is in the others.
     */
    public function string(string $value, Affinity $affinity): string
    {
        if (!$this->isText($value)) {
            return $this->blobLiteral($value);
        }
        $literal = (new ValueLiteralRenderer())->quoteValue($value);

        return match (true) {
            $affinity === Affinity::Text => $this->cast($literal, Affinity::Text->value),
            !$affinity->isNumeric(), !$this->isNumber($value) => $literal,
            $affinity === Affinity::Real => $this->cast((new ColumnStorage())->real($literal), Affinity::Real->value),
            default => $this->cast((new ColumnStorage())->numeric($literal), Affinity::Numeric->value),
        };
    }

    /**
     * Writes an integer or a REAL as the value a column of the affinity stores.
     *
     * A column of INTEGER affinity keeps a REAL that is not a whole number, which a CAST to INTEGER would cut, so
     * such a value is cast to NUMERIC, which compares as INTEGER does and leaves every number as it is.
     */
    public function number(int|float $value, Affinity $affinity): string
    {
        if (is_float($value) && ($affinity === Affinity::Integer || $affinity === Affinity::Numeric) && $this->isWhole($value)) {
            $value = (int) $value;
        }
        if (is_float($value) && $affinity === Affinity::Real && $value === 0.0) {
            $value = 0.0;
        }
        $literal = is_int($value) ? (string) $value : $this->realLiteral($value);

        return match ($affinity) {
            Affinity::Blob => $literal,
            Affinity::Integer => $this->cast($literal, is_int($value) ? Affinity::Integer->value : Affinity::Numeric->value),
            Affinity::Text, Affinity::Real, Affinity::Numeric => $this->cast($literal, $affinity->value),
        };
    }

    /**
     * Wraps a literal in a CAST that leaves its value as it is and gives it the affinity of the type.
     */
    public function cast(string $literal, string $type): string
    {
        return $this->castRenderer->renderCast($literal, new ColumnDeclaration(ColumnTypeFamily::UNKNOWN, $type));
    }

    /**
     * Whether a string is text rather than a BLOB.
     *
     * A driver hands text and a BLOB over alike, as a string, so the storage class is read off the bytes: a string
     * that is valid UTF-8 and holds no control character other than tab, line feed and carriage return is taken to
     * be text, and any other string to be a BLOB.
     */
    public function isText(string $value): bool
    {
        return preg_match('/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F]*\z/u', $value) === 1;
    }

    /**
     * Whether a column of numeric affinity converts the text into a number.
     *
     * The text has to be a number as SQLite reads one (sqlite3AtoF), with nothing else around it but white space:
     * an optional sign, digits with an optional decimal point, at least one digit, and an optional exponent with
     * at least one digit. A hexadecimal integer is not one.
     */
    public function isNumber(string $value): bool
    {
        return preg_match('/\A[ \t\n\x0B\f\r]*[+-]?(?:[0-9]+\.?[0-9]*|\.[0-9]+)(?:[eE][+-]?[0-9]+)?[ \t\n\x0B\f\r]*\z/', $value) === 1;
    }

    /**
     * Whether SQLite keeps a REAL as an INTEGER in a column of INTEGER or NUMERIC affinity: it holds a whole number
     * that is neither the smallest nor the largest 64-bit integer.
     */
    public function isWhole(float $value): bool
    {
        return is_finite($value) && floor($value) === $value
            && $value > -9223372036854775808.0 && $value < 9223372036854775808.0;
    }

    /**
     * Writes a REAL as a literal SQLite reads back as the same value; SQLite has no NaN, and stores it as NULL.
     */
    public function realLiteral(float $value): string
    {
        return match (true) {
            is_nan($value) => 'NULL',
            is_infinite($value) => $value > 0 ? '9e999' : '-9e999',
            default => var_export($value, true),
        };
    }

    /**
     * Writes bytes as a BLOB literal.
     */
    public function blobLiteral(string $value): string
    {
        return "X'" . bin2hex($value) . "'";
    }
}

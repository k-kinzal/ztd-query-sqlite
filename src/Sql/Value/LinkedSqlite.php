<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\Sqlite\Sql\Value;

use PDO;

/**
 * What the SQLite library linked into this process does where its releases differ, found by asking the library.
 *
 * SQLite releases differ in whether a STRICT table checks the value a generated column computes against the
 * column's type, and in the message ALTER TABLE ADD COLUMN gives when a populated STRICT table refuses the generated
 * value of the column added. The version a build reports is no evidence of either: a build can report a release
 * without carrying every change of it. So each is found by running the statement on a private in-memory database:
 * the connection ZTD wraps and the private one link the same library, and the connection ZTD wraps is never touched.
 *
 * @visibility ZtdQuery\Platform\Sqlite
 */
final class LinkedSqlite
{
    /**
     * What the library was found to do, once it has been asked.
     */
    private static ?self $linked = null;

    /**
     * @param bool $checksGenerated Whether a STRICT table refuses a generated value its column cannot store
     * @param string|null $addedGeneratedRefusal The message ALTER TABLE ADD COLUMN fails with when a populated STRICT
     *     table refuses the generated value of the column added, or null when it does not refuse it
     * @param string $addedGeneratedSqlState The SQLSTATE PDO reports with that message
     * @param int $addedGeneratedCode The error code SQLite reports with that message
     */
    public function __construct(
        public readonly bool $checksGenerated,
        public readonly ?string $addedGeneratedRefusal,
        public readonly string $addedGeneratedSqlState = '23000',
        public readonly int $addedGeneratedCode = 19,
    ) {
    }

    /**
     * Answers what the SQLite library linked into this process does, asking it once per process.
     *
     * Without the PDO SQLite driver there is no connection of this library for ZTD to wrap; what SQLite 3.54 does is
     * answered then.
     */
    public static function linked(): self
    {
        if (self::$linked === null) {
            self::$linked = class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true)
                ? self::probe(new PDO('sqlite::memory:'))
                : new self(true, 'constraint failed');
        }

        return self::$linked;
    }

    /**
     * Asks the SQLite library of a connection to an empty database what it does, by running the statements on it.
     *
     * A library without STRICT tables refuses their CREATE TABLE, so there is nothing to check for it.
     */
    public static function probe(PDO $sqlite): self
    {
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
        $strict = $sqlite->exec(
            'CREATE TABLE "stored" ("a" TEXT, "g" INT AS ("a") STORED) STRICT;'
            . ' CREATE TABLE "virtual" ("a" TEXT, "g" INT AS ("a") VIRTUAL) STRICT;'
            . ' CREATE TABLE "populated" ("a" INT) STRICT; INSERT INTO "populated" VALUES (1)',
        ) !== false;
        $checksGenerated = $strict
            && $sqlite->exec('INSERT INTO "stored" ("a") VALUES (\'x\')') === false
            && $sqlite->exec('INSERT INTO "virtual" ("a") VALUES (\'x\')') === false;
        $added = $strict ? $sqlite->exec('ALTER TABLE "populated" ADD COLUMN "b" INT AS ("a" || \'x\')') : 0;
        [$sqlState, $code, $message] = $sqlite->errorInfo() + [null, null, null];
        if ($added !== false || !is_string($message)) {
            return new self($checksGenerated, null);
        }

        return new self($checksGenerated, $message, is_string($sqlState) ? $sqlState : '23000', is_int($code) ? $code : 19);
    }
}

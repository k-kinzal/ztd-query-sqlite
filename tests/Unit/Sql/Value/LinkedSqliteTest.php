<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Value;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Sql\Value\LinkedSqlite;

#[CoversClass(LinkedSqlite::class)]
final class LinkedSqliteTest extends TestCase
{
    public function testLinkedIsWhatTheSqliteOfThisProcessDoesAskedOnce(): void
    {
        $linked = LinkedSqlite::linked();

        self::assertEquals(LinkedSqlite::probe(new PDO('sqlite::memory:')), $linked);
        self::assertSame($linked, LinkedSqlite::linked());
    }

    public function testProbeFindsWhetherAStrictTableRefusesAGeneratedValueItsColumnCannotStore(): void
    {
        $sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $sqlite->exec("CREATE TABLE readings (reading TEXT, value REAL AS (reading || 'x') STORED, doubled INTEGER AS (reading || 'x')) STRICT");
        $refused = $sqlite->exec("INSERT INTO readings (reading) VALUES ('1')") === false;

        self::assertSame($refused, LinkedSqlite::probe(new PDO('sqlite::memory:'))->checksGenerated);
    }

    public function testProbeFindsTheMessageOfAColumnAddedToAPopulatedStrictTableThatRefusesItsGeneratedValue(): void
    {
        $sqlite = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $sqlite->exec('CREATE TABLE readings (reading INTEGER) STRICT; INSERT INTO readings VALUES (7)');
        $sqlite->exec("ALTER TABLE readings ADD COLUMN label BLOB AS (reading || 'x')");

        self::assertSame($sqlite->errorInfo()[2] ?? null, LinkedSqlite::probe(new PDO('sqlite::memory:'))->addedGeneratedRefusal);
    }

    public function testProbeFindsNothingToCheckWhereNoStrictTableCanBeCreated(): void
    {
        $sqlite = new PDO('sqlite::memory:');
        $sqlite->exec('PRAGMA query_only = 1');

        self::assertEquals(new LinkedSqlite(false, null), LinkedSqlite::probe($sqlite));
    }
}

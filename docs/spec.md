# SQLite SQL Specification for ZTD

This document defines how ZTD (Zero Table Dependency) handles SQLite SQL statements. ZTD simulates query results without modifying the physical database by using CTEs to shadow tables and virtualize writes.

**Grammar Reference:** SQLite 3.47.2 official Lemon grammar (`parse.y`). The `cmd` rule defines 40 production alternatives. This spec covers all 40 alternatives. Additionally, the `explain` rule wraps `cmd` to add `EXPLAIN` and `EXPLAIN QUERY PLAN` prefixes.

## Overview

ZTD categorizes SQL statements into three handling modes:

| Mode | Description |
|------|-------------|
| **Rewrite** | Transform the query using CTE shadowing to simulate the operation |
| **Ignored** | Statement has no effect (by design) |
| **Unsupported** | Follows Unsupported SQL behavior (ignore/notice/exception/passthrough) |

> **Note:** SQLite does not have a separate TCL "Ignored" category in the query guard. Transaction statements are classified as unsupported (null from the classifier), not as SKIPPED.

---

## DML (Data Manipulation Language)

Grammar rules: `select` (via `cmd`), `INSERT`/`REPLACE` (via `insert_cmd`), `UPDATE`, `DELETE`

### SELECT (cmd -> select)

| Mode | Behavior |
|------|----------|
| Rewrite | Apply CTE shadowing to inject virtual mutations from ShadowStore |

**Grammar:** `cmd` alternative #11: `select`. The `select` rule expands to `selectnowith` or `with selectnowith`. The `oneselect` rule has 4 alternatives: basic SELECT, VALUES clause, and set operations via `multiselect_op` (UNION, UNION ALL, EXCEPT, INTERSECT).

**Supported Syntax:**
- `SELECT ... FROM ...` - Basic select
- `SELECT ... WHERE ...` - Conditional select
- `SELECT ... JOIN ...` - Join operations (INNER, LEFT, CROSS, NATURAL)
- `SELECT ... GROUP BY ...` - Aggregation
- `SELECT ... HAVING ...` - Aggregate filtering
- `SELECT ... ORDER BY ...` - Sorting
- `SELECT ... LIMIT ... OFFSET ...` - Pagination
- `SELECT ... UNION [ALL] ...` - Set union
- `SELECT ... EXCEPT ...` - Set difference
- `SELECT ... INTERSECT ...` - Set intersection
- `SELECT ... (subquery)` - Subqueries
- `WITH ... SELECT ...` - Common Table Expressions
- `WITH RECURSIVE ... SELECT ...` - Recursive CTEs
- `SELECT ... WINDOW ...` - Window function definitions (SQLite 3.25+)
- `SELECT DISTINCT ...` - Distinct filtering
- `VALUES (...)` - Values expression (standalone)

**Unsupported Syntax:**
- `SELECT ... INTO ...` - Not supported by SQLite

### INSERT (cmd -> with insert_cmd INTO ...)

| Mode | Behavior |
|------|----------|
| Rewrite | Convert to result-select query, store mutation in ShadowStore |

**Grammar:** `cmd` alternatives #16 and #17. Alternative #16: `with insert_cmd INTO xfullname idlist_opt select upsert` (INSERT with values/select). Alternative #17: `with insert_cmd INTO xfullname idlist_opt DEFAULT VALUES returning` (INSERT DEFAULT VALUES). The `insert_cmd` rule has 2 alternatives: `INSERT orconf` and `REPLACE`.

**Transformation:**
```sql
-- Original
INSERT INTO users (id, name) VALUES (1, 'Alice')

-- Transformed (Result Select)
SELECT 1 AS "id", 'Alice' AS "name"
```

When a column converts the values written to it (see [Column Affinity](#column-affinity)), this SELECT becomes a
subquery, and each such column is read from it through the conversion, so that each written expression is evaluated
once:

```sql
-- Schema: users (id INTEGER, name TEXT)
SELECT <id converted to integer> AS "id", <name converted to text> AS "name"
FROM (SELECT 1 AS "id", 'Alice' AS "name") AS "__ztd_stored"
```

**Supported Syntax:**
- `INSERT INTO ... VALUES (...)` - Single row insert
- `INSERT INTO ... VALUES (...), (...)` - Multi-row insert
- `INSERT ... SELECT ...` - Insert from subquery
- `INSERT ... ON CONFLICT ... DO UPDATE SET ...` - Upsert
- `INSERT ... ON CONFLICT ... DO NOTHING` - Skip conflicts
- `INSERT OR REPLACE INTO ...` - Replace on conflict
- `INSERT OR IGNORE INTO ...` - Ignore on conflict
- `INSERT OR ROLLBACK INTO ...` - Rollback on conflict
- `INSERT OR ABORT INTO ...` - Abort on conflict
- `INSERT OR FAIL INTO ...` - Fail on conflict
- `REPLACE INTO ...` - Replace (synonym for INSERT OR REPLACE)
- `WITH ... INSERT ...` - CTE with INSERT
- `INSERT INTO ... DEFAULT VALUES` - Insert defaults only

**SQLite-Specific Conflict Handling (from `orconf` rule):**
```sql
-- INSERT OR REPLACE
INSERT OR REPLACE INTO users (id, name) VALUES (1, 'Bob')
-- Resolved as ReplaceMutation

-- REPLACE INTO (synonym)
REPLACE INTO users (id, name) VALUES (1, 'Bob')
-- Resolved as ReplaceMutation

-- INSERT OR IGNORE
INSERT OR IGNORE INTO users (id, name) VALUES (1, 'Bob')
-- Resolved as InsertMutation with isIgnore=true

-- ON CONFLICT ... DO UPDATE (from `upsert` rule, 6 alternatives)
INSERT INTO users (id, name) VALUES (1, 'Bob')
ON CONFLICT (id) DO UPDATE SET name = excluded.name
-- Resolved as UpsertMutation
```

**Unsupported Syntax:**
- `INSERT ... RETURNING ...` - RETURNING clause (SQLite 3.35+); Result Select approach is used instead

### UPDATE (cmd -> with UPDATE ...)

| Mode | Behavior |
|------|----------|
| Rewrite | Convert to result-select query, store mutation in ShadowStore |

**Grammar:** `cmd` alternatives #14 and #15. Alternative #14: `with UPDATE orconf xfullname indexed_opt SET setlist from where_opt_ret orderby_opt limit_opt` (with ORDER BY/LIMIT). Alternative #15: `with UPDATE orconf xfullname indexed_opt SET setlist from where_opt_ret` (simple).

**Transformation:**
```sql
-- Original
UPDATE users SET name = 'Bob' WHERE id = 1

-- Transformed (Result Select with CTE shadowing)
WITH "users" AS (
  SELECT CAST(1 AS INTEGER) AS "id", CAST('Alice' AS TEXT) AS "name"
)
SELECT 'Bob' AS "name", "users"."id" FROM "users" WHERE id = 1
```

**Supported Syntax:**
- `UPDATE ... SET ... WHERE ...` - Single table update
- `UPDATE ... SET ... ORDER BY ... LIMIT ...` - Limited update
- `UPDATE OR ROLLBACK/ABORT/REPLACE/FAIL/IGNORE ... SET ...` - Conflict resolution (from `orconf` rule)
- `WITH ... UPDATE ...` - CTE with UPDATE
- `UPDATE ... SET ... FROM ...` - Multi-table update (SQLite 3.33+, from `from` rule)

**Unsupported Syntax:**
- `UPDATE ... RETURNING ...` - RETURNING clause (SQLite 3.35+); Result Select approach is used instead

### DELETE (cmd -> with DELETE FROM ...)

| Mode | Behavior |
|------|----------|
| Rewrite | Convert to result-select query, store mutation in ShadowStore |

**Grammar:** `cmd` alternatives #12 and #13. Alternative #12: `with DELETE FROM xfullname indexed_opt where_opt_ret orderby_opt limit_opt` (with ORDER BY/LIMIT). Alternative #13: `with DELETE FROM xfullname indexed_opt where_opt_ret` (simple).

**Transformation:**
```sql
-- Original
DELETE FROM users WHERE id = 1

-- Transformed (Result Select with CTE shadowing)
WITH "users" AS (
  SELECT CAST(1 AS INTEGER) AS "id", CAST('Alice' AS TEXT) AS "name"
)
SELECT "users"."id" AS "id", "users"."name" AS "name" FROM "users" WHERE id = 1
```

**Special Case - DELETE without WHERE (Truncate equivalent):**
```sql
-- Original
DELETE FROM users

-- No transformation needed (acts as TRUNCATE)
-- Returns: SELECT 1 WHERE 0
-- ShadowStore: DeleteMutation clears the table
```

**Supported Syntax:**
- `DELETE FROM ... WHERE ...` - Conditional delete
- `DELETE FROM ... ORDER BY ... LIMIT ...` - Limited delete
- `DELETE FROM ...` - Delete all rows (treated as truncation)
- `WITH ... DELETE ...` - CTE with DELETE

**Unsupported Syntax:**
- `DELETE ... RETURNING ...` - RETURNING clause; Result Select approach is used instead

### TRUNCATE

SQLite does not have a `TRUNCATE TABLE` statement. Use `DELETE FROM table` (without WHERE clause) instead, which ZTD handles as a truncation operation.

---

## DDL (Data Definition Language)

ZTD manages DDL virtually within SchemaRegistry. Physical database schema is never modified.

Grammar rules: SQLite has 14 DDL-related `cmd` alternatives covering tables, indexes, views, triggers, and virtual tables. Only table-related DDL is rewritten, including `CREATE VIRTUAL TABLE ... USING fts5(...)`; all other DDL is unsupported.

### CREATE TABLE (cmd -> create_table create_table_args)

| Mode | Behavior |
|------|----------|
| Rewrite | Register virtual table in SchemaRegistry |

**Grammar:** `cmd` alternative #7: `create_table create_table_args`. The `create_table` rule: `createkw temp TABLE ifnotexists nm dbnm`. The `create_table_args` rule has 2 alternatives: column definitions `LP columnlist conslist_opt RP table_option_set` and `AS select` (CREATE TABLE AS SELECT).

**Supported Syntax:**
- `CREATE TABLE ...` - Create virtual table
- `CREATE TABLE IF NOT EXISTS ...` - Conditional create
- `CREATE TEMPORARY TABLE ...` - Temporary table (treated as normal)
- `CREATE TABLE ... WITHOUT ROWID` - WITHOUT ROWID table (recognized in parsing, from `table_option` rule)

**Unsupported Syntax:**
- `CREATE TABLE ... AS SELECT ...` - Not handled (grammar supports it via `create_table_args`, but mutation resolver does not implement it)

### CREATE VIRTUAL TABLE (cmd -> create_vtab LP vtabarglist RP)

| Mode | Behavior |
|------|----------|
| Rewrite | Register an FTS5 table in SchemaRegistry |

Only the module of a virtual table knows its columns. ZTD reads them for FTS5 only: each argument that is not an option (`name = value`) names a TEXT column, optionally followed by `UNINDEXED`. A full-text match on a shadowed FTS5 table (`table MATCH 'query'`, `table = 'query'`, `column MATCH 'query'`) is evaluated over the shadow rows as a case-insensitive containment test of the query text.

**Unsupported Syntax:** refused as not simulated, before any check that the table exists:
- `CREATE VIRTUAL TABLE ... USING module(...)` for any module other than FTS5, such as FTS3, FTS4 or R-Tree, and for a module SQLite does not have
- `CREATE VIRTUAL TABLE ... USING fts5(...)` with no column, or with an argument that is neither a column nor an option
- `CREATE VIRTUAL TABLE ...` without a module argument list

### ALTER TABLE (cmd -> ALTER TABLE ...)

| Mode | Behavior |
|------|----------|
| Rewrite | Modify virtual table structure in SchemaRegistry |

**Grammar:** `cmd` alternatives #35-#38 define 4 ALTER TABLE operations:
- #35: `ALTER TABLE fullname RENAME TO nm` - Rename table
- #36: `ALTER TABLE add_column_fullname ADD kwcolumn_opt columnname carglist` - Add column
- #37: `ALTER TABLE fullname DROP kwcolumn_opt nm` - Drop column (SQLite 3.35+)
- #38: `ALTER TABLE fullname RENAME kwcolumn_opt nm TO nm` - Rename column (SQLite 3.25+)

**Supported Operations:**
- `ALTER TABLE ... ADD COLUMN ...` - Add virtual column (alternative #36)
- `ALTER TABLE ... ADD ...` - Add column (COLUMN keyword optional, from `kwcolumn_opt` rule)
- `ALTER TABLE ... DROP COLUMN ...` - Drop virtual column (alternative #37, SQLite 3.35+)
- `ALTER TABLE ... DROP ...` - Drop column (COLUMN keyword optional)
- `ALTER TABLE ... RENAME TO ...` - Rename virtual table (alternative #35)
- `ALTER TABLE ... RENAME COLUMN ... TO ...` - Rename column (alternative #38, SQLite 3.25+)
- `ALTER TABLE ... RENAME ... TO ...` - Rename column (without COLUMN keyword)

`ADD COLUMN` refuses the columns SQLite refuses to add, with SQLite's own message in an `InvalidStatementException`:
a `PRIMARY KEY` or `UNIQUE` column always; and, when the table holds a row, a `REFERENCES` column with a default
other than NULL (only while the connection's `foreign_keys` setting is on; this refusal is a database error that
quotes SQLite's message), a `NOT NULL` column whose default is NULL, a column whose default is not a constant (such as
`CURRENT_TIMESTAMP` or an expression in parentheses), and a `STORED` generated column. A refused statement leaves the
table as it was.

**Design Decision:** SQLite's ALTER TABLE is intentionally limited compared to MySQL/PostgreSQL. The grammar defines exactly 4 operations and ZTD supports all of them. Operations not listed above throw `UnsupportedSqlException`.

### DROP TABLE (cmd -> DROP TABLE ...)

| Mode | Behavior |
|------|----------|
| Rewrite | Remove virtual table from SchemaRegistry |

**Grammar:** `cmd` alternative #8: `DROP TABLE ifexists fullname`.

**Supported Syntax:**
- `DROP TABLE ...`
- `DROP TABLE IF EXISTS ...`

### Other DDL (Unsupported)

All non-table DDL follows Unsupported SQL behavior. The complete list from the grammar:

| # | Grammar Production | SQL Statement | Category |
|---|-------------------|---------------|----------|
| **Index** | | | |
| #18 | `createkw uniqueflag INDEX ifnotexists nm dbnm ON nm LP sortlist RP where_opt` | `CREATE [UNIQUE] INDEX ...` | Index |
| #19 | `DROP INDEX ifexists fullname` | `DROP INDEX ...` | Index |
| **View** | | | |
| #9 | `createkw temp VIEW ifnotexists nm dbnm eidlist_opt AS select` | `CREATE [TEMP] VIEW ...` | View |
| #10 | `DROP VIEW ifexists fullname` | `DROP VIEW ...` | View |
| **Trigger** | | | |
| #27 | `createkw trigger_decl BEGIN trigger_cmd_list END` | `CREATE TRIGGER ...` | Trigger |
| #28 | `DROP TRIGGER ifexists fullname` | `DROP TRIGGER ...` | Trigger |
| **Virtual Table** | | | |
| #39 | `create_vtab` | `CREATE VIRTUAL TABLE ...` | Virtual Table |
| #40 | `create_vtab LP vtabarglist RP` | `CREATE VIRTUAL TABLE ... USING module(args)` | Virtual Table |

---

## TCL (Transaction Control Language)

Grammar rules: `cmd` alternatives #1-#6

| Mode | Behavior |
|------|----------|
| Unsupported | Transaction statements are not classified by the query guard |

**Design Decision:** Unlike MySQL and PostgreSQL where TCL is explicitly classified as SKIPPED, SQLite's query guard does not recognize TCL statements. They are treated as unsupported and follow the configured Unsupported SQL behavior.

**Grammar alternatives (6 total):**
- #1: `BEGIN transtype trans_opt` - Begin transaction (from `transtype` rule: DEFERRED, IMMEDIATE, EXCLUSIVE, or empty)
- #2: `COMMIT trans_opt` - Commit transaction (also END)
- #3: `ROLLBACK trans_opt` - Rollback transaction
- #4: `SAVEPOINT nm` - Create savepoint
- #5: `RELEASE savepoint_opt nm` - Release savepoint
- #6: `ROLLBACK trans_opt TO savepoint_opt nm` - Rollback to savepoint

**Unrecognized Statements:**
- `BEGIN` / `BEGIN TRANSACTION` / `BEGIN DEFERRED/IMMEDIATE/EXCLUSIVE`
- `COMMIT` / `END` / `END TRANSACTION`
- `ROLLBACK` / `ROLLBACK TRANSACTION`
- `SAVEPOINT ...` / `RELEASE SAVEPOINT ...` / `ROLLBACK TO SAVEPOINT ...`

---

## DCL (Data Control Language)

SQLite does not have DCL statements. There is no GRANT, REVOKE, or user management in SQLite.

---

## Utility Statements

### PRAGMA (cmd alternatives #22-#26)

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior (ignore/notice/exception/passthrough) |

**Grammar:** 5 `cmd` alternatives for PRAGMA:
- #22: `PRAGMA nm dbnm` - Query pragma (e.g., `PRAGMA table_info`)
- #23: `PRAGMA nm dbnm EQ nmnum` - Set pragma with `=` (e.g., `PRAGMA journal_mode = WAL`)
- #24: `PRAGMA nm dbnm LP nmnum RP` - Set pragma with `()` (e.g., `PRAGMA journal_mode(WAL)`)
- #25: `PRAGMA nm dbnm EQ minus_num` - Set pragma with negative value
- #26: `PRAGMA nm dbnm LP minus_num RP` - Set pragma with negative value in parentheses

> **Note:** Schema reflection is performed via `sqlite_master` and PRAGMA queries internally by `SqliteSchemaReflector`, not through user-facing SQL.

### EXPLAIN (explain rule)

| Mode | Behavior |
|------|----------|
| Unsupported | Follows Unsupported SQL behavior |

**Grammar:** The `explain` rule wraps `cmd` with 2 alternatives:
- `EXPLAIN` - Explain query plan
- `EXPLAIN QUERY PLAN` - Detailed query plan

### Maintenance

| # | Grammar Production | SQL Statement | Mode | Notes |
|---|-------------------|---------------|------|-------|
| #20 | `VACUUM vinto` | `VACUUM` | Unsupported | Database compaction |
| #21 | `VACUUM nm vinto` | `VACUUM schema_name` | Unsupported | Named database compaction |
| #31 | `REINDEX` | `REINDEX` | Unsupported | Rebuild all indexes |
| #32 | `REINDEX nm dbnm` | `REINDEX table_or_index` | Unsupported | Rebuild specific index |
| #33 | `ANALYZE` | `ANALYZE` | Unsupported | Collect statistics for all |
| #34 | `ANALYZE nm dbnm` | `ANALYZE table_or_index` | Unsupported | Collect statistics for specific table |

### Database Attachment

| # | Grammar Production | SQL Statement | Mode | Notes |
|---|-------------------|---------------|------|-------|
| #29 | `ATTACH database_kw_opt expr AS expr key_opt` | `ATTACH DATABASE file AS name` | Unsupported | Attach external database |
| #30 | `DETACH database_kw_opt expr` | `DETACH DATABASE name` | Unsupported | Detach external database |

---

## Complete Grammar Coverage

The following table maps all 40 `cmd` alternatives to their ZTD handling mode:

| # | Grammar Production | SQL Statement | Mode | Category |
|---|-------------------|---------------|------|----------|
| 1 | `BEGIN transtype trans_opt` | `BEGIN [DEFERRED\|IMMEDIATE\|EXCLUSIVE] [TRANSACTION]` | Unsupported | TCL |
| 2 | `COMMIT trans_opt` | `COMMIT [TRANSACTION]` / `END [TRANSACTION]` | Unsupported | TCL |
| 3 | `ROLLBACK trans_opt` | `ROLLBACK [TRANSACTION]` | Unsupported | TCL |
| 4 | `SAVEPOINT nm` | `SAVEPOINT name` | Unsupported | TCL |
| 5 | `RELEASE savepoint_opt nm` | `RELEASE [SAVEPOINT] name` | Unsupported | TCL |
| 6 | `ROLLBACK trans_opt TO savepoint_opt nm` | `ROLLBACK [TRANSACTION] TO [SAVEPOINT] name` | Unsupported | TCL |
| 7 | `create_table create_table_args` | `CREATE [TEMP] TABLE ...` | **Rewrite** | DDL |
| 8 | `DROP TABLE ifexists fullname` | `DROP TABLE [IF EXISTS] name` | **Rewrite** | DDL |
| 9 | `createkw temp VIEW ...` | `CREATE [TEMP] VIEW ...` | Unsupported | DDL |
| 10 | `DROP VIEW ifexists fullname` | `DROP VIEW [IF EXISTS] name` | Unsupported | DDL |
| 11 | `select` | `SELECT ...` / `VALUES (...)` | **Rewrite** | DML |
| 12 | `with DELETE FROM ... orderby limit` | `[WITH ...] DELETE FROM ... ORDER BY ... LIMIT ...` | **Rewrite** | DML |
| 13 | `with DELETE FROM ...` | `[WITH ...] DELETE FROM ... [WHERE ...]` | **Rewrite** | DML |
| 14 | `with UPDATE orconf ... orderby limit` | `[WITH ...] UPDATE [OR ...] ... ORDER BY ... LIMIT ...` | **Rewrite** | DML |
| 15 | `with UPDATE orconf ...` | `[WITH ...] UPDATE [OR ...] ... SET ... [WHERE ...]` | **Rewrite** | DML |
| 16 | `with insert_cmd INTO ... select upsert` | `[WITH ...] INSERT/REPLACE INTO ... VALUES/SELECT ... [ON CONFLICT ...]` | **Rewrite** | DML |
| 17 | `with insert_cmd INTO ... DEFAULT VALUES` | `[WITH ...] INSERT INTO ... DEFAULT VALUES` | **Rewrite** | DML |
| 18 | `createkw uniqueflag INDEX ...` | `CREATE [UNIQUE] INDEX ...` | Unsupported | DDL |
| 19 | `DROP INDEX ifexists fullname` | `DROP INDEX [IF EXISTS] name` | Unsupported | DDL |
| 20 | `VACUUM vinto` | `VACUUM [INTO file]` | Unsupported | Utility |
| 21 | `VACUUM nm vinto` | `VACUUM schema [INTO file]` | Unsupported | Utility |
| 22 | `PRAGMA nm dbnm` | `PRAGMA name` | Unsupported | Utility |
| 23 | `PRAGMA nm dbnm EQ nmnum` | `PRAGMA name = value` | Unsupported | Utility |
| 24 | `PRAGMA nm dbnm LP nmnum RP` | `PRAGMA name(value)` | Unsupported | Utility |
| 25 | `PRAGMA nm dbnm EQ minus_num` | `PRAGMA name = -value` | Unsupported | Utility |
| 26 | `PRAGMA nm dbnm LP minus_num RP` | `PRAGMA name(-value)` | Unsupported | Utility |
| 27 | `createkw trigger_decl BEGIN ... END` | `CREATE TRIGGER ...` | Unsupported | DDL |
| 28 | `DROP TRIGGER ifexists fullname` | `DROP TRIGGER [IF EXISTS] name` | Unsupported | DDL |
| 29 | `ATTACH database_kw_opt expr AS expr key_opt` | `ATTACH [DATABASE] file AS name` | Unsupported | Utility |
| 30 | `DETACH database_kw_opt expr` | `DETACH [DATABASE] name` | Unsupported | Utility |
| 31 | `REINDEX` | `REINDEX` | Unsupported | Utility |
| 32 | `REINDEX nm dbnm` | `REINDEX name` | Unsupported | Utility |
| 33 | `ANALYZE` | `ANALYZE` | Unsupported | Utility |
| 34 | `ANALYZE nm dbnm` | `ANALYZE name` | Unsupported | Utility |
| 35 | `ALTER TABLE fullname RENAME TO nm` | `ALTER TABLE ... RENAME TO ...` | **Rewrite** | DDL |
| 36 | `ALTER TABLE ... ADD kwcolumn_opt columnname carglist` | `ALTER TABLE ... ADD [COLUMN] ...` | **Rewrite** | DDL |
| 37 | `ALTER TABLE fullname DROP kwcolumn_opt nm` | `ALTER TABLE ... DROP [COLUMN] ...` | **Rewrite** | DDL |
| 38 | `ALTER TABLE fullname RENAME kwcolumn_opt nm TO nm` | `ALTER TABLE ... RENAME [COLUMN] ... TO ...` | **Rewrite** | DDL |
| 39 | `create_vtab` | `CREATE VIRTUAL TABLE ...` | Unsupported | DDL |
| 40 | `create_vtab LP vtabarglist RP` | `CREATE VIRTUAL TABLE ... USING module(args)` | **Rewrite** for FTS5, Unsupported for any other module | DDL |

**Additional:** `explain` rule wraps `cmd`:
| | `EXPLAIN cmd` | `EXPLAIN ...` | Unsupported | Utility |
| | `EXPLAIN QUERY PLAN cmd` | `EXPLAIN QUERY PLAN ...` | Unsupported | Utility |

**Summary:** 14 Rewrite (#40 for FTS5 only) + 0 Ignored + 26 Unsupported = 40 total (+ 2 EXPLAIN wrappers).

---

## Multiple Statements

| Mode | Behavior |
|------|----------|
| Rewrite | Process each statement sequentially via `rewriteMultiple()` |

**Grammar:** The `input` -> `cmdlist` -> `ecmd` -> `cmdx` chain handles semicolon-separated statements. `cmdlist` is recursive: `cmdlist ecmd | ecmd`. Each `ecmd` is `SEMI | cmdx SEMI | explain cmdx SEMI`.

**Supported:**
```sql
SELECT 1; SELECT 2
INSERT INTO t VALUES (1); UPDATE t SET x = 2
```

**Result:** `MultiRewritePlan` containing individual `RewritePlan` for each statement.

**Result Retrieval:** Use `nextRowset()` to iterate through result sets.

**Parser Note:** The SQLite parser handles single-quoted strings (with `''` escaping), double-quoted identifiers (with `""` escaping), backtick-quoted identifiers, bracket-quoted identifiers (`[name]`), line comments (`--`), and block comments (`/* */`) when splitting statements by semicolons.

---

## CTE Shadowing Details (SQLite-Specific)

### UNION ALL Chains

SQLite uses `SELECT ... UNION ALL SELECT ...` chains for all multi-row CTEs:

```sql
WITH "users" AS (
  SELECT CAST(1 AS INTEGER) AS "id", CAST('Alice' AS TEXT) AS "name"
  UNION ALL
  SELECT CAST(2 AS INTEGER) AS "id", CAST('Bob' AS TEXT) AS "name"
)
SELECT * FROM "users"
```

**Design Decision:** Unlike PostgreSQL (which uses `VALUES` clause) and MySQL (which uses `UNION ALL`), SQLite uses `UNION ALL` chains. SQLite does not use `AS MATERIALIZED` since SQLite's CTE implementation does not inline CTEs by default (pre-3.35) and the keyword is not supported.

### Empty CTEs

For tables with no fixture data:

```sql
WITH "users" AS (SELECT CAST(NULL AS INTEGER) AS "id", CAST(NULL AS TEXT) AS "name" WHERE 0)
```

Note: SQLite uses `WHERE 0` instead of PostgreSQL's `WHERE FALSE`.

### Identifier Quoting

SQLite supports multiple quoting styles. ZTD uses double-quote identifiers (`"identifier"`), which is the SQL standard:

```sql
-- Table name: my table
SELECT * FROM "my table"
```

The parser also recognizes backtick-quoted (`` `identifier` ``) and bracket-quoted (`[identifier]`) identifiers when reading, but generates double-quoted identifiers for output.

---

## Type Mapping

### Column Affinity

SQLite does not give a column a type. It gives the column an affinity, read from the declared type by the
[rules of SQLite](https://www.sqlite.org/datatype3.html#determination_of_column_affinity), and the affinity decides
how a value is converted when it is stored. ZTD reads the affinity from the declared type in the same way, and does
not use the portable `ColumnTypeFamily` for it:

| Declared type | Affinity | Rule |
|---------------|----------|------|
| contains `INT` | `INTEGER` | 1 |
| contains `CHAR`, `CLOB` or `TEXT` | `TEXT` | 2 |
| contains `BLOB`, or no type | `BLOB` (none) | 3 |
| contains `REAL`, `FLOA` or `DOUB` | `REAL` | 4 |
| anything else (`NUMERIC`, `DECIMAL`, `BOOLEAN`, `DATE`, `DATETIME`, `JSON`, `STRING`, ...) | `NUMERIC` | 5 |

A column of a `STRICT` table declared `ANY` converts nothing.

**Writes.** Every value an INSERT, UPDATE or upsert writes is converted as the column converts it on storage:

- `INTEGER` and `NUMERIC`: text that is a well-formed number becomes that number (`'42'` and `'42.0'` become the
  integer 42, `'4.5'` the REAL 4.5; `' 42 '` too, but not `'0x10'` or `'abc'`), and a REAL that is a whole number
  within the 64-bit range becomes an integer.
- `REAL`: integers and text that is a well-formed number become REAL.
- `TEXT`: integers and REALs become text.
- `BLOB` (none): nothing is converted.
- BLOBs and NULL are never converted.

The conversion is evaluated by SQLite itself, around the written expression, so it holds for literals, bound
parameters, expressions, values read from other columns and rows of `INSERT ... SELECT`. Generated columns are
converted by the affinity of their own column. They are computed when an INSERT or UPDATE writes a row, over the
values the row stores and over the generated columns they read, so `RETURNING` gives what SQLite stores; they are
computed again when the row is read. `RETURNING` of an upsert whose `DO UPDATE` changes a row still gives the
generated values the row had before the update; a later read gives the new ones.

**Reads.** A shadowed row is written into the CTE as the value stored. A value of the column's own kind is wrapped in a
`CAST` to the affinity, which changes nothing but gives the CTE column the affinity, so a comparison such as
`WHERE id = '42'` converts `'42'` as it would against the table:

```sql
-- Schema: users (id INTEGER, name TEXT, active BOOLEAN, data BLOB)
WITH "users" AS (
  SELECT CAST(1 AS INTEGER) AS "id", CAST('Alice' AS TEXT) AS "name", CAST(1 AS NUMERIC) AS "active", X'00ff' AS "data"
)
```

A value the column stores as another kind (text in an `INTEGER` column, for example) is written without a `CAST`.

**Bytes.** PDO returns a BLOB and a TEXT value as the same PHP string. ZTD writes a string back as text when it is
valid UTF-8 without control characters other than tab, line feed and carriage return, and as a BLOB otherwise. A BLOB
whose bytes are such text (`x'3432'`, for example) is therefore read back as the text `'42'`, and converted as text.

### STRICT Tables

In a `STRICT` table, a value that is not of the declared type after conversion (`INT`, `INTEGER`, `REAL`, `TEXT`,
`BLOB`) fails the statement with the message SQLite gives: `cannot store TEXT value in INTEGER column readings.value`.
A column declared `ANY` keeps every value as it is given. The message is raised from the generated SELECT and reported
as SQLite reports it, with SQLSTATE `23000` and driver code 19.

A value refused on any row fails the whole statement, including when it is not the first row of a multi-row `INSERT`,
`INSERT ... SELECT`, `UPDATE` or upsert. The statement is reported as failed in every PDO error mode (an exception, a
warning, or `false` with `errorInfo()`), and the session keeps none of the rows the statement wrote.

Two orderings differ from SQLite:

- SQLite checks whether the `INTEGER PRIMARY KEY` of a rowid table is already taken before it checks the types, and
  checks `UNIQUE` indexes after. A row whose rowid is taken is therefore never type-checked when `OR IGNORE`,
  `ON CONFLICT DO NOTHING` or `DO UPDATE` resolves the conflict, and otherwise fails with
  `UNIQUE constraint failed: t.id`. ZTD checks the types first, so it refuses such a row with the type error.
- Inside an explicit transaction, SQLite may keep the rows a multi-row `UPDATE` changed before a row it refuses, when
  the type check is the only check the statement can fail. ZTD keeps none of them.

The generated columns of a `STRICT` table, `VIRTUAL` or `STORED`, are computed when a row is written, over the
values the row stores, and refused in the same way when the column cannot store the value. This holds for the row an
INSERT writes, the row an UPDATE leaves, and the row the `DO UPDATE` of an upsert leaves. A column added to a
`STRICT` table with `ALTER TABLE ... ADD COLUMN` is strict too.

SQLite releases differ here: SQLite 3.51.0 started to check generated columns this way ("Enforce STRICT typing on
computed columns", https://sqlite.org/changes.html), and an earlier SQLite stores what the expression computes,
converted by the column's affinity. The version a build reports does not settle it, so ZTD asks the SQLite linked
into the process: once per process, it runs the statements on a private in-memory database (never on the connection
it wraps) and writes the check only where they are refused. Without the PDO SQLite driver it assumes they are.

When the table holds rows, a column added to a `STRICT` table is checked against each of them, as SQLite checks it.
A default the column cannot store fails the statement with `type mismatch on DEFAULT`. A generated value it cannot
store fails it with the message the linked SQLite gives, found in the same way: `constraint failed` on SQLite 3.54,
`type mismatch on DEFAULT` on SQLite 3.46.

### Primary Keys and NULL

Following SQLite, a primary key column is `NOT NULL` only when it is declared so, or the table is `STRICT` or
`WITHOUT ROWID`. Any other primary key may hold NULL, and several rows may hold it.

The `INTEGER PRIMARY KEY` of a rowid table is the rowid. Given NULL, it takes the next rowid, as if it were not given:
one more than the largest rowid the table holds when the row is inserted, counting the rows the same statement
inserted before it. `INSERT INTO t (id) VALUES (NULL), (20), (NULL)` into a table whose largest rowid is 10 gives 11, 20
and 21, in `VALUES` lists and in `INSERT ... SELECT` alike. Given text or a REAL that converts to an integer, it
holds that integer; given anything else, or updated to NULL, the statement fails with `datatype mismatch`, raised in
the same way as the STRICT errors.

SQLite tells rows apart by their rowid, which the shadow does not hold. An UPDATE or DELETE finds the rows it changes
by the primary key when no column of the key can be NULL, and otherwise, as for a table without a primary key, by all
the columns that are not generated. Rows that share a NULL key are therefore changed one by one. Rows that agree on
every such column cannot be told apart by a statement that does not read the rowid, so each is changed once, and
which of them makes no difference.

### Native Type to ColumnTypeFamily Mapping

| SQLite Native Type | ColumnTypeFamily |
|-------------------|------------------|
| `INT`, `INTEGER`, `TINYINT`, `SMALLINT`, `MEDIUMINT`, `BIGINT`, `INT2`, `INT8` | `INTEGER` |
| `REAL`, `DOUBLE`, `DOUBLE PRECISION`, `FLOAT` | `FLOAT` |
| `DECIMAL`, `NUMERIC` | `DECIMAL` |
| `CHAR`, `CHARACTER`, `VARCHAR`, `VARYING CHARACTER`, `NCHAR`, `NATIVE CHARACTER`, `NVARCHAR` | `STRING` |
| `TEXT`, `CLOB` | `TEXT` |
| `BOOLEAN`, `BOOL` | `BOOLEAN` |
| `BLOB` | `BINARY` |
| `DATE` | `DATE` |
| `TIME` | `TIME` |
| `DATETIME` | `DATETIME` |
| `TIMESTAMP` | `TIMESTAMP` |
| `JSON` | `JSON` |

---

## Error Handling

### Error Classification

SQLite errors are classified using error codes and message patterns:

| Error Code | Meaning | Classification |
|------------|---------|----------------|
| `1` (SQLITE_ERROR) | General SQL error | Schema error (if message matches) |

**Message Pattern Matching:**
- `no such table: ...` - Schema error
- `no such column: ...` - Schema error
- `table ... has no column named ...` - Schema error

### Schema Errors

#### Non-existent Table

| Operation | Detection | Behavior |
|-----------|-----------|----------|
| SELECT FROM unknown_table | ZTD | `UnknownSchemaException` |
| INSERT INTO unknown_table | ZTD | `UnknownSchemaException` |
| UPDATE unknown_table | ZTD | `UnknownSchemaException` |
| DELETE FROM unknown_table | ZTD | `UnknownSchemaException` |
| DROP TABLE unknown_table | ZTD | `UnknownSchemaException` |
| ALTER TABLE unknown_table | ZTD | `UnknownSchemaException` |

An `INSERT` into a table the session does not know is reported as `UnknownSchemaException` and handled as configured by `unknownSchemaBehavior`, also in a session that knows no table yet: passed through, SQLite refuses it itself (`no such table`). ZTD never simulates rows into a table nothing declared.

#### Dropped Table

A table dropped or renamed in the session is gone for the session under its old name, whatever the physical database still holds under it. A statement that reads or writes it (`SELECT`, `INSERT`, `UPDATE`, `DELETE`, also through a join or a subquery) is refused whatever `unknownSchemaBehavior` says, as SQLite refuses a table that does not exist: `no such table: <name>` (SQLSTATE `HY000`, result code 1). The refusal is a `RemovedTableException`, which carries the SQLSTATE and the result code. A later `CREATE TABLE` of the name creates an empty table.

#### Table/Column Already Exists

| Operation | Detection | Behavior |
|-----------|-----------|----------|
| CREATE TABLE existing_table | ZTD | `TableAlreadyExistsException` |
| CREATE TABLE IF NOT EXISTS | ZTD | No action (table already exists) |

### CHECK Constraints

| Scenario | Detection | Behavior |
|----------|-----------|----------|
| INSERT, UPDATE, upsert or INSERT OR REPLACE writing a row that breaks a constraint | Database | Refused: `CHECK constraint failed: <name>` (SQLSTATE `23000`, result code 19) |
| ALTER TABLE ADD COLUMN whose constraint a row of the table breaks | Database | Refused: `CHECK constraint failed` (SQLSTATE `HY000`, result code 1) |
| A constraint whose condition is NULL for the row | Database | The row is kept, as SQLite keeps it |
| INSERT OR IGNORE or UPDATE OR IGNORE writing a row that breaks a constraint | Database | The row is left out, or left as it was, as SQLite leaves it; an upsert's update that breaks one is still refused, as SQLite refuses it |
| ALTER TABLE DROP COLUMN of a column a constraint names | ZTD | Refused: `error in table <table> after drop column: no such column: <column>` |

**Design Decision:** ZTD does not interpret the condition itself. ZTD asks the database about each row a statement writes, as SQLite checks it: after the row's NOT NULL columns and before its keys, and for the row an upsert proposes even when it conflicts. The statement is refused for the first row, in the order ZTD writes the rows, that breaks a constraint. The rows of a statement are asked about together, with one query over the shadowed table when none of them breaks one. SQLite evaluates the constraints in declaration order and reports the first one a row breaks; ZTD asks in that order and reports the same name. A refused statement leaves the session as it was.

A constraint is reported by the name SQLite gives it: the name of the last `CONSTRAINT <name>` before it in the same column definition, or before it in the table constraints since the last comma; otherwise the text of its condition. `ALTER TABLE ... RENAME COLUMN` renames the column in the conditions, as SQLite rewrites them. The constraints of a table the session did not create are read from the physical table.

### Data Type Errors

ZTD converts written values by the column's affinity, and refuses the values SQLite refuses, as described in
[Column Affinity](#column-affinity), [STRICT Tables](#strict-tables) and [Primary Keys and NULL](#primary-keys-and-null).

**Example:**
```sql
-- Schema: users (id INTEGER, name TEXT, active BOOLEAN)
-- Original
INSERT INTO users (id, name, active) VALUES ('123', 'Alice', '1')

-- Stored: id = 123 (integer), name = 'Alice' (text), active = 1 (integer)
```

### Schema Reflection

SQLite schema is reflected via `sqlite_master`:

- **CREATE statements:** `SELECT sql FROM sqlite_master WHERE type='table' AND name=?`
- **All tables:** `SELECT name, sql FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'`

The original `CREATE TABLE` SQL is stored directly in `sqlite_master.sql`, so no reconstruction is needed (unlike PostgreSQL).

---

### Constraint Checks

The database only runs the SELECT a write is turned into, so ZTD checks the rows that SELECT produces against the constraints the table declares before it keeps them.

| Statement | Checks | Refusal |
|-----------|--------|---------|
| `INSERT` | NOT NULL, primary key and every UNIQUE constraint | `NotNullViolationException`, `DuplicateKeyException` |
| `UPDATE` | NOT NULL, primary key and every UNIQUE constraint, row by row | `NotNullViolationException`, `DuplicateKeyException` |
| `ON CONFLICT (target) DO NOTHING` | A row conflicting on the target is skipped; NOT NULL and every other key still apply | `NotNullViolationException`, `DuplicateKeyException` |
| `ON CONFLICT (target) DO UPDATE` | A row that conflicts on nothing the target names is inserted and checked like an `INSERT`; the updated row must not repeat any key another row holds | `NotNullViolationException`, `DuplicateKeyException` |
| `INSERT OR IGNORE` | A row that breaks NOT NULL or repeats a key is left out | - |
| `INSERT OR REPLACE`, `REPLACE` | The rows a row would collide with on a key are deleted, one row after another, so a later row of the statement replaces an earlier one; a NULL in a NOT NULL column with a default is written as the default, and one in a column without a default is refused | `NotNullViolationException` |
| `UPDATE OR IGNORE` | A row that breaks any of these is left unchanged and not counted | - |
| `UPDATE OR REPLACE` | The rows a row would collide with on a key are deleted; a NULL in a NOT NULL column without a default is refused, and one with a default is unsupported | `NotNullViolationException`, `UnsupportedSqlException` |

The conflict target picks the one key a conflict is resolved on; a row colliding on any other key is refused, as SQLite refuses it. `OR ABORT`, `OR FAIL` and `OR ROLLBACK` refuse the statement and leave every row as it was, though SQLite keeps the rows `OR FAIL` changed before the failing one. Which primary keys take NULL is described in [Primary Keys and NULL](#primary-keys-and-null).

The affected row count is the count SQLite's `changes()` gives: each row a statement inserts, writes by REPLACE or updates through `ON CONFLICT DO UPDATE` counts once, whether the update changes the row or not. The rows a REPLACE deletes to make room for a row are not counted, and neither are the rows `OR IGNORE` or `DO NOTHING` leaves out.

An `UPDATE` is checked row by row, in the order the rows are read back, as SQLite checks it: each row is compared with the table as the rows before it left it, so `UPDATE t SET id = id + 1` is refused when a row takes a key that a later row still holds, while `UPDATE t SET id = id - 1` is accepted. The row being updated is found by the row key it had, so it never collides with itself. A refused statement leaves every row as it was.

---

## Unsupported SQL Handling

When an unsupported SQL statement is executed, behavior depends on configuration.

### Behavior Modes

| Mode | Description |
|------|-------------|
| `ignore` | Silently ignore, return empty result |
| `notice` | Log warning, continue with empty result |
| `exception` | Throw `UnsupportedSqlException` |
| `passthrough` | Execute against real database as-is |

### Per-Statement Configuration

| Pattern | Behavior | Reason |
|---------|----------|--------|
| `PRAGMA ...` | `passthrough` or `ignore` | SQLite configuration |
| `CREATE INDEX` | `ignore` | Index management not needed in tests |
| `BEGIN/COMMIT/ROLLBACK` | `passthrough` | Transaction management |
| Default | `ignore` | Fallback for unspecified patterns |

---

## Limitations

1. **No TRUNCATE TABLE** - Use `DELETE FROM table` (without WHERE) instead. ZTD treats this as a truncation.
2. **No multi-table DELETE** - SQLite only supports single-table DELETE (no USING clause).
3. **No RIGHT/FULL OUTER JOIN** - SQLite does not support RIGHT or FULL OUTER JOIN (LEFT JOIN and CROSS JOIN are supported).
4. **No RETURNING clause** - ZTD uses Result Select Query approach instead.
5. **No AS MATERIALIZED** - SQLite does not support the `MATERIALIZED` keyword in CTEs (unlike PostgreSQL).
6. **No VALUES clause in CTEs** - Multi-row CTEs use `UNION ALL` chains instead.
7. **No CREATE TABLE ... AS SELECT** - Grammar supports it but mutation resolver does not implement it.
8. **TCL not ignored** - Unlike MySQL/PostgreSQL, transaction statements are treated as unsupported, not silently ignored.
9. **Limited ALTER TABLE** - Only ADD COLUMN, DROP COLUMN, RENAME TABLE, and RENAME COLUMN are supported (all 4 grammar alternatives).
10. **No stored procedures / functions** - SQLite has no server-side programming.
11. **Triggers** - Not simulated.
12. **Type affinity** - A BLOB whose bytes are valid text is read back as text (see [Column Affinity](#column-affinity)).
13. **Virtual tables** - Only FTS5 tables are simulated (see [CREATE VIRTUAL TABLE](#create-virtual-table-cmd---create_vtab-lp-vtabarglist-rp)). FTS3, FTS4, R-Tree and other modules are refused as not simulated.

---

## Design Principles

1. **Zero Physical Impact** - All operations are virtual; physical tables are never modified
2. **SQL as Pure Functions** - Input (fixtures) and output (query results) only, no side effects
3. **Real Database Engine** - Uses actual SQLite database for SQL parsing, type inference, and query execution
4. **CTE-Based Isolation** - Tables are shadowed with CTEs, not mocked
5. **Simplicity** - Complex features (triggers, views, virtual tables other than FTS5) are out of scope
6. **Type Conversion by Affinity** - Written values are converted by the column affinity SQLite reads from the declared type
7. **Result Select over RETURNING** - Consistent cross-platform approach; does not rely on SQLite 3.35+ `RETURNING`

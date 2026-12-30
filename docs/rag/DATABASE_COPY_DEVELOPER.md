# Copying a database to another engine: developer guide

`db:copy` moves the data of the default connection into a freshly migrated connection of another engine. It exists to run the same schema and the same rows on every supported database, for comparisons and for reproducing an engine-specific bug with real data. It is a development tool, not a production migration path between engines.

## How it works

1. `DatabaseCopier` refuses a target that is the same database as the source (same driver, host, port and database; the same connection with another `--set=database=` is fine, the source then runs under a second name) and a non-local target without `--force`, replaces the configuration of the named target connection with the `--set` overrides for the run and runs `migrate:fresh` on it, so the schema is the one the current migrations build for that engine.
2. Unless `--no-migrate`, it runs `migrate` on the source (pending migrations only, never fresh: its rows are what is copied) and `migrate:fresh` on the target, so both sides are at the version of the code. A migration that edits a create migration in place does not change a database that already ran it: such a source keeps its old columns, and only the columns present on both sides are copied.
3. It lists the tables that exist on both sides, minus `core.db_copy.skip_tables`, `--except` and what `--only` leaves out. A source table with no target counterpart is reported as not copied.
4. `LoadMode::begin()` switches foreign keys and triggers off for the load. PostgreSQL: `session_replication_role = replica`. Oracle: `ALTER TABLE ... DISABLE CONSTRAINT` for every foreign key and `DISABLE ALL TRIGGERS` for every table with one, undone with `ENABLE` at the end (a constraint the copied rows violate is reported and fails the run). MySQL and MariaDB: foreign key checks off, and every trigger of the schema dropped for the load with its definition kept (`SHOW CREATE TRIGGER`) and created again at the end; one that cannot be created again fails the run. SQL Server: `NOCHECK CONSTRAINT` for every enabled foreign key and `DISABLE TRIGGER` for every enabled table trigger (the preset triggers are `INSTEAD OF` or derive version rows, so both kinds must be off), undone with `WITH CHECK CHECK CONSTRAINT` and `ENABLE TRIGGER`; one already disabled before the copy stays disabled. SQLite: the schema builder's foreign key switch.
5. `TableOrder` sorts the target tables by foreign key. With the keys off the order does not matter for correctness, but a family without a switch needs it and refuses a cycle.
6. `TableCopier` empties each target table (children first), reads the source in chunks keyed on the single primary key when there is one, converts each value with `ValueConverter` by the type of the target column, and writes the chunk in a transaction. A generated column is skipped. On SQL Server `IDENTITY_INSERT` is on for the table while its rows are written (through `PDO::exec`: a prepared `SET` lasts only for its own statement), an insert holds at most 1000 rows and 2000 bound values, and a `uniqueidentifier` read from the source is lower-cased, because SQL Server returns it in upper case. A spatial column is read with `ST_AsText` and rebuilt on the target with `ST_GeomFromText`; where the target has no such column (Oracle, Db2, SQL Server) nothing is written, latitude and longitude carry the point.
7. `SequenceSync` moves identity counters to the highest id copied: `setval` on PostgreSQL, `START WITH LIMIT VALUE` on Oracle identity columns. MySQL, SQL Server and SQLite follow the highest id by themselves.
8. The report holds the source and target row count of every table; any difference, any failed table and any constraint that could not be enabled again make the command fail.

## Adding an engine

Add its family name to `LoadMode` (how to switch constraints and triggers off and on), to `SequenceSync` (identity counters) and to `ValueConverter` if it stores booleans, JSON or vectors differently. Add one converter test per rule, and run the command against a container of the engine before writing it down as supported.

## Known limits

- A full load into an empty schema: no incremental copy, no schema translation, no masking.
- Large `LOB` values travel through PHP memory one row at a time on Oracle and Db2.

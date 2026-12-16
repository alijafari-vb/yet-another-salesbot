# MariaDB fixture schema catalog

Four independent empty databases were bootstrapped using the corresponding tree's `table.php`, PHP 8.2.35 and MariaDB 11.4.14 on an isolated Docker network. This catalog describes the resulting fresh schema. Historical upgrade paths and the rolled-back installation can produce a different schema. In particular, V1's explicit maintenance migrations for person, rename and ownership are tested separately.

| Tree | Tables | Columns | Index parts | FK parts | Triggers | Events |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| 5ff56945 | 88 | 1149 | 339 | 1 | 41 | 0 |
| 982cf236 | 89 | 1157 | 344 | 1 | 41 | 0 |
| ff3021e9 | 89 | 1158 | 344 | 1 | 41 | 0 |
| 53c7f494 | 89 | 1158 | 344 | 1 | 41 | 0 |

- [Main catalog](main.tsv), [predecessor delta](old.diff), [V1 delta](v1.diff), [integration delta](next.diff).
- Table fields are name, engine and collation. Column fields are table, ordinal, name, type, nullable, SHA-256 prefix of the default expression or `<none>`, collation, and extra. Index fields are table, index name, unique status, ordinal, column, prefix length, and type. FK fields are table, constraint, ordinal, column, referenced table, and referenced column. Triggers are table, name, timing and event. No record data, credential values or trigger bodies are included.
- Reproduce by running `table.php` in a fresh **isolated fixture** with blank installation config and `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` pointing to disposable MariaDB. Read `information_schema.TABLES`, `COLUMNS`, `STATISTICS`, `KEY_COLUMN_USAGE`, `TRIGGERS` and `EVENTS` for that schema. Sort by binary table/name and ordinal. Keep the network isolated: Legacy `table.php` attempts to register a Telegram webhook during schema setup. The outbound attempt was denied by the fixture network. On older trees the first blank run also reports an FX pricing bootstrap attempt before `invoice` exists. The schema capture succeeded and this is a catalog of the resulting state, with neither integration implied.

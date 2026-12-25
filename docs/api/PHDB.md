# PHDB API

Source: `library/PHDB.php`  
SHA-256: `c2ef736ab5731ff0f7ffa427a91be348c8b71e036a2982ad75b4529a63721a26`

Classes: `PHDB`, `PHDB_Query`, `PHDB_Result`, `PHDB_Driver`, `PHDB_SqliteDriver`, `PHDB_PgsqlDriver`, `PHDB_Studio`

## Public methods

### `static timestamps(bool $enabled = true): void`

Enable or disable opt-in automatic created_at / updated_at timestamps on insert/update.

### `static enableQueryLog(bool $enabled = true): void`

Enable or disable in-memory query profiling & logging.

### `static getQueryLog(): array`

Return recorded query log entries (SQL, timing in ms, driver, status).

### `static flushQueryLog(): void`

Clear recorded query log entries.

### `static error()`

Retrieve the last error message encountered.

### `static id()`

Get the ID generated from the last INSERT query.

### `static affected()`

Get the number of affected rows in the last query.

### `static checker(): array`

Performs a read-only database availability check without creating or

### `static connect()`

Connect to the database.

### `static disconnect()`

Disconnect from the database.

### `static querySystem(string $query, array $params = [])`

See executable source and call sites for the behavioral contract.

### `static query(string $query, array $params = [], bool $single = false)`

The Ultimate Auto-Healing, Bulletproof Query Executor.

### `static fast(string $query, array $params = [], string|array $columns = '*'): \Generator`

Stream a database result one row at a time without buffering the full

### `static first(string $query, array $params = []): ?array`

Execute a SELECT and return its first row, or null when no row matches.

### `static scalar(string $query, array $params = []): mixed`

Execute a SELECT and return the first value from its first row.

### `static save(string $table, array $data, mixed $uniqueKeys = null)`

Smart Save: Insert, Update, or Skip.

### `static insert(string $table, array $data, bool $overwrite = false)`

Insert a record into the database.

### `static batchInsert(string $table, array $data, bool $overwrite = false)`

Insert multiple records in a single query with optional overwrite

### `static update(string $table, array $data, array $where = [])`

Update records in the database based on specified conditions.

### `static delete(string $table, array $where = [], bool $allow_all = false)`

Delete records from the database based on specified conditions.

### `static select(string $table, string $columns = '*', array $where = [], ?int $limit = null, ?int $offset = null, ?string $orderBy = null, ?string $groupBy = null, ?array $joins = null, bool $distinct = false)`

Select records from the database based on specified conditions.

### `static find(string $table, $id, string $columns = '*')`

Find a record by its primary key (ID).

### `static specificSelect(string $query, array $params = [])`

Perform a specific selection from the database.

### `static getValue(string $table, string $column, array $where = [])`

Get a single value from the database.

### `static getSpecificValue(string $query, array $params = [])`

Get a specific value from the database.

### `static addDB(string $dbname, string $collation = 'utf8mb4_unicode_ci')`

Create a database manually (Utility function).

### `static createTable(string $table_name, array $columns, mixed $sync = true)`

Create or fully synchronize a table from one schema definition.

### `static dropTable(string $table_name)`

Drop a table from the database.

### `static alterTable(string $table_name, array $changes)`

Alter a table in the database.

### `static truncateTable(string $table_name)`

Truncate a table in the database.

### `static findBy(string $table, string $columns = '*', array $conditions = [], ?int $limit = null, ?int $offset = null)`

Find records in the database based on specific conditions.

### `static search(string $table, string $columns = '*', array|string $conditions = [], ?int $limit = null, ?int $offset = null, ?string $orderBy = null, ?string $groupBy = null, ?array $joins = null)`

Search records in the database based on specified conditions.

### `static columns(string $table, string|array|null $filter = null, string|array|null $skip = null)`

Get the available columns from a specified table in the database.

### `static deleteBy(string $table, array $conditions)`

Delete records from the database based on specific conditions.

### `static paginate(string $table, string $columns = '*', array $where = [], int $page = 1, int $per_page = 10)`

Paginate results with total count information

### `static sum(string $table, string $column, array $where = [])`

Get sum of a column safely.

### `static avg(string $table, string $column, array $where = [])`

Get average of a column safely.

### `static max(string $table, string $column, array $where = [])`

Get maximum value of a column safely.

### `static min(string $table, string $column, array $where = [])`

Get minimum value of a column safely.

### `static count(string $table, string|array|null $column = null, array|null $conditions = null): int`

Count records safely.

### `static exists(string $table, array $where = [])`

Check if a record exists in the database.

### `static api(string $table, string|array $columns = '*', array $where = [], array $options = [], bool $return = false)`

Serving JSON API responses instantly with Smart Pagination & Formatting.

### `static transaction(callable $callback)`

Execute operations within a database transaction.

### `static clean(string $table, array $options = [])`

See executable source and call sites for the behavioral contract.

### `static array_get(string $table, string $column, array $where, $key = null, $default = null)`

Gets a value from a column containing array-like data.

### `static array_set(string $table, string $column, array $where, $key = null, $value = null, bool $force = false)`

Sets a value in a column containing array-like data.

### `static primaryKey(string $table): string`

Helper method to get primary key column name

### `static close()`

Close the database connection.

### `static table(string $table): PHDB_Query`

Start a fluent, prepared Query Builder on any table across mysqli/sqlite/pgsql.

### `static quoteName(string $identifier): string`

Quote a single identifier or table.column expression safely for the active driver.

### `static relate(string $table, string $relation, array $spec): void`

Register a relation on a table for eager loading via with() / loadRelations().

### `static hasOne(string $table, string $relation, string $relatedTable, ?string $foreignKey = null, string $localKey = 'id'): void`

See executable source and call sites for the behavioral contract.

### `static hasMany(string $table, string $relation, string $relatedTable, ?string $foreignKey = null, string $localKey = 'id'): void`

See executable source and call sites for the behavioral contract.

### `static belongsTo(string $table, string $relation, string $relatedTable, ?string $foreignKey = null, string $ownerKey = 'id'): void`

See executable source and call sites for the behavioral contract.

### `static belongsToMany(string $table, string $relation, string $relatedTable, string $pivotTable, ?string $pivotLocalKey = null, ?string $pivotForeignKey = null, string $localKey = 'id', string $relatedKey = 'id'): void`

See executable source and call sites for the behavioral contract.

### `static clearRelations(): void`

See executable source and call sites for the behavioral contract.

### `static tables(): array`

List database tables across mysqli, sqlite, and pgsql in normalized form.

### `static indexes(string $table): array`

Inspect table indexes across mysqli, sqlite, and pgsql.

### `static createIndex(string $table, string|array $columns, ?string $indexName = null, bool $unique = false): bool`

Create a single or composite index (optionally unique) across mysqli/sqlite/pgsql.

### `static dropIndex(string $table, string $indexName): bool`

Drop an index cleanly across mysqli, sqlite, and pgsql.

### `static increment(string $table, string $column, int|float $amount = 1, array $where = [], array $extra = []): bool`

Atomically increment a numeric column for matching rows.

### `static decrement(string $table, string $column, int|float $amount = 1, array $where = [], array $extra = []): bool`

Atomically decrement a numeric column for matching rows.

### `static softDelete(string $table, array $where, string $column = 'deleted_at'): bool`

Soft-delete matching rows by setting a nullable timestamp column (default: deleted_at).

### `static restore(string $table, array $where, string $column = 'deleted_at'): bool`

Restore soft-deleted rows by clearing the deleted_at timestamp column to NULL.

### `static loadRelations(string $table, array $rows, array $relations): array`

Batch eager-load registered relations onto a result set (supports nested 'posts.comments' dot chains).

### `static diffSchema(string $table, array $columns): array`

Inspect table schema differences safely without modifying tables or data.

### `static syncSafe(string $table, array $columns, bool $allowDrop = false): array`

Non-destructive schema synchronization: creates missing table or adds missing

### `static appliedMigrations(): array`

List tracked schema migrations applied through PHDB::applyMigration().

### `static applyMigration(string $name, callable $up): array`

Apply a named migration once inside a transaction if not already recorded.

### `static rollbackMigration(string $name, callable $down): array`

Roll back a previously applied migration cleanly using its down callback.

### `static studioHandler(array $input = []): array`

Handle DevTools Data Studio AJAX actions (phdb_*). Debug-mode protected.

### `static studioMarkup(string $dataUrl = ''): string`

Render the Enterprise Data Studio HTML UI for DevTools Data tab.

### `static studioCss(): string`

Return scoped CSS for the DevTools Data Studio workspace.

### `static studioScript(string $dataUrl = ''): string`

Return self-contained JS controller for the DevTools Data Studio workspace.

### `__construct(string $table)`

See executable source and call sites for the behavioral contract.

### `select(string|array $columns = '*'): self`

See executable source and call sites for the behavioral contract.

### `distinct(bool $enabled = true): self`

See executable source and call sites for the behavioral contract.

### `where(string $column, mixed $operatorOrValue, mixed $value = null): self`

See executable source and call sites for the behavioral contract.

### `orWhere(string $column, mixed $operatorOrValue, mixed $value = null): self`

See executable source and call sites for the behavioral contract.

### `whereIn(string $column, array $values, string $boolean = 'AND', bool $notIn = false): self`

See executable source and call sites for the behavioral contract.

### `whereNotIn(string $column, array $values): self`

See executable source and call sites for the behavioral contract.

### `orWhereIn(string $column, array $values): self`

See executable source and call sites for the behavioral contract.

### `whereBetween(string $column, mixed $min, mixed $max, string $boolean = 'AND', bool $not = false): self`

See executable source and call sites for the behavioral contract.

### `whereNull(string $column, bool $notNull = false): self`

See executable source and call sites for the behavioral contract.

### `whereNotNull(string $column): self`

See executable source and call sites for the behavioral contract.

### `withoutTrashed(string $column = 'deleted_at'): self`

See executable source and call sites for the behavioral contract.

### `onlyTrashed(string $column = 'deleted_at'): self`

See executable source and call sites for the behavioral contract.

### `whereFullText(string|array $columns, string $query): self`

See executable source and call sites for the behavioral contract.

### `whereGroup(callable $callback, string $boolean = 'AND'): self`

See executable source and call sites for the behavioral contract.

### `orWhereGroup(callable $callback): self`

See executable source and call sites for the behavioral contract.

### `join(string $table, string $first, string $operator, string $second, string $type = 'INNER'): self`

See executable source and call sites for the behavioral contract.

### `leftJoin(string $table, string $first, string $operator, string $second): self`

See executable source and call sites for the behavioral contract.

### `groupBy(string|array $columns): self`

See executable source and call sites for the behavioral contract.

### `having(string $column, mixed $operatorOrValue, mixed $value = null): self`

See executable source and call sites for the behavioral contract.

### `orderBy(string $column, string $direction = 'ASC'): self`

See executable source and call sites for the behavioral contract.

### `limit(int $limit): self`

See executable source and call sites for the behavioral contract.

### `offset(int $offset): self`

See executable source and call sites for the behavioral contract.

### `with(string ...$relations): self`

See executable source and call sites for the behavioral contract.

### `lockForUpdate(): self`

See executable source and call sites for the behavioral contract.

### `sharedLock(): self`

See executable source and call sites for the behavioral contract.

### `toSql(): array`

See executable source and call sites for the behavioral contract.

### `get(): array`

See executable source and call sites for the behavioral contract.

### `stream(): \Generator`

See executable source and call sites for the behavioral contract.

### `chunk(int $size, callable $callback): int`

See executable source and call sites for the behavioral contract.

### `first(): ?array`

See executable source and call sites for the behavioral contract.

### `value(string $column, mixed $default = null): mixed`

See executable source and call sites for the behavioral contract.

### `count(): int`

See executable source and call sites for the behavioral contract.

### `exists(): bool`

See executable source and call sites for the behavioral contract.

### `paginate(int $page = 1, int $perPage = 15): array`

See executable source and call sites for the behavioral contract.

### `insert(array $data): bool`

See executable source and call sites for the behavioral contract.

### `upsert(array $data, bool $overwrite = true): bool`

See executable source and call sites for the behavioral contract.

### `firstOrCreate(array $where, array $defaults = []): ?array`

See executable source and call sites for the behavioral contract.

### `updateOrCreate(array $where, array $values = []): ?array`

See executable source and call sites for the behavioral contract.

### `increment(string $column, int|float $amount = 1, array $extra = []): bool`

See executable source and call sites for the behavioral contract.

### `decrement(string $column, int|float $amount = 1, array $extra = []): bool`

See executable source and call sites for the behavioral contract.

### `update(array $data): bool`

See executable source and call sites for the behavioral contract.

### `softDelete(string $column = 'deleted_at'): bool`

See executable source and call sites for the behavioral contract.

### `restore(string $column = 'deleted_at'): bool`

See executable source and call sites for the behavioral contract.

### `delete(bool $allowAll = false): bool`

See executable source and call sites for the behavioral contract.

### `__construct(public readonly bool $isSelect, public readonly array $rows = [], public readonly int $affected = 0, public readonly int|string|null $insertId = null,)`

See executable source and call sites for the behavioral contract.

### `name(): string`

See executable source and call sites for the behavioral contract.

### `isAvailable(): bool`

See executable source and call sites for the behavioral contract.

### `connect(array $config): void`

See executable source and call sites for the behavioral contract.

### `isConnected(): bool`

See executable source and call sites for the behavioral contract.

### `disconnect(): void`

See executable source and call sites for the behavioral contract.

### `run(string $sql, array $params = []): PHDB_Result`

See executable source and call sites for the behavioral contract.

### `stream(string $sql, array $params = []): \Generator`

See executable source and call sites for the behavioral contract.

### `quoteIdentifier(string $name): string`

See executable source and call sites for the behavioral contract.

### `tableExists(string $table): bool`

See executable source and call sites for the behavioral contract.

### `columns(string $table): array`

See executable source and call sites for the behavioral contract.

### `primaryKey(string $table): string`

See executable source and call sites for the behavioral contract.

### `uniqueConstraints(string $table): array`

See executable source and call sites for the behavioral contract.

### `normalizeColumn(string $mysqlDefinition): string`

See executable source and call sites for the behavioral contract.

### `createTableSql(string $table, array $definitions): string`

See executable source and call sites for the behavioral contract.

### `begin(): void`

See executable source and call sites for the behavioral contract.

### `commit(): void`

See executable source and call sites for the behavioral contract.

### `rollback(): void`

See executable source and call sites for the behavioral contract.

### `probe(array $config): array`

See executable source and call sites for the behavioral contract.

### `fullTextCondition(array $quotedColumns, string $query): array`

See executable source and call sites for the behavioral contract.

### `name(): string`

See executable source and call sites for the behavioral contract.

### `isAvailable(): bool`

See executable source and call sites for the behavioral contract.

### `connect(array $config): void`

See executable source and call sites for the behavioral contract.

### `isConnected(): bool`

See executable source and call sites for the behavioral contract.

### `disconnect(): void`

See executable source and call sites for the behavioral contract.

### `run(string $sql, array $params = []): PHDB_Result`

See executable source and call sites for the behavioral contract.

### `stream(string $sql, array $params = []): \Generator`

See executable source and call sites for the behavioral contract.

### `quoteIdentifier(string $name): string`

See executable source and call sites for the behavioral contract.

### `tableExists(string $table): bool`

See executable source and call sites for the behavioral contract.

### `columns(string $table): array`

See executable source and call sites for the behavioral contract.

### `primaryKey(string $table): string`

See executable source and call sites for the behavioral contract.

### `uniqueConstraints(string $table): array`

See executable source and call sites for the behavioral contract.

### `normalizeColumn(string $mysqlDefinition): string`

See executable source and call sites for the behavioral contract.

### `createTableSql(string $table, array $definitions): string`

See executable source and call sites for the behavioral contract.

### `begin(): void`

See executable source and call sites for the behavioral contract.

### `commit(): void`

See executable source and call sites for the behavioral contract.

### `rollback(): void`

See executable source and call sites for the behavioral contract.

### `probe(array $config): array`

See executable source and call sites for the behavioral contract.

### `fullTextCondition(array $quotedColumns, string $query): array`

See executable source and call sites for the behavioral contract.

### `name(): string`

See executable source and call sites for the behavioral contract.

### `isAvailable(): bool`

See executable source and call sites for the behavioral contract.

### `connect(array $config): void`

See executable source and call sites for the behavioral contract.

### `isConnected(): bool`

See executable source and call sites for the behavioral contract.

### `disconnect(): void`

See executable source and call sites for the behavioral contract.

### `run(string $sql, array $params = []): PHDB_Result`

See executable source and call sites for the behavioral contract.

### `stream(string $sql, array $params = []): \Generator`

See executable source and call sites for the behavioral contract.

### `quoteIdentifier(string $name): string`

See executable source and call sites for the behavioral contract.

### `tableExists(string $table): bool`

See executable source and call sites for the behavioral contract.

### `columns(string $table): array`

See executable source and call sites for the behavioral contract.

### `primaryKey(string $table): string`

See executable source and call sites for the behavioral contract.

### `uniqueConstraints(string $table): array`

See executable source and call sites for the behavioral contract.

### `normalizeColumn(string $mysqlDefinition): string`

See executable source and call sites for the behavioral contract.

### `createTableSql(string $table, array $definitions): string`

See executable source and call sites for the behavioral contract.

### `begin(): void`

See executable source and call sites for the behavioral contract.

### `commit(): void`

See executable source and call sites for the behavioral contract.

### `rollback(): void`

See executable source and call sites for the behavioral contract.

### `probe(array $config): array`

See executable source and call sites for the behavioral contract.

### `fullTextCondition(array $quotedColumns, string $query): array`

See executable source and call sites for the behavioral contract.

### `static purgeLegacySecretsFile(): void`

See executable source and call sites for the behavioral contract.

### `static tempGet(string $key): array`

See executable source and call sites for the behavioral contract.

### `static tempSet(string $key, array $value, int $ttlMinutes = 1440): bool`

See executable source and call sites for the behavioral contract.

### `static tempClear(string $key): void`

See executable source and call sites for the behavioral contract.

### `static displayDbName(string $drv, string $dbname): string`

See executable source and call sites for the behavioral contract.

### `static currentConfig(bool $masked = true): array`

See executable source and call sites for the behavioral contract.

### `static phpLiteral(string $value): string`

See executable source and call sites for the behavioral contract.

### `static syncIndexDbConfig(array $cfg): array`

Intelligently persist active DB config into index.php (Top Priority).

### `static syncIndexMailConfig(array $mail): array`

Intelligently persist SMTP Mail config into index.php (Top Priority).

### `static saveConnectionConfig(array $input): array`

Validate, test live, and persist DB connection (Priority 1: index.php, Temporary fallback: PHLS).

### `static bootRuntime(bool $force = false): void`

See executable source and call sites for the behavioral contract.

### `static handle(array $input): array`

See executable source and call sites for the behavioral contract.

### `static markup(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.

### `static css(): string`

See executable source and call sites for the behavioral contract.

### `static script(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.


Generated by `mystack docs:build`; do not hand-edit.

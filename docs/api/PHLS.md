# PHLS API

Source: `library/PHLS.php`  
SHA-256: `c8f765c397cb050023e52184bcd64ac8e687a85b3e3c8403a837dbdfad3a74f7`

Classes: `PHLS`, `PHLS_DatabaseBackend`, `PHLS_RedisBackend`

## Public methods

### `static useSqlite(): void`

Switch PHLS back to default single-host SQLite storage.

### `static useDatabase(string $table = '_phls_store', string $tagTable = '_phls_tags'): void`

Use a shared SQL database via PHDB for multi-server cluster state, locks & rate limits.

### `static useRedis(string $host = '127.0.0.1', int $port = 6379, string $password = '', string $prefix = 'mystack:phls:', int $db = 0, float $timeout = 1.5): void`

Use Redis (zero-extension RESP2 TCP client) for multi-server shared cluster state.

### `static clusterDriver(): string`

Return active storage driver ('sqlite' | 'database' | 'redis').

### `static disconnect()`

Closes the database connection. Intended for use with register_shutdown_function.

### `static setFile(string $path)`

Sets the storage file path. Must be called before any other method.

### `static checker(bool $write_test = false): array`

Checks storage availability and optionally verifies an actual write/read/delete cycle.

### `static add(string $key, $value, ?int $expiration = null, array $tags = []): bool`

Adds or updates a key-value pair, wrapping the operation in a transaction.

### `static addIfAbsent(string $key, $value, ?int $expiration = null, array $tags = []): bool`

Stores a value only when the key does not already exist.

### `static update(string $key, $value, ?int $expiration = null, array $tags = []): bool`

Alias for add(). Included for API completeness.

### `static set(string $key, $value, ?int $expiration = null, array $tags = []): bool`

Alias for add(). Stores or updates a key-value pair with optional TTL (minutes) and tags.

### `static remove(string $key)`

Removes a key-value pair. Handles nested keys automatically.

### `static expire(string $key)`

Manually expires a specific key.

### `static expireAllExpired()`

Manually expires all keys.

### `static isExpired(string $key): bool`

Checks if a key exists and has expired.

### `static getExpiredDetails(): array`

Gets details (value and expiration) of all expired keys.

### `static getActiveDetails(): array`

Gets details (value and expiration) of all active (non-expired) keys.

### `static limitizer(string $key, $value, int $limit = 20, ?int $expiration = null)`

Adds a value to an array, keeping the array size at a specified limit.

### `static get(string $key)`

Retrieves a value by its key. Handles nested keys automatically.

### `static getAll(): array`

Retrieves all active (non-expired) key-value pairs.

### `static remember(string $key, int $expiration, callable $callback, array $tags = [])`

*** NEW: "Cache & Fetch" atomic operation. ***

### `static increment(string $key, int $amount = 1, ?int $expiration = null): int`

Atomically increments a numeric value.

### `static decrement(string $key, int $amount = 1, ?int $expiration = null): int`

Atomically decrements a numeric value.

### `static flushByTag(string $tag)`

Flushes (removes) all cache entries associated with a given tag.

### `static flushTag(string $tag)`

Alias for flushByTag(). Removes all cache entries associated with a given tag.

### `static removeAll(bool $shrink = true)`

Removes all entries from the database. Use with caution!

### `__construct(string $table = '_phls_store', string $tagTable = '_phls_tags')`

See executable source and call sites for the behavioral contract.

### `checker(bool $writeTest = false): array`

See executable source and call sites for the behavioral contract.

### `add(string $key, mixed $value, ?int $expiration = null, array $tags = []): bool`

See executable source and call sites for the behavioral contract.

### `addIfAbsent(string $key, mixed $value, ?int $expiration = null, array $tags = []): bool`

See executable source and call sites for the behavioral contract.

### `get(string $key): mixed`

See executable source and call sites for the behavioral contract.

### `remove(string $key): bool`

See executable source and call sites for the behavioral contract.

### `increment(string $key, int $amount = 1, ?int $expiration = null): int`

See executable source and call sites for the behavioral contract.

### `limitizer(string $key, mixed $value, int $limit = 20, ?int $expiration = null): bool`

See executable source and call sites for the behavioral contract.

### `isExpired(string $key): bool`

See executable source and call sites for the behavioral contract.

### `cleanup(): void`

See executable source and call sites for the behavioral contract.

### `getExpiredDetails(): array`

See executable source and call sites for the behavioral contract.

### `getActiveDetails(): array`

See executable source and call sites for the behavioral contract.

### `getAll(): array`

See executable source and call sites for the behavioral contract.

### `flushByTag(string $tag): bool`

See executable source and call sites for the behavioral contract.

### `removeAll(): void`

See executable source and call sites for the behavioral contract.

### `__construct(string $host, int $port, string $password, string $prefix, int $db, float $timeout)`

See executable source and call sites for the behavioral contract.

### `checker(bool $writeTest = false): array`

See executable source and call sites for the behavioral contract.

### `add(string $key, mixed $value, ?int $expiration = null, array $tags = []): bool`

See executable source and call sites for the behavioral contract.

### `addIfAbsent(string $key, mixed $value, ?int $expiration = null, array $tags = []): bool`

See executable source and call sites for the behavioral contract.

### `get(string $key): mixed`

See executable source and call sites for the behavioral contract.

### `remove(string $key): bool`

See executable source and call sites for the behavioral contract.

### `increment(string $key, int $amount = 1, ?int $expiration = null): int`

See executable source and call sites for the behavioral contract.

### `limitizer(string $key, mixed $value, int $limit = 20, ?int $expiration = null): bool`

See executable source and call sites for the behavioral contract.

### `isExpired(string $key): bool`

See executable source and call sites for the behavioral contract.

### `cleanup(): void`

See executable source and call sites for the behavioral contract.

### `getExpiredDetails(): array`

See executable source and call sites for the behavioral contract.

### `getActiveDetails(): array`

See executable source and call sites for the behavioral contract.

### `getAll(): array`

See executable source and call sites for the behavioral contract.

### `flushByTag(string $tag): bool`

See executable source and call sites for the behavioral contract.

### `removeAll(): void`

See executable source and call sites for the behavioral contract.


Generated by `mystack docs:build`; do not hand-edit.

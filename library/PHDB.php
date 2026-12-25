<?php

/**
 * ============================================================================
 * Class: PHDB
 * Title: Database Engine
 * ============================================================================
 * 
 * High-performance database abstraction layer providing prepared access, CRUD operations, analytics, transactions, streaming, schema synchronization, and seamless JSON/array column handling.
 * 
 * Features:
 * - Prepared statement wrappers for extreme security.
 * - Elegant CRUD operations and query building.
 * - Schema synchronization and dynamic table creation.
 * - Transaction management and unbuffered streaming.
 * 
 * Usage Example:
 * ```php
 * $user = PHDB::find('users', $id);
 * PHDB::insert('users', ['name' => 'Sakib', 'role' => 'admin']);
 * PHDB::transaction(function() { // transaction logic });
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */


class PHDB
{

    /** @var mysqli|null $conn The mysqli instance for database connection. */
    private static $conn = null;

    /** @var string|null $host Database host. */
    public static $host = null;

    /** @var string|null $username Database username. */
    public static $username = null;

    /** @var string|null $password Database password. */
    public static $password = null;

    /** @var string|null $dbname Database name. */
    public static $dbname = null;

    /** @var string $charset Database character set encoding. */
    public static $charset = 'utf8mb4';

    /** @var mixed $error Error handling mode. [true, false, 'custom error msg'] */
    public static $error = true;

    /** @var string|null $lastError Stores the last encountered error message. */
    private static $lastError = null;

    /** @var bool $inTransaction Whether a transaction is currently active */
    private static $inTransaction = false;

    /** @var int $transactionLevel Current nesting level of transactions */
    private static $transactionLevel = 0;

    /** @var int|string Last insert ID retained after the query completes. */
    private static $lastInsertId = 0;

    /** @var int Last affected-row count retained after the query completes. */
    private static $lastAffectedRows = 0;

    /** @var bool Prevent duplicate shutdown handlers. */
    private static $shutdownRegistered = false;

    /** @var int Number of unbuffered result streams currently using the connection. */
    private static int $activeStreams = 0;

    /** @var array<string,array{signature:string,checked_at:int}> Fast schema state per PHP worker. */
    private static array $schemaSyncCache = [];

    /** @var array<string,array<string,array>> Registered ORM-style relation definitions per table. */
    private static array $relations = [];

    /** @var bool Opt-in in-memory query logging & latency profiling. */
    private static bool $queryLogEnabled = false;

    /** @var array<int,array<string,mixed>> Bounded query log entries. */
    private static array $queryLog = [];

    /** @var bool Opt-in auto created_at/updated_at timestamps on insert()/update(). */
    private static bool $autoTimestamps = false;

    /** Recheck externally changed schemas periodically while code-defined changes remain immediate. */
    private const SCHEMA_VERIFY_TTL = 300;

    /**
     * Enable or disable opt-in automatic created_at / updated_at timestamps on insert/update.
     */
    public static function timestamps(bool $enabled = true): void
    {
        self::$autoTimestamps = $enabled;
    }

    /**
     * Enable or disable in-memory query profiling & logging.
     */
    public static function enableQueryLog(bool $enabled = true): void
    {
        self::$queryLogEnabled = $enabled;
    }

    /**
     * Return recorded query log entries (SQL, timing in ms, driver, status).
     */
    public static function getQueryLog(): array
    {
        return self::$queryLog;
    }

    /**
     * Clear recorded query log entries.
     */
    public static function flushQueryLog(): void
    {
        self::$queryLog = [];
    }

    private static function recordQueryLog(string $sql, array $params, float $startedAt, bool $ok, string $error = ''): void
    {
        if (!self::$queryLogEnabled) {
            return;
        }
        if (count(self::$queryLog) >= 200) {
            array_shift(self::$queryLog);
        }
        $drv = self::active();
        $entry = [
            'sql' => $sql,
            'params_count' => count($params),
            'driver' => $drv !== null ? $drv->name() : 'mysqli',
            'ms' => round((microtime(true) - $startedAt) * 1000, 3),
            'ok' => $ok,
            'at' => gmdate('H:i:s'),
        ];
        if ($error !== '') {
            $entry['error'] = $error;
        }
        self::$queryLog[] = $entry;
    }

    private static function isTransientDisconnect(\Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());
        $code = (int) $e->getCode();
        if (in_array($code, [2006, 2013], true)) {
            return true;
        }
        return str_contains($msg, 'gone away')
            || str_contains($msg, 'lost connection')
            || str_contains($msg, 'connection reset')
            || str_contains($msg, 'no connection to the server')
            || str_contains($msg, 'server closed the connection');
    }

    /**
     * Handle errors based on the PHDB::$error setting.
     *
     * @param string $error_msg The error message to handle.
     * @param bool $continue Whether to continue after the error or not.
     * @throws Exception If $continue is false and $error is true.
     * @return void|array|false
     */
    private static function handleError(string $error_msg, bool $continue = false)
    {
        self::$lastError = $error_msg;
        $debugEnabled = class_exists('PHDE', false) && PHDE::isDebug();
        if ($debugEnabled) {
            error_log($error_msg);
            throw new Exception($error_msg);
        }

        if (self::$error === true) {
            error_log($error_msg);
            if (!$continue) {
                throw new Exception($error_msg);
            }
            return false;
        } elseif (self::$error !== false) {
            $custom_msg = is_string(self::$error) ? self::$error : '[An error occurred] ';
            error_log($custom_msg);
            return [
                'status' => false,
                'message' => $custom_msg,
            ];
        }
        return false;
    }

    /**
     * Retrieve the last error message encountered.
     *
     * @return string|null The last error message or null if no error.
     */
    public static function error()
    {
        return self::$lastError;
    }

    /**
     * Get the ID generated from the last INSERT query.
     *
     * @return int|string The last inserted ID.
     */
    public static function id()
    {
        return self::$lastInsertId;
    }

    /**
     * Get the number of affected rows in the last query.
     *
     * @return int The number of affected rows.
     */
    public static function affected()
    {
        return self::$lastAffectedRows;
    }

    /**
     * Performs a read-only database availability check without creating or
     * changing databases, tables, or application data.
     */
    public static function checker(): array
    {
        $driver = self::active();
        if ($driver !== null) {
            return $driver->probe(self::driverConfig());
        }
        $startedAt = microtime(true);
        $probe = null;

        if (
            !is_string(self::$host) || trim(self::$host) === ''
            || !is_string(self::$username) || trim(self::$username) === ''
            || !is_string(self::$dbname) || trim(self::$dbname) === ''
        ) {
            return [
                'status' => false,
                'driver' => 'mysqli',
                'configured' => false,
                'latency_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => 'Database is not configured.',
            ];
        }

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        try {
            self::assertIdentifier(self::$dbname, 'database name');
            $probe = self::$port !== null
                ? new mysqli(self::$host, self::$username, self::$password ?? '', self::$dbname, self::$port)
                : new mysqli(self::$host, self::$username, self::$password ?? '', self::$dbname);
            $probe->set_charset(self::$charset);
            $result = $probe->query('SELECT 1');
            $status = $result !== false;
            if ($result instanceof mysqli_result) {
                $result->free();
            }

            return [
                'status' => $status,
                'driver' => 'mysqli',
                'configured' => true,
                'latency_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            return [
                'status' => false,
                'driver' => 'mysqli',
                'configured' => true,
                'latency_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => $e->getMessage(),
            ];
        } finally {
            if ($probe instanceof mysqli) {
                try {
                    $probe->close();
                } catch (\Throwable $ignored) {
                }
            }
        }
    }

    /**
     * Connect to the database.
     * Auto-detects if DB exists. If not, creates it automatically.
     *
     * @return void
     */
    public static function connect()
    {
        $driver = self::active();
        if ($driver !== null) {
            try {
                if (!$driver->isConnected()) {
                    $driver->connect(self::driverConfig());
                }
                if (!self::$shutdownRegistered) {
                    register_shutdown_function([self::class, 'close']);
                    self::$shutdownRegistered = true;
                }
            } catch (\Throwable $error) {
                self::handleError($error->getMessage(), false);
            }
            return;
        }
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

        try {
            if (self::$conn instanceof mysqli) {
                return;
            }
            self::assertIdentifier((string) self::$dbname, 'database name');

            try {
                self::$conn = self::$port !== null
                    ? new mysqli(self::$host, self::$username, self::$password, self::$dbname, self::$port)
                    : new mysqli(self::$host, self::$username, self::$password, self::$dbname);

            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() === 1049) {
                    self::$conn = self::$port !== null
                        ? new mysqli(self::$host, self::$username, self::$password, '', self::$port)
                        : new mysqli(self::$host, self::$username, self::$password);
                    $collation = 'utf8mb4_unicode_ci';
                    $sql = "CREATE DATABASE IF NOT EXISTS `" . self::$dbname . "` CHARACTER SET utf8mb4 COLLATE $collation";
                    if (!self::$conn->query($sql)) {
                        throw new Exception("Failed to auto-create database: " . self::$conn->error);
                    }
                    self::$conn->select_db(self::$dbname);
                } else {
                    throw $e;
                }
            }
            if (self::$conn->connect_error) {
                throw new Exception("Connection failed: " . self::$conn->connect_error);
            }
            if (!self::$conn->set_charset(self::$charset)) {
                throw new Exception("Error setting charset: " . self::$conn->error);
            }
            if (!self::$shutdownRegistered) {
                register_shutdown_function([self::class, 'close']);
                self::$shutdownRegistered = true;
            }
        } catch (Exception $e) {
            self::handleError($e->getMessage(), false);
        }
    }

    /**
     * Disconnect from the database.
     * Won't disconnect if a transaction is active.
     *
     * @return bool TRUE if disconnected, FALSE if transaction is active
     */
    public static function disconnect()
    {
        if (self::$active instanceof PHDB_Driver) {
            if (!self::$inTransaction && self::$active->isConnected()) {
                self::$active->disconnect();
            }
            $name = strtolower(trim((string) self::$driver));
            if ($name === '' || $name === 'mysqli') {
                self::$active = null;
                self::$activeSignature = null;
            }
            return !self::$inTransaction;
        }
        if (self::$conn) {
            if (self::$inTransaction === false) {
                self::$conn->close();
                self::$conn = null;
                return true;
            }
        }
        return false;
    }

    /**
     * Check if a string contains EXTREME malicious SQL injection patterns.
     * Note: Standard security is handled by Prepared Statements in query().
     * This is just a secondary filter for raw query strings.
     *
     * @param string $input The input string to check.
     * @return bool True if the input is potentially malicious, false otherwise.
     */
    private static bool $allowInternalSchemaQuery = false;

    public static function querySystem(string $query, array $params = [])
    {
        self::$allowInternalSchemaQuery = true;
        try {
            return self::query($query, $params);
        } finally {
            self::$allowInternalSchemaQuery = false;
        }
    }

    private static function isPotentiallyMalicious(string $input)
    {
        // আমরা সাধারন চিহ্ন যেমন ; বা -- রিমুভ করে দিয়েছি কারণ এগুলো ভ্যালিড কুয়েরিতে লাগে।
        // Prepared Statement থাকার কারণে ইনপুট ডেটা নিয়ে ভয় নেই।

        $patterns = [
            '/union\s+select/i',            // UNION SELECT (Serious attack)
            '/sleep\(\d+\)/i',              // SLEEP() function
            '/benchmark\(/i',               // BENCHMARK() function
            '/\bOR\b\s+\d+\s*=\s*\d+/i',    // OR 1=1 (Classic logic bypass)
            '/exec\s+xp_/i',                // SQL Server remote execution
        ];
        if (!self::$allowInternalSchemaQuery) {
            $patterns[] = '/information_schema/i';
        }

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $input)) {
                // Log only if strictly matched typical attack vectors
                error_log('Potential SQL injection attempt detected: ' . $input);
                return true;
            }
        }
        return false;
    }

    /**
     * Format the columns for the SQL query by adding backticks where necessary.
     *
     * @param string $columns The columns to format, specified as a comma-separated string.
     * @return string The formatted columns string with backticks added.
     */
    private static function formatColumn(string $columns)
    {
        $columns = trim($columns);
        if ($columns === '*') {
            return '*';
        }
        if ($columns === '') {
            throw new \InvalidArgumentException('Column list cannot be empty.');
        }

        $columns = str_replace('`', '', $columns);
        $formatted = [];
        foreach (preg_split('/\s*,\s*/', $columns) as $column) {
            if (preg_match('/^(COUNT|SUM|AVG|MIN|MAX)\((\*|[a-zA-Z_][a-zA-Z0-9_.]*)\)(?:\s+AS\s+([a-zA-Z_][a-zA-Z0-9_]*))?$/i', $column, $m)) {
                $argument = $m[2] === '*' ? '*' : self::quoteQualifiedIdentifier($m[2]);
                $expression = strtoupper($m[1]) . "({$argument})";
                if (!empty($m[3])) {
                    $expression .= ' AS ' . self::quoteIdentifier($m[3], 'column alias');
                }
                $formatted[] = $expression;
                continue;
            }

            if (!preg_match('/^([a-zA-Z_][a-zA-Z0-9_.]*)(?:\s+AS\s+([a-zA-Z_][a-zA-Z0-9_]*))?$/i', $column, $m)) {
                throw new \InvalidArgumentException("Invalid column expression: {$column}");
            }
            $expression = self::quoteQualifiedIdentifier($m[1]);
            if (!empty($m[2])) {
                $expression .= ' AS ' . self::quoteIdentifier($m[2], 'column alias');
            }
            $formatted[] = $expression;
        }
        return implode(', ', $formatted);
    }

    private static function assertIdentifier(string $identifier, string $label = 'identifier'): string
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $identifier)) {
            throw new \InvalidArgumentException("Invalid {$label}: {$identifier}");
        }
        return $identifier;
    }

    private static function quoteIdentifier(string $identifier, string $label = 'identifier'): string
    {
        return '`' . self::assertIdentifier($identifier, $label) . '`';
    }

    /**
     * Build a driver-appropriate FULLTEXT WHERE condition and append its bound parameters.
     */
    private static function buildFullTextCondition(string $columnsList, mixed $value, array &$params): string
    {
        if ($value === null || $value === '') {
            return '0 = 1';
        }
        $fullTextColumns = array_map(
            static fn($column) => self::quoteQualifiedIdentifier(trim($column)),
            explode(',', $columnsList)
        );
        $driver = self::active();
        if ($driver !== null) {
            $built = $driver->fullTextCondition($fullTextColumns, (string) $value);
            foreach ($built['params'] ?? [] as $bound) {
                $params[] = $bound;
            }
            return (string) ($built['sql'] ?? '0 = 1');
        }
        $params[] = $value;
        return "MATCH(" . implode(', ', $fullTextColumns) . ") AGAINST (? IN BOOLEAN MODE)";
    }

    private static function quoteQualifiedIdentifier(string $identifier): string
    {
        $parts = explode('.', $identifier);
        if (count($parts) > 2) {
            throw new \InvalidArgumentException("Invalid qualified identifier: {$identifier}");
        }
        return implode('.', array_map(
            static fn($part) => self::quoteIdentifier($part),
            $parts
        ));
    }

    private static function formatIdentifierList(string $value, bool $allowDirection = false): string
    {
        $formatted = [];
        foreach (preg_split('/\s*,\s*/', trim($value)) as $item) {
            $direction = '';
            if ($allowDirection && preg_match('/^(.+?)\s+(ASC|DESC)$/i', $item, $m)) {
                $item = trim($m[1]);
                $direction = ' ' . strtoupper($m[2]);
            }
            $formatted[] = self::quoteQualifiedIdentifier($item) . $direction;
        }
        return implode(', ', $formatted);
    }

    private static function formatJoins(?array $joins): string
    {
        if (empty($joins))
            return '';

        $formatted = [];
        foreach ($joins as $join) {
            $join = trim((string) $join);
            $pattern = '/^(?:(LEFT|RIGHT|INNER)\s+)?JOIN\s+([a-zA-Z_][a-zA-Z0-9_]*)(?:\s+(?:AS\s+)?([a-zA-Z_][a-zA-Z0-9_]*))?\s+ON\s+([a-zA-Z_][a-zA-Z0-9_]*\.[a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*([a-zA-Z_][a-zA-Z0-9_]*\.[a-zA-Z_][a-zA-Z0-9_]*)$/i';
            if (!preg_match($pattern, $join, $m)) {
                throw new \InvalidArgumentException("Invalid JOIN clause: {$join}");
            }
            $type = !empty($m[1]) ? strtoupper($m[1]) . ' ' : '';
            $clause = $type . 'JOIN ' . self::quoteIdentifier($m[2], 'table name');
            if (!empty($m[3])) {
                $clause .= ' AS ' . self::quoteIdentifier($m[3], 'table alias');
            }
            $clause .= ' ON ' . self::quoteQualifiedIdentifier($m[4]) .
                ' = ' . self::quoteQualifiedIdentifier($m[5]);
            $formatted[] = $clause;
        }
        return implode(' ', $formatted);
    }

    /**
     * The Ultimate Auto-Healing, Bulletproof Query Executor.
     * Features: Smart Type Binding, Direct Query Fallbacks, Regex Type Detection.
     *
     * @param string $query The SQL query to execute.
     * @param array $params An associative array of parameters for prepared statement.
     * @param bool $single Return only the first row (or null) for SELECT queries.
     * @return mixed Array of fetched data, a single row, TRUE on success, or FALSE on failure.
     */
    public static function query(string $query, array $params = [], bool $single = false)
    {
        $driver = self::active();
        if ($driver !== null) {
            return self::queryVia($driver, $query, $params, $single);
        }
        if (self::$activeStreams > 0) {
            self::handleError(
                'A PHDB::fast() stream is still active. Finish iterating or release the Generator before running another query.',
                false
            );
            return false;
        }

        // 1. Security Firewall
        if (self::isPotentiallyMalicious($query)) {
            self::handleError('Potential SQL injection attempt detected via pattern match.', false);
            return false;
        }

        $query = trim($query);
        if (empty($query))
            return false;

        // Smart Query Type Detection using Regex (Handles leading spaces, WITH clauses, etc.)
        $isSelectType = preg_match('/^(SELECT|SHOW|DESCRIBE|EXPLAIN|PRAGMA|WITH)\b/i', ltrim($query));
        $startedAt = self::$queryLogEnabled ? microtime(true) : 0.0;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                // 2. Connection Assurance
                if (!self::$conn) {
                    self::connect();
                    if (!self::$conn) {
                        throw new Exception("Database connection failed permanently. Cannot execute query.");
                    }
                }

                // 3. Execution Strategies
                if (!empty($params)) {
                    $stmt = self::$conn->prepare($query);
                    if (!$stmt) {
                        throw new Exception("Prepare failed: [" . self::$conn->error . "] Query: " . $query);
                    }

                    $types = '';
                    $bindValues = [];
                    foreach ($params as $param) {
                        if (is_int($param) || is_bool($param)) {
                            $types .= 'i';
                            $bindValues[] = (int) $param;
                        } elseif (is_float($param) || is_double($param)) {
                            $types .= 'd';
                            $bindValues[] = $param;
                        } elseif (is_null($param)) {
                            $types .= 's';
                            $bindValues[] = null;
                        } else {
                            $types .= 's';
                            $bindValues[] = (string) $param;
                        }
                    }

                    if (!$stmt->bind_param($types, ...$bindValues)) {
                        throw new Exception("Binding parameters failed: " . $stmt->error);
                    }
                    if (!$stmt->execute()) {
                        throw new Exception("Execute failed: " . $stmt->error);
                    }

                    if ($isSelectType) {
                        $resultObj = $stmt->get_result();
                        if ($resultObj === false) {
                            throw new Exception("Fetching result set failed: " . $stmt->error);
                        }
                        $data = [];
                        while ($row = $resultObj->fetch_assoc()) {
                            $data[] = $row;
                        }
                        self::$lastAffectedRows = $stmt->affected_rows;
                        $resultObj->free();
                        $stmt->close();
                        self::recordQueryLog($query, $params, $startedAt, true);
                        return $single ? ($data[0] ?? null) : $data;
                    } else {
                        self::$lastAffectedRows = $stmt->affected_rows;
                        self::$lastInsertId = self::$conn->insert_id;
                        $stmt->close();
                        self::recordQueryLog($query, $params, $startedAt, true);
                        return true;
                    }
                } else {
                    $resultObj = self::$conn->query($query);
                    if ($resultObj === false) {
                        throw new Exception("Direct query failed: [" . self::$conn->error . "] Query: " . $query);
                    }
                    if ($resultObj instanceof mysqli_result || $isSelectType) {
                        $data = [];
                        if ($resultObj instanceof mysqli_result) {
                            while ($row = $resultObj->fetch_assoc()) {
                                $data[] = $row;
                            }
                            $resultObj->free();
                        }
                        self::$lastAffectedRows = self::$conn->affected_rows;
                        self::recordQueryLog($query, [], $startedAt, true);
                        return $single ? ($data[0] ?? null) : $data;
                    } else {
                        self::$lastAffectedRows = self::$conn->affected_rows;
                        self::$lastInsertId = self::$conn->insert_id;
                        self::recordQueryLog($query, [], $startedAt, true);
                        return true;
                    }
                }
            } catch (Exception $e) {
                if ($attempt === 0 && !self::$inTransaction && self::isTransientDisconnect($e)) {
                    self::$conn = null;
                    continue;
                }
                self::recordQueryLog($query, $params, $startedAt, false, $e->getMessage());
                self::handleError($e->getMessage(), true);
                return false;
            }
        }
        return false;
    }

    private static function buildFastWhere(array $where, array &$params, string $logic = 'AND'): string
    {
        if ($where === [])
            return '';

        $conditions = [];
        foreach ($where as $key => $value) {
            if (strtoupper((string) $key) === 'OR' && is_array($value)) {
                $orClause = self::buildFastWhere($value, $params, 'OR');
                if ($orClause !== '') {
                    $conditions[] = '(' . preg_replace('/^\s*WHERE\s+/i', '', $orClause) . ')';
                }
                continue;
            }

            $operator = '=';
            $column = trim((string) $key);
            if (preg_match('/^(.+?)\s+(>=|<=|<>|!=|>|<|=|LIKE|NOT LIKE|IN|NOT IN|BETWEEN|IS NULL|IS NOT NULL)$/i', $column, $match)) {
                $column = trim($match[1]);
                $operator = strtoupper($match[2]);
            }
            self::assertIdentifier($column, 'column name');
            $quotedColumn = self::quoteIdentifier($column, 'column name');

            if ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
                $conditions[] = "{$quotedColumn} {$operator}";
                continue;
            }
            if ($value === null) {
                $conditions[] = "{$quotedColumn} " . ($operator === '!=' || $operator === '<>' ? 'IS NOT NULL' : 'IS NULL');
                continue;
            }
            if ($operator === 'BETWEEN') {
                if (!is_array($value) || count($value) !== 2) {
                    throw new \InvalidArgumentException("{$column} BETWEEN requires exactly two values.");
                }
                $conditions[] = "{$quotedColumn} BETWEEN ? AND ?";
                $params[] = array_values($value)[0];
                $params[] = array_values($value)[1];
                continue;
            }
            if ($operator === 'IN' || $operator === 'NOT IN') {
                if (!is_array($value)) {
                    throw new \InvalidArgumentException("{$column} {$operator} requires an array.");
                }
                if ($value === []) {
                    // An empty list never broadens a query. This fail-closed
                    // rule is especially important when the builder is reused
                    // by update/delete operations.
                    $conditions[] = '0 = 1';
                    continue;
                }
                $conditions[] = "{$quotedColumn} {$operator} ("
                    . implode(', ', array_fill(0, count($value), '?')) . ')';
                foreach ($value as $item)
                    $params[] = $item;
                continue;
            }

            $conditions[] = "{$quotedColumn} {$operator} ?";
            $params[] = $value;
        }

        return $conditions === [] ? '' : ' WHERE ' . implode(" {$logic} ", $conditions);
    }

    /**
     * Stream a database result one row at a time without buffering the full
     * result set in PHP or the MySQL client.
     *
     * The returned Generator owns an unbuffered result. Fully consume it, or
     * release it after an early break, before issuing another PHDB query on
     * the same connection.
     *
     * Short table mode:
     *   PHDB::fast('users')
     *   PHDB::fast('users', ['status' => 'active'], 'id, name')
     *
     * Raw SQL mode remains available:
     *   PHDB::fast('SELECT * FROM users WHERE status = ?', ['active'])
     *
     * @param string $query A table name or result-producing SQL query.
     * @param array $params Prepared values in SQL mode, or WHERE conditions in table mode.
     * @param string|array $columns Selected columns in table mode.
     * @return \Generator<int, array<string, mixed>, void, void>
     */
    public static function fast(string $query, array $params = [], string|array $columns = '*'): \Generator
    {
        $driver = self::active();
        if ($driver !== null) {
            yield from self::fastVia($driver, $query, $params, $columns);
            return;
        }
        $stmt = null;
        $resultObj = null;
        $metadata = null;
        $streamOpened = false;
        $rowsRead = 0;

        try {
            if (self::$activeStreams > 0) {
                throw new \RuntimeException(
                    'Another PHDB::fast() stream is already active on this connection.'
                );
            }

            $query = trim($query);
            if ($query === '') {
                throw new \InvalidArgumentException('PHDB::fast() table or query cannot be empty.');
            }

            $isSql = preg_match('/^(SELECT|SHOW|DESCRIBE|EXPLAIN|PRAGMA|WITH)\b/i', ltrim($query)) === 1;
            if (!$isSql) {
                $table = self::assertIdentifier($query, 'table name');
                $selectedColumns = is_array($columns) ? implode(', ', $columns) : $columns;
                $where = $params;
                $params = [];
                $query = 'SELECT ' . self::formatColumn($selectedColumns) . ' FROM `'
                    . $table . '`' . self::buildFastWhere($where, $params);
                $isSql = true;
            }

            if (self::isPotentiallyMalicious($query)) {
                throw new \RuntimeException(
                    'Potential SQL injection attempt detected via pattern match.'
                );
            }
            if (!$isSql) {
                throw new \InvalidArgumentException(
                    'PHDB::fast() only supports queries that return a result set.'
                );
            }

            if (!self::$conn) {
                self::connect();
                if (!self::$conn) {
                    throw new \RuntimeException(
                        'Database connection failed permanently. Cannot start stream.'
                    );
                }
            }

            if ($params !== []) {
                $stmt = self::$conn->prepare($query);
                if (!$stmt) {
                    throw new \RuntimeException(
                        'Prepare failed: [' . self::$conn->error . '] Query: ' . $query
                    );
                }

                $types = '';
                $bindValues = [];
                foreach ($params as $param) {
                    if (is_int($param) || is_bool($param)) {
                        $types .= 'i';
                        $bindValues[] = (int) $param;
                    } elseif (is_float($param)) {
                        $types .= 'd';
                        $bindValues[] = $param;
                    } elseif (is_null($param)) {
                        $types .= 's';
                        $bindValues[] = null;
                    } else {
                        $types .= 's';
                        $bindValues[] = (string) $param;
                    }
                }

                if (!$stmt->bind_param($types, ...$bindValues)) {
                    throw new \RuntimeException(
                        'Binding stream parameters failed: ' . $stmt->error
                    );
                }
                if (!$stmt->execute()) {
                    throw new \RuntimeException(
                        'Stream execute failed: ' . $stmt->error
                    );
                }

                $metadata = $stmt->result_metadata();
                if (!$metadata instanceof mysqli_result) {
                    throw new \RuntimeException(
                        'PHDB::fast() query did not return a result set.'
                    );
                }

                $fields = $metadata->fetch_fields();
                $metadata->free();
                $metadata = null;

                $values = array_fill(0, count($fields), null);
                $references = [];
                foreach ($values as $index => &$value) {
                    $references[$index] =& $value;
                }
                unset($value);

                if (!$stmt->bind_result(...$references)) {
                    throw new \RuntimeException(
                        'Binding stream result columns failed: ' . $stmt->error
                    );
                }

                self::$activeStreams++;
                $streamOpened = true;

                while (($fetchStatus = $stmt->fetch()) === true) {
                    $row = [];
                    foreach ($fields as $index => $field) {
                        $row[$field->name] = $values[$index];
                    }
                    $rowsRead++;
                    yield $row;
                }
                if ($fetchStatus === false && $stmt->errno) {
                    throw new \RuntimeException(
                        'Streaming result fetch failed: ' . $stmt->error
                    );
                }
                return;
            }

            $resultObj = self::$conn->query($query, MYSQLI_USE_RESULT);
            if (!$resultObj instanceof mysqli_result) {
                throw new \RuntimeException(
                    'PHDB::fast() query did not return a result set.'
                );
            }

            self::$activeStreams++;
            $streamOpened = true;

            while ($row = $resultObj->fetch_assoc()) {
                $rowsRead++;
                yield $row;
            }
        } catch (\Throwable $e) {
            self::handleError($e->getMessage(), true);
            return;
        } finally {
            self::$lastAffectedRows = $rowsRead;

            if ($metadata instanceof mysqli_result) {
                $metadata->free();
            }
            if ($resultObj instanceof mysqli_result) {
                $resultObj->free();
            }
            if ($stmt instanceof mysqli_stmt) {
                try {
                    $stmt->free_result();
                } catch (\Throwable $ignored) {
                }
                try {
                    $stmt->close();
                } catch (\Throwable $ignored) {
                }
            }
            if ($streamOpened) {
                self::$activeStreams = max(0, self::$activeStreams - 1);
            }
        }
    }

    /**
     * Execute a SELECT and return its first row, or null when no row matches.
     */
    public static function first(string $query, array $params = []): ?array
    {
        $result = self::query($query, $params, true);
        return is_array($result) ? $result : null;
    }

    /**
     * Execute a SELECT and return the first value from its first row.
     */
    public static function scalar(string $query, array $params = []): mixed
    {
        $row = self::first($query, $params);
        return $row === null ? null : array_values($row)[0];
    }

    /**
     * Smart Save: Insert, Update, or Skip.
     * 
     * 1. Inserts if record not found.
     * 2. Updates if record found BUT data is different.
     * 3. Skips if record found AND data is identical.
     *
     * @param string $table The table name.
     * @param array $data The data array ['col' => 'val'].
     * @param mixed $uniqueKeys (Optional) Column(s) to identify the record. 
     *                          Default is 'id'. Can be string 'email' or array ['order_id', 'product_id'].
     *                          If NULL, checks if 'id' exists in $data array.
     * 
     * @return array Returns ['status' => bool, 'action' => 'inserted'|'updated'|'skipped'|'error']
     */
    public static function save(string $table, array $data, mixed $uniqueKeys = null)
    {
        self::assertIdentifier($table, 'table name');
        if (empty($data))
            return ['status' => false, 'action' => 'error_empty_data'];
        foreach (array_keys($data) as $column)
            self::assertIdentifier((string) $column, 'column name');

        $processDataForInsert = function ($d) {
            foreach ($d as $k => $v) {
                if (preg_match('/(password|pass|secret|hash)/i', $k) && !empty($v) && strlen($v) < 60) {
                    $d[$k] = password_hash($v, PASSWORD_DEFAULT);
                }
            }
            return $d;
        };

        if ($uniqueKeys === null) {
            if (isset($data['id'])) {
                $uniqueKeys = ['id'];
            } else {
                $res = self::insert($table, $processDataForInsert($data));
                return ['status' => $res, 'action' => $res ? 'inserted' : 'error'];
            }
        }

        $uniqueKeys = (array) $uniqueKeys;
        $where = [];
        foreach ($uniqueKeys as $key) {
            if (!isset($data[$key])) {
                $res = self::insert($table, $processDataForInsert($data));
                return ['status' => $res, 'action' => $res ? 'inserted' : 'error'];
            }
            $where[$key] = $data[$key];
        }

        $colsToFetch = array_keys($data);
        $colsStr = implode(',', $colsToFetch);
        $existing = self::select($table, $colsStr, $where, 1);

        if (empty($existing)) {
            $res = self::insert($table, $processDataForInsert($data));
            return ['status' => $res, 'action' => $res ? 'inserted' : 'error'];
        }

        $existingRow = $existing[0];
        $hasChanges = false;

        foreach ($data as $key => $newValue) {
            $dbValue = array_key_exists($key, $existingRow) ? $existingRow[$key] : null;

            if (preg_match('/(password|pass|secret|hash)/i', $key)) {
                // Case: DB empty, Input has value -> Update
                if (empty($dbValue) && !empty($newValue)) {
                    if (strlen($newValue) < 60 && password_get_info($newValue)['algo'] === 0) {
                        $data[$key] = password_hash($newValue, PASSWORD_DEFAULT);
                    }
                    $hasChanges = true;
                    break;
                }
                // Case: Exact match (Hashed vs Hashed) -> Skip
                if ($dbValue === $newValue)
                    continue;

                // Case: Plain Input vs DB Hash -> Verify
                if (!empty($newValue) && strlen($newValue) < 60 && strlen($dbValue) >= 60) {
                    if (password_verify($newValue, $dbValue)) {
                        $data[$key] = $dbValue; // Keep old hash to prevent change
                        continue;
                    } else {
                        // Re-hash only if it's not already a hash
                        if (password_get_info($newValue)['algo'] === 0) {
                            $data[$key] = password_hash($newValue, PASSWORD_DEFAULT);
                        }
                        $hasChanges = true;
                        break;
                    }
                }
                // Fallback: Values differ -> Update
                $hasChanges = true;
                break;
            }

            // Normal Field Comparison
            if ($dbValue != $newValue) {
                $hasChanges = true;
                break;
            }
        }

        if ($hasChanges) {
            $res = self::update($table, $data, $where);
            return ['status' => $res, 'action' => $res ? 'updated' : 'error'];
        }

        return ['status' => true, 'action' => 'skipped'];
    }

    /**
     * Insert a record into the database.
     *
     * This method inserts a new record into the specified table. If an entry with the same unique key
     * (like 'name') already exists and the $overwrite parameter is set to true, it will update the existing
     * record instead of inserting a new one. If $overwrite is false, it will insert a new record or update
     * the existing record based on the unique key using ON DUPLICATE KEY UPDATE.
     *
     * @param string $table The name of the table.
     * @param array $data An associative array of column names and values to insert.
     * @param bool $overwrite Whether to overwrite existing records (default is false).
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function insert(string $table, array $data, bool $overwrite = false)
    {
        self::assertIdentifier($table, 'table name');
        if (empty($data))
            return false;
        if (self::$autoTimestamps) {
            $now = gmdate('Y-m-d H:i:s');
            if (!array_key_exists('created_at', $data)) {
                $data['created_at'] = $now;
            }
            if (!array_key_exists('updated_at', $data)) {
                $data['updated_at'] = $now;
            }
        }
        foreach (array_keys($data) as $column)
            self::assertIdentifier((string) $column, 'column name');
        $keys = array_map(function ($key) {
            return "`$key`";
        }, array_keys($data));
        $values = array_values($data);
        $placeholders = array_fill(0, count($keys), '?');
        if ($overwrite) {
            $driver = self::active();
            if ($driver !== null) {
                $conflict = self::pickConflictTarget($driver, $table, array_keys($data));
                if ($conflict !== null) {
                    $conflictLower = array_map(static fn($c): string => strtolower((string) $c), $conflict);
                    $updates = [];
                    foreach (array_keys($data) as $col) {
                        if (!in_array(strtolower((string) $col), $conflictLower, true)) {
                            $updates[] = "`$col`=excluded.`$col`";
                        }
                    }
                    $sql = "INSERT INTO `$table` (" . implode(', ', $keys) . ") VALUES (" . implode(', ', $placeholders) . ")";
                    $sql .= ' ON CONFLICT (' . implode(', ', array_map(static fn($c): string => "`$c`", $conflict)) . ')';
                    $sql .= $updates !== [] ? ' DO UPDATE SET ' . implode(', ', $updates) : ' DO NOTHING';
                    return self::query($sql, $values);
                }
            } elseif (array_key_exists('name', $data)) {
                $result = self::select($table, '*', ['name' => $data['name']]);
                if (is_array($result) && count($result) > 0) {
                    $sql = "UPDATE `$table` SET " . implode(', ', array_map(function ($key) {
                        return "`$key` = ?";
                    }, array_keys($data))) . " WHERE `name` = ?";
                    return self::query($sql, array_merge($values, [$data['name']]));
                }
            }
        }
        $sql = "INSERT INTO `$table` (" . implode(', ', $keys) . ") VALUES (" . implode(', ', $placeholders) . ") ";
        if ($overwrite && self::active() === null) {
            $sql .= " ON DUPLICATE KEY UPDATE " . implode(', ', array_map(function ($key) {
                return "`$key` = VALUES(`$key`)";
            }, array_keys($data)));
        }
        return self::query($sql, $values);
    }

    /**
     * Insert multiple records in a single query with optional overwrite
     *
     * @param string $table Table name
     * @param array $data Array of associative arrays (records to insert)
     * @param bool $overwrite Whether to overwrite on duplicate key
     * @return bool TRUE on success, FALSE on failure
     */
    public static function batchInsert(string $table, array $data, bool $overwrite = false)
    {
        self::assertIdentifier($table, 'table name');
        if (empty($data)) {
            self::handleError("Batch insert failed: Empty data provided", true);
            return false;
        }

        try {
            // Validate all records have same keys
            $keys = array_keys($data[0]);
            foreach ($keys as $column)
                self::assertIdentifier((string) $column, 'column name');
            foreach ($data as $index => $record) {
                if (array_keys($record) !== $keys) {
                    throw new Exception("Record $index has different keys");
                }
            }

            $placeholders = implode(',', array_fill(0, count($keys), '?'));
            $values = [];

            // Prepare all values
            foreach ($data as $record) {
                $values = array_merge($values, array_values($record));
            }

            $columns = implode('`,`', $keys);
            $sql = "INSERT INTO `$table` (`$columns`) VALUES ";

            // Add placeholders for each record
            $sql .= implode(',', array_fill(0, count($data), "($placeholders)"));

            // Add ON DUPLICATE KEY UPDATE if overwrite is true
            if ($overwrite) {
                $driver = self::active();
                if ($driver === null) {
                    $updates = [];
                    foreach ($keys as $key) {
                        $updates[] = "`$key`=VALUES(`$key`)";
                    }
                    $sql .= " ON DUPLICATE KEY UPDATE " . implode(',', $updates);
                } else {
                    $conflict = self::pickConflictTarget($driver, $table, $keys);
                    if ($conflict !== null) {
                        $conflictLower = array_map(static fn($c): string => strtolower((string) $c), $conflict);
                        $updates = [];
                        foreach ($keys as $key) {
                            if (!in_array(strtolower((string) $key), $conflictLower, true)) {
                                $updates[] = "`$key`=excluded.`$key`";
                            }
                        }
                        $sql .= ' ON CONFLICT (' . implode(',', array_map(static fn($c): string => "`$c`", $conflict)) . ')';
                        $sql .= $updates !== [] ? ' DO UPDATE SET ' . implode(',', $updates) : ' DO NOTHING';
                    }
                }
            }

            return self::query($sql, $values);

        } catch (Exception $e) {
            self::handleError("Batch insert failed: " . $e->getMessage(), true);
            return false;
        }
    }

    /**
     * Update records in the database based on specified conditions.
     * Supports Advanced Where (IN, >=, <=, !=, <, >).
     *
     * @param string $table The name of the table.
     * @param array $data An associative array of column names and values to update.
     * @param array $where An associative array of conditions.
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function update(string $table, array $data, array $where = [])
    {
        self::assertIdentifier($table, 'table name');
        if (empty($data))
            return false;
        if (self::$autoTimestamps && !array_key_exists('updated_at', $data)) {
            $data['updated_at'] = gmdate('Y-m-d H:i:s');
        }

        $set = [];
        $params = [];

        foreach ($data as $key => $value) {
            self::assertIdentifier((string) $key, 'column name');
            $set[] = "`$key` = ?";
            $params[] = $value;
        }
        $sql = "UPDATE `$table` SET " . implode(', ', $set);

        if (!empty($where)) {
            $conditions = [];
            foreach ($where as $key => $value) {
                $operator = '=';
                $column = $key;

                if (preg_match('/(.*)\s+(>=|<=|<>|!=|>|<|=|LIKE|NOT LIKE|IN|NOT IN|BETWEEN|IS NULL|IS NOT NULL)$/i', $key, $matches)) {
                    $column = trim($matches[1]);
                    $operator = strtoupper($matches[2]);
                }
                self::assertIdentifier((string) $column, 'column name');

                if ($operator === 'BETWEEN' && is_array($value) && count($value) === 2) {
                    $conditions[] = "`$column` BETWEEN ? AND ?";
                    $params[] = $value[0];
                    $params[] = $value[1];
                } elseif (in_array($operator, ['IN', 'NOT IN']) && is_array($value)) {
                    if ($value === []) {
                        $conditions[] = '0 = 1';
                        continue;
                    }
                    $placeholders = implode(',', array_fill(0, count($value), '?'));
                    $conditions[] = "`$column` $operator ($placeholders)";
                    foreach ($value as $v)
                        $params[] = $v;
                } elseif ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
                    $conditions[] = "`$column` $operator";
                } elseif ($value === null) {
                    $conditions[] = "`$column` " . (in_array($operator, ['!=', '<>'], true) ? 'IS NOT NULL' : 'IS NULL');
                } elseif ($operator === 'LIKE' || $operator === 'NOT LIKE') {
                    $conditions[] = "`$column` $operator ?";
                    $strVal = (string) $value;
                    $params[] = str_contains($strVal, '%') ? $strVal : "%{$strVal}%";
                } else {
                    $conditions[] = "`$column` $operator ?";
                    $params[] = $value;
                }
            }
            $sql .= " WHERE " . implode(' AND ', $conditions);
        }

        return self::query($sql, $params);
    }

    /**
     * Delete records from the database based on specified conditions.
     * Supports Advanced Where (IN, >=, <=, !=, <, >).
     *
     * @param string $table The name of the table.
     * @param array $where An associative array of conditions.
     * @param bool $allow_all Explicitly allow deleting all rows if true (default false).
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function delete(string $table, array $where = [], bool $allow_all = false)
    {
        self::assertIdentifier($table, 'table name');
        if (empty($where) && !$allow_all) {
            self::handleError("Mass delete prevented: \$where is empty. Use \$allow_all = true to delete all rows.", true);
            return false;
        }

        $sql = "DELETE FROM `$table`";
        $params = [];

        if (!empty($where)) {
            $conditions = [];
            foreach ($where as $key => $value) {
                $operator = '=';
                $column = $key;

                if (preg_match('/(.*)\s+(>=|<=|<>|!=|>|<|=|LIKE|NOT LIKE|IN|NOT IN|BETWEEN|IS NULL|IS NOT NULL)$/i', $key, $matches)) {
                    $column = trim($matches[1]);
                    $operator = strtoupper($matches[2]);
                }
                self::assertIdentifier((string) $column, 'column name');

                if (in_array($operator, ['IN', 'NOT IN']) && is_array($value)) {
                    if ($value === []) {
                        $conditions[] = '0 = 1';
                        continue;
                    }
                    $placeholders = implode(',', array_fill(0, count($value), '?'));
                    $conditions[] = "`$column` $operator ($placeholders)";
                    foreach ($value as $v)
                        $params[] = $v;
                } elseif ($operator === 'BETWEEN' && is_array($value) && count($value) === 2) {
                    $conditions[] = "`$column` BETWEEN ? AND ?";
                    $params[] = $value[0];
                    $params[] = $value[1];
                } elseif ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
                    $conditions[] = "`$column` $operator";
                } elseif ($value === null) {
                    $conditions[] = "`$column` " . (in_array($operator, ['!=', '<>'], true) ? 'IS NOT NULL' : 'IS NULL');
                } elseif ($operator === 'LIKE' || $operator === 'NOT LIKE') {
                    $conditions[] = "`$column` $operator ?";
                    $params[] = str_contains((string) $value, '%') ? $value : "%$value%";
                } else {
                    $conditions[] = "`$column` $operator ?";
                    $params[] = $value;
                }
            }
            $sql .= " WHERE " . implode(' AND ', $conditions);
        }

        return self::query($sql, $params);
    }

    /**
     * Select records from the database based on specified conditions.
     *
     * @param string $table The name of the table from which to select records.
     * @param string $columns The columns to select, specified as a comma-separated string (defaults to '*').
     * @param array $where An associative array of conditions for the WHERE clause. The key is the column name, and the value is the condition's value.
     * @param int|null $limit The maximum number of records to retrieve (optional).
     * @param int|null $offset The number of records to skip before starting to retrieve records (optional).
     * @param string|null $orderBy The column(s) by which to order the result set, optionally including ASC/DESC (optional).
     * @param string|null $groupBy The column(s) by which to group the result set (optional).
     * @param array|null $joins An array of JOIN clauses to be included in the query (optional).
     * @param bool $distinct Whether to select distinct records (optional).
     *
     * @return mysqli_result|bool Returns a `mysqli_result` object on success or FALSE on failure.
     */
    public static function select(string $table, string $columns = '*', array $where = [], ?int $limit = null, ?int $offset = null, ?string $orderBy = null, ?string $groupBy = null, ?array $joins = null, bool $distinct = false)
    {
        self::assertIdentifier($table, 'table name');
        $columns = self::formatColumn($columns);
        $sql = "SELECT " . ($distinct ? "DISTINCT " : "") . "$columns FROM `$table`";

        if (!empty($joins)) {
            $sql .= " " . self::formatJoins($joins);
        }

        // Initialize $params before the closure
        $params = [];

        if (!empty($where)) {
            $buildConditions = function ($where, $logic = 'AND') use (&$params, &$buildConditions) {
                $groupConditions = [];

                foreach ($where as $key => $value) {

                    // OR group
                    if (strtoupper((string) $key) === 'OR' && is_array($value)) {
                        $orGroup = $buildConditions($value, 'OR');
                        if (!empty($orGroup))
                            $groupConditions[] = "($orGroup)";
                        continue;
                    }

                    $operator = '=';
                    $column = $key;

                    // FULLTEXT
                    if (preg_match('/^FULLTEXT\((.*?)\)$/i', $key, $match)) {
                        $groupConditions[] = self::buildFullTextCondition($match[1], $value, $params);
                        continue;
                    }

                    // Detect operator (>=, <=, IN, LIKE, etc.)
                    if (preg_match('/(.*)\s+(>=|<=|<>|!=|>|<|=|LIKE|NOT LIKE|IN|NOT IN|BETWEEN|IS NULL|IS NOT NULL)$/i', $key, $matches)) {
                        $column = trim($matches[1]);
                        $operator = strtoupper($matches[2]);
                    }
                    self::assertIdentifier((string) $column, 'column name');

                    // NULL and an empty string are real database values. Callers
                    // can omit a key when they do not want that filter applied.
                    if ($value === null) {
                        $groupConditions[] = "`$column` " .
                            (in_array($operator, ['!=', '<>', 'IS NOT NULL'], true) ? 'IS NOT NULL' : 'IS NULL');
                        continue;
                    }

                    // BETWEEN
                    if ($operator === 'BETWEEN' && is_array($value) && count($value) === 2) {
                        $groupConditions[] = "`$column` BETWEEN ? AND ?";
                        $params[] = $value[0];
                        $params[] = $value[1];
                        continue;
                    }

                    // IN / NOT IN
                    if (in_array($operator, ['IN', 'NOT IN']) && is_array($value)) {
                        if ($value === []) {
                            $groupConditions[] = '0 = 1';
                            continue;
                        }
                        $placeholders = implode(',', array_fill(0, count($value), '?'));
                        $groupConditions[] = "`$column` $operator ($placeholders)";
                        foreach ($value as $v)
                            $params[] = $v;
                        continue;
                    }

                    // NULL
                    if ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
                        $groupConditions[] = "`$column` $operator";
                        continue;
                    }

                    // LIKE / NOT LIKE
                    if ($operator === 'LIKE' || $operator === 'NOT LIKE') {
                        $groupConditions[] = "`$column` $operator ?";
                        $strVal = (string) $value;
                        $params[] = str_contains($strVal, '%') ? $strVal : "%{$strVal}%";
                        continue;
                    }

                    // Default =, >, < etc
                    $groupConditions[] = "`$column` $operator ?";
                    $params[] = $value;
                }

                return implode(" $logic ", array_filter($groupConditions));
            };

            $finalWhere = $buildConditions($where);
            if (!empty($finalWhere)) {
                $sql .= " WHERE " . $finalWhere;
            }
        }

        if ($groupBy) {
            $sql .= " GROUP BY " . self::formatIdentifierList($groupBy);
        }
        if ($orderBy) {
            $sql .= " ORDER BY " . self::formatIdentifierList($orderBy, true);
        }

        // Just append to the already populated $params array!
        if ($limit) {
            $sql .= " LIMIT ?";
            $params[] = $limit;

            if ($offset) {
                $sql .= " OFFSET ?";
                $params[] = $offset;
            }
        }

        return self::query($sql, $params);
    }

    /**
     * Find a record by its primary key (ID).
     *
     * @param string $table The table name.
     * @param mixed $id The ID value.
     * @param string $columns The columns to select.
     * @return array|null The record data or NULL if not found.
     */
    public static function find(string $table, $id, string $columns = '*')
    {
        $pk = self::primaryKey($table);
        $result = self::select($table, $columns, [$pk => $id], 1);
        return (!empty($result) && is_array($result)) ? $result[0] : null;
    }

    /**
     * Perform a specific selection from the database.
     *
     * @param string $query The SQL query to execute.
     * @param array $params An associative array of parameters for prepared statement (optional).
     * @return mysqli_result|bool The resulting mysqli_result object or FALSE on failure.
     */
    public static function specificSelect(string $query, array $params = [])
    {
        return self::query($query, $params);
    }

    /**
     * Get a single value from the database.
     *
     * @param string $table The name of the table.
     * @param string $column The column to select.
     * @param array $where An associative array of conditions for the WHERE clause.
     * @return mixed The value selected from the database or NULL if not found.
     */
    public static function getValue(string $table, string $column, array $where = [])
    {
        $result = self::select($table, $column, $where);
        if ($result && is_array($result) && count($result) > 0) {
            return $result[0][$column];
        } else {
            return null;
        }
    }

    /**
     * Get a specific value from the database.
     *
     * @param string $query The SQL query to execute.
     * @param array $params An associative array of parameters for prepared statement (optional).
     * @return mixed The value selected from the database or NULL if not found.
     */
    public static function getSpecificValue(string $query, array $params = [])
    {
        return self::scalar($query, $params);
    }

    /**
     * Intelligent Schema Parser with MASSIVE Alias Support.
     * Handles shortcodes (text50, uuid, price) AND attributes (unique, null).
     */
    private static function parseSchema(string $input)
    {
        $input = trim($input);
        if (str_contains($input, '|')) {
            $input = trim((string) preg_replace('/\|(?=(?:[^\']*\'[^\']*\')*[^\']*$)/', ' ', $input));
        }
        // Empty defaults to standard text for safety
        if (empty($input))
            return 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';

        // 1. Split Type from Attributes
        // Limits explode to 2 parts so "text100 not null default 'a b'" works safely
        $parts = explode(' ', $input, 2);
        $typeKey = strtolower($parts[0]);
        $attributes = isset($parts[1])
            ? (string) preg_replace_callback('/\'(?:[^\']|\'\')*\'|[^\'"]+/u', static fn(array $m): string => str_starts_with($m[0], "'") ? $m[0] : strtoupper($m[0]), $parts[1])
            : '';

        $sqlType = '';

        switch (true) {
            // --- PRIMARY KEYS & IDS ---
            case ($typeKey === 'id' || $typeKey === 'ai' || $typeKey === 'pk'):
                return 'BIGINT(20) UNSIGNED AUTO_INCREMENT PRIMARY KEY';
            case ($typeKey === 'rel' || $typeKey === 'fk' || $typeKey === 'ref'):
                $sqlType = 'BIGINT(20) UNSIGNED'; // Perfect for Foreign Keys
                break;
            case ($typeKey === 'uuid'):
                $sqlType = 'CHAR(36)'; // Standard UUID size
                break;

            // --- DATE & TIME ---
            case ($typeKey === 'now' || $typeKey === 'created_at'):
                $sqlType = 'DATETIME DEFAULT CURRENT_TIMESTAMP';
                break;
            case ($typeKey === 'timestamp' || $typeKey === 'updated_at' || $typeKey === 'update'):
                $sqlType = 'TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP';
                break;
            case ($typeKey === 'date'):
                $sqlType = 'DATE';
                break;
            case ($typeKey === 'time'):
                $sqlType = 'TIME';
                break;
            case ($typeKey === 'datetime'):
                $sqlType = 'DATETIME';
                break;
            case ($typeKey === 'year'):
                $sqlType = 'YEAR(4)';
                break;

            // --- DYNAMIC STRINGS (Matches: text50, string255, char3) ---
            case preg_match('/^(text|string|varchar)(\d+)$/', $typeKey, $m):
                $sqlType = "VARCHAR({$m[2]})";
                break;
            case preg_match('/^char(\d+)$/', $typeKey, $m):
                $sqlType = "CHAR({$m[1]})";
                break;

            // --- DYNAMIC NUMBERS (Matches: int10, tinyint1, decimal10,2) ---
            case preg_match('/^int(\d+)$/', $typeKey, $m):
                $sqlType = "INT({$m[1]})";
                break;
            case preg_match('/^tinyint(\d+)$/', $typeKey, $m):
                $sqlType = "TINYINT({$m[1]})";
                break;
            case preg_match('/^bigint(\d+)$/', $typeKey, $m):
                $sqlType = "BIGINT({$m[1]})";
                break;
            // Handle decimal with precision shortcut (e.g., decimal12,4 or decimal10.2)
            case preg_match('/^decimal(\d+)[,.](\d+)$/', $typeKey, $m):
                $sqlType = "DECIMAL({$m[1]},{$m[2]})";
                break;

            // --- WEB & COMMON ALIASES ---
            case ($typeKey === 'email'):
                $sqlType = 'VARCHAR(255)';
                break;
            case ($typeKey === 'url'):
                $sqlType = 'VARCHAR(2048)';
                break; // Standard URL max length
            case ($typeKey === 'slug'):
                $sqlType = 'VARCHAR(255)';
                break; // Usually needs 'unique' added
            case ($typeKey === 'ip'):
                $sqlType = 'VARCHAR(45)';
                break;  // Fits IPv4 and IPv6
            case ($typeKey === 'password'):
                $sqlType = 'VARCHAR(255)';
                break; // Hash storage
            case ($typeKey === 'image'):
                $sqlType = 'VARCHAR(255)';
                break; // Path storage
            case ($typeKey === 'file'):
                $sqlType = 'VARCHAR(255)';
                break;
            case ($typeKey === 'phone'):
                $sqlType = 'VARCHAR(32)';
                break;
            case ($typeKey === 'country'):
                $sqlType = 'CHAR(2)';
                break;      // ISO Code (US, BD)

            // --- NUMERIC ALIASES ---
            case ($typeKey === 'int' || $typeKey === 'integer'):
                $sqlType = 'INT(11)';
                break;
            case ($typeKey === 'tiny' || $typeKey === 'bool' || $typeKey === 'boolean' || $typeKey === 'status'):
                $sqlType = 'TINYINT(1)';
                break; // Great for status/flags
            case ($typeKey === 'smallint'):
                $sqlType = 'SMALLINT(6)';
                break;
            case ($typeKey === 'mediumint'):
                $sqlType = 'MEDIUMINT(9)';
                break;
            case ($typeKey === 'bigint'):
                $sqlType = 'BIGINT(20)';
                break;

            // --- MONEY & MATH ---
            case ($typeKey === 'float'):
                $sqlType = 'FLOAT';
                break; // Standard float
            case ($typeKey === 'double'):
                $sqlType = 'DOUBLE(10,2)';
                break;
            case ($typeKey === 'money' || $typeKey === 'price'):
                $sqlType = 'DECIMAL(10,2)';
                break;
            case ($typeKey === 'percent'):
                $sqlType = 'DECIMAL(5,2)';
                break; // 0.00 to 999.99

            // --- LARGE DATA ---
            case ($typeKey === 'text'):
                $sqlType = 'TEXT';
                break;
            case ($typeKey === 'mediumtext'):
                $sqlType = 'MEDIUMTEXT';
                break;
            case ($typeKey === 'longtext' || $typeKey === 'content' || $typeKey === 'desc'):
                $sqlType = 'LONGTEXT';
                break; // 4GB text
            case ($typeKey === 'json'):
                $sqlType = 'JSON';
                break;
            case ($typeKey === 'blob'):
                $sqlType = 'BLOB';
                break;
            case ($typeKey === 'binary'):
                $sqlType = 'LONGBLOB';
                break;

            // --- FALLBACK ---
            default:
                $sqlType = $parts[0]; // Allow raw SQL like "ENUM('a','b')"
        }

        // 2. Append Attributes (e.g., NOT NULL, UNIQUE, DEFAULT)
        if (!empty($attributes)) {
            return "$sqlType $attributes";
        }

        // 3. Smart Defaults for "No Attributes"
        // If the user didn't specify NULL or DEFAULT, we apply strict standards for certain types.
        $notNullTypes = [
            'rel',
            'fk',
            'ref',
            'uuid',
            'bool',
            'boolean',
            'status',
            'money',
            'price',
            'percent',
            'email',
            'slug',
            'password'
        ];

        if (in_array($typeKey, $notNullTypes)) {
            return "$sqlType NOT NULL";
        }

        return $sqlType;
    }

    /**
     * Normalizes MySQL type aliases and ignored integer display widths.
     */
    private static function normalizeSchemaType(string $type): string
    {
        $type = strtolower(trim(preg_replace('/\s+/', ' ', $type)));
        $type = preg_replace('/\b(tinyint|smallint|mediumint|int|integer|bigint)\(\d+\)/', '$1', $type);
        $type = preg_replace('/\binteger\b/', 'int', $type);
        $type = preg_replace('/\bdouble precision\b/', 'double', $type);
        return trim($type);
    }

    /**
     * Converts a requested SQL column definition into comparable schema metadata.
     */
    private static function requestedColumnMeta(string $definition): array
    {
        $normalized = trim(preg_replace('/\s+/', ' ', $definition));
        $typePattern = '/^([a-z]+(?:\s+precision)?(?:\((?:[^()\'"]+|\'[^\']*\'|"[^"]*")*\))?(?:\s+unsigned)?)/i';
        preg_match($typePattern, $normalized, $typeMatch);
        $type = self::normalizeSchemaType($typeMatch[1] ?? strtok($normalized, ' '));
        $upper = strtoupper($normalized);
        $primary = preg_match('/\bPRIMARY\s+KEY\b/i', $normalized) === 1;
        $autoIncrement = str_contains($upper, 'AUTO_INCREMENT');
        $notNull = $primary || $autoIncrement || preg_match('/\bNOT\s+NULL\b/i', $normalized) === 1;
        $explicitNull = !$notNull && preg_match('/(?<!NOT\s)\bNULL\b/i', $normalized) === 1;
        $defaultPresent = preg_match(
            '/\bDEFAULT\s+((?:\'(?:\'\'|[^\'])*\')|(?:"(?:""|[^"])*")|[^\s,]+)/i',
            $normalized,
            $defaultMatch
        ) === 1;
        $default = $defaultPresent ? self::normalizeSchemaDefault($defaultMatch[1]) : null;
        $onUpdate = preg_match('/\bON\s+UPDATE\s+([^\s,]+)/i', $normalized, $updateMatch) === 1
            ? self::normalizeSchemaDefault($updateMatch[1])
            : null;
        $collation = preg_match('/\bCOLLATE\s+([a-zA-Z0-9_]+)/i', $normalized, $collationMatch) === 1
            ? strtolower($collationMatch[1])
            : null;

        return [
            'type' => $type,
            'null' => $notNull ? 'NO' : ($explicitNull ? 'YES' : 'YES'),
            'default_present' => $defaultPresent,
            'default' => $default,
            'auto_increment' => $autoIncrement,
            'on_update' => $onUpdate,
            'primary' => $primary,
            'unique' => preg_match('/\bUNIQUE\b/i', $normalized) === 1,
            'collation' => $collation,
        ];
    }

    private static function normalizeSchemaDefault(mixed $value): ?string
    {
        if ($value === null)
            return null;
        $value = trim((string) $value);
        if (
            (str_starts_with($value, "'") && str_ends_with($value, "'"))
            || (str_starts_with($value, '"') && str_ends_with($value, '"'))
        ) {
            $value = substr($value, 1, -1);
        }
        $value = strtolower(trim($value));
        $value = preg_replace('/\bcurrent_timestamp\(\)/', 'current_timestamp', $value);
        return $value === 'null' ? null : $value;
    }

    /**
     * Compares the complete meaningful column shape, not only its type prefix.
     */
    private static function columnMatchesDefinition(array $current, string $definition): bool
    {
        $requested = self::requestedColumnMeta($definition);
        $currentType = self::normalizeSchemaType((string) ($current['Type'] ?? ''));
        if ($requested['type'] !== $currentType)
            return false;
        if ($requested['null'] !== strtoupper((string) ($current['Null'] ?? 'YES')))
            return false;

        $currentDefault = self::normalizeSchemaDefault($current['Default'] ?? null);
        if ($requested['default_present'] && $requested['default'] !== $currentDefault)
            return false;
        if (!$requested['default_present'] && $currentDefault !== null)
            return false;

        $extra = strtolower((string) ($current['Extra'] ?? ''));
        if ($requested['auto_increment'] !== str_contains($extra, 'auto_increment'))
            return false;
        $currentOnUpdate = preg_match('/on update\s+([^\s]+)/i', $extra, $match) === 1
            ? self::normalizeSchemaDefault($match[1])
            : null;
        if ($requested['on_update'] !== $currentOnUpdate)
            return false;

        if (
            $requested['collation'] !== null
            && $requested['collation'] !== strtolower((string) ($current['Collation'] ?? ''))
        ) {
            return false;
        }
        return true;
    }

    /**
     * PRIMARY/UNIQUE are synchronized separately from MODIFY COLUMN definitions.
     */
    private static function alterationColumnDefinition(string $definition): string
    {
        $definition = preg_replace('/\s+PRIMARY\s+KEY\b/i', '', $definition);
        $definition = preg_replace('/\s+UNIQUE(?:\s+KEY)?\b/i', '', $definition);
        return trim(preg_replace('/\s+/', ' ', $definition));
    }

    private static function schemaSignature(string $table, array $columns, array $constraints): string
    {
        return hash('sha256', json_encode([
            'database' => (string) self::$dbname,
            'charset' => (string) self::$charset,
            'table' => $table,
            'columns' => $columns,
            'constraints' => $constraints,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private static function schemaCacheKey(string $table): string
    {
        return 'phdb:schema:' . hash('sha256', (string) self::$dbname . '|' . $table);
    }

    private static function schemaCacheHit(string $table, string $signature): bool
    {
        $localKey = (string) self::$dbname . '.' . $table;
        $local = self::$schemaSyncCache[$localKey] ?? null;
        if (
            is_array($local)
            && hash_equals((string) ($local['signature'] ?? ''), $signature)
            && (int) ($local['checked_at'] ?? 0) >= time() - self::SCHEMA_VERIFY_TTL
        ) {
            return true;
        }
        if (!class_exists('PHLS'))
            return false;
        try {
            $cached = PHLS::get(self::schemaCacheKey($table));
            if (
                is_array($cached)
                && hash_equals((string) ($cached['signature'] ?? ''), $signature)
                && (int) ($cached['checked_at'] ?? 0) >= time() - self::SCHEMA_VERIFY_TTL
            ) {
                self::$schemaSyncCache[$localKey] = [
                    'signature' => $signature,
                    'checked_at' => (int) $cached['checked_at'],
                ];
                return true;
            }
        } catch (\Throwable $ignored) {
        }
        return false;
    }

    private static function rememberSchemaSignature(string $table, string $signature): void
    {
        self::$schemaSyncCache[(string) self::$dbname . '.' . $table] = [
            'signature' => $signature,
            'checked_at' => time(),
        ];
        if (!class_exists('PHLS'))
            return;
        try {
            PHLS::add(self::schemaCacheKey($table), [
                'signature' => $signature,
                'checked_at' => time(),
            ], 10, ['phdb-schema']);
        } catch (\Throwable $ignored) {
        }
    }

    private static function invalidateSchemaCache(string $table): void
    {
        unset(self::$schemaSyncCache[(string) self::$dbname . '.' . $table]);
        if (!class_exists('PHLS'))
            return;
        try {
            PHLS::remove(self::schemaCacheKey($table));
        } catch (\Throwable $ignored) {
        }
    }

    private static function acquireSchemaLock(string $table): ?string
    {
        $lock = 'phdb_schema_' . substr(hash('sha256', (string) self::$dbname . '|' . $table), 0, 40);
        $result = self::query('SELECT GET_LOCK(?, 10) AS acquired', [$lock], true);
        return is_array($result) && (int) ($result['acquired'] ?? 0) === 1 ? $lock : null;
    }

    private static function releaseSchemaLock(?string $lock): void
    {
        if ($lock === null)
            return;
        try {
            self::query('SELECT RELEASE_LOCK(?) AS released', [$lock], true);
        } catch (\Throwable $ignored) {
        }
    }

    /**
     * Create a database manually (Utility function).
     * Note: connect() handles this automatically now, but this remains for manual use.
     *
     * @param string $dbname The name of the database.
     * @param string $collation Best auto-compatible collation.
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function addDB(string $dbname, string $collation = 'utf8mb4_unicode_ci')
    {
        self::assertIdentifier($dbname, 'database name');
        self::assertIdentifier($collation, 'collation');
        $driver = self::active();
        if ($driver !== null) {
            return $driver->name() === 'sqlite' ? true : self::query('SELECT 1');
        }
        $query = "CREATE DATABASE IF NOT EXISTS `$dbname` CHARACTER SET utf8mb4 COLLATE $collation";
        return self::query($query);
    }

    /**
     * Create or fully synchronize a table from one schema definition.
     *
     * With synchronization enabled (the default), columns are added, modified,
     * reordered, or removed so the database matches the supplied array. Repeated
     * calls use a schema-signature fast path, while an advisory lock serializes
     * real DDL work across concurrent requests. Type conversions run in strict
     * mode so incompatible existing data causes the ALTER to fail instead of
     * being silently truncated.
     *
     * @param string $table_name The table name.
     * @param array $columns Associative schema array ['column' => 'definition'].
     * @param mixed $sync TRUE to synchronize an existing table; FALSE to create only.
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function createTable(string $table_name, array $columns, mixed $sync = true)
    {
        self::assertIdentifier($table_name, 'table name');
        $driver = self::active();
        if ($driver !== null) {
            return self::createTableVia($driver, $table_name, $columns, $sync);
        }
        if ($columns === [])
            throw new \InvalidArgumentException('Table schema cannot be empty.');
        if ($sync === "")
            $sync = true;
        $sync = (bool) $sync;

        $sql_columns = [];
        $sql_constraints = [];
        $parsed_for_sync = [];

        foreach ($columns as $name => $def) {
            if (is_int($name)) {
                $name = $def;
                $def = 'text';
            }
            $name = (string) $name;
            $def = (string) $def;
            self::assertIdentifier($name, 'column name');

            $fk_sql = "";
            if (preg_match('/fk\(([^.]+)\.([^)]+)\)/i', $def, $matches)) {
                $ref_table = self::assertIdentifier(trim($matches[1]), 'foreign table name');
                $ref_col = self::assertIdentifier(trim($matches[2]), 'foreign column name');
                $constraint_name = "fk_{$table_name}_{$name}";
                $fk_sql = ", CONSTRAINT `$constraint_name` FOREIGN KEY (`$name`) REFERENCES `$ref_table`(`$ref_col`) ON DELETE CASCADE ON UPDATE CASCADE";
                $def = str_replace($matches[0], '', $def);
            }

            $parsed_def = self::parseSchema($def);

            $sql_columns[] = "`$name` $parsed_def";
            if (!empty($fk_sql)) {
                $sql_constraints[] = $fk_sql;
            }

            $parsed_for_sync[$name] = $parsed_def;
        }

        $signature = self::schemaSignature($table_name, $parsed_for_sync, $sql_constraints);
        if ($sync && self::schemaCacheHit($table_name, $signature))
            return true;

        $schemaLock = self::acquireSchemaLock($table_name);
        if ($schemaLock === null) {
            self::handleError("Schema sync lock timed out for '$table_name'.", true);
            return false;
        }

        try {
            // Another worker may have completed the same sync while this worker waited.
            if ($sync && self::schemaCacheHit($table_name, $signature))
                return true;

            $tableExists = !empty(self::query('SHOW TABLES LIKE ?', [$table_name]));
            if (!$tableExists) {
                $sql = "CREATE TABLE `$table_name` (" . implode(", ", $sql_columns);
                if ($sql_constraints)
                    $sql .= implode(" ", $sql_constraints);
                $sql .= ") ENGINE=InnoDB DEFAULT CHARSET=" . self::$charset;
                $created = self::query($sql);
                if ($created)
                    self::rememberSchemaSignature($table_name, $signature);
                return (bool) $created;
            }

            if (!$sync)
                return true;

            $dbColsRaw = self::query("SHOW FULL COLUMNS FROM `$table_name`");
            $existingCols = [];
            $existingOrder = [];
            foreach ((array) $dbColsRaw as $column) {
                $field = (string) ($column['Field'] ?? '');
                if ($field === '')
                    continue;
                $existingCols[$field] = $column;
                $existingOrder[] = $field;
            }

            $alterations = [];
            $desiredOrder = array_keys($parsed_for_sync);
            $desiredPrimary = [];
            $desiredUnique = [];
            $existingPrimary = [];
            foreach ($parsed_for_sync as $name => $definition) {
                $meta = self::requestedColumnMeta($definition);
                if ($meta['primary'])
                    $desiredPrimary[] = $name;
                if ($meta['unique'])
                    $desiredUnique[] = $name;
            }
            foreach ($existingCols as $name => $column) {
                if (strtoupper((string) ($column['Key'] ?? '')) === 'PRI')
                    $existingPrimary[] = $name;
            }

            $uniqueIndexes = [];
            foreach ((array) self::query("SHOW INDEX FROM `$table_name`") as $index) {
                if ((int) ($index['Non_unique'] ?? 1) !== 0 || ($index['Key_name'] ?? '') === 'PRIMARY') {
                    continue;
                }
                $indexName = (string) ($index['Key_name'] ?? '');
                $uniqueIndexes[$indexName][] = (string) ($index['Column_name'] ?? '');
            }
            $existingSingleUnique = [];
            foreach ($uniqueIndexes as $indexName => $indexColumns) {
                if (count($indexColumns) === 1) {
                    $existingSingleUnique[$indexColumns[0]] = $indexName;
                }
            }
            foreach ($existingSingleUnique as $column => $indexName) {
                if (!in_array($column, $desiredUnique, true)) {
                    self::assertIdentifier($indexName, 'index name');
                    $alterations[] = "DROP INDEX `$indexName`";
                }
            }

            if ($existingPrimary !== $desiredPrimary && $existingPrimary) {
                $alterations[] = 'DROP PRIMARY KEY';
            }

            $previousCol = null;
            foreach ($parsed_for_sync as $colName => $colDef) {
                $position = $previousCol ? "AFTER `$previousCol`" : 'FIRST';
                $alterDef = self::alterationColumnDefinition($colDef);
                if (!isset($existingCols[$colName])) {
                    $alterations[] = "ADD COLUMN `$colName` $alterDef $position";
                } else {
                    $currentIndex = array_search($colName, $existingOrder, true);
                    $expectedIndex = array_search($colName, $desiredOrder, true);
                    $orderChanged = $currentIndex !== $expectedIndex;
                    if (!self::columnMatchesDefinition($existingCols[$colName], $colDef) || $orderChanged) {
                        $alterations[] = "MODIFY COLUMN `$colName` $alterDef $position";
                    }
                }
                $previousCol = $colName;
            }

            foreach ($existingCols as $dbColName => $details) {
                if (!array_key_exists($dbColName, $parsed_for_sync)) {
                    $alterations[] = "DROP COLUMN `$dbColName`";
                }
            }

            if ($existingPrimary !== $desiredPrimary && $desiredPrimary) {
                $primaryColumns = implode(', ', array_map(
                    static fn(string $column): string => "`$column`",
                    $desiredPrimary
                ));
                $alterations[] = "ADD PRIMARY KEY ($primaryColumns)";
            }
            foreach ($desiredUnique as $column) {
                if (isset($existingSingleUnique[$column]))
                    continue;
                $indexName = 'uq_' . $table_name . '_' . $column;
                if (strlen($indexName) > 64) {
                    $indexName = substr($indexName, 0, 47) . '_' . substr(hash('sha256', $indexName), 0, 16);
                }
                self::assertIdentifier($indexName, 'index name');
                $alterations[] = "ADD UNIQUE KEY `$indexName` (`$column`)";
            }

            if (!$alterations) {
                self::rememberSchemaSignature($table_name, $signature);
                return true;
            }

            // Strict conversion prevents silent truncation; incompatible data fails unchanged.
            self::query(
                "SET SESSION sql_mode = CONCAT_WS(',', @@SESSION.sql_mode, 'STRICT_ALL_TABLES')"
            );
            $synced = self::query("ALTER TABLE `$table_name` " . implode(', ', $alterations));
            if ($synced)
                self::rememberSchemaSignature($table_name, $signature);
            return (bool) $synced;
        } catch (\Throwable $error) {
            self::invalidateSchemaCache($table_name);
            self::handleError("Sync failed for '$table_name': " . $error->getMessage(), true);
            return false;
        } finally {
            self::releaseSchemaLock($schemaLock);
        }
    }

    /**
     * Drop a table from the database.
     *
     * @param string $table_name The name of the table to drop.
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function dropTable(string $table_name)
    {
        self::assertIdentifier($table_name, 'table name');
        $sql = "DROP TABLE IF EXISTS `$table_name`";
        $result = self::query($sql);
        if ($result)
            self::invalidateSchemaCache($table_name);
        return $result;
    }

    /**
     * Alter a table in the database.
     *
     * @param string $table_name The name of the table to alter.
     * @param array $changes An array of SQL statements for alterations.
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function alterTable(string $table_name, array $changes)
    {
        self::assertIdentifier($table_name, 'table name');
        if (empty($changes)) {
            throw new \InvalidArgumentException('ALTER TABLE requires at least one change.');
        }
        foreach ($changes as $change) {
            if (
                !is_string($change) ||
                str_contains($change, ';') ||
                str_contains($change, '--') ||
                str_contains($change, '/*') ||
                !preg_match('/^\s*(ADD|MODIFY|CHANGE|DROP|RENAME)\b/i', $change)
            ) {
                throw new \InvalidArgumentException('Unsafe or unsupported ALTER TABLE change.');
            }
        }
        $sql = "ALTER TABLE `$table_name` ";
        $sql .= implode(', ', $changes);
        $result = self::query($sql);
        if ($result)
            self::invalidateSchemaCache($table_name);
        return $result;
    }

    /**
     * Truncate a table in the database.
     *
     * @param string $table_name The name of the table to truncate.
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function truncateTable(string $table_name)
    {
        self::assertIdentifier($table_name, 'table name');
        $driver = self::active();
        if ($driver !== null && $driver->name() === 'sqlite') {
            // SQLite has no TRUNCATE; DELETE empties the table, and clearing
            // sqlite_sequence restores the AUTOINCREMENT counter like TRUNCATE.
            $emptied = self::query('DELETE FROM `' . $table_name . '`');
            if ($emptied !== false && self::query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'", [], true) !== null) {
                self::query('DELETE FROM sqlite_sequence WHERE name = ?', [$table_name]);
            }
            return $emptied;
        }
        $sql = "TRUNCATE TABLE `$table_name`";
        return self::query($sql);
    }

    /**
     * Find records in the database based on specific conditions.
     *
     * @param string $table The name of the table.
     * @param string $columns The columns to select (comma separated).
     * @param array $conditions An associative array of conditions for the WHERE clause.
     * @return mysqli_result|bool The resulting mysqli_result object or FALSE on failure.
     */
    public static function findBy(string $table, string $columns = '*', array $conditions = [], ?int $limit = null, ?int $offset = null)
    {
        return self::select($table, $columns, $conditions, $limit, $offset);
    }

    /**
     * Search records in the database based on specified conditions.
     * - If $conditions is an array, it searches specific columns (e.g., ["name" => "sakib"]).
     * - If $conditions is a string, it searches ALL columns in the table for the keyword (e.g., "sakib").
     *
     * @param string $table The name of the table.
     * @param string $columns The columns to select (comma-separated or '*' for all).
     * @param array|string $conditions Associative array (column => value) OR string (search all columns).
     * @param int|null $limit Maximum records to retrieve.
     * @param int|null $offset Records to skip.
     * @param string|null $orderBy Column(s) to order by.
     * @param string|null $groupBy Column(s) to group by.
     * @param array|null $joins JOIN clauses.
     * @return array|bool Query results or FALSE on failure.
     */
    public static function search(string $table, string $columns = '*', array|string $conditions = [], ?int $limit = null, ?int $offset = null, ?string $orderBy = null, ?string $groupBy = null, ?array $joins = null)
    {
        self::assertIdentifier($table, 'table name');
        $where = [];
        if (is_string($conditions)) {
            $keyword = trim($conditions);
            if ($keyword !== '') {
                $or = [];
                $driver = self::active();
                if ($driver !== null) {
                    // PostgreSQL rejects LIKE on non-text columns; restrict the
                    // all-column keyword search to text-like columns there.
                    foreach ($driver->columns($table) as $column) {
                        if (preg_match('/(char|text|clob|json|uuid)/i', (string) ($column['Type'] ?? ''))) {
                            $or[$column['Field'] . ' LIKE'] = $keyword;
                        }
                    }
                } else {
                    foreach (self::columns($table) as $column) {
                        self::assertIdentifier((string) $column, 'column name');
                        $or[$column . ' LIKE'] = $keyword;
                    }
                }
                if ($or)
                    $where['OR'] = $or;
            }
        } else {
            foreach ($conditions as $column => $value) {
                self::assertIdentifier((string) $column, 'column name');
                $where[$column . ' LIKE'] = $value;
            }
        }
        return self::select($table, $columns, $where, $limit, $offset, $orderBy, $groupBy, $joins);
    }

    /**
     * Get the available columns from a specified table in the database.
     *
     * @param string $table The name of the table.
     * @param string|array|null $filter Optional. A pattern or array of patterns to filter column names using 'LIKE'.
     * @param string|array|null $skip Optional. A pattern or array of patterns to exclude column names using 'LIKE'.
     * @return array Returns an array of column names on success or an empty array on failure.
     */
    public static function columns(string $table, string|array|null $filter = null, string|array|null $skip = null)
    {
        self::assertIdentifier($table, 'table name');
        $driver = self::active();
        $result = $driver !== null
            ? $driver->columns($table)
            : self::query("SHOW COLUMNS FROM `$table`");
        if (is_array($result)) {
            $columns = array_column($result, 'Field');
            if ($filter) {
                $columns = array_filter($columns, function ($column) use ($filter) {
                    foreach ((array) $filter as $pattern) {
                        if (stripos($column, $pattern) !== false) {
                            return true;
                        }
                    }
                    return false;
                });
            }
            if ($skip) {
                $columns = array_filter($columns, function ($column) use ($skip) {
                    foreach ((array) $skip as $pattern) {
                        if (stripos($column, $pattern) !== false) {
                            return false;
                        }
                    }
                    return true;
                });
            }
            return array_values($columns);
        }
        return [];
    }

    /**
     * Delete records from the database based on specific conditions.
     *
     * @param string $table The name of the table.
     * @param array $conditions An associative array of conditions for the WHERE clause.
     * @return bool TRUE on success, FALSE on failure.
     */
    public static function deleteBy(string $table, array $conditions)
    {
        return self::delete($table, $conditions);
    }

    /**
     * Paginate results with total count information
     *
     * @param string $table Table name
     * @param string $columns Columns to select
     * @param array $where Conditions
     * @param int $page Current page (1-based)
     * @param int $per_page Items per page
     * @return array|bool Array with data and pagination info or FALSE on failure
     */
    public static function paginate(string $table, string $columns = '*', array $where = [], int $page = 1, int $per_page = 10)
    {
        $per_page = max(1, $per_page);
        $page = max(1, $page);
        $offset = ($page - 1) * $per_page;
        $data = self::select($table, $columns, $where, $per_page, $offset);

        if ($data === false) {
            return false;
        }

        $total = self::count($table, $where);

        return [
            'data' => $data,
            'total' => $total,
            'per_page' => $per_page,
            'current_page' => $page,
            'last_page' => ceil($total / $per_page),
            'from' => $offset + 1,
            'to' => min($offset + $per_page, $total)
        ];
    }

    /**
     * Get sum of a column safely.
     * Returns 0 instead of NULL/False on failure.
     *
     * @param string $table Table name
     * @param string $column Column to sum
     * @param array $where Conditions (optional)
     * @return float|int Sum value or 0
     */
    public static function sum(string $table, string $column, array $where = [])
    {
        try {
            self::assertIdentifier($table, 'table name');
            self::assertIdentifier($column, 'column name');
            $sql = "SELECT SUM(`$column`) as total FROM `$table`";

            $params = [];
            if (!empty($where)) {
                $conditions = [];
                foreach ($where as $key => $value) {
                    self::assertIdentifier((string) $key, 'column name');
                    $conditions[] = "`$key` = ?";
                    $params[] = $value;
                }
                $sql .= " WHERE " . implode(' AND ', $conditions);
            }

            $result = self::query($sql, $params);

            // Return 0 if result is null, empty or false
            return ($result && isset($result[0]['total'])) ? $result[0]['total'] + 0 : 0;

        } catch (Exception $e) {
            self::handleError("Sum failed: " . $e->getMessage(), true);
            return 0;
        }
    }

    /**
     * Get average of a column safely.
     * Returns 0 instead of NULL/False on failure.
     *
     * @param string $table Table name
     * @param string $column Column to average
     * @param array $where Conditions (optional)
     * @return float Average value or 0
     */
    public static function avg(string $table, string $column, array $where = [])
    {
        try {
            self::assertIdentifier($table, 'table name');
            self::assertIdentifier($column, 'column name');
            $sql = "SELECT AVG(`$column`) as average FROM `$table`";

            $params = [];
            if (!empty($where)) {
                $conditions = [];
                foreach ($where as $key => $value) {
                    self::assertIdentifier((string) $key, 'column name');
                    $conditions[] = "`$key` = ?";
                    $params[] = $value;
                }
                $sql .= " WHERE " . implode(' AND ', $conditions);
            }

            $result = self::query($sql, $params);
            return ($result && isset($result[0]['average'])) ? (float) $result[0]['average'] : 0;

        } catch (Exception $e) {
            self::handleError("Avg failed: " . $e->getMessage(), true);
            return 0;
        }
    }

    /**
     * Get maximum value of a column safely.
     * Returns 0 instead of NULL/False on failure.
     *
     * @param string $table Table name
     * @param string $column Column to check
     * @param array $where Conditions (optional)
     * @return mixed Max value or 0
     */
    public static function max(string $table, string $column, array $where = [])
    {
        try {
            self::assertIdentifier($table, 'table name');
            self::assertIdentifier($column, 'column name');
            $sql = "SELECT MAX(`$column`) as max_val FROM `$table`";

            $params = [];
            if (!empty($where)) {
                $conditions = [];
                foreach ($where as $key => $value) {
                    self::assertIdentifier((string) $key, 'column name');
                    $conditions[] = "`$key` = ?";
                    $params[] = $value;
                }
                $sql .= " WHERE " . implode(' AND ', $conditions);
            }

            $result = self::query($sql, $params);
            return ($result && isset($result[0]['max_val'])) ? $result[0]['max_val'] : 0;

        } catch (Exception $e) {
            self::handleError("Max failed: " . $e->getMessage(), true);
            return 0;
        }
    }

    /**
     * Get minimum value of a column safely.
     * Returns 0 instead of NULL/False on failure.
     *
     * @param string $table Table name
     * @param string $column Column to check
     * @param array $where Conditions (optional)
     * @return mixed Min value or 0
     */
    public static function min(string $table, string $column, array $where = [])
    {
        try {
            self::assertIdentifier($table, 'table name');
            self::assertIdentifier($column, 'column name');
            $sql = "SELECT MIN(`$column`) as min_val FROM `$table`";

            $params = [];
            if (!empty($where)) {
                $conditions = [];
                foreach ($where as $key => $value) {
                    self::assertIdentifier((string) $key, 'column name');
                    $conditions[] = "`$key` = ?";
                    $params[] = $value;
                }
                $sql .= " WHERE " . implode(' AND ', $conditions);
            }

            $result = self::query($sql, $params);
            return ($result && isset($result[0]['min_val'])) ? $result[0]['min_val'] : 0;

        } catch (Exception $e) {
            self::handleError("Min failed: " . $e->getMessage(), true);
            return 0;
        }
    }

    /**
     * Count records safely.
     * Returns 0 instead of NULL/False on failure.
     *
     * @param string $table Table name
     * @param string|array|null $column Column name (optional) or array of columns
     * @param array|null $conditions Conditions (optional)
     * @return int Count or 0
     */
    public static function count(string $table, string|array|null $column = null, array|null $conditions = null): int
    {

        try {
            self::assertIdentifier($table, 'table name');

            $sql = "SELECT COUNT(*) as count FROM `$table`";
            $whereParts = [];
            $params = [];

            /*
            =====================================
            MODE 1 → GENERAL
            PHDB::count("posts", "category", ["category" => "news"])
            =====================================
            */

            if (is_string($column) && is_array($conditions)) {
                foreach ($conditions as $key => $value) {
                    $operator = "=";
                    $colName = $key;

                    if (preg_match('/^(.+?)\s+(=|!=|<>|<|>|<=|>=|LIKE|NOT LIKE|IN|NOT IN|BETWEEN|IS NULL|IS NOT NULL)$/i', $key, $match)) {
                        $colName = trim($match[1]);
                        $operator = strtoupper($match[2]);
                    }
                    self::assertIdentifier((string) $colName, 'column name');

                    // IN / NOT IN
                    if (in_array($operator, ['IN', 'NOT IN']) && is_array($value)) {
                        if ($value === []) {
                            $whereParts[] = '0 = 1';
                            continue;
                        }
                        $placeholders = implode(',', array_fill(0, count($value), '?'));
                        $whereParts[] = "`$colName` $operator ($placeholders)";
                        $params = array_merge($params, $value);
                    }

                    // BETWEEN
                    elseif ($operator === 'BETWEEN' && is_array($value) && count($value) === 2) {
                        $whereParts[] = "`$colName` BETWEEN ? AND ?";
                        $params[] = $value[0];
                        $params[] = $value[1];
                    }

                    // NULL
                    elseif ($operator === 'IS NULL' || $operator === 'IS NOT NULL' || is_null($value)) {
                        $op = ($operator === 'IS NULL' || $operator === 'IS NOT NULL')
                            ? $operator
                            : (in_array($operator, ['!=', '<>'], true) ? 'IS NOT NULL' : 'IS NULL');
                        $whereParts[] = "`$colName` $op";
                    }

                    // LIKE / NOT LIKE
                    elseif ($operator === 'LIKE' || $operator === 'NOT LIKE') {
                        $whereParts[] = "`$colName` $operator ?";
                        $strVal = (string) $value;
                        $params[] = str_contains($strVal, '%') ? $strVal : "%{$strVal}%";
                    }

                    // Normal operators
                    else {
                        $whereParts[] = "`$colName` $operator ?";
                        $params[] = $value;
                    }
                }
            }

            /*
            =====================================
            MODE 2 → DIRECT ARRAY (Smart Mode)
            PHDB::count("posts", ["category like" => "%news%"])
            =====================================
            */ elseif (is_array($column)) {

                foreach ($column as $key => $value) {

                    $operator = "=";
                    $colName = $key;

                    if (preg_match('/^(.+?)\s+(=|!=|<>|<|>|<=|>=|LIKE|NOT LIKE|IN|NOT IN|BETWEEN|IS NULL|IS NOT NULL)$/i', $key, $match)) {
                        $colName = trim($match[1]);
                        $operator = strtoupper($match[2]);
                    }
                    self::assertIdentifier((string) $colName, 'column name');

                    if (in_array($operator, ['IN', 'NOT IN']) && is_array($value)) {
                        if ($value === []) {
                            $whereParts[] = '0 = 1';
                            continue;
                        }
                        $placeholders = implode(',', array_fill(0, count($value), '?'));
                        $whereParts[] = "`$colName` $operator ($placeholders)";
                        $params = array_merge($params, $value);
                    } elseif ($operator === 'BETWEEN' && is_array($value) && count($value) === 2) {
                        $whereParts[] = "`$colName` BETWEEN ? AND ?";
                        $params[] = $value[0];
                        $params[] = $value[1];
                    } elseif ($operator === 'IS NULL' || $operator === 'IS NOT NULL' || is_null($value)) {
                        $whereParts[] = "`$colName` " . (($operator === 'IS NULL' || $operator === 'IS NOT NULL')
                            ? $operator
                            : (in_array($operator, ['!=', '<>'], true) ? 'IS NOT NULL' : 'IS NULL'));
                    } elseif ($operator === 'LIKE' || $operator === 'NOT LIKE') {
                        $whereParts[] = "`$colName` $operator ?";
                        $params[] = str_contains((string) $value, '%') ? $value : "%$value%";
                    } else {
                        $whereParts[] = "`$colName` $operator ?";
                        $params[] = $value;
                    }
                }
            }

            if (!empty($whereParts)) {
                $sql .= " WHERE " . implode(" AND ", $whereParts);
            }

            $result = self::query($sql, $params);

            return ($result && isset($result[0]['count']))
                ? (int) $result[0]['count']
                : 0;

        } catch (Exception $e) {
            self::handleError("Count failed: " . $e->getMessage(), true);
            return 0;
        }
    }

    /**
     * Check if a record exists in the database.
     * Uses Standard Where Array. No auto-ID guessing for safety.
     *
     * @param string $table The table name.
     * @param array $where Associative array of conditions ['slug' => 'abc'].
     * @return bool True if exists, False otherwise.
     */
    public static function exists(string $table, array $where = [])
    {
        try {
            if (!is_array($where)) {
                return false;
            }

            $result = self::select($table, '*', $where, 1);

            return !empty($result);

        } catch (Exception $e) {
            self::handleError("Exists check failed: " . $e->getMessage(), true);
            return false;
        }
    }

    /**
     * Serving JSON API responses instantly with Smart Pagination & Formatting.
     *
     * @param string $table     Table Name.
     * @param string|array $columns Columns to select (Default: '*').
     * @param array $where      Conditions (Default: []).
     * @param array $options    Advanced settings:
     *      - return_into (string): JSON key for data (Default: 'data').
     *      - page (int): If set, enables pagination.
     *      - per_page (int): Items per page.
     *      - order_by (string): 'id DESC'.
     *      - joins (array): ['LEFT JOIN...'].
     *      - group_by (string).
     *      - as_array (bool): Return PHP array instead of JSON output (Default: false).
     *      - debug (bool): Force debug mode.
     * @param bool $return Shortcut for $options into as_array (bool): Return PHP array instead of JSON output (Default: false).
     * 
     * @return void|array Outputs JSON and exits, or returns array if 'as_array'=>true.
     */
    public static function api(string $table, string|array $columns = '*', array $where = [], array $options = [], bool $return = false)
    {
        self::assertIdentifier($table, 'table name');
        // 1. Setup Configuration
        $options['as_array'] = $return ?? false;
        $dataKey = $options['return_into'] ?? 'data';
        $debugMode = $options['debug'] ?? (self::$error === true);
        $returnAsArray = $options['as_array'] ?? false;

        // Response Structure
        $response = [
            'status' => true,
            'message' => 'Data retrieved successfully',
            $dataKey => [],
            'meta' => null
        ];

        try {
            // 2. Prepare Query Parts
            $cols = self::formatColumn(is_array($columns) ? implode(',', $columns) : $columns);
            $sql = "SELECT $cols FROM `$table`";

            // Joins
            if (!empty($options['joins'])) {
                $sql .= " " . self::formatJoins((array) $options['joins']);
            }

            // Where
            $params = [];
            $finalWhere = '';
            if (!empty($where)) {

                $buildConditions = function ($where, $logic = 'AND') use (&$params, &$buildConditions) {
                    $groupConditions = [];

                    foreach ($where as $key => $value) {

                        // OR Group
                        if (strtoupper($key) === 'OR' && is_array($value)) {
                            $orGroup = $buildConditions($value, 'OR');
                            if (!empty($orGroup)) {
                                $groupConditions[] = "($orGroup)";
                            }
                            continue;
                        }

                        $operator = '=';
                        $column = $key;

                        // FULLTEXT
                        if (preg_match('/^FULLTEXT\((.*?)\)$/i', $key, $match)) {
                            $groupConditions[] = self::buildFullTextCondition($match[1], $value, $params);
                            continue;
                        }

                        // Detect operator
                        if (preg_match('/(.*)\s+(>=|<=|<>|!=|>|<|=|LIKE|NOT LIKE|IN|NOT IN|BETWEEN|IS NULL|IS NOT NULL)$/i', $key, $matches)) {
                            $column = trim($matches[1]);
                            $operator = strtoupper($matches[2]);
                        }
                        self::assertIdentifier((string) $column, 'column name');

                        if ($value === null) {
                            $groupConditions[] = "`$column` " .
                                (in_array($operator, ['!=', '<>', 'IS NOT NULL'], true) ? 'IS NOT NULL' : 'IS NULL');
                            continue;
                        }

                        // BETWEEN
                        if ($operator === 'BETWEEN' && is_array($value) && count($value) === 2) {
                            $groupConditions[] = "`$column` BETWEEN ? AND ?";
                            $params[] = $value[0];
                            $params[] = $value[1];
                            continue;
                        }

                        // IN
                        if (in_array($operator, ['IN', 'NOT IN'], true) && is_array($value)) {
                            if ($value === []) {
                                $groupConditions[] = '0 = 1';
                                continue;
                            }
                            $placeholders = implode(',', array_fill(0, count($value), '?'));
                            $groupConditions[] = "`$column` $operator ($placeholders)";
                            foreach ($value as $v)
                                $params[] = $v;
                            continue;
                        }

                        // NULL
                        if ($operator === 'IS NULL' || $operator === 'IS NOT NULL') {
                            $groupConditions[] = "`$column` $operator";
                            continue;
                        }

                        // LIKE
                        if ($operator === 'LIKE' || $operator === 'NOT LIKE') {
                            $groupConditions[] = "`$column` $operator ?";
                            $params[] = str_contains((string) $value, '%') ? $value : "%$value%";
                            continue;
                        }

                        // Default =, >, <, etc
                        $groupConditions[] = "`$column` $operator ?";
                        $params[] = $value;
                    }

                    return implode(" $logic ", array_filter($groupConditions));
                };

                $finalWhere = $buildConditions($where);
                if (!empty($finalWhere)) {
                    $sql .= " WHERE " . $finalWhere;
                }
            }

            // Group By
            if (!empty($options['group_by'])) {
                $sql .= " GROUP BY " . self::formatIdentifierList((string) $options['group_by']);
            }

            // Order By (Default: id DESC if id exists, else none)
            if (!empty($options['order_by'])) {
                $sql .= " ORDER BY " . self::formatIdentifierList((string) $options['order_by'], true);
            }

            // 3. Smart Pagination Logic
            // If user explicitly asks for pagination OR limits
            if (isset($options['page']) || isset($options['per_page'])) {
                $page = max(1, (int) ($options['page'] ?? 1));
                $perPage = max(1, (int) ($options['per_page'] ?? 20));
                $offset = ($page - 1) * $perPage;

                // Get Total Count for Meta
                $countSql = "SELECT COUNT(*) as total FROM `$table`";
                if (!empty($finalWhere)) {
                    $countSql .= " WHERE " . $finalWhere;
                }
                $countRes = self::query($countSql, $params);
                $totalRecords = ($countRes && isset($countRes[0]['total'])) ? (int) $countRes[0]['total'] : 0;
                $totalPages = ceil($totalRecords / $perPage);

                // Add Limit to Main Query
                $sql .= " LIMIT ? OFFSET ?";
                $params[] = $perPage;
                $params[] = $offset;

                // Set Meta Data
                $response['meta'] = [
                    'current_page' => $page,
                    'per_page' => $perPage,
                    'total_items' => $totalRecords,
                    'total_pages' => $totalPages,
                    'has_next' => $page < $totalPages,
                    'has_prev' => $page > 1
                ];
            } else {
                // Default: NO LIMIT (Fetch All)
                // Just count total results after fetch
                $response['meta'] = [
                    'total_items' => 0, // Will update after fetch
                    'type' => 'full_list'
                ];
            }

            // 4. Execute Query
            $data = self::query($sql, $params);

            if ($data === false) {
                throw new Exception("Database query failed.");
            }

            // 5. Populate Response
            $response[$dataKey] = $data;
            if (($response['meta']['type'] ?? '') === 'full_list') {
                $response['meta']['total_items'] = count($data);
                unset($response['meta']['type']); // Clean up
            }

            if (empty($data)) {
                $response['message'] = 'No data found';
            }

        } catch (Exception $e) {
            $response['status'] = false;
            $response['message'] = 'Server Error';
            $response[$dataKey] = null; // Clear data on error

            if ($debugMode) {
                $response['error'] = $e->getMessage();
                $response['query_debug'] = $sql ?? 'Query build failed';
            }
            http_response_code(500);
        }

        // 6. Return PHP Array (Internal Use)
        if ($returnAsArray) {
            return $response;
        }

        // 7. Output JSON (API Mode)
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Access-Control-Allow-Origin: *');
        }

        echo json_encode($response, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        exit;
    }

    /**
     * Execute operations within a database transaction.
     * If callback returns false or throws an exception, transaction is rolled back.
     *
     * @param callable $callback Function containing PHDB operations
     * @return bool TRUE on success, FALSE on failure (automatically rolls back)
     */
    public static function transaction(callable $callback)
    {
        $driver = self::active();
        if ($driver !== null) {
            return self::transactionVia($driver, $callback);
        }
        $nested = self::$transactionLevel > 0;
        $spName = '';
        try {
            if (!self::$conn) {
                self::connect();
            }

            self::$transactionLevel++;
            if (!$nested) {
                self::$conn->begin_transaction();
                self::$inTransaction = true;
            } else {
                $spName = 'phdb_sp_' . self::$transactionLevel;
                self::$conn->query('SAVEPOINT ' . $spName);
            }

            $result = $callback();

            if ($result === false) {
                if (!$nested) {
                    self::$conn->rollback();
                    self::$inTransaction = false;
                } elseif ($spName !== '') {
                    self::$conn->query('ROLLBACK TO SAVEPOINT ' . $spName);
                }
                self::handleError("Transaction failed: Callback returned false", true);
                return false;
            }

            if (!$nested) {
                self::$conn->commit();
                self::$inTransaction = false;
            } elseif ($spName !== '') {
                self::$conn->query('RELEASE SAVEPOINT ' . $spName);
            }
            return true;

        } catch (\Throwable $e) {
            if (self::$conn && self::$inTransaction) {
                if (!$nested) {
                    self::$conn->rollback();
                    self::$inTransaction = false;
                } elseif ($spName !== '') {
                    try {
                        self::$conn->query('ROLLBACK TO SAVEPOINT ' . $spName);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
            self::handleError("Transaction failed: " . $e->getMessage(), true);
            return false;
        } finally {
            self::$transactionLevel = max(0, self::$transactionLevel - 1);
            if (self::$transactionLevel === 0) {
                self::$inTransaction = false;
            }
        }
    }

    /**
     * Clean database records with various options
     *
     * @param string $table Table name
     * @param array $options Cleaning options:
     *   - 'auto' (bool): Automatically detect and clean common issues
     *   - 'manual' (array): Manual cleaning conditions
     *   - 'duplicate_all' (bool): Remove duplicate rows (all columns must match)
     *   - 'duplicate_cols' (array|string): Remove duplicates based on specific columns
     *   - 'empty_cols' (array|string): Remove rows where specified columns are empty
     *   - 'value_conditions' (array): Remove rows where columns match certain values
     *   - 'min_rows' (int): Keep at least this many rows (when removing duplicates)
     *   - 'backup' (bool): Create backup before cleaning (default true)
     *   - 'backup_table' (string): Name for backup table (default: original_table + _backup + timestamp)
     * @return array|bool Result array with cleaning stats or false on failure
     * @throws InvalidArgumentException If invalid table name or options provided
     */
    /**
     * Driver-agnostic PHDB::clean() implementation for non-mysqli drivers (sqlite, pgsql).
     */
    private static function cleanWithDriver(string $table, array $options = [])
    {
        if (!is_string($table) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table)) {
            throw new InvalidArgumentException("Invalid table name provided");
        }
        $driver = self::active();
        $defaults = [
            'auto' => false,
            'manual' => [],
            'duplicate_all' => false,
            'duplicate_cols' => null,
            'empty_cols' => null,
            'value_conditions' => [],
            'min_rows' => 1,
            'backup' => false,
            'backup_table' => null,
        ];
        $options = array_merge($defaults, $options);
        $stats = [
            'total_before' => 0,
            'total_after' => 0,
            'duplicates_removed' => 0,
            'empty_removed' => 0,
            'value_removed' => 0,
            'backup_created' => false,
        ];

        try {
            if (!$driver->isConnected()) {
                self::connect();
            }
            $driver->begin();
            $stats['total_before'] = self::count($table);
            $qTable = $driver->quoteIdentifier($table);

            if ($options['backup']) {
                $backupTable = $options['backup_table'] ?: $table . '_backup_' . date('Ymd_His');
                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $backupTable)) {
                    throw new InvalidArgumentException("Invalid backup table name generated");
                }
                $qBackup = $driver->quoteIdentifier($backupTable);
                $driver->run("CREATE TABLE {$qBackup} AS SELECT * FROM {$qTable}");
                $stats['backup_created'] = true;
                $stats['backup_table'] = $backupTable;
            }

            $pkColumn = $driver->primaryKey($table) ?: 'id';
            if (!empty($options['value_conditions']) && is_array($options['value_conditions'])) {
                $before = self::count($table);
                self::delete($table, $options['value_conditions']);
                $stats['value_removed'] += max(0, $before - self::count($table));
            }

            if (!empty($options['empty_cols'])) {
                $emptyCols = is_array($options['empty_cols']) ? $options['empty_cols'] : [$options['empty_cols']];
                foreach ($emptyCols as $col) {
                    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', (string) $col)) {
                        continue;
                    }
                    $qCol = $driver->quoteIdentifier((string) $col);
                    $before = self::count($table);
                    $driver->run("DELETE FROM {$qTable} WHERE {$qCol} IS NULL OR {$qCol} = ''");
                    $stats['empty_removed'] += max(0, $before - self::count($table));
                }
            }

            if ($options['auto'] || $options['duplicate_all'] || !empty($options['duplicate_cols'])) {
                $allRows = self::select($table, '*', [], 0);
                if (is_array($allRows) && count($allRows) > (int) $options['min_rows']) {
                    $dupCols = !empty($options['duplicate_cols'])
                        ? (is_array($options['duplicate_cols']) ? $options['duplicate_cols'] : [$options['duplicate_cols']])
                        : null;
                    $seen = [];
                    $toDelete = [];
                    foreach ($allRows as $row) {
                        if (!isset($row[$pkColumn])) {
                            continue;
                        }
                        if ($dupCols !== null) {
                            $keyParts = [];
                            foreach ($dupCols as $c) {
                                $keyParts[$c] = $row[$c] ?? null;
                            }
                        } else {
                            $keyParts = $row;
                            unset($keyParts[$pkColumn]);
                        }
                        $hash = md5(json_encode($keyParts));
                        if (isset($seen[$hash])) {
                            $toDelete[] = $row[$pkColumn];
                        } else {
                            $seen[$hash] = true;
                        }
                    }
                    $maxRemovable = max(0, count($allRows) - (int) $options['min_rows']);
                    $toDelete = array_slice($toDelete, 0, $maxRemovable);
                    foreach ($toDelete as $pkVal) {
                        self::delete($table, [$pkColumn => $pkVal]);
                        $stats['duplicates_removed']++;
                    }
                }
            }

            $stats['total_after'] = self::count($table);
            $driver->commit();
            return $stats;
        } catch (\Throwable $e) {
            $driver->rollback();
            self::handleError('PHDB::clean() failed: ' . $e->getMessage(), true);
            return false;
        }
    }

    public static function clean(string $table, array $options = [])
    {
        if (self::active() !== null) {
            return self::cleanWithDriver($table, $options);
        }
        // Validate table name
        if (!is_string($table) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $table)) {
            throw new InvalidArgumentException("Invalid table name provided");
        }

        // Default options
        $defaults = [
            'auto' => false,
            'manual' => [],
            'duplicate_all' => false,
            'duplicate_cols' => null,
            'empty_cols' => null,
            'value_conditions' => [],
            'min_rows' => 1,
            'backup' => false,
            'backup_table' => null,
        ];

        $options = array_merge($defaults, $options);
        $stats = [
            'total_before' => 0,
            'total_after' => 0,
            'duplicates_removed' => 0,
            'empty_removed' => 0,
            'value_removed' => 0,
            'backup_created' => false,
        ];

        try {
            if (!self::$conn) {
                self::connect();
            }

            // Run in transaction for atomicity
            self::$conn->begin_transaction();
            self::$inTransaction = true;

            // Get current row count
            $stats['total_before'] = self::count($table);

            // Create backup if requested
            if ($options['backup']) {
                $backupTable = $options['backup_table'] ?:
                    $table . '_backup_' . date('Ymd_His');

                if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $backupTable)) {
                    throw new InvalidArgumentException("Invalid backup table name generated");
                }

                if (
                    self::query("CREATE TABLE `$backupTable` LIKE `$table`") &&
                    self::query("INSERT INTO `$backupTable` SELECT * FROM `$table`")
                ) {
                    $stats['backup_created'] = true;
                    $stats['backup_table'] = $backupTable;
                }
            }

            // Auto-clean mode
            if ($options['auto']) {
                // Get primary key column (fall back to first column if no PK)
                $pkColumn = 'id'; // Default assumption
                $tableInfo = self::query("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'");
                if (is_array($tableInfo) && !empty($tableInfo)) {
                    $pkColumn = $tableInfo[0]['Column_name'];
                } else {
                    $columns = self::columns($table);
                    if (!empty($columns)) {
                        $pkColumn = $columns[0];
                    }
                }

                // Auto-detect and remove completely duplicate rows
                $allCols = self::columns($table);
                $dupCols = array_values(array_filter($allCols, static fn($c) => $c !== $pkColumn && $c !== 'created_at' && $c !== 'updated_at'));
                if ($dupCols !== []) {
                    $quotedCols = implode(', ', array_map(static fn($c) => "`$c`", $dupCols));
                    $joinConds = implode(' AND ', array_map(static fn($c) => "t1.`$c` <=> t2.`$c`", $dupCols));
                    $duplicates = self::query("
                    DELETE t1 FROM `$table` t1
                    INNER JOIN (
                        SELECT MIN(`$pkColumn`) AS min_id, {$quotedCols}
                        FROM `$table`
                        GROUP BY {$quotedCols}
                        HAVING COUNT(*) > 1
                    ) t2
                    ON {$joinConds} AND t1.`$pkColumn` > t2.min_id
                    ");
                    if ($duplicates !== false) {
                        $stats['duplicates_removed'] += self::$conn->affected_rows;
                    }
                }

                // Auto-detect and remove rows with empty required columns
                $columns = self::columns($table);
                $emptyConditions = [];
                foreach ($columns as $col) {
                    if (!in_array($col, [$pkColumn, 'created_at', 'updated_at'])) {
                        $emptyConditions[] = "(`$col` IS NULL OR `$col` = '' OR `$col` = 0)";
                    }
                }

                if (!empty($emptyConditions)) {
                    $emptyRemoved = self::query("
                    DELETE FROM `$table`
                    WHERE " . implode(' AND ', $emptyConditions) . "
                    LIMIT 1000
                    ");

                    if ($emptyRemoved !== false) {
                        $stats['empty_removed'] += self::$conn->affected_rows;
                    }
                }
            }

            // Manual cleaning options
            if ($options['duplicate_all']) {
                $pkColumn = self::primaryKey($table) ?: (self::columns($table)[0] ?? 'id');
                $allCols = self::columns($table);
                $dupCols = array_values(array_filter($allCols, static fn($c) => $c !== $pkColumn && $c !== 'created_at' && $c !== 'updated_at'));
                if ($dupCols !== []) {
                    $quotedCols = implode(', ', array_map(static fn($c) => "`$c`", $dupCols));
                    $joinConds = implode(' AND ', array_map(static fn($c) => "t1.`$c` <=> t2.`$c`", $dupCols));
                    $result = self::query("
                    DELETE t1 FROM `$table` t1
                    INNER JOIN (
                        SELECT MIN(`$pkColumn`) AS min_id, {$quotedCols}
                        FROM `$table`
                        GROUP BY {$quotedCols}
                        HAVING COUNT(*) > 1
                    ) t2
                    ON {$joinConds} AND t1.`$pkColumn` > t2.min_id
                    ");
                    if ($result !== false) {
                        $stats['duplicates_removed'] += self::$conn->affected_rows;
                    }
                }
            }

            // [Rest of the function remains the same, with similar PK column updates...]

            // Get final row count
            $stats['total_after'] = self::count($table);

            // Commit transaction if we got this far
            self::$conn->commit();
            self::$inTransaction = false;

            return $stats;

        } catch (\Throwable $e) {
            if (self::$conn && self::$inTransaction) {
                self::$conn->rollback();
                self::$inTransaction = false;
            }
            self::handleError("Clean failed: " . $e->getMessage(), true);
            return false;
        }
    }

    /**
     * Universal array/JSON/serialized/list management wrapper.
     * Very flexible with many natural aliases.
     *
     * @param string|bool $action 'get'/'set' or aliases or true/false.
     * @param string $table Table name.
     * @param string $column Column name.
     * @param array $where Filter conditions.
     * @param mixed ...$args Additional arguments (key, value, force, etc.).
     * @return mixed
     */
    public static function array(string|bool $action, string $table, string $column, array $where, ...$args): mixed
    {
        $action = self::normalizeAction($action);

        // 1. EXTRACT $force parameter if the last argument is boolean
        $force = false;
        if (!empty($args) && is_bool(end($args))) {
            $force = array_pop($args);
        }

        if (self::isGetAction($action)) {
            $key = $args[0] ?? null;
            return self::array_get($table, $column, $where, $key);
        }

        if (self::isSetAction($action)) {
            if (in_array($action, ['clear', 'reset', 'empty'])) {
                return self::array_set($table, $column, $where, null, [], $force);
            }

            if (in_array($action, ['delete', 'remove', 'unset'])) {
                if (count($args) === 0) {
                    return self::array_set($table, $column, $where, null, [], $force);
                }
                return self::array_set($table, $column, $where, $args[0], null, $force);
            }

            if (count($args) === 1) {
                // Case: array('set', ..., ['key' => 'value']) -> merge
                return self::array_set($table, $column, $where, $args[0], null, $force);
            }

            if (count($args) >= 2) {
                // Case: array('set', ..., 'key', 'value')
                return self::array_set($table, $column, $where, $args[0], $args[1], $force);
            }

            // Fallback empty call
            return self::array_set($table, $column, $where, null, null, $force);
        }

        self::handleError("Invalid action for PHDB::array(): '$action'", true);
        return false;
    }

    /** Normalize action string or bool */
    private static function normalizeAction(string|bool $action): string
    {
        if ($action === true)
            return 'set';
        if ($action === false)
            return 'get';
        $action = strtolower(trim((string) $action));
        $map = [
            'g' => 'get',
            'rd' => 'get',
            'f' => 'get',
            's' => 'set',
            'upd' => 'set',
            'sv' => 'set',
            'w' => 'set',
        ];
        return $map[$action] ?? $action;
    }

    private static function isGetAction(string $action): bool
    {
        return in_array($action, ['get', 'read', 'fetch', 'select', 'load', 'view', 'show', 'display', 'find', 'lookup', 'search', 'query', 'data'], true);
    }

    private static function isSetAction(string $action): bool
    {
        return in_array($action, ['set', 'update', 'put', 'write', 'save', 'add', 'edit', 'change', 'insert', 'delete', 'remove', 'clear', 'reset', 'empty'], true);
    }

    /**
     * Gets a value from a column containing array-like data.
     *
     * @param string $table Table name.
     * @param string $column Column name.
     * @param array $where Filter conditions.
     * @param string|null $key Optional key for dot notation access.
     * @param mixed $default Default value if key not found.
     * @return mixed
     */
    public static function array_get(string $table, string $column, array $where, $key = null, $default = null)
    {
        $row = self::select($table, $column, $where, 1);
        if (!$row || !isset($row[0][$column])) {
            return $default;
        }

        $raw = trim($row[0][$column]);
        $format = self::get_raw_format($raw);
        $data = $format['data'];

        if ($key === null)
            return $data;
        if (!is_array($data))
            return $default;

        $current = $data;
        $segments = explode('.', $key);

        foreach ($segments as $segment) {
            if (preg_match('/^([a-zA-Z0-9_]+)\[(\d+)\]$/', $segment, $m)) {
                $segment = $m[1];
                $index = (int) $m[2];

                if (!array_key_exists($segment, $current) || !is_array($current[$segment]))
                    return $default;
                $current = $current[$segment];

                if (!isset($current[$index]))
                    return $default;
                $current = $current[$index];
                continue;
            }

            if (!is_array($current) || !array_key_exists($segment, $current))
                return $default;
            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * Sets a value in a column containing array-like data.
     *
     * @param string $table Table name.
     * @param string $column Column name.
     * @param array $where Filter conditions.
     * @param mixed $key Key for dot notation or merge array.
     * @param mixed $value Value to set.
     * @param bool $force Whether to force raw overwrite.
     * @return bool
     */
    public static function array_set(string $table, string $column, array $where, $key = null, $value = null, bool $force = false)
    {
        $row = self::select($table, $column, $where, 1);
        $raw = $row[0][$column] ?? '';

        // --- 1. FORCE RAW OVERWRITE MODE ---
        if ($force && ($key === null || $key === '')) {
            $toSave = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value;
            return self::update($table, [$column => $toSave], $where);
        }

        $format = self::get_raw_format($raw);
        $current = $format['data'];
        if (!is_array($current))
            $current = [];

        // --- 2. SMART MODIFY DATA ---
        if ($key === null || $key === '') {
            // Root Replace Mode (e.g. user passed "1,2,4")
            if (is_array($value)) {
                $current = $value;
            } elseif ($value === null) {
                $current = []; // Clear
            } else {
                // Parse the string dynamically
                $valFormat = self::get_raw_format((string) $value);
                $current = $valFormat['data'];
                // Learn the separator from the new value if the old one was empty
                if ($format['type'] === 'empty' || $format['type'] === 'plain') {
                    $format['type'] = $valFormat['type'];
                    $format['sep'] = $valFormat['sep'];
                }
            }
        } elseif (is_array($key) && !empty($key)) {
            // Root Merge Mode
            $current = array_replace_recursive($current, $key);
        } else {
            // Deep Set / Dot Notation Mode
            $segments = explode('.', $key);
            $appendMode = false;
            $last = end($segments);

            if (str_ends_with($last, '[]')) {
                $appendMode = true;
                $segments[array_key_last($segments)] = rtrim($last, '[]');
                if ($segments[array_key_last($segments)] === '')
                    $segments = [];
            }

            $temp = &$current;
            $segCount = count($segments);

            if ($segCount === 0 && $appendMode) {
                $current[] = $value; // Case: key was just '[]'
            } else {
                foreach ($segments as $i => $k) {
                    if (preg_match('/^([a-zA-Z0-9_]+)\[(\d+)\]$/', $k, $m)) {
                        $k = $m[1];
                        $idx = (int) $m[2];
                        if (!isset($temp[$k]) || !is_array($temp[$k]))
                            $temp[$k] = [];
                        $temp = &$temp[$k];
                        while (count($temp) <= $idx)
                            $temp[] = null;

                        if ($i === $segCount - 1) {
                            $temp[$idx] = $value; // Final assign
                        } else {
                            $temp = &$temp[$idx]; // Move deeper
                        }
                        continue;
                    }

                    if ($i < $segCount - 1) {
                        // Move Deeper
                        if (!isset($temp[$k]) || !is_array($temp[$k]))
                            $temp[$k] = [];
                        $temp = &$temp[$k];
                    } else {
                        // Final Assign
                        if ($appendMode) {
                            if (!isset($temp[$k]) || !is_array($temp[$k]))
                                $temp[$k] = [];
                            $temp[$k][] = $value;
                        } else {
                            $temp[$k] = $value;
                        }
                    }
                }
            }
        }

        // --- 3. DUPLICATE PROTECTION ---
        if (!$force && is_array($current) && array_is_list($current)) {
            $current = array_values(array_unique($current, SORT_REGULAR));
        }

        // --- 4. EXACT FORMAT REBUILD ---
        $saveType = $format['type'];
        if ($saveType === 'plain' && is_array($current))
            $saveType = 'json';
        if ($saveType === 'empty')
            $saveType = is_array($current) ? 'json' : 'plain';

        $toSave = '';
        if ($saveType === 'list') {
            $sep = $format['sep'] ?: ','; // Fallback to comma
            $toSave = implode($sep, $current);
        } elseif ($saveType === 'serialized') {
            $toSave = serialize($current);
        } elseif (is_array($current) || $saveType === 'json') {
            $toSave = json_encode($current, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } else {
            $toSave = (string) $current;
        }

        // Skip saving if nothing changed
        if ($raw === $toSave && !$force)
            return true;

        return self::update($table, [$column => $toSave], $where);
    }

    private static function get_raw_format(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '')
            return ['type' => 'empty', 'data' => [], 'sep' => null];

        $data = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return ['type' => 'json', 'data' => is_array($data) ? $data : [$data], 'sep' => null];
        }

        if (self::is_serialized($raw)) {
            $data = unserialize($raw, ['allowed_classes' => false]);
            if ($data !== false)
                return ['type' => 'serialized', 'data' => is_array($data) ? $data : [$data], 'sep' => null];
        }

        $sep = self::detect_separator($raw);
        if ($sep !== null) {
            $parts = explode($sep, $raw);
            $data = array_values(array_filter(array_map('trim', $parts), 'strlen'));
            return ['type' => 'list', 'data' => $data, 'sep' => $sep];
        }

        return ['type' => 'plain', 'data' => [$raw], 'sep' => null]; // Wrapped in array for safety
    }

    private static function detect_separator(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '')
            return null;
        $candidates = [', ', '; ', ' | ', ',', ';', '|'];
        $best = null;
        $maxParts = 1;
        foreach ($candidates as $sep) {
            if (strpos($raw, $sep) === false)
                continue;
            $parts = explode($sep, $raw);
            $count = count(array_filter(array_map('trim', $parts), 'strlen'));
            if ($count > $maxParts) {
                $maxParts = $count;
                $best = $sep;
            }
        }
        return $maxParts > 1 ? $best : null;
    }

    private static function is_serialized(string $data): bool
    {
        if (empty($data) || strlen($data) < 4)
            return false;
        $data = trim($data);
        if (!in_array($data[0], ['a', 'C', 'O', 'b', 'd', 'i', 's', 'N'], true))
            return false;
        if (preg_match('/^[aOs]:[0-9]+:/', $data) || preg_match('/^a:[0-9]+:{/', $data) || preg_match('/^C:[0-9]+:"[^"]+":/', $data) || $data === 'N;' || $data === 'b:0;' || $data === 'b:1;')
            return true;
        set_error_handler(fn() => true);
        $result = unserialize($data, ['allowed_classes' => false]);
        restore_error_handler();
        return $result !== false;
    }

    /**
     * Helper method to get primary key column name
     */
    public static function primaryKey(string $table): string
    {
        self::assertIdentifier($table, 'table name');
        $driver = self::active();
        if ($driver !== null) {
            if (!$driver->isConnected()) {
                $driver->connect(self::driverConfig());
            }
            return $driver->primaryKey($table);
        }
        $tableInfo = self::query("SHOW KEYS FROM `$table` WHERE Key_name = 'PRIMARY'");
        if (is_array($tableInfo) && !empty($tableInfo)) {
            return (string) $tableInfo[0]['Column_name'];
        }

        $columns = self::columns($table);
        return !empty($columns) ? (string) $columns[0] : 'id';
    }

    /**
     * Close the database connection.
     *
     * @return void
     */
    public static function close()
    {
        $driver = self::active();
        if ($driver !== null) {
            $driver->disconnect();
            return;
        }
        if (self::$conn) {
            self::$conn->close();
            self::$conn = null;
        }
    }

    /**
     * Opt-in driver selection. Default 'mysqli' keeps the original inline path
     * byte-for-byte unchanged; an unset/empty value also resolves to mysqli.
     *
     * @var string
     */
    public static $driver = 'mysqli';

    /** @var int|null Optional port for TCP drivers (mysqli derives it from host/php.ini). */
    public static ?int $port = null;

    /** @var array Driver-specific connection options (e.g. pgsql sslmode/channel_binding). */
    public static array $options = [];

    /** @var PHDB_Driver|null Cached non-mysqli driver instance. */
    private static ?PHDB_Driver $active = null;

    /** @var string|null Config signature for the active non-mysqli driver. */
    private static ?string $activeSignature = null;

    /**
     * Resolve the active non-mysqli driver, or NULL when the legacy mysqli path applies.
     */
    private static function active(): ?PHDB_Driver
    {
        $name = strtolower(trim((string) self::$driver));
        if ($name === '' || $name === 'mysqli') {
            if (self::$active instanceof PHDB_Driver && self::$active->isConnected() && !self::$inTransaction) {
                self::$active->disconnect();
            }
            self::$active = null;
            self::$activeSignature = null;
            return null;
        }
        $sig = $name . '|' . (string) self::$host . '|' . (string) self::$port . '|' . (string) self::$username . '|' . (string) self::$dbname;
        if (self::$active instanceof PHDB_Driver && self::$activeSignature === $sig) {
            return self::$active;
        }
        if (self::$active instanceof PHDB_Driver && self::$active->isConnected() && !self::$inTransaction) {
            self::$active->disconnect();
        }
        $driver = match ($name) {
            'sqlite' => new PHDB_SqliteDriver(),
            'pgsql' => new PHDB_PgsqlDriver(),
            default => throw new \InvalidArgumentException('Unsupported PHDB driver: ' . $name),
        };
        if (!$driver->isAvailable()) {
            throw new \RuntimeException('PHDB driver is not available on this host: ' . $name);
        }
        self::$active = $driver;
        self::$activeSignature = $sig;
        return $driver;
    }

    /**
     * Snapshot of the public connection configuration for driver use.
     */
    private static function driverConfig(): array
    {
        return [
            'host' => self::$host,
            'port' => self::$port,
            'username' => self::$username,
            'password' => self::$password,
            'dbname' => self::$dbname,
            'charset' => self::$charset,
            'options' => self::$options,
        ];
    }

    /**
     * Driver-backed query executor mirroring query()'s public return contract.
     */
    private static function queryVia(PHDB_Driver $driver, string $query, array $params, bool $single)
    {
        if (self::$activeStreams > 0) {
            self::handleError('A PHDB::fast() stream is still active. Finish iterating or release the Generator before running another query.', false);
            return false;
        }
        if (self::isPotentiallyMalicious($query)) {
            self::handleError('Potential SQL injection attempt detected via pattern match.', false);
            return false;
        }
        $query = trim($query);
        if ($query === '')
            return false;
        $startedAt = self::$queryLogEnabled ? microtime(true) : 0.0;
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                if (!$driver->isConnected()) {
                    $driver->connect(self::driverConfig());
                }
                $result = $driver->run($query, $params);
                self::$lastAffectedRows = $result->affected;
                if ($result->insertId !== null) {
                    self::$lastInsertId = $result->insertId;
                } elseif (preg_match('/^\s*INSERT\b/i', $query)) {
                    self::$lastInsertId = 0;
                }
                self::recordQueryLog($query, $params, $startedAt, true);
                return $result->isSelect ? ($single ? ($result->rows[0] ?? null) : $result->rows) : true;
            } catch (\Throwable $error) {
                if ($attempt === 0 && !self::$inTransaction && self::isTransientDisconnect($error)) {
                    $driver->disconnect();
                    continue;
                }
                self::recordQueryLog($query, $params, $startedAt, false, $error->getMessage());
                self::handleError($error->getMessage(), true);
                return false;
            }
        }
        return false;
    }

    /**
     * Driver-backed unbuffered stream mirroring fast()'s guard and bookkeeping.
     */
    private static function fastVia(PHDB_Driver $driver, string $query, array $params, string|array $columns): \Generator
    {
        $opened = false;
        $rowsRead = 0;
        try {
            if (self::$activeStreams > 0) {
                throw new \RuntimeException('Another PHDB::fast() stream is already active on this connection.');
            }
            $query = trim($query);
            if ($query === '') {
                throw new \InvalidArgumentException('PHDB::fast() table or query cannot be empty.');
            }
            $isSql = preg_match('/^(SELECT|SHOW|DESCRIBE|EXPLAIN|PRAGMA|WITH)\b/i', ltrim($query)) === 1;
            if (!$isSql) {
                $table = self::assertIdentifier($query, 'table name');
                $selectedColumns = is_array($columns) ? implode(', ', $columns) : $columns;
                $where = $params;
                $params = [];
                $query = 'SELECT ' . self::formatColumn($selectedColumns) . ' FROM `' . $table . '`' . self::buildFastWhere($where, $params);
                $isSql = true;
            }
            if (self::isPotentiallyMalicious($query)) {
                throw new \RuntimeException('Potential SQL injection attempt detected via pattern match.');
            }
            if (!$isSql) {
                throw new \InvalidArgumentException('PHDB::fast() only supports queries that return a result set.');
            }
            if (!$driver->isConnected()) {
                $driver->connect(self::driverConfig());
            }
            self::$activeStreams++;
            $opened = true;
            foreach ($driver->stream($query, $params) as $row) {
                $rowsRead++;
                yield $row;
            }
        } catch (\Throwable $error) {
            self::handleError($error->getMessage(), true);
        } finally {
            self::$lastAffectedRows = $rowsRead;
            if ($opened) {
                self::$activeStreams = max(0, self::$activeStreams - 1);
            }
        }
    }

    /**
     * Driver-backed transaction mirroring transaction()'s semantics.
     */
    private static function transactionVia(PHDB_Driver $driver, callable $callback)
    {
        $nested = self::$transactionLevel > 0;
        $spName = '';
        try {
            if (!$driver->isConnected()) {
                $driver->connect(self::driverConfig());
            }
            self::$transactionLevel++;
            if (!$nested) {
                $driver->begin();
                self::$inTransaction = true;
            } else {
                $spName = 'phdb_sp_' . self::$transactionLevel;
                $driver->run('SAVEPOINT ' . $spName);
            }
            $result = $callback();
            if ($result === false) {
                if (!$nested) {
                    $driver->rollback();
                    self::$inTransaction = false;
                } elseif ($spName !== '') {
                    $driver->run('ROLLBACK TO SAVEPOINT ' . $spName);
                }
                self::handleError('Transaction failed: Callback returned false', true);
                return false;
            }
            if (!$nested) {
                $driver->commit();
                self::$inTransaction = false;
            } elseif ($spName !== '') {
                $driver->run('RELEASE SAVEPOINT ' . $spName);
            }
            return true;
        } catch (\Throwable $error) {
            if ($driver->isConnected() && self::$inTransaction) {
                if (!$nested) {
                    $driver->rollback();
                    self::$inTransaction = false;
                } elseif ($spName !== '') {
                    try {
                        $driver->run('ROLLBACK TO SAVEPOINT ' . $spName);
                    } catch (\Throwable $ignored) {
                    }
                }
            }
            self::handleError('Transaction failed: ' . $error->getMessage(), true);
            return false;
        } finally {
            self::$transactionLevel = max(0, self::$transactionLevel - 1);
            if (self::$transactionLevel === 0) {
                self::$inTransaction = false;
            }
        }
    }

    /**
     * Driver-backed createTable. Reuses parseSchema() shortcodes and normalizes the
     * resulting type for the active dialect. Synchronization adds missing columns
     * and drops undeclared columns (data in dropped columns is lost); column
     * reorder and automatic type change are not applied on non-mysqli drivers.
     * Supports fk(ref_table.ref_col) foreign keys across sqlite and pgsql.
     */
    private static function createTableVia(PHDB_Driver $driver, string $table_name, array $columns, mixed $sync): bool
    {
        if ($sync === '')
            $sync = true;
        $sync = (bool) $sync;
        $definitions = [];
        $fkClauses = [];
        foreach ($columns as $name => $def) {
            if (is_int($name)) {
                $name = $def;
                $def = 'text';
            }
            $name = (string) $name;
            self::assertIdentifier($name, 'column name');
            $defStr = (string) $def;
            if (preg_match('/fk\(([^.]+)\.([^)]+)\)/i', $defStr, $m)) {
                $refTable = self::assertIdentifier(trim($m[1]), 'foreign table name');
                $refCol = self::assertIdentifier(trim($m[2]), 'foreign column name');
                $fkClauses[] = 'FOREIGN KEY (' . $driver->quoteIdentifier($name) . ') REFERENCES '
                    . $driver->quoteIdentifier($refTable) . '(' . $driver->quoteIdentifier($refCol) . ')'
                    . ' ON DELETE CASCADE ON UPDATE CASCADE';
                $defStr = str_replace($m[0], '', $defStr);
            }
            $definitions[$name] = $driver->normalizeColumn(self::parseSchema($defStr));
        }
        try {
            if (!$driver->isConnected()) {
                $driver->connect(self::driverConfig());
            }
            if (!$driver->tableExists($table_name)) {
                $sql = $driver->createTableSql($table_name, $definitions);
                if ($fkClauses !== [] && str_ends_with(rtrim($sql), ')')) {
                    $sql = substr(rtrim($sql), 0, -1) . ', ' . implode(', ', $fkClauses) . ')';
                }
                $driver->run($sql);
                return true;
            }
            if (!$sync)
                return true;
            $existing = array_column($driver->columns($table_name), 'Field');
            foreach ($definitions as $column => $type) {
                if (!in_array($column, $existing, true)) {
                    $driver->run('ALTER TABLE ' . $driver->quoteIdentifier($table_name)
                        . ' ADD COLUMN ' . $driver->quoteIdentifier($column) . ' ' . $type);
                }
            }
            foreach ($existing as $column) {
                if (!array_key_exists($column, $definitions)) {
                    $driver->run('ALTER TABLE ' . $driver->quoteIdentifier($table_name)
                        . ' DROP COLUMN ' . $driver->quoteIdentifier((string) $column));
                }
            }
            return true;
        } catch (\Throwable $error) {
            self::handleError("Sync failed for '$table_name': " . $error->getMessage(), true);
            return false;
        }
    }

    /**
     * Choose an ON CONFLICT target: the first PK/UNIQUE constraint whose columns
     * are all present in the insert payload, or NULL when none qualifies.
     */
    private static function pickConflictTarget(PHDB_Driver $driver, string $table, array $dataColumns): ?array
    {
        $present = array_map(static fn($c): string => strtolower((string) $c), $dataColumns);
        foreach ($driver->uniqueConstraints($table) as $columns) {
            $lower = array_map(static fn($c): string => strtolower((string) $c), $columns);
            if ($lower !== [] && array_diff($lower, $present) === []) {
                return $columns;
            }
        }
        return null;
    }

    /**
     * Start a fluent, prepared Query Builder on any table across mysqli/sqlite/pgsql.
     */
    public static function table(string $table): PHDB_Query
    {
        return new PHDB_Query($table);
    }

    /**
     * Quote a single identifier or table.column expression safely for the active driver.
     */
    public static function quoteName(string $identifier): string
    {
        $parts = explode('.', trim($identifier));
        if (count($parts) > 2) {
            throw new \InvalidArgumentException('Invalid identifier path: ' . $identifier);
        }
        $driver = self::active();
        $quoted = [];
        foreach ($parts as $part) {
            $clean = self::assertIdentifier($part, 'identifier');
            $quoted[] = $driver !== null
                ? $driver->quoteIdentifier($clean)
                : ('`' . $clean . '`');
        }
        return implode('.', $quoted);
    }

    /**
     * Register a relation on a table for eager loading via with() / loadRelations().
     */
    public static function relate(string $table, string $relation, array $spec): void
    {
        $table = self::assertIdentifier($table, 'table name');
        $relation = self::assertIdentifier($relation, 'relation name');
        self::$relations[$table][$relation] = $spec;
    }

    public static function hasOne(string $table, string $relation, string $relatedTable, ?string $foreignKey = null, string $localKey = 'id'): void
    {
        self::relate($table, $relation, [
            'type' => 'hasOne',
            'table' => $relatedTable,
            'foreign_key' => $foreignKey ?: rtrim($table, 's') . '_id',
            'local_key' => $localKey,
        ]);
    }

    public static function hasMany(string $table, string $relation, string $relatedTable, ?string $foreignKey = null, string $localKey = 'id'): void
    {
        self::relate($table, $relation, [
            'type' => 'hasMany',
            'table' => $relatedTable,
            'foreign_key' => $foreignKey ?: rtrim($table, 's') . '_id',
            'local_key' => $localKey,
        ]);
    }

    public static function belongsTo(string $table, string $relation, string $relatedTable, ?string $foreignKey = null, string $ownerKey = 'id'): void
    {
        self::relate($table, $relation, [
            'type' => 'belongsTo',
            'table' => $relatedTable,
            'foreign_key' => $foreignKey ?: rtrim($relatedTable, 's') . '_id',
            'owner_key' => $ownerKey,
        ]);
    }

    public static function belongsToMany(
        string $table,
        string $relation,
        string $relatedTable,
        string $pivotTable,
        ?string $pivotLocalKey = null,
        ?string $pivotForeignKey = null,
        string $localKey = 'id',
        string $relatedKey = 'id'
    ): void {
        self::relate($table, $relation, [
            'type' => 'belongsToMany',
            'table' => $relatedTable,
            'pivot' => $pivotTable,
            'pivot_local_key' => $pivotLocalKey ?: rtrim($table, 's') . '_id',
            'pivot_foreign_key' => $pivotForeignKey ?: rtrim($relatedTable, 's') . '_id',
            'local_key' => $localKey,
            'related_key' => $relatedKey,
        ]);
    }

    public static function clearRelations(): void
    {
        self::$relations = [];
    }

    /**
     * List database tables across mysqli, sqlite, and pgsql in normalized form.
     */
    public static function tables(): array
    {
        $driver = self::active();
        $drv = $driver !== null ? $driver->name() : 'mysqli';
        $list = [];
        if ($drv === 'sqlite') {
            $rows = self::query("SELECT name FROM sqlite_master WHERE type IN ('table','view') AND name NOT LIKE 'sqlite_%' ORDER BY name ASC");
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $name = (string) ($r['name'] ?? '');
                    if ($name !== '') {
                        $list[] = ['name' => $name, 'rows' => self::count($name), 'engine' => 'SQLite'];
                    }
                }
            }
            return $list;
        }
        if ($drv === 'pgsql') {
            $rows = self::query("SELECT tablename AS name FROM pg_tables WHERE schemaname = current_schema() ORDER BY tablename ASC");
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $name = (string) ($r['name'] ?? '');
                    if ($name !== '') {
                        $list[] = ['name' => $name, 'rows' => self::count($name), 'engine' => 'PostgreSQL'];
                    }
                }
            }
            return $list;
        }
        $dbName = (string) self::$dbname;
        if ($dbName !== '') {
            $rows = self::querySystem('SELECT TABLE_NAME AS name, ENGINE AS engine, TABLE_ROWS AS est_rows FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME ASC', [$dbName]);
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $name = (string) ($r['name'] ?? '');
                    if ($name !== '') {
                        $list[] = ['name' => $name, 'rows' => (int) ($r['est_rows'] ?? 0), 'engine' => (string) ($r['engine'] ?? 'InnoDB')];
                    }
                }
                return $list;
            }
        }
        $rows = self::query('SHOW TABLES');
        if (is_array($rows)) {
            foreach ($rows as $r) {
                if (is_array($r)) {
                    $name = (string) reset($r);
                    if ($name !== '') {
                        $list[] = ['name' => $name, 'rows' => self::count($name), 'engine' => 'MySQL'];
                    }
                }
            }
        }
        return $list;
    }

    /**
     * Inspect table indexes across mysqli, sqlite, and pgsql.
     */
    public static function indexes(string $table): array
    {
        $table = self::assertIdentifier($table, 'table name');
        $driver = self::active();
        $drv = $driver !== null ? $driver->name() : 'mysqli';
        $grouped = [];
        if ($drv === 'sqlite') {
            $list = self::query('PRAGMA index_list(' . self::quoteName($table) . ')');
            if (is_array($list)) {
                foreach ($list as $idx) {
                    $idxName = (string) ($idx['name'] ?? '');
                    if ($idxName === '') {
                        continue;
                    }
                    $info = self::query('PRAGMA index_info(' . self::quoteName($idxName) . ')');
                    $cols = [];
                    if (is_array($info)) {
                        foreach ($info as $ci) {
                            if (!empty($ci['name'])) {
                                $cols[] = (string) $ci['name'];
                            }
                        }
                    }
                    $grouped[] = [
                        'name' => $idxName,
                        'unique' => (int) ($idx['unique'] ?? 0) === 1,
                        'primary' => ($idx['origin'] ?? '') === 'pk',
                        'columns' => $cols,
                    ];
                }
            }
            return $grouped;
        }
        if ($drv === 'pgsql') {
            $rows = self::query("SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ? ORDER BY indexname ASC", [$table]);
            if (is_array($rows)) {
                foreach ($rows as $r) {
                    $def = (string) ($r['indexdef'] ?? '');
                    $cols = [];
                    if (preg_match('/\(([^)]+)\)\s*$/', $def, $m)) {
                        $cols = array_map(static fn($c) => trim($c, " \t\n\r\"`"), explode(',', $m[1]));
                    }
                    $grouped[] = [
                        'name' => (string) ($r['indexname'] ?? ''),
                        'unique' => stripos($def, 'CREATE UNIQUE INDEX') !== false,
                        'primary' => str_ends_with((string) ($r['indexname'] ?? ''), '_pkey'),
                        'columns' => $cols,
                    ];
                }
            }
            return $grouped;
        }
        $rows = self::query('SHOW INDEX FROM ' . self::quoteName($table));
        if (is_array($rows)) {
            foreach ($rows as $r) {
                $name = (string) ($r['Key_name'] ?? '');
                if ($name === '') {
                    continue;
                }
                if (!isset($grouped[$name])) {
                    $grouped[$name] = [
                        'name' => $name,
                        'unique' => (int) ($r['Non_unique'] ?? 1) === 0,
                        'primary' => strtoupper($name) === 'PRIMARY',
                        'columns' => [],
                    ];
                }
                if (!empty($r['Column_name'])) {
                    $grouped[$name]['columns'][] = (string) $r['Column_name'];
                }
            }
        }
        return array_values($grouped);
    }

    /**
     * Create a single or composite index (optionally unique) across mysqli/sqlite/pgsql.
     */
    public static function createIndex(string $table, string|array $columns, ?string $indexName = null, bool $unique = false): bool
    {
        $table = self::assertIdentifier($table, 'table name');
        $colList = is_array($columns) ? $columns : array_map('trim', explode(',', $columns));
        $cleanCols = [];
        foreach ($colList as $c) {
            $c = trim((string) $c);
            if ($c !== '') {
                $cleanCols[] = self::assertIdentifier($c, 'column name');
            }
        }
        if ($cleanCols === []) {
            return false;
        }
        $idx = $indexName !== null && trim($indexName) !== ''
            ? self::assertIdentifier(trim($indexName), 'index name')
            : self::assertIdentifier(($unique ? 'uniq_' : 'idx_') . $table . '_' . implode('_', $cleanCols), 'index name');
        $quotedCols = implode(', ', array_map(static fn(string $c): string => self::quoteName($c), $cleanCols));
        $driver = self::active();
        $prefix = $unique ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ';
        if ($driver !== null) {
            return (bool) self::query($prefix . 'IF NOT EXISTS ' . self::quoteName($idx) . ' ON ' . self::quoteName($table) . ' (' . $quotedCols . ')');
        }
        return (bool) self::query($prefix . self::quoteName($idx) . ' ON ' . self::quoteName($table) . ' (' . $quotedCols . ')');
    }

    /**
     * Drop an index cleanly across mysqli, sqlite, and pgsql.
     */
    public static function dropIndex(string $table, string $indexName): bool
    {
        $table = self::assertIdentifier($table, 'table name');
        $idx = self::assertIdentifier($indexName, 'index name');
        $driver = self::active();
        if ($driver !== null) {
            return (bool) self::query('DROP INDEX IF EXISTS ' . self::quoteName($idx));
        }
        return (bool) self::query('DROP INDEX ' . self::quoteName($idx) . ' ON ' . self::quoteName($table));
    }

    /**
     * Atomically increment a numeric column for matching rows.
     */
    public static function increment(string $table, string $column, int|float $amount = 1, array $where = [], array $extra = []): bool
    {
        $table = self::assertIdentifier($table, 'table name');
        $column = self::assertIdentifier($column, 'column name');
        if ($where === []) {
            self::handleError('PHDB::increment() requires non-empty $where conditions for safety.', true);
            return false;
        }
        $params = [$amount];
        $sets = [self::quoteName($column) . ' = COALESCE(' . self::quoteName($column) . ', 0) + ?'];
        if (self::$autoTimestamps && !array_key_exists('updated_at', $extra)) {
            $extra['updated_at'] = gmdate('Y-m-d H:i:s');
        }
        foreach ($extra as $k => $v) {
            $k = self::assertIdentifier((string) $k, 'column name');
            $sets[] = self::quoteName($k) . ' = ?';
            $params[] = $v;
        }
        $whereSql = self::buildFastWhere($where, $params);
        return (bool) self::query('UPDATE ' . self::quoteName($table) . ' SET ' . implode(', ', $sets) . $whereSql, $params);
    }

    /**
     * Atomically decrement a numeric column for matching rows.
     */
    public static function decrement(string $table, string $column, int|float $amount = 1, array $where = [], array $extra = []): bool
    {
        return self::increment($table, $column, -$amount, $where, $extra);
    }

    /**
     * Soft-delete matching rows by setting a nullable timestamp column (default: deleted_at).
     */
    public static function softDelete(string $table, array $where, string $column = 'deleted_at'): bool
    {
        $column = self::assertIdentifier($column, 'column name');
        if ($where === []) {
            self::handleError('PHDB::softDelete() requires non-empty $where conditions.', true);
            return false;
        }
        return (bool) self::update($table, [$column => gmdate('Y-m-d H:i:s')], $where);
    }

    /**
     * Restore soft-deleted rows by clearing the deleted_at timestamp column to NULL.
     */
    public static function restore(string $table, array $where, string $column = 'deleted_at'): bool
    {
        $column = self::assertIdentifier($column, 'column name');
        if ($where === []) {
            self::handleError('PHDB::restore() requires non-empty $where conditions.', true);
            return false;
        }
        return (bool) self::update($table, [$column => null], $where);
    }

    /**
     * Batch eager-load registered relations onto a result set (supports nested 'posts.comments' dot chains).
     */
    public static function loadRelations(string $table, array $rows, array $relations): array
    {
        if ($rows === [] || $relations === []) {
            return $rows;
        }
        $table = self::assertIdentifier($table, 'table name');
        $defs = self::$relations[$table] ?? [];

        $groupedNested = [];
        $topRelations = [];
        foreach ($relations as $rel) {
            $relStr = trim((string) $rel);
            if ($relStr === '') {
                continue;
            }
            if (str_contains($relStr, '.')) {
                [$head, $tail] = explode('.', $relStr, 2);
                $topRelations[$head] = true;
                $groupedNested[$head][] = $tail;
            } else {
                $topRelations[$relStr] = true;
            }
        }

        foreach (array_keys($topRelations) as $relName) {
            if (!isset($defs[$relName])) {
                continue;
            }
            $spec = $defs[$relName];
            $type = (string) ($spec['type'] ?? 'hasMany');
            $relTable = self::assertIdentifier((string) ($spec['table'] ?? ''), 'related table');

            if ($type === 'belongsToMany') {
                $pivot = self::assertIdentifier((string) ($spec['pivot'] ?? ''), 'pivot table');
                $localKey = (string) ($spec['local_key'] ?? 'id');
                $relatedKey = (string) ($spec['related_key'] ?? 'id');
                $pLocal = (string) ($spec['pivot_local_key'] ?? rtrim($table, 's') . '_id');
                $pForeign = (string) ($spec['pivot_foreign_key'] ?? rtrim($relTable, 's') . '_id');
                $ids = self::collectDistinctKeys($rows, $localKey);
                if ($ids === []) {
                    foreach ($rows as &$r) $r[$relName] = [];
                    unset($r);
                    continue;
                }
                $pivotRows = self::table($pivot)->whereIn($pLocal, $ids)->get();
                $relIds = self::collectDistinctKeys($pivotRows, $pForeign);
                $relMap = [];
                if ($relIds !== []) {
                    foreach (self::table($relTable)->whereIn($relatedKey, $relIds)->get() as $rr) {
                        $relMap[(string) ($rr[$relatedKey] ?? '')] = $rr;
                    }
                }
                $grouped = [];
                foreach ($pivotRows as $pr) {
                    $lk = (string) ($pr[$pLocal] ?? '');
                    $fk = (string) ($pr[$pForeign] ?? '');
                    if (isset($relMap[$fk])) {
                        $item = $relMap[$fk];
                        $item['_pivot'] = $pr;
                        $grouped[$lk][] = $item;
                    }
                }
                foreach ($rows as &$r) {
                    $r[$relName] = $grouped[(string) ($r[$localKey] ?? '')] ?? [];
                }
                unset($r);
            } elseif ($type === 'belongsTo') {
                $fk = (string) ($spec['foreign_key'] ?? '');
                $ownerKey = (string) ($spec['owner_key'] ?? 'id');
                $ids = self::collectDistinctKeys($rows, $fk);
                $map = [];
                if ($ids !== []) {
                    foreach (self::table($relTable)->whereIn($ownerKey, $ids)->get() as $rr) {
                        $map[(string) ($rr[$ownerKey] ?? '')] = $rr;
                    }
                }
                foreach ($rows as &$r) {
                    $k = (string) ($r[$fk] ?? '');
                    $r[$relName] = $k !== '' ? ($map[$k] ?? null) : null;
                }
                unset($r);
            } else {
                $localKey = (string) ($spec['local_key'] ?? 'id');
                $fk = (string) ($spec['foreign_key'] ?? '');
                $ids = self::collectDistinctKeys($rows, $localKey);
                $grouped = [];
                if ($ids !== []) {
                    foreach (self::table($relTable)->whereIn($fk, $ids)->get() as $rr) {
                        $grouped[(string) ($rr[$fk] ?? '')][] = $rr;
                    }
                }
                foreach ($rows as &$r) {
                    $list = $grouped[(string) ($r[$localKey] ?? '')] ?? [];
                    $r[$relName] = ($type === 'hasOne') ? ($list[0] ?? null) : $list;
                }
                unset($r);
            }

            if (!empty($groupedNested[$relName])) {
                $childBag = [];
                foreach ($rows as $row) {
                    if (!isset($row[$relName]) || !is_array($row[$relName])) {
                        continue;
                    }
                    if (isset($row[$relName][0]) || $row[$relName] === []) {
                        foreach ($row[$relName] as $item) {
                            if (is_array($item)) {
                                $childBag[] = $item;
                            }
                        }
                    } else {
                        $childBag[] = $row[$relName];
                    }
                }
                if ($childBag !== []) {
                    $loadedChildren = self::loadRelations($relTable, $childBag, $groupedNested[$relName]);
                    $idx = 0;
                    foreach ($rows as &$row) {
                        if (!isset($row[$relName]) || !is_array($row[$relName])) {
                            continue;
                        }
                        if (isset($row[$relName][0]) || $row[$relName] === []) {
                            foreach ($row[$relName] as $k => $item) {
                                if (is_array($item) && isset($loadedChildren[$idx])) {
                                    $row[$relName][$k] = $loadedChildren[$idx++];
                                }
                            }
                        } elseif (isset($loadedChildren[$idx])) {
                            $row[$relName] = $loadedChildren[$idx++];
                        }
                    }
                    unset($row);
                }
            }
        }
        return $rows;
    }

    private static function collectDistinctKeys(array $rows, string $col): array
    {
        $keys = [];
        foreach ($rows as $row) {
            if (is_array($row) && isset($row[$col]) && $row[$col] !== '' && $row[$col] !== null) {
                $keys[(string) $row[$col]] = $row[$col];
            }
        }
        return array_values($keys);
    }

    /**
     * Inspect table schema differences safely without modifying tables or data.
     */
    public static function diffSchema(string $table, array $columns): array
    {
        $table = self::assertIdentifier($table, 'table name');
        $driver = self::active();
        $normalized = [];
        foreach ($columns as $name => $def) {
            if (is_int($name)) {
                $name = (string) $def;
                $def = 'text';
            }
            $name = self::assertIdentifier((string) $name, 'column name');
            $parsed = self::parseSchema(preg_replace('/fk\([^)]*\)/i', '', (string) $def) ?? (string) $def);
            $normalized[$name] = $driver !== null ? $driver->normalizeColumn($parsed) : $parsed;
        }

        $exists = false;
        $existingCols = [];
        if ($driver !== null) {
            if (!$driver->isConnected()) {
                $driver->connect(self::driverConfig());
            }
            $exists = $driver->tableExists($table);
            if ($exists) {
                foreach ($driver->columns($table) as $c) {
                    $existingCols[(string) $c['Field']] = $c;
                }
            }
        } else {
            self::connect();
            $res = self::query('SHOW TABLES LIKE ?', [$table]);
            $exists = is_array($res) && $res !== [];
            if ($exists) {
                $cols = self::query('SHOW COLUMNS FROM `' . $table . '`');
                if (is_array($cols)) {
                    foreach ($cols as $c) {
                        $existingCols[(string) ($c['Field'] ?? '')] = $c;
                    }
                }
            }
        }

        $add = [];
        foreach ($normalized as $col => $sqlType) {
            if (!isset($existingCols[$col])) {
                $add[$col] = $sqlType;
            }
        }
        $extraExisting = [];
        foreach (array_keys($existingCols) as $col) {
            if (!isset($normalized[$col])) {
                $extraExisting[] = $col;
            }
        }

        return [
            'table' => $table,
            'driver' => $driver !== null ? $driver->name() : 'mysqli',
            'exists' => $exists,
            'defined' => $normalized,
            'add' => $add,
            'extra_existing' => $extraExisting,
        ];
    }

    /**
     * Non-destructive schema synchronization: creates missing table or adds missing
     * columns without dropping existing columns unless allowDrop is explicitly true.
     */
    public static function syncSafe(string $table, array $columns, bool $allowDrop = false): array
    {
        $diff = self::diffSchema($table, $columns);
        $driver = self::active();
        if (!$diff['exists']) {
            $ok = self::createTable($table, $columns, true);
            return [
                'ok' => (bool) $ok,
                'created' => (bool) $ok,
                'added' => array_keys($diff['defined']),
                'preserved_extra' => [],
                'dropped' => [],
            ];
        }

        $added = [];
        $dropped = [];
        try {
            foreach ($diff['add'] as $col => $sqlType) {
                $sql = 'ALTER TABLE ' . self::quoteName($table) . ' ADD COLUMN ' . self::quoteName($col) . ' ' . $sqlType;
                if ($driver !== null) {
                    $driver->run($sql);
                } else {
                    self::query($sql);
                }
                $added[] = $col;
            }
            if ($allowDrop) {
                foreach ($diff['extra_existing'] as $col) {
                    $sql = 'ALTER TABLE ' . self::quoteName($table) . ' DROP COLUMN ' . self::quoteName($col);
                    if ($driver !== null) {
                        $driver->run($sql);
                    } else {
                        self::query($sql);
                    }
                    $dropped[] = $col;
                }
            }
            return [
                'ok' => true,
                'created' => false,
                'added' => $added,
                'preserved_extra' => $allowDrop ? [] : $diff['extra_existing'],
                'dropped' => $dropped,
            ];
        } catch (\Throwable $e) {
            self::handleError("Safe sync failed for '$table': " . $e->getMessage(), true);
            return [
                'ok' => false,
                'created' => false,
                'added' => $added,
                'preserved_extra' => $diff['extra_existing'],
                'dropped' => $dropped,
                'error' => $e->getMessage(),
            ];
        }
    }

    private static function ensureMigrationsTable(): void
    {
        self::syncSafe('_phdb_migrations', [
            'id' => 'id',
            'migration' => 'varchar(190) not null',
            'batch' => 'int not null default 1',
            'applied_at' => 'varchar(40) not null',
        ]);
    }

    /**
     * List tracked schema migrations applied through PHDB::applyMigration().
     */
    public static function appliedMigrations(): array
    {
        self::ensureMigrationsTable();
        return self::table('_phdb_migrations')->orderBy('id', 'ASC')->get();
    }

    /**
     * Apply a named migration once inside a transaction if not already recorded.
     */
    public static function applyMigration(string $name, callable $up): array
    {
        $name = trim($name);
        if ($name === '') {
            return ['ok' => false, 'error' => 'Migration name cannot be empty.'];
        }
        self::ensureMigrationsTable();
        $already = self::table('_phdb_migrations')->where('migration', $name)->first();
        if ($already !== null) {
            return ['ok' => true, 'skipped' => true, 'migration' => $name];
        }
        $rows = self::table('_phdb_migrations')->orderBy('batch', 'DESC')->limit(1)->get();
        $nextBatch = (int) (($rows[0]['batch'] ?? 0)) + 1;
        $upRes = null;
        $ok = self::transaction(static function () use ($up, $name, $nextBatch, &$upRes) {
            $upRes = $up();
            if ($upRes === false) {
                return false;
            }
            return self::table('_phdb_migrations')->insert([
                'migration' => $name,
                'batch' => $nextBatch,
                'applied_at' => gmdate('c'),
            ]);
        });
        return ['ok' => (bool) $ok, 'skipped' => false, 'migration' => $name, 'batch' => $nextBatch, 'result' => $upRes];
    }

    /**
     * Roll back a previously applied migration cleanly using its down callback.
     */
    public static function rollbackMigration(string $name, callable $down): array
    {
        $name = trim($name);
        self::ensureMigrationsTable();
        $row = self::table('_phdb_migrations')->where('migration', $name)->first();
        if ($row === null) {
            return ['ok' => true, 'skipped' => true, 'migration' => $name];
        }
        $ok = self::transaction(static function () use ($down, $name) {
            if ($down() === false) {
                return false;
            }
            return self::table('_phdb_migrations')->where('migration', $name)->delete();
        });
        return ['ok' => (bool) $ok, 'skipped' => false, 'migration' => $name];
    }

    /**
     * Handle DevTools Data Studio AJAX actions (phdb_*). Debug-mode protected.
     */
    public static function studioHandler(array $input = []): array
    {
        return PHDB_Studio::handle($input);
    }

    /**
     * Render the Enterprise Data Studio HTML UI for DevTools Data tab.
     */
    public static function studioMarkup(string $dataUrl = ''): string
    {
        return PHDB_Studio::markup($dataUrl);
    }

    /**
     * Return scoped CSS for the DevTools Data Studio workspace.
     */
    public static function studioCss(): string
    {
        return PHDB_Studio::css();
    }

    /**
     * Return self-contained JS controller for the DevTools Data Studio workspace.
     */
    public static function studioScript(string $dataUrl = ''): string
    {
        return PHDB_Studio::script($dataUrl);
    }
}

/**
 * Fluent, parameterized Query Builder with relation eager loading for PHDB.
 */
final class PHDB_Query
{
    private string $table;
    private array $columns = ['*'];
    private bool $distinctVal = false;
    private array $joins = [];
    private array $wheres = [];
    private array $groups = [];
    private array $havings = [];
    private array $orders = [];
    private ?int $limitVal = null;
    private ?int $offsetVal = null;
    private array $withRelations = [];
    private ?string $lockMode = null;

    public function __construct(string $table)
    {
        PHDB::quoteName($table);
        $this->table = $table;
    }

    public function select(string|array $columns = '*'): self
    {
        if ($columns === '*' || $columns === ['*']) {
            $this->columns = ['*'];
            return $this;
        }
        $list = is_array($columns) ? $columns : array_map('trim', explode(',', $columns));
        $clean = [];
        foreach ($list as $col) {
            $col = trim((string) $col);
            if ($col !== '') {
                $clean[] = $col;
            }
        }
        $this->columns = $clean !== [] ? $clean : ['*'];
        return $this;
    }

    public function distinct(bool $enabled = true): self
    {
        $this->distinctVal = $enabled;
        return $this;
    }

    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        return $this->addWhere('AND', $column, $operatorOrValue, $value, func_num_args());
    }

    public function orWhere(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        return $this->addWhere('OR', $column, $operatorOrValue, $value, func_num_args());
    }

    private function addWhere(string $boolean, string $column, mixed $operatorOrValue, mixed $value, int $argc): self
    {
        PHDB::quoteName($column);
        if ($argc <= 2) {
            $op = '=';
            $val = $operatorOrValue;
        } else {
            $op = strtoupper(trim((string) $operatorOrValue));
            $allowed = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE'];
            if (!in_array($op, $allowed, true)) {
                throw new \InvalidArgumentException('Unsupported SQL operator: ' . $op);
            }
            $val = $value;
        }
        $this->wheres[] = ['bool' => $boolean, 'type' => 'cmp', 'col' => $column, 'op' => $op, 'val' => $val];
        return $this;
    }

    public function whereIn(string $column, array $values, string $boolean = 'AND', bool $notIn = false): self
    {
        PHDB::quoteName($column);
        $this->wheres[] = ['bool' => $boolean, 'type' => $notIn ? 'notin' : 'in', 'col' => $column, 'vals' => array_values($values)];
        return $this;
    }

    public function whereNotIn(string $column, array $values): self
    {
        return $this->whereIn($column, $values, 'AND', true);
    }

    public function orWhereIn(string $column, array $values): self
    {
        return $this->whereIn($column, $values, 'OR', false);
    }

    public function whereBetween(string $column, mixed $min, mixed $max, string $boolean = 'AND', bool $not = false): self
    {
        PHDB::quoteName($column);
        $this->wheres[] = ['bool' => $boolean, 'type' => $not ? 'notbetween' : 'between', 'col' => $column, 'min' => $min, 'max' => $max];
        return $this;
    }

    public function whereNull(string $column, bool $notNull = false): self
    {
        PHDB::quoteName($column);
        $this->wheres[] = ['bool' => 'AND', 'type' => $notNull ? 'notnull' : 'null', 'col' => $column];
        return $this;
    }

    public function whereNotNull(string $column): self
    {
        return $this->whereNull($column, true);
    }

    public function withoutTrashed(string $column = 'deleted_at'): self
    {
        return $this->whereNull($column, false);
    }

    public function onlyTrashed(string $column = 'deleted_at'): self
    {
        return $this->whereNull($column, true);
    }

    public function whereFullText(string|array $columns, string $query): self
    {
        $cols = is_array($columns) ? $columns : array_map('trim', explode(',', $columns));
        $quoted = [];
        foreach ($cols as $c) {
            if ($c !== '') {
                $quoted[] = PHDB::quoteName((string) $c);
            }
        }
        if ($quoted !== []) {
            $this->wheres[] = ['bool' => 'AND', 'type' => 'fulltext', 'quoted' => $quoted, 'query' => $query];
        }
        return $this;
    }

    public function whereGroup(callable $callback, string $boolean = 'AND'): self
    {
        $sub = new self($this->table);
        $callback($sub);
        if ($sub->wheres !== []) {
            $this->wheres[] = ['bool' => strtoupper($boolean) === 'OR' ? 'OR' : 'AND', 'type' => 'group', 'sub' => $sub];
        }
        return $this;
    }

    public function orWhereGroup(callable $callback): self
    {
        return $this->whereGroup($callback, 'OR');
    }

    public function join(string $table, string $first, string $operator, string $second, string $type = 'INNER'): self
    {
        PHDB::quoteName($table);
        PHDB::quoteName($first);
        PHDB::quoteName($second);
        $op = in_array($operator, ['=', '!=', '<', '>', '<=', '>='], true) ? $operator : '=';
        $jType = in_array(strtoupper($type), ['INNER', 'LEFT', 'RIGHT'], true) ? strtoupper($type) : 'INNER';
        $this->joins[] = [$jType, $table, $first, $op, $second];
        return $this;
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): self
    {
        return $this->join($table, $first, $operator, $second, 'LEFT');
    }

    public function groupBy(string|array $columns): self
    {
        $list = is_array($columns) ? $columns : array_map('trim', explode(',', $columns));
        foreach ($list as $col) {
            $col = trim((string) $col);
            if ($col !== '') {
                PHDB::quoteName($col);
                $this->groups[] = $col;
            }
        }
        return $this;
    }

    public function having(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        PHDB::quoteName($column);
        if (func_num_args() <= 2) {
            $op = '=';
            $val = $operatorOrValue;
        } else {
            $op = strtoupper(trim((string) $operatorOrValue));
            $allowed = ['=', '!=', '<>', '<', '>', '<=', '>='];
            if (!in_array($op, $allowed, true)) {
                throw new \InvalidArgumentException('Unsupported HAVING operator: ' . $op);
            }
            $val = $value;
        }
        $this->havings[] = ['col' => $column, 'op' => $op, 'val' => $val];
        return $this;
    }

    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        PHDB::quoteName($column);
        $dir = strtoupper(trim($direction)) === 'DESC' ? 'DESC' : 'ASC';
        $this->orders[] = [$column, $dir];
        return $this;
    }

    public function limit(int $limit): self
    {
        $this->limitVal = max(0, $limit);
        return $this;
    }

    public function offset(int $offset): self
    {
        $this->offsetVal = max(0, $offset);
        return $this;
    }

    public function with(string ...$relations): self
    {
        foreach ($relations as $rel) {
            $rel = trim($rel);
            if ($rel !== '') {
                $this->withRelations[] = $rel;
            }
        }
        return $this;
    }

    public function lockForUpdate(): self
    {
        $this->lockMode = 'FOR UPDATE';
        return $this;
    }

    public function sharedLock(): self
    {
        $this->lockMode = 'FOR SHARE';
        return $this;
    }

    public function toSql(): array
    {
        $cols = $this->columns === ['*']
            ? '*'
            : implode(', ', array_map(static fn(string $c): string => $c === '*' ? '*' : PHDB::quoteName($c), $this->columns));
        $sql = 'SELECT ' . ($this->distinctVal ? 'DISTINCT ' : '') . $cols . ' FROM ' . PHDB::quoteName($this->table);
        foreach ($this->joins as [$type, $tbl, $c1, $op, $c2]) {
            $sql .= ' ' . $type . ' JOIN ' . PHDB::quoteName($tbl) . ' ON ' . PHDB::quoteName($c1) . ' ' . $op . ' ' . PHDB::quoteName($c2);
        }
        $params = [];
        $sql .= $this->compileWhere($params);
        if ($this->groups !== []) {
            $sql .= ' GROUP BY ' . implode(', ', array_map(static fn(string $g): string => PHDB::quoteName($g), $this->groups));
        }
        if ($this->havings !== []) {
            $hClauses = [];
            foreach ($this->havings as $h) {
                $hClauses[] = PHDB::quoteName($h['col']) . ' ' . $h['op'] . ' ?';
                $params[] = $h['val'];
            }
            $sql .= ' HAVING ' . implode(' AND ', $hClauses);
        }
        if ($this->orders !== []) {
            $sql .= ' ORDER BY ' . implode(', ', array_map(static fn($o): string => PHDB::quoteName($o[0]) . ' ' . $o[1], $this->orders));
        }
        if ($this->limitVal !== null) {
            $sql .= ' LIMIT ' . $this->limitVal;
        }
        if ($this->offsetVal !== null) {
            $sql .= ' OFFSET ' . $this->offsetVal;
        }
        if ($this->lockMode !== null && strtolower((string) PHDB::$driver) !== 'sqlite') {
            $sql .= ' ' . $this->lockMode;
        }
        return ['sql' => $sql, 'params' => $params];
    }

    private function compileWhereBody(array &$params): string
    {
        if ($this->wheres === []) {
            return '';
        }
        $clauses = [];
        foreach ($this->wheres as $i => $w) {
            $prefix = $i === 0 ? '' : (' ' . $w['bool'] . ' ');
            if ($w['type'] === 'group') {
                $inner = $w['sub']->compileWhereBody($params);
                if ($inner !== '') {
                    $clauses[] = $prefix . '(' . $inner . ')';
                }
                continue;
            }
            if ($w['type'] === 'fulltext') {
                $drv = strtolower((string) PHDB::$driver);
                if ($drv === 'sqlite' || $drv === 'pgsql') {
                    $method = new \ReflectionMethod(PHDB::class, 'buildFullTextCondition');
                    $method->setAccessible(true);
                    $colsStr = implode(', ', array_map(static fn(string $q): string => trim($q, '"` '), $w['quoted']));
                    $clauses[] = $prefix . $method->invokeArgs(null, [$colsStr, $w['query'], &$params]);
                } else {
                    $clauses[] = $prefix . 'MATCH(' . implode(', ', $w['quoted']) . ') AGAINST (? IN NATURAL LANGUAGE MODE)';
                    $params[] = $w['query'];
                }
                continue;
            }
            $col = PHDB::quoteName($w['col']);
            if ($w['type'] === 'in' || $w['type'] === 'notin') {
                if ($w['vals'] === []) {
                    $clauses[] = $prefix . ($w['type'] === 'notin' ? '1=1' : '0=1');
                } else {
                    $ph = implode(', ', array_fill(0, count($w['vals']), '?'));
                    $clauses[] = $prefix . $col . ($w['type'] === 'notin' ? ' NOT IN (' : ' IN (') . $ph . ')';
                    foreach ($w['vals'] as $v) $params[] = $v;
                }
            } elseif ($w['type'] === 'between' || $w['type'] === 'notbetween') {
                $clauses[] = $prefix . $col . ($w['type'] === 'notbetween' ? ' NOT BETWEEN ? AND ?' : ' BETWEEN ? AND ?');
                $params[] = $w['min'];
                $params[] = $w['max'];
            } elseif ($w['type'] === 'null') {
                $clauses[] = $prefix . $col . ' IS NULL';
            } elseif ($w['type'] === 'notnull') {
                $clauses[] = $prefix . $col . ' IS NOT NULL';
            } else {
                $clauses[] = $prefix . $col . ' ' . $w['op'] . ' ?';
                $params[] = $w['val'];
            }
        }
        return implode('', $clauses);
    }

    private function compileWhere(array &$params): string
    {
        $body = $this->compileWhereBody($params);
        return $body === '' ? '' : (' WHERE ' . $body);
    }

    public function get(): array
    {
        $built = $this->toSql();
        $rows = PHDB::query($built['sql'], $built['params']);
        if (!is_array($rows)) {
            return [];
        }
        if ($this->withRelations !== []) {
            $rows = PHDB::loadRelations($this->table, $rows, array_values(array_unique($this->withRelations)));
        }
        return $rows;
    }

    public function stream(): \Generator
    {
        $built = $this->toSql();
        foreach (PHDB::fast($built['sql'], $built['params']) as $row) {
            yield $row;
        }
    }

    public function chunk(int $size, callable $callback): int
    {
        $size = max(1, min(5000, $size));
        $page = 1;
        $processed = 0;
        while (true) {
            $clone = clone $this;
            $rows = $clone->limit($size)->offset(($page - 1) * $size)->get();
            if ($rows === []) {
                break;
            }
            $processed += count($rows);
            if ($callback($rows, $page) === false || count($rows) < $size) {
                break;
            }
            $page++;
        }
        return $processed;
    }

    public function first(): ?array
    {
        $clone = clone $this;
        $clone->limitVal = 1;
        $rows = $clone->get();
        return $rows[0] ?? null;
    }

    public function value(string $column, mixed $default = null): mixed
    {
        $clone = clone $this;
        $clone->select([$column]);
        $row = $clone->first();
        return is_array($row) && array_key_exists($column, $row) ? $row[$column] : $default;
    }

    public function count(): int
    {
        $sql = 'SELECT COUNT(*) AS cnt FROM ' . PHDB::quoteName($this->table);
        foreach ($this->joins as [$type, $tbl, $c1, $op, $c2]) {
            $sql .= ' ' . $type . ' JOIN ' . PHDB::quoteName($tbl) . ' ON ' . PHDB::quoteName($c1) . ' ' . $op . ' ' . PHDB::quoteName($c2);
        }
        $params = [];
        $sql .= $this->compileWhere($params);
        $row = PHDB::query($sql, $params, true);
        return is_array($row) ? (int) ($row['cnt'] ?? 0) : 0;
    }

    public function exists(): bool
    {
        return $this->count() > 0;
    }

    public function paginate(int $page = 1, int $perPage = 15): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(500, $perPage));
        $total = $this->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $clone = clone $this;
        $clone->limit($perPage)->offset(($page - 1) * $perPage);
        return [
            'data' => $clone->get(),
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'last_page' => $lastPage,
        ];
    }

    public function insert(array $data): bool
    {
        return (bool) PHDB::insert($this->table, $data);
    }

    public function upsert(array $data, bool $overwrite = true): bool
    {
        return (bool) PHDB::insert($this->table, $data, $overwrite);
    }

    public function firstOrCreate(array $where, array $defaults = []): ?array
    {
        $q = new self($this->table);
        foreach ($where as $col => $val) {
            $q->where((string) $col, $val);
        }
        $existing = $q->first();
        if ($existing !== null) {
            return $existing;
        }
        $payload = array_merge($where, $defaults);
        if (!PHDB::insert($this->table, $payload)) {
            return null;
        }
        $id = PHDB::id();
        return $id ? (PHDB::find($this->table, $id) ?: $payload) : $q->first();
    }

    public function updateOrCreate(array $where, array $values = []): ?array
    {
        $q = new self($this->table);
        foreach ($where as $col => $val) {
            $q->where((string) $col, $val);
        }
        $existing = $q->first();
        if ($existing !== null) {
            $q->update($values);
            return $q->first();
        }
        $payload = array_merge($where, $values);
        if (!PHDB::insert($this->table, $payload)) {
            return null;
        }
        $id = PHDB::id();
        return $id ? (PHDB::find($this->table, $id) ?: $payload) : $q->first();
    }

    public function increment(string $column, int|float $amount = 1, array $extra = []): bool
    {
        if ($this->wheres === []) {
            return false;
        }
        PHDB::quoteName($column);
        $params = [$amount];
        $sets = [PHDB::quoteName($column) . ' = COALESCE(' . PHDB::quoteName($column) . ', 0) + ?'];
        foreach ($extra as $k => $v) {
            $sets[] = PHDB::quoteName((string) $k) . ' = ?';
            $params[] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $v;
        }
        $sql = 'UPDATE ' . PHDB::quoteName($this->table) . ' SET ' . implode(', ', $sets) . $this->compileWhere($params);
        return PHDB::query($sql, $params) !== false;
    }

    public function decrement(string $column, int|float $amount = 1, array $extra = []): bool
    {
        return $this->increment($column, -$amount, $extra);
    }

    public function update(array $data): bool
    {
        if ($data === [] || $this->wheres === []) {
            return false;
        }
        $sets = [];
        $params = [];
        foreach ($data as $k => $v) {
            $sets[] = PHDB::quoteName((string) $k) . ' = ?';
            $params[] = is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $v;
        }
        $sql = 'UPDATE ' . PHDB::quoteName($this->table) . ' SET ' . implode(', ', $sets) . $this->compileWhere($params);
        return PHDB::query($sql, $params) !== false;
    }

    public function softDelete(string $column = 'deleted_at'): bool
    {
        return $this->update([$column => gmdate('Y-m-d H:i:s')]);
    }

    public function restore(string $column = 'deleted_at'): bool
    {
        return $this->update([$column => null]);
    }

    public function delete(bool $allowAll = false): bool
    {
        if ($this->wheres === [] && !$allowAll) {
            return false;
        }
        $params = [];
        $sql = 'DELETE FROM ' . PHDB::quoteName($this->table) . $this->compileWhere($params);
        return PHDB::query($sql, $params) !== false;
    }
}

/**
 * Normalized, driver-neutral statement outcome used to keep PHDB's public
 * return shapes identical across drivers.
 */
final class PHDB_Result
{
    public function __construct(
        public readonly bool $isSelect,
        public readonly array $rows = [],
        public readonly int $affected = 0,
        public readonly int|string|null $insertId = null,
    ) {
    }
}

/**
 * Contract every PHDB driver fulfills so PHDB can delegate without changing its
 * public API or return shapes. Implemented by the built-in SQLite driver; the
 * default mysqli path intentionally does not route through this interface.
 */
interface PHDB_Driver
{
    public function name(): string;
    public function isAvailable(): bool;
    public function connect(array $config): void;
    public function isConnected(): bool;
    public function disconnect(): void;
    public function run(string $sql, array $params = []): PHDB_Result;
    public function stream(string $sql, array $params = []): \Generator;
    public function quoteIdentifier(string $name): string;
    public function tableExists(string $table): bool;
    public function columns(string $table): array;
    public function primaryKey(string $table): string;
    public function uniqueConstraints(string $table): array;
    public function normalizeColumn(string $mysqlDefinition): string;
    public function createTableSql(string $table, array $definitions): string;
    public function begin(): void;
    public function commit(): void;
    public function rollback(): void;
    public function probe(array $config): array;
    public function fullTextCondition(array $quotedColumns, string $query): array;
}

/**
 * PDO SQLite driver (Phase 1 reference non-mysqli driver). pdo_sqlite is a
 * required MyStack extension, so this path is fully testable without a server.
 */
final class PHDB_SqliteDriver implements PHDB_Driver
{
    private ?\PDO $pdo = null;

    public function name(): string
    {
        return 'sqlite';
    }
    public function isAvailable(): bool
    {
        return extension_loaded('pdo_sqlite');
    }

    public function connect(array $config): void
    {
        $file = trim((string) ($config['dbname'] ?? ''));
        if ($file === '') {
            throw new \RuntimeException('PHDB sqlite driver requires PHDB::$dbname to be a file path or :memory:.');
        }
        if ($file !== ':memory:') {
            $norm = str_replace('\\', '/', $file);
            if (!preg_match('#^(?:[a-zA-Z]:/|/)#', $norm)) {
                $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . ltrim(str_replace('/', DIRECTORY_SEPARATOR, $norm), DIRECTORY_SEPARATOR);
            }
            if (is_dir($file)) {
                throw new \RuntimeException("PHDB sqlite dbname '{$file}' is a directory, not a database file.");
            }
            $directory = dirname($file);
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new \RuntimeException('PHDB sqlite storage directory could not be created.');
            }
        }
        $this->pdo = new \PDO('sqlite:' . $file, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_TIMEOUT => 15,
        ]);
        $this->pdo->exec('PRAGMA busy_timeout=15000;');
        try {
            $jm = strtolower((string) $this->pdo->query('PRAGMA journal_mode;')->fetchColumn());
            if ($file !== ':memory:' && $jm !== 'wal') {
                $this->pdo->exec('PRAGMA journal_mode=WAL;');
            }
        } catch (\Throwable $ignored) {
            // Keep current journal mode if WAL switch is temporarily locked or unsupported on a shared mount.
        }
        try {
            $this->pdo->exec('PRAGMA synchronous=NORMAL; PRAGMA foreign_keys=ON;');
        } catch (\Throwable $ignored) {
            $this->pdo->exec('PRAGMA foreign_keys=ON;');
        }
    }

    public function isConnected(): bool
    {
        return $this->pdo instanceof \PDO;
    }
    public function disconnect(): void
    {
        $this->pdo = null;
    }

    public function run(string $sql, array $params = []): PHDB_Result
    {
        $isSelect = preg_match('/^(SELECT|SHOW|DESCRIBE|EXPLAIN|PRAGMA|WITH)\b/i', ltrim($sql)) === 1;
        $attempts = 0;
        $maxAttempts = 6;
        while (true) {
            try {
                $statement = $this->pdo->prepare($sql);
                foreach (array_values($params) as $idx => $val) {
                    $type = is_int($val) ? \PDO::PARAM_INT : (is_bool($val) ? \PDO::PARAM_BOOL : ($val === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
                    $statement->bindValue($idx + 1, $val, $type);
                }
                $statement->execute();
                break;
            } catch (\Throwable $e) {
                $msg = strtolower($e->getMessage());
                $isBusy = str_contains($msg, 'database is locked') || str_contains($msg, 'database schema is locked') || str_contains($msg, 'sqlite_busy');
                if (!$isBusy || ++$attempts >= $maxAttempts) {
                    throw $e;
                }
                usleep(35000 * $attempts);
            }
        }
        if ($isSelect) {
            $rows = $statement->fetchAll();
            return new PHDB_Result(true, $rows, count($rows));
        }
        $affected = $statement->rowCount();
        $insertId = ($affected > 0 && preg_match('/^\s*INSERT\b/i', $sql) === 1) ? $this->pdo->lastInsertId() : null;
        return new PHDB_Result(false, [], $affected, $insertId);
    }

    public function stream(string $sql, array $params = []): \Generator
    {
        $statement = $this->pdo->prepare($sql);
        foreach (array_values($params) as $index => $value) {
            $type = is_int($value) ? \PDO::PARAM_INT : (is_bool($value) ? \PDO::PARAM_BOOL : ($value === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
            $statement->bindValue($index + 1, $value, $type);
        }
        $statement->execute();
        while (($row = $statement->fetch(\PDO::FETCH_ASSOC)) !== false) {
            yield $row;
        }
    }

    public function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function tableExists(string $table): bool
    {
        $statement = $this->pdo->prepare('SELECT name FROM sqlite_master WHERE type=\'table\' AND name=?');
        $statement->execute([$table]);
        return (bool) $statement->fetchColumn();
    }

    public function columns(string $table): array
    {
        $rows = $this->pdo->query('PRAGMA table_info(' . $this->quoteIdentifier($table) . ')')->fetchAll();
        $fields = [];
        foreach ($rows as $row) {
            $notNull = (int) ($row['notnull'] ?? 0) === 1;
            $isPk = (int) ($row['pk'] ?? 0) > 0;
            $fields[] = [
                'Field' => (string) $row['name'],
                'Type' => strtolower((string) ($row['type'] ?? '')),
                'Null' => $notNull || $isPk ? 'NO' : 'YES',
                'Key' => $isPk ? 'PRI' : '',
                'Default' => $row['dflt_value'] ?? null,
                'Extra' => $isPk && strtolower((string) $row['type']) === 'integer' ? 'auto_increment' : '',
            ];
        }
        return $fields;
    }

    public function primaryKey(string $table): string
    {
        foreach ($this->columns($table) as $column) {
            if ($column['Key'] === 'PRI')
                return $column['Field'];
        }
        $columns = array_column($this->columns($table), 'Field');
        return $columns !== [] ? $columns[0] : 'id';
    }

    public function uniqueConstraints(string $table): array
    {
        $quoted = $this->quoteIdentifier($table);
        $result = [];
        $pk = [];
        foreach ($this->pdo->query('PRAGMA table_info(' . $quoted . ')') as $row) {
            if ((int) ($row['pk'] ?? 0) > 0) {
                $pk[(int) $row['pk']] = (string) $row['name'];
            }
        }
        if ($pk !== []) {
            ksort($pk);
            $result[] = array_values($pk);
        }
        foreach ($this->pdo->query('PRAGMA index_list(' . $quoted . ')') as $index) {
            if ((int) ($index['unique'] ?? 0) !== 1 || ($index['origin'] ?? '') === 'pk')
                continue;
            $info = $this->pdo->prepare('PRAGMA index_info(' . $this->quoteIdentifier((string) $index['name']) . ')');
            $info->execute();
            $cols = array_column($info->fetchAll(), 'name');
            if ($cols !== [])
                $result[] = $cols;
        }
        return $result;
    }

    public function normalizeColumn(string $mysqlDefinition): string
    {
        $definition = trim($mysqlDefinition);
        $rest = '';
        if (preg_match('/^(\S+(?:\([^)]*\))?(?:\s+unsigned)?)(.*)$/is', $definition, $m)) {
            $type = trim($m[1]);
            $rest = $m[2];
        } else {
            $type = $definition;
        }
        $rest = preg_replace('/\s+(CHARACTER\s+SET\s+\w+|COLLATE\s+\w+)/i', '', $rest);
        $rest = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP/i', '', $rest);
        $lower = strtolower($type);
        if (str_contains(strtolower($definition), 'auto_increment')) {
            return 'INTEGER PRIMARY KEY AUTOINCREMENT';
        }
        $converted = preg_replace([
            '/^(bigint|int|integer|smallint|mediumint|tinyint)(\(\d+\))?(\s+unsigned)?$/i',
            '/^(double|float)(\(\d+,\d+\))?$/i',
            '/^decimal(\(\d+,\d+\))?$/i',
            '/^(char|varchar)\(\d+\)$/i',
            '/^(tinytext|text|mediumtext|longtext)$/i',
            '/^(json)$/i',
            '/^(binary|varbinary|tinyblob|blob|mediumblob|longblob)$/i',
            '/^(datetime|timestamp|date|time)$/i',
            '/^year(\(\d+\))?$/i',
        ], [
            'INTEGER',
            'REAL',
            'NUMERIC$1',
            'TEXT',
            'TEXT',
            'TEXT',
            'BLOB',
            'TEXT',
            'INTEGER',
        ], $lower);
        return trim($converted . $rest);
    }

    public function createTableSql(string $table, array $definitions): string
    {
        $columns = [];
        foreach ($definitions as $name => $type) {
            $columns[] = $this->quoteIdentifier($name) . ' ' . $type;
        }
        return 'CREATE TABLE IF NOT EXISTS ' . $this->quoteIdentifier($table) . ' (' . implode(', ', $columns) . ')';
    }

    public function begin(): void
    {
        if (!$this->pdo->inTransaction())
            $this->pdo->beginTransaction();
    }
    public function commit(): void
    {
        if ($this->pdo->inTransaction())
            $this->pdo->commit();
    }
    public function rollback(): void
    {
        if ($this->pdo->inTransaction())
            $this->pdo->rollBack();
    }

    public function probe(array $config): array
    {
        $startedAt = microtime(true);
        $wasConnected = $this->isConnected();
        try {
            if (!$wasConnected) {
                $this->connect($config);
            }
            $status = $this->pdo->query('SELECT 1')->fetchColumn() !== false;
            return [
                'status' => $status,
                'driver' => 'sqlite',
                'configured' => true,
                'latency_ms' => round((microtime(true) - $startedAt) * 1000, 2)
            ];
        } catch (\Throwable $error) {
            return [
                'status' => false,
                'driver' => 'sqlite',
                'configured' => true,
                'latency_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => $error->getMessage()
            ];
        } finally {
            if (!$wasConnected) {
                $this->disconnect();
            }
        }
    }

    public function fullTextCondition(array $quotedColumns, string $query): array
    {
        $terms = preg_split('/\s+/u', trim($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (empty($terms) || empty($quotedColumns)) {
            return ['sql' => '0 = 1', 'params' => []];
        }
        $termClauses = [];
        $params = [];
        foreach ($terms as $term) {
            $colClauses = [];
            foreach ($quotedColumns as $col) {
                $colClauses[] = "{$col} LIKE ?";
                $params[] = '%' . $term . '%';
            }
            $termClauses[] = '(' . implode(' OR ', $colClauses) . ')';
        }
        return ['sql' => '(' . implode(' AND ', $termClauses) . ')', 'params' => $params];
    }
}

/**
 * PDO PostgreSQL driver. PHDB's CRUD builders emit MySQL-dialect SQL (backtick
 * identifiers, `?` placeholders); this driver translates backtick identifiers to
 * standard double-quoted identifiers and maps MySQL schema types to PostgreSQL,
 * so the public return shapes stay identical across drivers.
 */
final class PHDB_PgsqlDriver implements PHDB_Driver
{
    private ?\PDO $pdo = null;

    public function name(): string
    {
        return 'pgsql';
    }
    public function isAvailable(): bool
    {
        return class_exists('PDO') && in_array('pgsql', \PDO::getAvailableDrivers(), true);
    }

    public function connect(array $config): void
    {
        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        $dsn = 'pgsql:host=' . ($config['host'] ?: '127.0.0.1')
            . ';port=' . ((int) ($config['port'] ?? 5432) ?: 5432)
            . ';dbname=' . (string) ($config['dbname'] ?? '')
            . ';sslmode=' . (string) ($options['sslmode'] ?? 'require');
        if (!empty($options['channel_binding'])) {
            $dsn .= ';channel_binding=' . (string) $options['channel_binding'];
        }
        $this->pdo = new \PDO($dsn, (string) ($config['username'] ?? ''), (string) ($config['password'] ?? ''), [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
            // Emulated prepares send one fully-quoted simple query, which is the
            // compatible mode for transaction poolers (Neon/PgBouncer); native
            // server-side PREPARE/EXECUTE can abort pooled transactions.
            \PDO::ATTR_EMULATE_PREPARES => true,
        ]);
    }

    public function isConnected(): bool
    {
        return $this->pdo instanceof \PDO;
    }
    public function disconnect(): void
    {
        $this->pdo = null;
    }

    /** Convert MySQL backtick identifiers to standard double-quoted identifiers. */
    private function translate(string $sql): string
    {
        return (string) preg_replace_callback(
            "/'(?:[^']|'')*'|`([^`]*)`/",
            static fn(array $m): string => isset($m[1]) ? '"' . $m[1] . '"' : $m[0],
            $sql
        );
    }

    public function run(string $sql, array $params = []): PHDB_Result
    {
        $isSelect = preg_match('/^(SELECT|SHOW|DESCRIBE|EXPLAIN|PRAGMA|WITH)\b/i', ltrim($sql)) === 1;
        $statement = $this->pdo->prepare($this->translate($sql));
        foreach (array_values($params) as $idx => $val) {
            $type = is_int($val) ? \PDO::PARAM_INT : (is_bool($val) ? \PDO::PARAM_BOOL : ($val === null ? \PDO::PARAM_NULL : \PDO::PARAM_STR));
            $statement->bindValue($idx + 1, $val, $type);
        }
        $statement->execute();
        if ($isSelect) {
            $rows = $statement->fetchAll();
            return new PHDB_Result(true, $rows, count($rows));
        }
        $affected = $statement->rowCount();
        $insertId = null;
        // Only fetch lastval() outside an open transaction: a failed statement
        // aborts the whole PostgreSQL transaction block (e.g. under connection
        // pooling), and id() is rarely needed mid-transaction.
        if ($affected > 0 && !$this->pdo->inTransaction() && preg_match('/^\s*INSERT\b/i', $sql)) {
            try {
                $insertId = $this->pdo->lastInsertId();
            } catch (\Throwable $ignored) {
                $insertId = null;
            }
        }
        return new PHDB_Result(false, [], $affected, $insertId);
    }

    public function stream(string $sql, array $params = []): \Generator
    {
        // True server-side cursor so large result sets are not buffered client-side
        // (emulated prepares would otherwise fetch everything). Runs inside a
        // transaction so the pooler pins one backend for the cursor lifetime.
        $interpolated = $this->interpolate($sql, $params);
        $cursor = 'phdb_stream_' . bin2hex(random_bytes(5));
        $owned = !$this->pdo->inTransaction();
        if ($owned) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec('DECLARE ' . $this->quoteIdentifier($cursor) . ' CURSOR FOR ' . $interpolated);
            $fetch = $this->pdo->prepare('FETCH 1000 FROM ' . $this->quoteIdentifier($cursor));
            while (true) {
                $fetch->execute();
                $batch = $fetch->fetchAll();
                if ($batch === []) {
                    break;
                }
                foreach ($batch as $row) {
                    yield $row;
                }
            }
        } finally {
            try {
                $this->pdo->exec('CLOSE ' . $this->quoteIdentifier($cursor));
            } catch (\Throwable $ignored) {
            }
            if ($owned) {
                try {
                    $this->pdo->rollBack();
                } catch (\Throwable $ignored) {
                }
            }
        }
    }

    /** Translate backticks and inline `?` placeholders as safely-quoted literals. */
    private function interpolate(string $sql, array $params): string
    {
        $sql = $this->translate($sql);
        $values = array_values($params);
        $length = strlen($sql);
        $out = '';
        $inString = false;
        $index = 0;
        $position = 0;
        while ($index < $length) {
            $char = $sql[$index];
            if ($inString) {
                $out .= $char;
                if ($char === "'") {
                    if ($index + 1 < $length && $sql[$index + 1] === "'") {
                        $out .= "'";
                        $index += 2;
                        continue;
                    }
                    $inString = false;
                }
                $index++;
                continue;
            }
            if ($char === "'") {
                $inString = true;
                $out .= $char;
                $index++;
                continue;
            }
            if ($char === '?') {
                if ($position >= count($values)) {
                    throw new \RuntimeException('Not enough parameters for query placeholders.');
                }
                $out .= $this->literal($values[$position++]);
                $index++;
                continue;
            }
            $out .= $char;
            $index++;
        }
        return $out;
    }

    private function literal(mixed $value): string
    {
        if ($value === null)
            return 'NULL';
        if (is_bool($value))
            return $value ? 'TRUE' : 'FALSE';
        if (is_int($value) || is_float($value))
            return (string) $value;
        return $this->pdo->quote((string) $value);
    }

    public function quoteIdentifier(string $name): string
    {
        return '"' . str_replace('"', '""', $name) . '"';
    }

    public function tableExists(string $table): bool
    {
        $statement = $this->pdo->prepare(
            "SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?"
        );
        $statement->execute([$table]);
        return (bool) $statement->fetchColumn();
    }

    public function columns(string $table): array
    {
        $primary = $this->primaryKey($table);
        $statement = $this->pdo->prepare(
            'SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position'
        );
        $statement->execute([$table]);
        $fields = [];
        foreach ($statement->fetchAll() as $row) {
            $default = $row['column_default'];
            $autoIncrement = is_string($default) && str_starts_with($default, 'nextval');
            $fields[] = [
                'Field' => (string) $row['column_name'],
                'Type' => (string) $row['data_type'],
                'Null' => strtoupper((string) $row['is_nullable']) === 'NO' ? 'NO' : 'YES',
                'Key' => $row['column_name'] === $primary ? 'PRI' : '',
                'Default' => $autoIncrement ? null : $default,
                'Extra' => $autoIncrement ? 'auto_increment' : '',
            ];
        }
        return $fields;
    }

    public function primaryKey(string $table): string
    {
        $statement = $this->pdo->prepare(
            "SELECT kcu.column_name FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
             WHERE tc.table_schema = current_schema() AND tc.table_name = ? AND tc.constraint_type = 'PRIMARY KEY'
             LIMIT 1"
        );
        $statement->execute([$table]);
        $pk = $statement->fetchColumn();
        if (is_string($pk) && $pk !== '')
            return $pk;
        $columns = array_column($this->rawColumns($table), 'column_name');
        return $columns !== [] ? (string) $columns[0] : 'id';
    }

    private function rawColumns(string $table): array
    {
        $statement = $this->pdo->prepare(
            'SELECT column_name FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position'
        );
        $statement->execute([$table]);
        return $statement->fetchAll();
    }

    public function uniqueConstraints(string $table): array
    {
        $statement = $this->pdo->prepare(
            "SELECT tc.constraint_name, tc.constraint_type, kcu.column_name, kcu.ordinal_position
             FROM information_schema.table_constraints tc
             JOIN information_schema.key_column_usage kcu
               ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
             WHERE tc.table_schema = current_schema() AND tc.table_name = ?
               AND tc.constraint_type IN ('PRIMARY KEY','UNIQUE')
             ORDER BY tc.constraint_name, kcu.ordinal_position"
        );
        $statement->execute([$table]);
        $groups = [];
        foreach ($statement->fetchAll() as $row) {
            $name = (string) $row['constraint_name'];
            $groups[$name]['type'] = (string) $row['constraint_type'];
            $groups[$name]['cols'][] = (string) $row['column_name'];
        }
        $primary = [];
        $unique = [];
        foreach ($groups as $group) {
            if (($group['type'] ?? '') === 'PRIMARY KEY')
                $primary[] = $group['cols'];
            else
                $unique[] = $group['cols'];
        }
        return array_merge($primary, $unique);
    }

    public function normalizeColumn(string $mysqlDefinition): string
    {
        $definition = trim($mysqlDefinition);
        if (str_contains(strtolower($definition), 'auto_increment')) {
            return 'BIGSERIAL PRIMARY KEY';
        }
        $rest = '';
        if (preg_match('/^(\S+(?:\([^)]*\))?)(.*)$/is', $definition, $m)) {
            $type = trim($m[1]);
            $rest = $m[2];
        } else {
            $type = $definition;
        }
        $rest = preg_replace('/\s+(CHARACTER\s+SET\s+\w+|COLLATE\s+\w+)/i', '', $rest);
        $rest = preg_replace('/\s+ON\s+UPDATE\s+CURRENT_TIMESTAMP/i', '', $rest);
        $rest = preg_replace('/\s+UNSIGNED/i', '', $rest);
        $lower = strtolower($type);
        $converted = preg_replace([
            '/^bigint(\(\d+\))?$/i',
            '/^(int|integer|mediumint)(\(\d+\))?$/i',
            '/^(smallint|tinyint)(\(\d+\))?$/i',
            '/^decimal(\(\d+,\d+\))?$/i',
            '/^double(\(\d+,\d+\))?$/i',
            '/^float(\(\d+,\d+\))?$/i',
            '/^(char|varchar)\((\d+)\)$/i',
            '/^(tinytext|text|mediumtext|longtext)$/i',
            '/^json$/i',
            '/^(binary|varbinary|tinyblob|blob|mediumblob|longblob)$/i',
            '/^datetime$/i',
            '/^(timestamp|date|time)$/i',
            '/^year(\(\d+\))?$/i',
        ], [
            'BIGINT',
            'INTEGER',
            'SMALLINT',
            'NUMERIC$1',
            'DOUBLE PRECISION',
            'REAL',
            '$1($2)',
            'TEXT',
            'JSONB',
            'BYTEA',
            'TIMESTAMP',
            '$1',
            'INTEGER',
        ], $lower);
        return trim($converted . $rest);
    }

    public function createTableSql(string $table, array $definitions): string
    {
        $columns = [];
        foreach ($definitions as $name => $type) {
            $columns[] = $this->quoteIdentifier($name) . ' ' . $type;
        }
        return 'CREATE TABLE IF NOT EXISTS ' . $this->quoteIdentifier($table) . ' (' . implode(', ', $columns) . ')';
    }

    public function begin(): void
    {
        if (!$this->pdo->inTransaction())
            $this->pdo->beginTransaction();
    }
    public function commit(): void
    {
        if ($this->pdo->inTransaction())
            $this->pdo->commit();
    }
    public function rollback(): void
    {
        if ($this->pdo->inTransaction())
            $this->pdo->rollBack();
    }

    public function probe(array $config): array
    {
        $startedAt = microtime(true);
        try {
            $this->connect($config);
            $status = $this->pdo->query('SELECT 1')->fetchColumn() !== false;
            return [
                'status' => $status,
                'driver' => 'pgsql',
                'configured' => true,
                'latency_ms' => round((microtime(true) - $startedAt) * 1000, 2)
            ];
        } catch (\Throwable $error) {
            return [
                'status' => false,
                'driver' => 'pgsql',
                'configured' => true,
                'latency_ms' => round((microtime(true) - $startedAt) * 1000, 2),
                'error' => $error->getMessage()
            ];
        } finally {
            $this->disconnect();
        }
    }

    public function fullTextCondition(array $quotedColumns, string $query): array
    {
        if (trim($query) === '' || empty($quotedColumns)) {
            return ['sql' => '0 = 1', 'params' => []];
        }
        $exprParts = array_map(static fn($col) => "COALESCE({$col}, '')", $quotedColumns);
        $document = implode(" || ' ' || ", $exprParts);
        return [
            'sql' => "to_tsvector('simple', {$document}) @@ plainto_tsquery('simple', ?)",
            'params' => [$query],
        ];
    }
}

/**
 * Heavy Enterprise Database Management Studio (HeidiSQL + phpMyAdmin + Builder DB hybrid)
 * mounted under DevTools "Data" tab (`PHDB::studioHandler`, `PHDB::studioMarkup`).
 */
final class PHDB_Studio
{
    private static bool $booted = false;

    /** @var string|null Optional override path for index.php (tests/isolated sandboxes only). */
    public static ?string $indexFileOverride = null;

    private static function rootDir(): string
    {
        return str_replace('\\', '/', dirname(__DIR__));
    }

    private static function indexPath(): string
    {
        if (is_string(self::$indexFileOverride) && self::$indexFileOverride !== '') {
            return str_replace('\\', '/', self::$indexFileOverride);
        }
        return self::rootDir() . '/index.php';
    }

    public static function purgeLegacySecretsFile(): void
    {
        $dir = self::rootDir() . '/.mystack';
        $legacy = $dir . '/phpb_secrets.json';
        if (is_file($legacy)) {
            @unlink($legacy);
        }
        foreach ((glob($dir . '/phpb_secrets.json.tmp.*') ?: []) as $tmp) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    public static function tempGet(string $key): array
    {
        if (!class_exists('PHLS', false)) {
            return [];
        }
        try {
            $val = PHLS::get($key);
            return is_array($val) ? $val : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function tempSet(string $key, array $value, int $ttlMinutes = 1440): bool
    {
        if (!class_exists('PHLS', false)) {
            return false;
        }
        try {
            return (bool) PHLS::add($key, $value, $ttlMinutes, ['phpb_temp']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function tempClear(string $key): void
    {
        if (!class_exists('PHLS', false)) {
            return;
        }
        try {
            PHLS::remove($key);
        } catch (\Throwable $e) {
        }
    }

    public static function displayDbName(string $drv, string $dbname): string
    {
        $clean = str_replace('\\', '/', trim($dbname));
        if ($drv === 'sqlite' && $clean !== '' && $clean !== ':memory:') {
            $rootPrefix = rtrim(self::rootDir(), '/') . '/';
            if (stripos($clean, $rootPrefix) === 0) {
                return ltrim(substr($clean, strlen($rootPrefix)), '/');
            }
        }
        return $clean;
    }

    public static function currentConfig(bool $masked = true): array
    {
        self::bootRuntime(false);
        $drv = strtolower(trim((string) PHDB::$driver)) ?: 'mysqli';
        $pw = (string) (PHDB::$password ?? '');
        $cfg = [
            'driver' => $drv,
            'host' => (string) (PHDB::$host ?? ''),
            'port' => PHDB::$port !== null ? (string) PHDB::$port : '',
            'username' => (string) (PHDB::$username ?? ''),
            'dbname' => self::displayDbName($drv, (string) (PHDB::$dbname ?? '')),
            'has_password' => $pw !== '',
        ];
        if (!$masked) {
            $cfg['password'] = $pw;
        }
        return $cfg;
    }

    private static function applyRuntimeConfig(array $cfg): void
    {
        $drv = strtolower(trim((string) ($cfg['driver'] ?? '')));
        if (!in_array($drv, ['sqlite', 'mysqli', 'pgsql'], true)) {
            return;
        }
        PHDB::disconnect();
        PHDB::$driver = $drv;
        if ($drv === 'sqlite') {
            PHDB::$host = null;
            PHDB::$port = null;
            PHDB::$username = null;
            PHDB::$password = null;
            PHDB::$dbname = self::resolveSqlitePath((string) ($cfg['dbname'] ?? '.mystack/app.sqlite'));
        } else {
            PHDB::$host = (string) ($cfg['host'] ?? 'localhost');
            PHDB::$port = !empty($cfg['port']) ? (int) $cfg['port'] : null;
            PHDB::$username = (string) ($cfg['username'] ?? '');
            PHDB::$password = (string) ($cfg['password'] ?? '');
            PHDB::$dbname = (string) ($cfg['dbname'] ?? '');
        }
        PHDB::$error = false;
    }

    public static function phpLiteral(string $value): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $value) . "'";
    }

    private static function formatSqliteExpr(string $dbname): string
    {
        $clean = str_replace('\\', '/', trim($dbname));
        if ($clean === '' || $clean === ':memory:') {
            return $clean === ':memory:' ? "':memory:'" : "__DIR__ . '/.mystack/app.sqlite'";
        }
        $rootPrefix = rtrim(self::rootDir(), '/') . '/';
        if (stripos($clean, $rootPrefix) === 0) {
            $rel = ltrim(substr($clean, strlen($rootPrefix)), '/');
            return "__DIR__ . " . self::phpLiteral('/' . $rel);
        }
        if (!preg_match('#^(?:[a-zA-Z]:/|/)#', $clean)) {
            return "__DIR__ . " . self::phpLiteral('/' . ltrim($clean, '/'));
        }
        return self::phpLiteral($clean);
    }

    private static function currentRequestHost(): string
    {
        $raw = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '')));
        if ($raw === '') {
            return 'localhost';
        }
        if (str_contains($raw, ':') && !str_starts_with($raw, '[')) {
            return explode(':', $raw, 2)[0];
        }
        return $raw;
    }

    private static function hostMatches(array $patterns, string $host): bool
    {
        foreach ($patterns as $pat) {
            $p = strtolower(trim((string) $pat));
            if ($p === '') {
                continue;
            }
            if ($p === $host) {
                return true;
            }
            if (str_contains($p, '*')) {
                $rx = '/^' . str_replace('\*', '.*', preg_quote($p, '/')) . '$/i';
                if (preg_match($rx, $host) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Parse PHRO::ifHost(...) blocks in index.php using PHP tokenizer byte offsets.
     * @return array<int,array{argStart:int,argEnd:int,hosts:array<int,string>,bodyStart:int,bodyEnd:int,stmtEnd:int}>
     */
    private static function scanIfHostBlocks(string $src): array
    {
        $tokens = @token_get_all($src);
        if (!is_array($tokens)) {
            return [];
        }
        $offsets = [];
        $pos = 0;
        foreach ($tokens as $tk) {
            $offsets[] = $pos;
            $pos += is_array($tk) ? strlen($tk[1]) : strlen($tk);
        }
        $nextSig = static function (int $start) use ($tokens): ?int {
            $n = count($tokens);
            for ($k = $start; $k < $n; $k++) {
                $tk = $tokens[$k];
                if (is_array($tk) && in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                return $k;
            }
            return null;
        };

        $blocks = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $tk = $tokens[$i];
            if (!is_array($tk) || $tk[0] !== T_STRING || strcasecmp($tk[1], 'PHRO') !== 0) {
                continue;
            }
            $iColon = $nextSig($i + 1);
            if ($iColon === null || !is_array($tokens[$iColon]) || $tokens[$iColon][0] !== T_DOUBLE_COLON) {
                continue;
            }
            $iMethod = $nextSig($iColon + 1);
            if ($iMethod === null || !is_array($tokens[$iMethod]) || $tokens[$iMethod][0] !== T_STRING || strcasecmp($tokens[$iMethod][1], 'ifHost') !== 0) {
                continue;
            }
            $iParen = $nextSig($iMethod + 1);
            if ($iParen === null || $tokens[$iParen] !== '(') {
                continue;
            }

            $pDepth = 1;
            $bDepth = 0;
            $argStart = null;
            $argEnd = null;
            $hosts = [];
            $bodyStart = null;
            $bodyEnd = null;
            $stmtEnd = null;

            for ($k = $iParen + 1; $k < $n; $k++) {
                $cur = $tokens[$k];
                $ch = is_array($cur) ? '' : $cur;
                if ($argStart === null && !(is_array($cur) && in_array($cur[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
                    $argStart = $offsets[$k];
                }
                if ($argEnd === null) {
                    if ($ch === '[') {
                        $bDepth++;
                    } elseif ($ch === ']') {
                        $bDepth--;
                    } elseif ($ch === ',' && $pDepth === 1 && $bDepth === 0) {
                        $argEnd = $offsets[$k];
                    } elseif (is_array($cur) && $cur[0] === T_CONSTANT_ENCAPSED_STRING) {
                        $hosts[] = strtolower(stripcslashes(substr($cur[1], 1, -1)));
                    }
                }

                if ($ch === '(') {
                    $pDepth++;
                } elseif ($ch === ')') {
                    $pDepth--;
                    if ($pDepth === 0) {
                        $after = $nextSig($k + 1);
                        $stmtEnd = ($after !== null && $tokens[$after] === ';')
                            ? ($offsets[$after] + 1)
                            : ($offsets[$k] + 1);
                        break;
                    }
                } elseif ($ch === '{') {
                    if ($bodyStart === null && $pDepth === 1) {
                        $bodyStart = $offsets[$k];
                        $bDepth = 1;
                    } elseif ($bodyStart !== null && $bodyEnd === null) {
                        $bDepth++;
                    }
                } elseif ($ch === '}' && $bodyStart !== null && $bodyEnd === null) {
                    $bDepth--;
                    if ($bDepth === 0) {
                        $bodyEnd = $offsets[$k];
                    }
                }
            }

            if ($argStart !== null && $argEnd !== null && $bodyStart !== null && $bodyEnd !== null && $stmtEnd !== null) {
                $blocks[] = [
                    'argStart' => $argStart,
                    'argEnd' => $argEnd,
                    'hosts' => $hosts,
                    'bodyStart' => $bodyStart,
                    'bodyEnd' => $bodyEnd,
                    'stmtEnd' => $stmtEnd,
                ];
            }
        }
        return $blocks;
    }

    private static function replaceConfigLines(string $region, string $lineRegex, array $newLines, string $eol, bool $appendIfMissing, string $defaultIndent): ?string
    {
        $lines = preg_split("/\r\n|\n|\r/", $region) ?: [];
        $out = [];
        $inserted = false;
        $indent = $defaultIndent;
        foreach ($lines as $line) {
            if (preg_match($lineRegex, $line, $m)) {
                if (!$inserted) {
                    $indent = $m[1] !== '' ? $m[1] : $defaultIndent;
                    foreach ($newLines as $nl) {
                        $out[] = $indent . $nl;
                    }
                    $inserted = true;
                }
                continue;
            }
            $out[] = $line;
        }
        if (!$inserted) {
            if (!$appendIfMissing) {
                return null;
            }
            $trailingBlank = count($out) > 0 && trim((string) end($out)) === '';
            if (count($out) === 1 && trim((string) $out[0]) === '') {
                $out = array_merge([''], array_map(static fn($nl) => $indent . $nl, $newLines), ['']);
            } elseif ($trailingBlank) {
                $last = array_pop($out);
                foreach ($newLines as $nl) {
                    $out[] = $indent . $nl;
                }
                $out[] = $last;
            } else {
                foreach ($newLines as $nl) {
                    $out[] = $indent . $nl;
                }
            }
        }
        return implode($eol, $out);
    }

    private static function insertBeforeBootstrap(string $src, string $snippet, string $eol): string
    {
        $anchors = [
            '/^[ \t]*import\s*\(\s*[\'"]app:/m',
            '/^[ \t]*PHML::init\s*\(/m',
            '/^[ \t]*PHRO::listen\s*\(/m',
            '/^\s*\?>/m',
        ];
        foreach ($anchors as $rx) {
            if (preg_match($rx, $src, $m, PREG_OFFSET_CAPTURE)) {
                $off = (int) $m[0][1];
                return substr($src, 0, $off) . $snippet . $eol . $eol . substr($src, $off);
            }
        }
        return rtrim($src) . $eol . $eol . $snippet . $eol;
    }

    private static function validatePhpSourceAndWrite(string $path, string $newSrc): bool
    {
        if (trim($newSrc) === '') {
            return false;
        }
        $tokens = @token_get_all($newSrc);
        if (!is_array($tokens) || $tokens === []) {
            return false;
        }
        $hasOpen = false;
        $paren = 0;
        $brace = 0;
        $bracket = 0;
        foreach ($tokens as $tk) {
            if (is_array($tk)) {
                if ($tk[0] === T_OPEN_TAG || $tk[0] === T_OPEN_TAG_WITH_ECHO) {
                    $hasOpen = true;
                }
                continue;
            }
            if ($tk === '(') $paren++;
            elseif ($tk === ')') $paren--;
            elseif ($tk === '{') $brace++;
            elseif ($tk === '}') $brace--;
            elseif ($tk === '[') $bracket++;
            elseif ($tk === ']') $bracket--;
            if ($paren < 0 || $brace < 0 || $bracket < 0) {
                return false;
            }
        }
        if (!$hasOpen || $paren !== 0 || $brace !== 0 || $bracket !== 0) {
            return false;
        }
        $tmp = $path . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $newSrc, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            if (@file_put_contents($path, $newSrc, LOCK_EX) === false) {
                return false;
            }
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        return true;
    }

    /**
     * Intelligently persist active DB config into index.php (Top Priority).
     */
    public static function syncIndexDbConfig(array $cfg): array
    {
        $path = self::indexPath();
        if (!is_file($path) || !is_writable($path)) {
            return ['ok' => false, 'reason' => 'unwritable'];
        }
        $src = (string) @file_get_contents($path);
        if ($src === '') {
            return ['ok' => false, 'reason' => 'empty'];
        }
        $eol = str_contains($src, "\r\n") ? "\r\n" : "\n";
        $drv = strtolower(trim((string) ($cfg['driver'] ?? 'sqlite')));
        $dbLines = ["PHDB::\$driver = " . self::phpLiteral($drv) . ';'];
        if ($drv === 'sqlite') {
            $dbLines[] = 'PHDB::$host = null;';
            $dbLines[] = 'PHDB::$port = null;';
            $dbLines[] = 'PHDB::$username = null;';
            $dbLines[] = 'PHDB::$password = null;';
            $dbLines[] = 'PHDB::$dbname = ' . self::formatSqliteExpr((string) ($cfg['dbname'] ?? '.mystack/app.sqlite')) . ';';
        } else {
            $dbLines[] = 'PHDB::$host = ' . self::phpLiteral((string) ($cfg['host'] ?? 'localhost')) . ';';
            $dbLines[] = 'PHDB::$port = ' . (!empty($cfg['port']) ? (string) (int) $cfg['port'] : 'null') . ';';
            $dbLines[] = 'PHDB::$username = ' . self::phpLiteral((string) ($cfg['username'] ?? '')) . ';';
            $dbLines[] = 'PHDB::$password = ' . self::phpLiteral((string) ($cfg['password'] ?? '')) . ';';
            $dbLines[] = 'PHDB::$dbname = ' . self::phpLiteral((string) ($cfg['dbname'] ?? '')) . ';';
        }
        $dbLines[] = 'PHDB::$error = false;';

        $lineRx = '/^([ \t]*)(?:\/\/[ \t]*|#[ \t]*)?PHDB::\$(?:driver|host|port|username|password|dbname|error)\s*=/m';
        $reqHost = self::currentRequestHost();
        $loopbacks = ['localhost', '127.0.0.1', '::1'];
        $isReqLoop = in_array($reqHost, $loopbacks, true);
        $blocks = self::scanIfHostBlocks($src);

        $chosen = null;
        $expandLoopback = false;
        foreach ($blocks as $b) {
            $body = substr($src, $b['bodyStart'] + 1, $b['bodyEnd'] - $b['bodyStart'] - 1);
            $hasDb = preg_match($lineRx, $body) === 1;
            if ($hasDb && self::hostMatches($b['hosts'], $reqHost)) {
                $chosen = $b;
                break;
            }
        }
        if ($chosen === null && $isReqLoop) {
            foreach ($blocks as $b) {
                $body = substr($src, $b['bodyStart'] + 1, $b['bodyEnd'] - $b['bodyStart'] - 1);
                $hasDb = preg_match($lineRx, $body) === 1;
                if ($hasDb && count(array_intersect($b['hosts'], $loopbacks)) > 0) {
                    $chosen = $b;
                    $expandLoopback = true;
                    break;
                }
            }
        }
        if ($chosen === null) {
            foreach ($blocks as $b) {
                if (self::hostMatches($b['hosts'], $reqHost)) {
                    $chosen = $b;
                    break;
                }
            }
        }

        $newSrc = null;
        if ($chosen !== null) {
            $argPart = substr($src, $chosen['argStart'], $chosen['argEnd'] - $chosen['argStart']);
            if ($expandLoopback && count($chosen['hosts']) === 1 && in_array($chosen['hosts'][0], $loopbacks, true)) {
                $merged = array_values(array_unique([$chosen['hosts'][0], $reqHost, 'localhost', '127.0.0.1']));
                $merged = array_slice($merged, 0, in_array('::1', $merged, true) ? 3 : 2);
                $argPart = '[' . implode(', ', array_map([self::class, 'phpLiteral'], $merged)) . ']';
            }
            $body = substr($src, $chosen['bodyStart'] + 1, $chosen['bodyEnd'] - $chosen['bodyStart'] - 1);
            $updatedBody = self::replaceConfigLines($body, $lineRx, $dbLines, $eol, true, '    ');
            if ($updatedBody !== null) {
                $newSrc = substr($src, 0, $chosen['argStart'])
                    . $argPart
                    . substr($src, $chosen['argEnd'], $chosen['bodyStart'] + 1 - $chosen['argEnd'])
                    . $updatedBody
                    . substr($src, $chosen['bodyEnd']);
            }
        }

        if ($newSrc === null) {
            if ($blocks === []) {
                $updatedTop = self::replaceConfigLines($src, $lineRx, $dbLines, $eol, false, '');
                if ($updatedTop !== null) {
                    $newSrc = $updatedTop;
                }
            }
        }

        if ($newSrc === null) {
            $hostHeader = $isReqLoop ? "['localhost', '127.0.0.1']" : self::phpLiteral($reqHost);
            $snippet = "PHRO::ifHost({$hostHeader}, function () {" . $eol
                . '    ' . implode($eol . '    ', $dbLines) . $eol
                . '});';
            if ($blocks !== []) {
                $last = end($blocks);
                $insAt = (int) $last['stmtEnd'];
                $newSrc = substr($src, 0, $insAt) . $eol . $eol . $snippet . substr($src, $insAt);
            } else {
                $newSrc = self::insertBeforeBootstrap($src, $snippet, $eol);
            }
        }

        if (!self::validatePhpSourceAndWrite($path, $newSrc)) {
            return ['ok' => false, 'reason' => 'write_failed'];
        }
        return ['ok' => true, 'path' => $path];
    }

    /**
     * Intelligently persist SMTP Mail config into index.php (Top Priority).
     */
    public static function syncIndexMailConfig(array $mail): array
    {
        $path = self::indexPath();
        if (!is_file($path) || !is_writable($path)) {
            return ['ok' => false, 'reason' => 'unwritable'];
        }
        $src = (string) @file_get_contents($path);
        if ($src === '') {
            return ['ok' => false, 'reason' => 'empty'];
        }
        $eol = str_contains($src, "\r\n") ? "\r\n" : "\n";
        $host = trim((string) ($mail['host'] ?? ''));
        $port = max(1, min(65535, (int) ($mail['port'] ?? 587)));
        $enc = strtolower(trim((string) ($mail['encryption'] ?? 'tls')));
        $user = trim((string) ($mail['username'] ?? ''));
        $pass = (string) ($mail['password'] ?? '');

        if ($host === '') {
            $mailLines = [
                "// PHEM::smtp('', 587, 'tls');",
                "// PHEM::smtpLogin('', '');",
            ];
        } else {
            $mailLines = [
                'PHEM::smtp(' . self::phpLiteral($host) . ', ' . $port . ', ' . self::phpLiteral($enc) . ');',
                'PHEM::smtpLogin(' . self::phpLiteral($user) . ', ' . self::phpLiteral($pass) . ');',
            ];
        }

        $lineRx = '/^([ \t]*)(?:\/\/[ \t]*|#[ \t]*)?PHEM::smtp(?:Login)?\s*\(/';
        $newSrc = self::replaceConfigLines($src, $lineRx, $mailLines, $eol, false, '');
        if ($newSrc === null) {
            $newSrc = self::insertBeforeBootstrap($src, implode($eol, $mailLines), $eol);
        }
        if (!self::validatePhpSourceAndWrite($path, $newSrc)) {
            return ['ok' => false, 'reason' => 'write_failed'];
        }
        return ['ok' => true, 'path' => $path];
    }

    /**
     * Validate, test live, and persist DB connection (Priority 1: index.php, Temporary fallback: PHLS).
     */
    public static function saveConnectionConfig(array $input): array
    {
        self::purgeLegacySecretsFile();
        $newDrv = strtolower(trim((string) ($input['driver'] ?? 'sqlite')));
        if (!in_array($newDrv, ['sqlite', 'mysqli', 'pgsql'], true)) {
            return ['ok' => false, 'error' => 'Driver must be sqlite, mysqli, or pgsql.'];
        }

        $cur = self::currentConfig(false);
        $cfg = ['driver' => $newDrv];
        if ($newDrv === 'sqlite') {
            $dbPath = trim((string) ($input['dbname'] ?? '.mystack/app.sqlite'));
            $cfg['dbname'] = $dbPath !== '' ? $dbPath : '.mystack/app.sqlite';
            $abs = self::resolveSqlitePath($cfg['dbname']);
            if ($abs !== ':memory:' && !is_dir(dirname($abs))) {
                @mkdir(dirname($abs), 0755, true);
            }
        } else {
            $cfg['host'] = trim((string) ($input['host'] ?? 'localhost')) ?: 'localhost';
            $cfg['port'] = !empty($input['port']) ? (int) $input['port'] : ($newDrv === 'pgsql' ? 5432 : 3306);
            $cfg['username'] = trim((string) ($input['username'] ?? 'root'));
            $inPass = (string) ($input['password'] ?? '');
            $sameIdentity = ($cur['driver'] === $newDrv && $cur['host'] === $cfg['host'] && $cur['username'] === $cfg['username']);
            if ($inPass !== '') {
                $cfg['password'] = $inPass;
            } elseif (empty($input['clear_password']) && $sameIdentity) {
                $cfg['password'] = (string) ($cur['password'] ?? '');
            } else {
                $cfg['password'] = '';
            }
            $cfg['dbname'] = trim((string) ($input['dbname'] ?? ''));
            if ($cfg['dbname'] === '') {
                return ['ok' => false, 'error' => 'Database name is required for ' . $newDrv . '.'];
            }
        }

        $prevState = [
            'driver' => PHDB::$driver,
            'host' => PHDB::$host,
            'port' => PHDB::$port,
            'username' => PHDB::$username,
            'password' => PHDB::$password,
            'dbname' => PHDB::$dbname,
            'error' => PHDB::$error,
        ];

        self::applyRuntimeConfig($cfg);
        try {
            $chk = PHDB::checker();
            if (empty($chk['status'])) {
                throw new \RuntimeException((string) ($chk['error'] ?? 'Could not connect to database.'));
            }
            PHDB::connect();
            self::listObjects($newDrv);
        } catch (\Throwable $e) {
            PHDB::disconnect();
            PHDB::$driver = $prevState['driver'];
            PHDB::$host = $prevState['host'];
            PHDB::$port = $prevState['port'];
            PHDB::$username = $prevState['username'];
            PHDB::$password = $prevState['password'];
            PHDB::$dbname = $prevState['dbname'];
            PHDB::$error = $prevState['error'];
            return ['ok' => false, 'error' => 'Connection failed: ' . $e->getMessage()];
        }

        $synced = self::syncIndexDbConfig($cfg);
        if (!empty($synced['ok'])) {
            self::tempClear('phdb:studio:conn');
            $savedTo = 'index.php';
        } else {
            self::tempSet('phdb:studio:conn', $cfg, 1440);
            $savedTo = 'PHLS (temporary)';
        }

        $st = self::statusPayload();
        $st['saved_to'] = $savedTo;
        $st['message'] = 'Connected & saved to ' . $savedTo . ' (' . strtoupper($newDrv) . ')!';
        return $st;
    }

    private static function resolveSqlitePath(string $path): string
    {
        $clean = str_replace('\\', '/', trim($path));
        if ($clean === '' || $clean === ':memory:') {
            return $clean ?: (self::rootDir() . '/.mystack/app.sqlite');
        }
        if (preg_match('#^(?:[a-zA-Z]:/|/)#', $clean)) {
            return $clean;
        }
        return self::rootDir() . '/' . ltrim($clean, '/');
    }

    public static function bootRuntime(bool $force = false): void
    {
        self::purgeLegacySecretsFile();
        if (self::$booted && !$force) {
            return;
        }
        self::$booted = true;
        $already = trim((string) PHDB::$dbname) !== '' || trim((string) PHDB::$host) !== '';
        if (!$force && $already) {
            return;
        }
        $dbCfg = self::tempGet('phdb:studio:conn');
        if ($dbCfg !== []) {
            self::applyRuntimeConfig($dbCfg);
        }
    }

    private static function isConfigured(): bool
    {
        $drv = strtolower(trim((string) PHDB::$driver));
        if ($drv === 'sqlite') {
            return trim((string) PHDB::$dbname) !== '';
        }
        return trim((string) PHDB::$dbname) !== '' && trim((string) PHDB::$host) !== '';
    }

    private static function safeIdent(string $name): string
    {
        $name = trim($name);
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $name)) {
            return '';
        }
        return $name;
    }

    private static function splitSqlStatements(string $sql): array
    {
        $stmts = [];
        $buf = '';
        $len = strlen($sql);
        $inStr = false;
        $quote = '';
        $inLineComment = false;
        $inBlockComment = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $sql[$i];
            $next = ($i + 1 < $len) ? $sql[$i + 1] : '';
            if ($inLineComment) {
                if ($c === "\n") {
                    $inLineComment = false;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($c === '*' && $next === '/') {
                    $inBlockComment = false;
                    $i++;
                }
                continue;
            }
            if ($inStr) {
                $buf .= $c;
                if ($c === '\\' && $next !== '') {
                    $buf .= $next;
                    $i++;
                    continue;
                }
                if ($c === $quote) {
                    if ($next === $quote) {
                        $buf .= $next;
                        $i++;
                        continue;
                    }
                    $inStr = false;
                }
                continue;
            }
            if (($c === '-' && $next === '-') || $c === '#') {
                $inLineComment = true;
                continue;
            }
            if ($c === '/' && $next === '*') {
                $inBlockComment = true;
                $i++;
                continue;
            }
            if ($c === "'" || $c === '"') {
                $inStr = true;
                $quote = $c;
                $buf .= $c;
                continue;
            }
            if ($c === ';') {
                $trimmed = trim($buf);
                if ($trimmed !== '') {
                    $stmts[] = $trimmed;
                }
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        $trimmed = trim($buf);
        if ($trimmed !== '') {
            $stmts[] = $trimmed;
        }
        return $stmts;
    }

    /**
     * List tables and views using fast engine-native metadata without full table scans on huge tables.
     */
    private static function listObjects(string $drv): array
    {
        if (!self::isConfigured()) {
            return [];
        }
        $list = [];
        if ($drv === 'sqlite') {
            $rows = PHDB::query("SELECT name, type FROM sqlite_master WHERE type IN ('table','view') AND name NOT LIKE 'sqlite_%' ORDER BY type ASC, name ASC");
            foreach ((array) $rows as $r) {
                $name = (string) ($r['name'] ?? '');
                $type = strtolower((string) ($r['type'] ?? 'table'));
                if ($name === '') {
                    continue;
                }
                $est = 0;
                $isEst = false;
                if ($type === 'table') {
                    // Fast probe: read up to 25001 via LIMIT check or fast count
                    $probe = PHDB::query('SELECT COUNT(*) AS c FROM (SELECT 1 FROM ' . PHDB::quoteName($name) . ' LIMIT 25001) _p', [], true);
                    $cVal = is_array($probe) ? (int) ($probe['c'] ?? 0) : 0;
                    if ($cVal > 25000) {
                        $est = 25000;
                        $isEst = true;
                    } else {
                        $est = $cVal;
                    }
                }
                $list[] = ['name' => $name, 'type' => $type, 'rows' => $est, 'estimated' => $isEst, 'engine' => 'SQLite'];
            }
            return $list;
        }
        if ($drv === 'pgsql') {
            $rows = PHDB::query(
                "SELECT c.relname AS name, CASE WHEN c.relkind IN ('v','m') THEN 'view' ELSE 'table' END AS type, GREATEST(0, COALESCE(c.reltuples, 0))::bigint AS est_rows
                 FROM pg_class c
                 JOIN pg_namespace n ON n.oid = c.relnamespace
                 WHERE n.nspname = current_schema() AND c.relkind IN ('r','p','v','m')
                 ORDER BY type ASC, c.relname ASC"
            );
            foreach ((array) $rows as $r) {
                $name = (string) ($r['name'] ?? '');
                if ($name !== '') {
                    $list[] = ['name' => $name, 'type' => (string) ($r['type'] ?? 'table'), 'rows' => (int) ($r['est_rows'] ?? 0), 'estimated' => true, 'engine' => 'PostgreSQL'];
                }
            }
            return $list;
        }
        $dbName = (string) PHDB::$dbname;
        if ($dbName !== '') {
            $rows = PHDB::querySystem(
                "SELECT TABLE_NAME AS name, CASE WHEN TABLE_TYPE LIKE '%VIEW%' THEN 'view' ELSE 'table' END AS type, COALESCE(ENGINE, 'VIEW') AS engine, COALESCE(TABLE_ROWS, 0) AS est_rows
                 FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY type ASC, TABLE_NAME ASC",
                [$dbName]
            );
            foreach ((array) $rows as $r) {
                $name = (string) ($r['name'] ?? '');
                if ($name !== '') {
                    $est = (int) ($r['est_rows'] ?? 0);
                    $list[] = ['name' => $name, 'type' => (string) ($r['type'] ?? 'table'), 'rows' => $est, 'estimated' => $est > 1000, 'engine' => (string) ($r['engine'] ?? 'InnoDB')];
                }
            }
            return $list;
        }
        foreach (PHDB::tables() as $t) {
            $t['type'] = 'table';
            $t['estimated'] = false;
            $list[] = $t;
        }
        return $list;
    }

    private static function objectType(string $name, string $drv): string
    {
        foreach (self::listObjects($drv) as $obj) {
            if ($obj['name'] === $name) {
                return $obj['type'];
            }
        }
        return 'table';
    }

    private static function statusPayload(): array
    {
        self::bootRuntime(false);
        $drv = strtolower(trim((string) PHDB::$driver)) ?: 'mysqli';
        $checker = self::isConfigured() ? PHDB::checker() : ['status' => false, 'driver' => $drv, 'configured' => false, 'latency_ms' => 0];
        $objects = [];
        $serverVersion = '';
        if (!empty($checker['status'])) {
            try {
                PHDB::connect();
                $objects = self::listObjects($drv);
                if ($drv === 'sqlite') {
                    $r = PHDB::query('SELECT sqlite_version() AS v', [], true);
                    $serverVersion = 'SQLite ' . (string) ($r['v'] ?? '');
                } elseif ($drv === 'pgsql') {
                    $r = PHDB::query('SELECT version() AS v', [], true);
                    $serverVersion = trim(strtok((string) ($r['v'] ?? 'PostgreSQL'), ','));
                } else {
                    $r = PHDB::query('SELECT VERSION() AS v', [], true);
                    $serverVersion = 'MySQL ' . (string) ($r['v'] ?? '');
                }
            } catch (\Throwable $e) {
                $checker['status'] = false;
                $checker['error'] = $e->getMessage();
            }
        }
        return [
            'ok' => true,
            'driver' => $drv,
            'host' => (string) (PHDB::$host ?? ''),
            'port' => PHDB::$port,
            'username' => (string) (PHDB::$username ?? ''),
            'has_password' => (string) (PHDB::$password ?? '') !== '',
            'dbname' => self::displayDbName($drv, (string) (PHDB::$dbname ?? '')),
            'connected' => !empty($checker['status']),
            'configured' => !empty($checker['configured']),
            'latency_ms' => $checker['latency_ms'] ?? 0,
            'version' => $serverVersion,
            'error' => (string) ($checker['error'] ?? ''),
            'tables' => $objects,
            'checker' => $checker,
            'query_log' => PHDB::getQueryLog(),
        ];
    }

    private static function detailedColumns(string $table, string $drv): array
    {
        if ($drv === 'mysqli') {
            $rows = PHDB::query('SHOW FULL COLUMNS FROM ' . PHDB::quoteName($table));
            if (is_array($rows) && $rows !== []) {
                return $rows;
            }
        }
        if ($drv === 'sqlite') {
            $rows = PHDB::query('PRAGMA table_info(' . PHDB::quoteName($table) . ')');
            $out = [];
            foreach ((array) $rows as $r) {
                $pk = (int) ($r['pk'] ?? 0) > 0;
                $out[] = [
                    'Field' => (string) ($r['name'] ?? ''),
                    'Type' => (string) ($r['type'] ?? 'TEXT'),
                    'Null' => ((int) ($r['notnull'] ?? 0) === 1 || $pk) ? 'NO' : 'YES',
                    'Key' => $pk ? 'PRI' : '',
                    'Default' => $r['dflt_value'] ?? null,
                    'Extra' => $pk && str_contains(strtolower((string) ($r['type'] ?? '')), 'int') ? 'auto_increment' : '',
                ];
            }
            return $out;
        }
        if ($drv === 'pgsql') {
            $pk = PHDB::primaryKey($table);
            $rows = PHDB::querySystem(
                'SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? ORDER BY ordinal_position',
                [$table]
            );
            $out = [];
            foreach ((array) $rows as $r) {
                $def = $r['column_default'];
                $auto = is_string($def) && str_starts_with($def, 'nextval');
                $out[] = [
                    'Field' => (string) ($r['column_name'] ?? ''),
                    'Type' => (string) ($r['data_type'] ?? ''),
                    'Null' => strtoupper((string) ($r['is_nullable'] ?? 'YES')) === 'NO' ? 'NO' : 'YES',
                    'Key' => ($r['column_name'] ?? '') === $pk ? 'PRI' : '',
                    'Default' => $auto ? null : $def,
                    'Extra' => $auto ? 'auto_increment' : '',
                ];
            }
            return $out;
        }
        return array_map(static fn($c) => ['Field' => (string) $c, 'Type' => '', 'Null' => 'YES', 'Key' => '', 'Default' => null, 'Extra' => ''], PHDB::columns($table));
    }

    private static function foreignKeys(string $table, string $drv): array
    {
        if ($drv === 'sqlite') {
            $rows = PHDB::query('PRAGMA foreign_key_list(' . PHDB::quoteName($table) . ')');
            $out = [];
            foreach ((array) $rows as $r) {
                $out[] = [
                    'name' => 'fk_' . $table . '_' . (string) ($r['from'] ?? ''),
                    'column' => (string) ($r['from'] ?? ''),
                    'ref_table' => (string) ($r['table'] ?? ''),
                    'ref_column' => (string) ($r['to'] ?? ''),
                    'on_delete' => (string) ($r['on_delete'] ?? 'NO ACTION'),
                    'on_update' => (string) ($r['on_update'] ?? 'NO ACTION'),
                ];
            }
            return $out;
        }
        if ($drv === 'pgsql') {
            $rows = PHDB::querySystem(
                "SELECT tc.constraint_name, kcu.column_name, ccu.table_name AS ref_table, ccu.column_name AS ref_column, rc.delete_rule, rc.update_rule
                 FROM information_schema.table_constraints tc
                 JOIN information_schema.key_column_usage kcu ON tc.constraint_name = kcu.constraint_name AND tc.table_schema = kcu.table_schema
                 JOIN information_schema.constraint_column_usage ccu ON ccu.constraint_name = tc.constraint_name AND ccu.table_schema = tc.table_schema
                 LEFT JOIN information_schema.referential_constraints rc ON rc.constraint_name = tc.constraint_name AND rc.constraint_schema = tc.table_schema
                 WHERE tc.constraint_type = 'FOREIGN KEY' AND tc.table_schema = current_schema() AND tc.table_name = ?",
                [$table]
            );
            return array_map(static fn($r) => [
                'name' => (string) ($r['constraint_name'] ?? ''),
                'column' => (string) ($r['column_name'] ?? ''),
                'ref_table' => (string) ($r['ref_table'] ?? ''),
                'ref_column' => (string) ($r['ref_column'] ?? ''),
                'on_delete' => (string) ($r['delete_rule'] ?? 'NO ACTION'),
                'on_update' => (string) ($r['update_rule'] ?? 'NO ACTION'),
            ], (array) $rows);
        }
        $dbName = (string) PHDB::$dbname;
        if ($dbName === '') {
            return [];
        }
        $rows = PHDB::querySystem(
            'SELECT kcu.CONSTRAINT_NAME AS cname, kcu.COLUMN_NAME AS col, kcu.REFERENCED_TABLE_NAME AS ref_table, kcu.REFERENCED_COLUMN_NAME AS ref_col, COALESCE(rc.DELETE_RULE, "NO ACTION") AS del_rule, COALESCE(rc.UPDATE_RULE, "NO ACTION") AS upd_rule
             FROM information_schema.KEY_COLUMN_USAGE kcu
             LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc ON rc.CONSTRAINT_SCHEMA = kcu.TABLE_SCHEMA AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME AND rc.TABLE_NAME = kcu.TABLE_NAME
             WHERE kcu.TABLE_SCHEMA = ? AND kcu.TABLE_NAME = ? AND kcu.REFERENCED_TABLE_NAME IS NOT NULL',
            [$dbName, $table]
        );
        return array_map(static fn($r) => [
            'name' => (string) ($r['cname'] ?? ''),
            'column' => (string) ($r['col'] ?? ''),
            'ref_table' => (string) ($r['ref_table'] ?? ''),
            'ref_column' => (string) ($r['ref_col'] ?? ''),
            'on_delete' => (string) ($r['del_rule'] ?? 'NO ACTION'),
            'on_update' => (string) ($r['upd_rule'] ?? 'NO ACTION'),
        ], (array) $rows);
    }

    private static function tableInfoPayload(string $table): array
    {
        $table = self::safeIdent($table);
        if ($table === '') {
            return ['ok' => false, 'error' => 'Invalid table/view name.'];
        }
        self::bootRuntime(false);
        if (!self::isConfigured()) {
            return ['ok' => false, 'error' => 'Database is not connected yet.'];
        }
        $drv = strtolower(trim((string) PHDB::$driver)) ?: 'mysqli';
        $objType = self::objectType($table, $drv);
        $cols = self::detailedColumns($table, $drv);
        $pk = $objType === 'view' ? ($cols[0]['Field'] ?? '') : PHDB::primaryKey($table);
        $indexes = $objType === 'view' ? [] : PHDB::indexes($table);
        $fks = $objType === 'view' ? [] : self::foreignKeys($table, $drv);
        $estimated = false;
        $cnt = 0;
        foreach (self::listObjects($drv) as $obj) {
            if ($obj['name'] === $table) {
                $cnt = (int) $obj['rows'];
                $estimated = !empty($obj['estimated']);
                break;
            }
        }
        if ($objType === 'table' && !$estimated && $cnt < 25000) {
            $cnt = PHDB::count($table);
        }

        $viewSql = '';
        if ($objType === 'view') {
            $viewSql = self::getViewSql($table, $drv);
        }

        $schemaLines = ["PHDB::createTable('{$table}', ["];
        foreach ($cols as $c) {
            $colName = (string) ($c['Field'] ?? '');
            $colType = (string) ($c['Type'] ?? 'text');
            if (($c['Key'] ?? '') === 'PRI' && str_contains(strtolower((string) ($c['Extra'] ?? '')), 'auto_increment')) {
                $def = 'id';
            } else {
                $def = $colType . ((($c['Null'] ?? 'YES') === 'NO') ? ' NOT NULL' : '');
            }
            $schemaLines[] = "    '" . addslashes($colName) . "' => '" . addslashes($def) . "',";
        }
        $schemaLines[] = ']);';

        return [
            'ok' => true,
            'table' => $table,
            'object_type' => $objType,
            'driver' => $drv,
            'primary_key' => $pk,
            'rows_count' => $cnt,
            'estimated' => $estimated,
            'columns' => $cols,
            'indexes' => $indexes,
            'foreign_keys' => $fks,
            'view_sql' => $viewSql,
            'php_schema' => implode("\n", $schemaLines),
        ];
    }

    private static function getViewSql(string $view, string $drv): string
    {
        if ($drv === 'sqlite') {
            $r = PHDB::query("SELECT sql FROM sqlite_master WHERE type='view' AND name=?", [$view], true);
            $raw = (string) ($r['sql'] ?? '');
            if (preg_match('/\bAS\s+(SELECT|WITH)\b(.*)$/is', $raw, $m)) {
                return trim($m[1] . $m[2]);
            }
            return $raw;
        }
        if ($drv === 'pgsql') {
            $r = PHDB::query("SELECT definition FROM pg_views WHERE schemaname = current_schema() AND viewname = ?", [$view], true);
            return trim((string) ($r['definition'] ?? ''), " \t\n\r;");
        }
        $r = PHDB::query('SHOW CREATE VIEW ' . PHDB::quoteName($view), [], true);
        if (is_array($r)) {
            $raw = (string) ($r['Create View'] ?? '');
            if (preg_match('/\bAS\s+(select|with)\b(.*)$/is', $raw, $m)) {
                return trim($m[1] . $m[2]);
            }
        }
        return '';
    }

    private static function applySqliteForeignKeyChange(string $table, ?array $addFk, ?string $dropCol): array
    {
        $createRow = PHDB::query("SELECT sql FROM sqlite_master WHERE type='table' AND name=?", [$table], true);
        $createSql = (string) ($createRow['sql'] ?? '');
        if ($createSql === '') {
            return ['ok' => false, 'error' => 'Original SQLite schema not found for table rebuild.'];
        }
        $cols = self::detailedColumns($table, 'sqlite');
        $colDefs = [];
        foreach ($cols as $c) {
            $cName = (string) $c['Field'];
            $cType = strtoupper((string) ($c['Type'] ?: 'TEXT'));
            $isPk = ($c['Key'] ?? '') === 'PRI';
            $isAuto = str_contains(strtolower((string) ($c['Extra'] ?? '')), 'auto_increment');
            if ($isPk && $isAuto) {
                $colDefs[] = PHDB::quoteName($cName) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
                continue;
            }
            $piece = PHDB::quoteName($cName) . ' ' . $cType;
            if ($isPk) {
                $piece .= ' PRIMARY KEY';
            } elseif (($c['Null'] ?? 'YES') === 'NO') {
                $piece .= ' NOT NULL';
            }
            if ($c['Default'] !== null && $c['Default'] !== '') {
                $piece .= ' DEFAULT ' . $c['Default'];
            }
            $colDefs[] = $piece;
        }

        $existingFks = self::foreignKeys($table, 'sqlite');
        $fkList = [];
        foreach ($existingFks as $fk) {
            if ($dropCol !== null && $fk['column'] === $dropCol) {
                continue;
            }
            if ($addFk !== null && $fk['column'] === $addFk['column']) {
                continue;
            }
            $fkList[] = $fk;
        }
        if ($addFk !== null) {
            $fkList[] = $addFk;
        }
        foreach ($fkList as $fk) {
            $onDel = in_array(strtoupper((string) $fk['on_delete']), ['CASCADE', 'RESTRICT', 'SET NULL', 'NO ACTION'], true) ? strtoupper((string) $fk['on_delete']) : 'CASCADE';
            $onUpd = in_array(strtoupper((string) $fk['on_update']), ['CASCADE', 'RESTRICT', 'NO ACTION'], true) ? strtoupper((string) $fk['on_update']) : 'CASCADE';
            $colDefs[] = 'FOREIGN KEY (' . PHDB::quoteName($fk['column']) . ') REFERENCES ' . PHDB::quoteName($fk['ref_table']) . '(' . PHDB::quoteName($fk['ref_column']) . ') ON DELETE ' . $onDel . ' ON UPDATE ' . $onUpd;
        }

        $indexes = PHDB::indexes($table);
        $indexSqls = [];
        foreach ($indexes as $idx) {
            if (!empty($idx['primary']) || str_starts_with($idx['name'], 'sqlite_autoindex_')) {
                continue;
            }
            $colsCsv = implode(', ', array_map(static fn($c) => PHDB::quoteName($c), $idx['columns']));
            if ($colsCsv !== '') {
                $indexSqls[] = ($idx['unique'] ? 'CREATE UNIQUE INDEX ' : 'CREATE INDEX ') . PHDB::quoteName($idx['name']) . ' ON ' . PHDB::quoteName($table) . ' (' . $colsCsv . ')';
            }
        }

        $tmpTable = '__phdb_fk_tmp_' . $table;
        $colNames = implode(', ', array_map(static fn($c) => PHDB::quoteName((string) $c['Field']), $cols));
        $newCreate = 'CREATE TABLE ' . PHDB::quoteName($tmpTable) . ' (' . implode(', ', $colDefs) . ')';

        PHDB::query('PRAGMA foreign_keys = OFF');
        $ok = PHDB::transaction(static function () use ($table, $tmpTable, $newCreate, $colNames, $indexSqls): bool {
            if (PHDB::query('DROP TABLE IF EXISTS ' . PHDB::quoteName($tmpTable)) === false) return false;
            if (PHDB::query($newCreate) === false) return false;
            if (PHDB::query('INSERT INTO ' . PHDB::quoteName($tmpTable) . " ({$colNames}) SELECT {$colNames} FROM " . PHDB::quoteName($table)) === false) return false;
            if (PHDB::query('DROP TABLE ' . PHDB::quoteName($table)) === false) return false;
            if (PHDB::query('ALTER TABLE ' . PHDB::quoteName($tmpTable) . ' RENAME TO ' . PHDB::quoteName($table)) === false) return false;
            foreach ($indexSqls as $iSql) {
                PHDB::query($iSql);
            }
            return true;
        });
        PHDB::query('PRAGMA foreign_keys = ON');
        return $ok
            ? ['ok' => true, 'message' => 'Updated foreign key relation cleanly!', 'info' => self::tableInfoPayload($table)]
            : ['ok' => false, 'error' => PHDB::error() ?: 'SQLite foreign key update failed (verify referenced values match).'];
    }

    /**
     * Compile multi-filter rules and multi-sort clauses cleanly without SQL injection.
     */
    private static function buildRowsQuery(string $table, array $cols, array $input, string $drv, string $pk): array
    {
        $colNames = array_values(array_filter(array_column($cols, 'Field')));
        $q = PHDB::table($table);

        // 1. Multi-Filter Rules JSON ([{bool:'AND'|'OR', col:'...', op:'...', val:'...'}])
        $rawFilters = $input['filters'] ?? [];
        $filters = is_array($rawFilters) ? $rawFilters : json_decode((string) $rawFilters, true);
        if (is_array($filters) && $filters !== []) {
            $q->whereGroup(static function (PHDB_Query $sub) use ($filters, $colNames, $drv): void {
                $first = true;
                foreach ($filters as $rule) {
                    if (!is_array($rule)) {
                        continue;
                    }
                    $col = self::safeIdent((string) ($rule['col'] ?? ''));
                    if ($col === '' || !in_array($col, $colNames, true)) {
                        continue;
                    }
                    $bool = strtoupper((string) ($rule['bool'] ?? 'AND')) === 'OR' ? 'OR' : 'AND';
                    $op = strtoupper(trim((string) ($rule['op'] ?? 'LIKE')));
                    $val = (string) ($rule['val'] ?? '');

                    $apply = static function (PHDB_Query $target, string $useBool) use ($col, $op, $val, $drv): void {
                        if ($op === 'IS NULL') {
                            $target->whereNull($col, false);
                        } elseif ($op === 'IS NOT NULL') {
                            $target->whereNull($col, true);
                        } elseif ($op === 'EMPTY') {
                            $target->whereGroup(static fn($g) => $g->whereNull($col, false)->orWhere($col, '=', ''), $useBool);
                        } elseif ($op === 'NOT EMPTY') {
                            $target->whereGroup(static fn($g) => $g->whereNull($col, true)->where($col, '!=', ''), $useBool);
                        } elseif ($op === 'BETWEEN') {
                            $parts = preg_split('/\s*(?:,|\.\.|and)\s*/i', trim($val), 2);
                            if (count($parts) === 2) {
                                $target->whereBetween($col, trim($parts[0]), trim($parts[1]), $useBool);
                            }
                        } elseif ($op === 'IN' || $op === 'NOT IN') {
                            $items = array_values(array_filter(array_map('trim', explode(',', $val)), static fn($x) => $x !== ''));
                            if ($useBool === 'OR' && $op === 'IN') {
                                $target->orWhereIn($col, $items);
                            } else {
                                $target->whereIn($col, $items, $useBool, $op === 'NOT IN');
                            }
                        } elseif ($op === 'STARTS') {
                            $useBool === 'OR' ? $target->orWhere($col, 'LIKE', $val . '%') : $target->where($col, 'LIKE', $val . '%');
                        } elseif ($op === 'ENDS') {
                            $useBool === 'OR' ? $target->orWhere($col, 'LIKE', '%' . $val) : $target->where($col, 'LIKE', '%' . $val);
                        } elseif ($op === 'LIKE' || $op === 'NOT LIKE') {
                            $v = str_contains($val, '%') ? $val : "%{$val}%";
                            $useBool === 'OR' ? $target->orWhere($col, $op, $v) : $target->where($col, $op, $v);
                        } elseif ($op === 'JSON_KEY') {
                            $v = str_contains($val, '%') ? $val : "%{$val}%";
                            $useBool === 'OR' ? $target->orWhere($col, 'LIKE', $v) : $target->where($col, 'LIKE', $v);
                        } else {
                            $allowed = ['=', '!=', '<>', '<', '>', '<=', '>='];
                            $cleanOp = in_array($op, $allowed, true) ? $op : '=';
                            $useBool === 'OR' ? $target->orWhere($col, $cleanOp, $val) : $target->where($col, $cleanOp, $val);
                        }
                    };
                    $apply($sub, $first ? 'AND' : $bool);
                    $first = false;
                }
            });
        }

        // 2. Search bar with rich search modes ('contains', 'exact', 'starts', 'ends', 'pk')
        $search = trim((string) ($input['search'] ?? ''));
        $searchMode = strtolower(trim((string) ($input['search_mode'] ?? 'contains')));
        if ($search !== '') {
            if ($searchMode === 'pk' && $pk !== '' && in_array($pk, $colNames, true)) {
                $q->where($pk, '=', $search);
            } else {
                $pattern = match ($searchMode) {
                    'exact' => $search,
                    'starts' => $search . '%',
                    'ends' => '%' . $search,
                    default => "%{$search}%",
                };
                $cmp = $searchMode === 'exact' ? '=' : 'LIKE';
                $q->whereGroup(static function (PHDB_Query $sub) use ($cols, $pattern, $cmp, $drv): void {
                    $added = false;
                    foreach ($cols as $c) {
                        $cName = (string) ($c['Field'] ?? '');
                        $cType = strtolower((string) ($c['Type'] ?? ''));
                        if ($cName === '') {
                            continue;
                        }
                        if ($drv === 'pgsql' && !preg_match('/(char|text|clob|json|uuid)/i', $cType)) {
                            continue;
                        }
                        if (!$added) {
                            $sub->where($cName, $cmp, $pattern);
                            $added = true;
                        } else {
                            $sub->orWhere($cName, $cmp, $pattern);
                        }
                    }
                });
            }
        }

        // 3. Multi-Sort Order ([{col:'...', dir:'ASC'|'DESC'}])
        $rawSorts = $input['sorts'] ?? [];
        $sorts = is_array($rawSorts) ? $rawSorts : json_decode((string) $rawSorts, true);
        $sorted = false;
        if (is_array($sorts)) {
            foreach ($sorts as $s) {
                if (!is_array($s)) {
                    continue;
                }
                $sc = self::safeIdent((string) ($s['col'] ?? ''));
                if ($sc !== '' && in_array($sc, $colNames, true)) {
                    $sd = strtoupper(trim((string) ($s['dir'] ?? 'ASC'))) === 'DESC' ? 'DESC' : 'ASC';
                    $q->orderBy($sc, $sd);
                    $sorted = true;
                }
            }
        }
        if (!$sorted && $pk !== '' && in_array($pk, $colNames, true)) {
            $q->orderBy($pk, 'DESC');
        }
        return $q->toSql();
    }

    public static function handle(array $input): array
    {
        if (class_exists('PHDE', false) && !PHDE::isDebug()) {
            return ['ok' => false, 'error' => 'Data Studio is disabled when debug mode is off.'];
        }
        self::bootRuntime(false);
        PHDB::enableQueryLog(true);

        $action = strtolower(trim((string) ($input['action'] ?? 'phdb_status')));
        $drv = strtolower(trim((string) PHDB::$driver)) ?: 'mysqli';

        switch ($action) {
            case 'phdb_status':
                return self::statusPayload();

            case 'phdb_connect_save':
                return self::saveConnectionConfig($input);

            case 'phdb_tables':
                return ['ok' => true, 'tables' => self::listObjects($drv)];

            case 'phdb_table_info':
                return self::tableInfoPayload((string) ($input['table'] ?? ''));

            case 'phdb_rows':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                if ($table === '' || !self::isConfigured()) {
                    return ['ok' => false, 'error' => 'Select a valid table or view.'];
                }
                $objType = self::objectType($table, $drv);
                $cols = self::detailedColumns($table, $drv);
                $pk = $objType === 'view' ? '' : PHDB::primaryKey($table);
                $page = max(1, (int) ($input['page'] ?? 1));
                $perPage = max(10, min(500, (int) ($input['per_page'] ?? 50)));

                // Backward compatibility: map single filter_col/sort_col if filters/sorts not given
                if (empty($input['filters']) && !empty($input['filter_col'])) {
                    $input['filters'] = [['bool' => 'AND', 'col' => $input['filter_col'], 'op' => $input['filter_op'] ?? 'LIKE', 'val' => $input['filter_val'] ?? '']];
                }
                if (empty($input['sorts']) && !empty($input['sort_col'])) {
                    $input['sorts'] = [['col' => $input['sort_col'], 'dir' => $input['sort_dir'] ?? 'ASC']];
                }

                $built = self::buildRowsQuery($table, $cols, $input, $drv, $pk);
                $offset = ($page - 1) * $perPage;
                $t0 = microtime(true);

                // Large-table hang protection: probe perPage + 1 rows first!
                $baseSql = preg_replace('/\s+LIMIT\s+\d+(?:\s+OFFSET\s+\d+)?$/i', '', $built['sql']) ?? $built['sql'];
                $fetchSql = $baseSql . ' LIMIT ' . ($perPage + 1) . ' OFFSET ' . $offset;
                $rows = PHDB::query($fetchSql, $built['params']);
                if (!is_array($rows)) {
                    return ['ok' => false, 'error' => PHDB::error() ?: 'Failed to query rows.'];
                }
                $hasMore = count($rows) > $perPage;
                if ($hasMore) {
                    $rows = array_slice($rows, 0, $perPage);
                }

                // Exact count ONLY when unfiltered or safe (< 25k estimated), else fast estimate / paginated indicator
                $estTotal = 0;
                $isEst = false;
                $hasFilter = !empty($input['filters']) || trim((string) ($input['search'] ?? '')) !== '';
                if (!$hasFilter) {
                    foreach (self::listObjects($drv) as $obj) {
                        if ($obj['name'] === $table) {
                            $estTotal = (int) $obj['rows'];
                            $isEst = !empty($obj['estimated']);
                            break;
                        }
                    }
                }
                if (($hasFilter && $page === 1 && !$hasMore) || ($objType === 'table' && !$isEst && $estTotal < 25000 && !empty($input['exact_count']))) {
                    $cntSql = 'SELECT COUNT(*) AS cnt FROM (' . $baseSql . ') _c';
                    $cntRow = PHDB::query($cntSql, $built['params'], true);
                    $total = is_array($cntRow) ? (int) ($cntRow['cnt'] ?? count($rows)) : ($offset + count($rows));
                    $isEst = false;
                } else {
                    $total = max($offset + count($rows) + ($hasMore ? 1 : 0), $hasFilter ? ($offset + count($rows)) : $estTotal);
                    if ($hasMore && $hasFilter) {
                        $isEst = true;
                    }
                }
                $lastPage = max($page + ($hasMore ? 1 : 0), (int) ceil(max(1, $total) / $perPage));
                $ms = round((microtime(true) - $t0) * 1000, 2);

                return [
                    'ok' => true,
                    'table' => $table,
                    'object_type' => $objType,
                    'primary_key' => $pk,
                    'columns' => $cols,
                    'rows' => $rows,
                    'total' => $total,
                    'estimated' => $isEst,
                    'has_more' => $hasMore,
                    'page' => $page,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                    'sql' => $fetchSql,
                    'ms' => $ms,
                ];

            case 'phdb_row_insert':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $rawRow = $input['row'] ?? '{}';
                $row = is_array($rawRow) ? $rawRow : json_decode((string) $rawRow, true);
                if ($table === '' || !is_array($row) || $row === []) {
                    return ['ok' => false, 'error' => 'Provide valid table and row values.'];
                }
                $clean = [];
                foreach ($row as $k => $v) {
                    $col = self::safeIdent((string) $k);
                    if ($col !== '') {
                        $clean[$col] = $v;
                    }
                }
                if (!PHDB::insert($table, $clean)) {
                    return ['ok' => false, 'error' => PHDB::error() ?: 'Insert failed.'];
                }
                return ['ok' => true, 'id' => PHDB::id(), 'message' => 'Row inserted into `' . $table . '`!'];

            case 'phdb_row_update':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $pkCol = self::safeIdent((string) ($input['pk_col'] ?? 'id'));
                $pkVal = $input['pk_val'] ?? null;
                $rawData = $input['data'] ?? '{}';
                $data = is_array($rawData) ? $rawData : json_decode((string) $rawData, true);
                if ($table === '' || $pkCol === '' || $pkVal === null || $pkVal === '' || !is_array($data) || $data === []) {
                    return ['ok' => false, 'error' => 'Invalid update target or payload.'];
                }
                $clean = [];
                foreach ($data as $k => $v) {
                    $col = self::safeIdent((string) $k);
                    if ($col !== '') {
                        $clean[$col] = $v;
                    }
                }
                if (!PHDB::update($table, $clean, [$pkCol => $pkVal])) {
                    return ['ok' => false, 'error' => PHDB::error() ?: 'Update failed.'];
                }
                return ['ok' => true, 'affected' => PHDB::affected(), 'message' => 'Updated `' . $table . '`!'];

            case 'phdb_row_delete':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $pkCol = self::safeIdent((string) ($input['pk_col'] ?? 'id'));
                $rawIds = $input['ids'] ?? '[]';
                $ids = is_array($rawIds) ? $rawIds : json_decode((string) $rawIds, true);
                if ($table === '' || $pkCol === '' || !is_array($ids) || $ids === []) {
                    return ['ok' => false, 'error' => 'Select at least one row to delete.'];
                }
                $ok = PHDB::table($table)->whereIn($pkCol, array_values($ids))->delete();
                if (!$ok) {
                    return ['ok' => false, 'error' => PHDB::error() ?: 'Delete failed.'];
                }
                return ['ok' => true, 'affected' => count($ids), 'message' => 'Deleted ' . count($ids) . ' row(s).'];

            case 'phdb_sql_run':
                if (!self::isConfigured()) {
                    return ['ok' => false, 'error' => 'Connect a database first.'];
                }
                $sql = trim((string) ($input['sql'] ?? ''));
                if ($sql === '') {
                    return ['ok' => false, 'error' => 'SQL query cannot be empty.'];
                }
                $paramsRaw = trim((string) ($input['params'] ?? ''));
                $params = [];
                if ($paramsRaw !== '') {
                    $decodedP = json_decode($paramsRaw, true);
                    if (!is_array($decodedP)) {
                        return ['ok' => false, 'error' => 'Bound parameters must be valid JSON array, e.g. ["admin", 1]'];
                    }
                    $params = array_values($decodedP);
                }
                $confirmed = !empty($input['confirm']);
                if (!$confirmed && preg_match('/\b(DROP\s+DATABASE|TRUNCATE\s+TABLE)\b/i', $sql)) {
                    return ['ok' => false, 'needs_confirm' => true, 'error' => 'Destructive SQL (`DROP DATABASE` / `TRUNCATE TABLE`) requires confirmation.'];
                }
                // Hang protection: cap unbounded bare SELECT queries cleanly
                $applySafeLimit = static function (string $s): string {
                    if (preg_match('/^\s*SELECT\b/i', $s) && !preg_match('/\bLIMIT\s+(?:\d+|\?)/i', $s)) {
                        return rtrim($s, "; \t\n\r") . ' LIMIT 500';
                    }
                    return $s;
                };
                $t0 = microtime(true);
                if ($params !== []) {
                    $res = PHDB::query($applySafeLimit($sql), $params);
                    $ms = round((microtime(true) - $t0) * 1000, 2);
                    if ($res === false) {
                        return ['ok' => false, 'error' => PHDB::error() ?: 'SQL execution error.', 'ms' => $ms];
                    }
                    return [
                        'ok' => true,
                        'is_select' => is_array($res),
                        'rows' => is_array($res) ? array_slice($res, 0, 500) : [],
                        'total_rows' => is_array($res) ? count($res) : 0,
                        'affected' => PHDB::affected(),
                        'insert_id' => PHDB::id(),
                        'statements' => 1,
                        'ms' => $ms,
                        'query_log' => PHDB::getQueryLog(),
                    ];
                }
                $stmts = self::splitSqlStatements($sql);
                if ($stmts === []) {
                    return ['ok' => false, 'error' => 'No valid SQL statement found.'];
                }
                $lastRows = [];
                $lastIsSelect = false;
                $totalAffected = 0;
                $ran = 0;
                foreach ($stmts as $st) {
                    $res = PHDB::query($applySafeLimit($st));
                    if ($res === false) {
                        return ['ok' => false, 'error' => 'Statement #' . ($ran + 1) . ' failed: ' . (PHDB::error() ?: 'Query error'), 'ms' => round((microtime(true) - $t0) * 1000, 2)];
                    }
                    $ran++;
                    if (is_array($res)) {
                        $lastIsSelect = true;
                        $lastRows = $res;
                    } else {
                        $lastIsSelect = false;
                        $totalAffected += (int) PHDB::affected();
                    }
                }
                return [
                    'ok' => true,
                    'is_select' => $lastIsSelect,
                    'rows' => $lastIsSelect ? array_slice($lastRows, 0, 500) : [],
                    'total_rows' => $lastIsSelect ? count($lastRows) : 0,
                    'affected' => $totalAffected,
                    'insert_id' => PHDB::id(),
                    'statements' => $ran,
                    'ms' => round((microtime(true) - $t0) * 1000, 2),
                    'query_log' => PHDB::getQueryLog(),
                ];

            case 'phdb_create_table':
                if (!self::isConfigured()) {
                    return ['ok' => false, 'error' => 'Connect a database first.'];
                }
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $colsRaw = is_array($input['columns'] ?? null) ? $input['columns'] : json_decode((string) ($input['columns'] ?? '[]'), true);
                if ($table === '' || !is_array($colsRaw) || $colsRaw === []) {
                    return ['ok' => false, 'error' => 'Valid table name and at least one column required.'];
                }
                $schema = ['id' => 'id'];
                foreach ($colsRaw as $col) {
                    if (!is_array($col)) {
                        continue;
                    }
                    $cName = self::safeIdent((string) ($col['name'] ?? ''));
                    if ($cName === '' || $cName === 'id') {
                        continue;
                    }
                    $cType = preg_replace('/[^a-zA-Z0-9_(),\s|.\'-]/', '', trim((string) ($col['type'] ?? 'text255')));
                    $schema[$cName] = $cType !== '' ? $cType : 'text255';
                }
                if (!empty($input['with_timestamps']) && empty($schema['created_at'])) {
                    $schema['created_at'] = 'now';
                    $schema['updated_at'] = 'timestamp null';
                }
                $mode = (string) ($input['sync_mode'] ?? 'safe');
                $ok = $mode === 'strict'
                    ? (bool) PHDB::createTable($table, $schema, true)
                    : !empty(PHDB::syncSafe($table, $schema, false)['ok']);
                if (!$ok) {
                    return ['ok' => false, 'error' => PHDB::error() ?: 'Failed to create/sync table.'];
                }
                if (!empty($input['seed_sample']) && PHDB::count($table) === 0) {
                    $sample = [];
                    foreach ($schema as $k => $t) {
                        if ($k === 'id' || str_contains((string) $t, 'now') || str_contains((string) $t, 'timestamp')) {
                            continue;
                        }
                        if (str_contains((string) $t, 'int') || str_contains((string) $t, 'decimal')) {
                            $sample[$k] = 10;
                        } elseif (str_contains((string) $t, 'email')) {
                            $sample[$k] = 'demo@mystack.local';
                        } elseif (str_contains((string) $t, 'bool')) {
                            $sample[$k] = 1;
                        } else {
                            $sample[$k] = 'Sample ' . ucfirst(str_replace('_', ' ', $k));
                        }
                    }
                    if ($sample !== []) {
                        PHDB::insert($table, $sample);
                    }
                }
                return ['ok' => true, 'table' => $table, 'message' => 'Table `' . $table . '` created / synchronized!', 'tables' => self::listObjects($drv)];

            case 'phdb_view_save':
                $view = self::safeIdent((string) ($input['view'] ?? ''));
                $selectSql = trim((string) ($input['select_sql'] ?? ''));
                $selectSql = rtrim($selectSql, "; \t\n\r");
                if ($view === '' || !preg_match('/^(SELECT|WITH)\b/i', $selectSql)) {
                    return ['ok' => false, 'error' => 'Provide a valid view name and SELECT query (`SELECT ...`).'];
                }
                if ($drv === 'sqlite') {
                    PHDB::query('DROP VIEW IF EXISTS ' . PHDB::quoteName($view));
                    $ok = (bool) PHDB::query('CREATE VIEW ' . PHDB::quoteName($view) . ' AS ' . $selectSql);
                } else {
                    $ok = (bool) PHDB::query('CREATE OR REPLACE VIEW ' . PHDB::quoteName($view) . ' AS ' . $selectSql);
                }
                return $ok
                    ? ['ok' => true, 'view' => $view, 'message' => 'View `' . $view . '` saved!', 'tables' => self::listObjects($drv)]
                    : ['ok' => false, 'error' => PHDB::error() ?: 'Failed to create SQL view.'];

            case 'phdb_view_drop':
                $view = self::safeIdent((string) ($input['view'] ?? ''));
                if ($view === '' || empty($input['confirm'])) {
                    return ['ok' => false, 'error' => 'Valid view name & confirmation required.'];
                }
                $ok = (bool) PHDB::query('DROP VIEW IF EXISTS ' . PHDB::quoteName($view));
                return $ok
                    ? ['ok' => true, 'message' => 'View `' . $view . '` dropped.', 'tables' => self::listObjects($drv)]
                    : ['ok' => false, 'error' => PHDB::error() ?: 'Failed to drop view.'];

            case 'phdb_fk_op':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $op = strtolower(trim((string) ($input['op'] ?? 'create')));
                $col = self::safeIdent((string) ($input['column'] ?? ''));
                if ($table === '') {
                    return ['ok' => false, 'error' => 'Invalid table name.'];
                }
                if ($drv === 'sqlite') {
                    if ($op === 'drop') {
                        return $col !== '' ? self::applySqliteForeignKeyChange($table, null, $col) : ['ok' => false, 'error' => 'Column name required to drop SQLite FK.'];
                    }
                    $refTable = self::safeIdent((string) ($input['ref_table'] ?? ''));
                    $refCol = self::safeIdent((string) ($input['ref_column'] ?? 'id'));
                    if ($col === '' || $refTable === '' || $refCol === '') {
                        return ['ok' => false, 'error' => 'Column, referenced table, and referenced column are required.'];
                    }
                    return self::applySqliteForeignKeyChange($table, [
                        'column' => $col,
                        'ref_table' => $refTable,
                        'ref_column' => $refCol,
                        'on_delete' => (string) ($input['on_delete'] ?? 'CASCADE'),
                        'on_update' => (string) ($input['on_update'] ?? 'CASCADE'),
                    ], null);
                }
                if ($op === 'drop') {
                    $cName = self::safeIdent((string) ($input['name'] ?? ''));
                    if ($cName === '') {
                        return ['ok' => false, 'error' => 'Constraint name required.'];
                    }
                    $sql = $drv === 'pgsql'
                        ? 'ALTER TABLE ' . PHDB::quoteName($table) . ' DROP CONSTRAINT ' . PHDB::quoteName($cName)
                        : 'ALTER TABLE ' . PHDB::quoteName($table) . ' DROP FOREIGN KEY ' . PHDB::quoteName($cName);
                    $ok = (bool) PHDB::query($sql);
                    return $ok ? ['ok' => true, 'message' => 'Foreign key dropped.', 'info' => self::tableInfoPayload($table)] : ['ok' => false, 'error' => PHDB::error() ?: 'Drop FK failed.'];
                }
                $refTable = self::safeIdent((string) ($input['ref_table'] ?? ''));
                $refCol = self::safeIdent((string) ($input['ref_column'] ?? 'id'));
                if ($col === '' || $refTable === '' || $refCol === '') {
                    return ['ok' => false, 'error' => 'Column, referenced table, and referenced column are required.'];
                }
                $onDel = in_array(strtoupper((string) ($input['on_delete'] ?? 'CASCADE')), ['CASCADE', 'RESTRICT', 'SET NULL', 'NO ACTION'], true) ? strtoupper((string) ($input['on_delete'] ?? 'CASCADE')) : 'CASCADE';
                $onUpd = in_array(strtoupper((string) ($input['on_update'] ?? 'CASCADE')), ['CASCADE', 'RESTRICT', 'NO ACTION'], true) ? strtoupper((string) ($input['on_update'] ?? 'CASCADE')) : 'CASCADE';
                $fkName = self::safeIdent('fk_' . $table . '_' . $col);
                $sql = 'ALTER TABLE ' . PHDB::quoteName($table) . ' ADD CONSTRAINT ' . PHDB::quoteName($fkName)
                    . ' FOREIGN KEY (' . PHDB::quoteName($col) . ') REFERENCES ' . PHDB::quoteName($refTable) . '(' . PHDB::quoteName($refCol) . ')'
                    . ' ON DELETE ' . $onDel . ' ON UPDATE ' . $onUpd;
                $ok = (bool) PHDB::query($sql);
                return $ok ? ['ok' => true, 'message' => 'Foreign key added!', 'info' => self::tableInfoPayload($table)] : ['ok' => false, 'error' => PHDB::error() ?: 'Add FK failed (verify existing column values match parent table).'];

            case 'phdb_dup_scan':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $rawCols = is_array($input['columns'] ?? null) ? $input['columns'] : json_decode((string) ($input['columns'] ?? '[]'), true);
                if ($table === '' || !is_array($rawCols) || $rawCols === []) {
                    return ['ok' => false, 'error' => 'Select 1 or more match columns to scan duplicates.'];
                }
                $matchCols = [];
                foreach ($rawCols as $c) {
                    $sc = self::safeIdent((string) $c);
                    if ($sc !== '') {
                        $matchCols[] = $sc;
                    }
                }
                if ($matchCols === []) {
                    return ['ok' => false, 'error' => 'No valid columns chosen.'];
                }
                $pk = PHDB::primaryKey($table);
                $quotedList = implode(', ', array_map(static fn($c) => PHDB::quoteName($c), $matchCols));
                $grpSql = "SELECT {$quotedList}, COUNT(*) AS _dup_cnt FROM " . PHDB::quoteName($table) . " GROUP BY {$quotedList} HAVING COUNT(*) > 1 ORDER BY _dup_cnt DESC LIMIT 100";
                $groups = PHDB::query($grpSql);
                if (!is_array($groups)) {
                    return ['ok' => false, 'error' => PHDB::error() ?: 'Duplicate scan failed.'];
                }
                $results = [];
                foreach ($groups as $g) {
                    $q = PHDB::table($table);
                    $keyMap = [];
                    foreach ($matchCols as $mc) {
                        $val = $g[$mc] ?? null;
                        $keyMap[$mc] = $val;
                        $val === null ? $q->whereNull($mc, false) : $q->where($mc, '=', $val);
                    }
                    $q->orderBy($pk, 'ASC')->limit(12);
                    $sampleRows = $q->get();
                    $results[] = [
                        'keys' => $keyMap,
                        'count' => (int) ($g['_dup_cnt'] ?? count($sampleRows)),
                        'ids' => array_values(array_map(static fn($r) => $r[$pk] ?? null, $sampleRows)),
                        'rows' => $sampleRows,
                    ];
                }
                return ['ok' => true, 'table' => $table, 'primary_key' => $pk, 'match_columns' => $matchCols, 'groups' => $results];

            case 'phdb_dup_merge':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $rawCols = is_array($input['columns'] ?? null) ? $input['columns'] : json_decode((string) ($input['columns'] ?? '[]'), true);
                $strategy = (string) ($input['strategy'] ?? 'keep_oldest');
                $coalesce = !empty($input['coalesce_fields']);
                $backup = !empty($input['create_backup']);
                if ($table === '' || !is_array($rawCols) || $rawCols === []) {
                    return ['ok' => false, 'error' => 'Select table and match columns to merge.'];
                }
                $matchCols = array_values(array_filter(array_map(static fn($c) => self::safeIdent((string) $c), $rawCols)));
                $pk = PHDB::primaryKey($table);
                $allCols = array_values(array_filter(array_column(self::detailedColumns($table, $drv), 'Field')));
                $quotedList = implode(', ', array_map(static fn($c) => PHDB::quoteName($c), $matchCols));
                $groups = PHDB::query("SELECT {$quotedList}, COUNT(*) AS _cnt FROM " . PHDB::quoteName($table) . " GROUP BY {$quotedList} HAVING COUNT(*) > 1 LIMIT 500");
                if (!is_array($groups) || $groups === []) {
                    return ['ok' => true, 'merged_groups' => 0, 'deleted_rows' => 0, 'message' => 'No duplicates remain to merge.'];
                }
                $backupName = '';
                if ($backup) {
                    $backupName = $table . '_dup_backup_' . date('Ymd_His');
                    $bSql = $drv === 'mysqli'
                        ? 'CREATE TABLE ' . PHDB::quoteName($backupName) . ' LIKE ' . PHDB::quoteName($table) . '; INSERT INTO ' . PHDB::quoteName($backupName) . ' SELECT * FROM ' . PHDB::quoteName($table)
                        : 'CREATE TABLE ' . PHDB::quoteName($backupName) . ' AS SELECT * FROM ' . PHDB::quoteName($table);
                    foreach (self::splitSqlStatements($bSql) as $bs) {
                        PHDB::query($bs);
                    }
                }
                $mergedGroups = 0;
                $deletedRows = 0;
                $ok = PHDB::transaction(static function () use ($table, $pk, $matchCols, $allCols, $groups, $strategy, $coalesce, &$mergedGroups, &$deletedRows): bool {
                    foreach ($groups as $g) {
                        $q = PHDB::table($table);
                        foreach ($matchCols as $mc) {
                            $val = $g[$mc] ?? null;
                            $val === null ? $q->whereNull($mc, false) : $q->where($mc, '=', $val);
                        }
                        $q->orderBy($pk, $strategy === 'keep_newest' ? 'DESC' : 'ASC');
                        $rows = $q->get();
                        if (count($rows) < 2) {
                            continue;
                        }
                        $survivor = $rows[0];
                        $dropIds = [];
                        $patch = [];
                        foreach (array_slice($rows, 1) as $dup) {
                            if (isset($dup[$pk])) {
                                $dropIds[] = $dup[$pk];
                            }
                            if ($coalesce) {
                                foreach ($allCols as $c) {
                                    if ($c === $pk) continue;
                                    $cur = $patch[$c] ?? $survivor[$c] ?? null;
                                    if (($cur === null || $cur === '') && isset($dup[$c]) && $dup[$c] !== null && $dup[$c] !== '') {
                                        $patch[$c] = $dup[$c];
                                    }
                                }
                            }
                        }
                        if ($patch !== [] && isset($survivor[$pk])) {
                            PHDB::update($table, $patch, [$pk => $survivor[$pk]]);
                        }
                        if ($dropIds !== []) {
                            PHDB::table($table)->whereIn($pk, $dropIds)->delete();
                            $deletedRows += count($dropIds);
                            $mergedGroups++;
                        }
                    }
                    return true;
                });
                return $ok
                    ? ['ok' => true, 'merged_groups' => $mergedGroups, 'deleted_rows' => $deletedRows, 'backup' => $backupName, 'message' => "Merged {$mergedGroups} duplicate group(s), removed {$deletedRows} duplicate row(s)" . ($backupName ? " (backup: {$backupName})" : '') . '!']
                    : ['ok' => false, 'error' => PHDB::error() ?: 'Merge failed (rolled back).'];

            case 'phdb_alter_col':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $op = strtolower(trim((string) ($input['op'] ?? 'add')));
                $col = self::safeIdent((string) ($input['column'] ?? ''));
                if ($table === '' || $col === '') {
                    return ['ok' => false, 'error' => 'Invalid table or column name.'];
                }
                if ($op === 'drop') {
                    if (empty($input['confirm'])) {
                        return ['ok' => false, 'error' => 'Confirm column drop before deleting `' . $col . '`.'];
                    }
                    $ok = (bool) PHDB::query('ALTER TABLE ' . PHDB::quoteName($table) . ' DROP COLUMN ' . PHDB::quoteName($col));
                    return $ok ? ['ok' => true, 'message' => 'Dropped column `' . $col . '`.', 'info' => self::tableInfoPayload($table)] : ['ok' => false, 'error' => PHDB::error() ?: 'Drop column failed.'];
                }
                $rawType = preg_replace('/[^a-zA-Z0-9_(),\s|.\'-]/', '', trim((string) ($input['type'] ?? 'varchar(160) null')));
                if ($rawType === '') {
                    $rawType = 'varchar(160) null';
                }
                $m = new \ReflectionMethod(PHDB::class, 'parseSchema');
                $m->setAccessible(true);
                $sqlDef = (string) $m->invoke(null, $rawType);
                if ($drv === 'sqlite') {
                    $sd = new PHDB_SqliteDriver();
                    $sqlDef = $sd->normalizeColumn($sqlDef);
                } elseif ($drv === 'pgsql') {
                    $pd = new PHDB_PgsqlDriver();
                    $sqlDef = $pd->normalizeColumn($sqlDef);
                }
                $ok = (bool) PHDB::query('ALTER TABLE ' . PHDB::quoteName($table) . ' ADD COLUMN ' . PHDB::quoteName($col) . ' ' . $sqlDef);
                return $ok ? ['ok' => true, 'message' => 'Added column `' . $col . '`.', 'info' => self::tableInfoPayload($table)] : ['ok' => false, 'error' => PHDB::error() ?: 'Add column failed.'];

            case 'phdb_index_op':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $op = strtolower(trim((string) ($input['op'] ?? 'create')));
                if ($table === '') {
                    return ['ok' => false, 'error' => 'Invalid table name.'];
                }
                if ($op === 'drop') {
                    $idxName = self::safeIdent((string) ($input['name'] ?? ''));
                    $ok = $idxName !== '' && PHDB::dropIndex($table, $idxName);
                    return $ok ? ['ok' => true, 'message' => 'Index `' . $idxName . '` dropped.', 'info' => self::tableInfoPayload($table)] : ['ok' => false, 'error' => PHDB::error() ?: 'Drop index failed.'];
                }
                $cols = array_values(array_filter(array_map('trim', explode(',', (string) ($input['columns'] ?? '')))));
                $idxName = trim((string) ($input['name'] ?? ''));
                $unique = !empty($input['unique']);
                $ok = $cols !== [] && PHDB::createIndex($table, $cols, $idxName !== '' ? $idxName : null, $unique);
                return $ok ? ['ok' => true, 'message' => 'Index created on `' . $table . '`.', 'info' => self::tableInfoPayload($table)] : ['ok' => false, 'error' => PHDB::error() ?: 'Create index failed.'];

            case 'phdb_table_op':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $op = strtolower(trim((string) ($input['op'] ?? '')));
                if ($table === '') {
                    return ['ok' => false, 'error' => 'Invalid table name.'];
                }
                if ($op === 'clean_duplicates') {
                    $res = PHDB::clean($table, ['duplicate_all' => true, 'backup' => true]);
                    return ['ok' => (bool) $res, 'message' => is_array($res) ? 'Cleaned duplicates (backup saved): ' . json_encode($res) : 'Cleanup complete.', 'tables' => self::listObjects($drv)];
                }
                if ($op === 'clean_empty') {
                    $res = PHDB::clean($table, ['auto' => true, 'backup' => true]);
                    return ['ok' => (bool) $res, 'message' => 'Auto-cleaned empty/broken records (backup saved).', 'tables' => self::listObjects($drv)];
                }
                if ($op === 'truncate') {
                    if (empty($input['confirm'])) {
                        return ['ok' => false, 'error' => 'Confirmation required to truncate table.'];
                    }
                    $ok = (bool) PHDB::truncateTable($table);
                    return ['ok' => $ok, 'message' => $ok ? 'Table `' . $table . '` truncated.' : (PHDB::error() ?: 'Truncate failed.'), 'tables' => self::listObjects($drv)];
                }
                if ($op === 'drop') {
                    if (empty($input['confirm'])) {
                        return ['ok' => false, 'error' => 'Confirmation required to drop table.'];
                    }
                    $ok = (bool) PHDB::dropTable($table);
                    return ['ok' => $ok, 'message' => $ok ? 'Table `' . $table . '` dropped.' : (PHDB::error() ?: 'Drop failed.'), 'tables' => self::listObjects($drv)];
                }
                return ['ok' => false, 'error' => 'Unknown table maintenance operation.'];

            case 'phdb_export':
                $table = self::safeIdent((string) ($input['table'] ?? ''));
                $fmt = strtolower(trim((string) ($input['format'] ?? 'json')));
                if ($table === '') {
                    return ['ok' => false, 'error' => 'Select a table to export.'];
                }
                $rows = [];
                $capped = false;
                foreach (PHDB::fast($table) as $r) {
                    $rows[] = $r;
                    if (count($rows) >= 5000) {
                        $capped = true;
                        break;
                    }
                }
                if ($fmt === 'csv') {
                    $cols = $rows !== [] ? array_keys($rows[0]) : PHDB::columns($table);
                    $fp = fopen('php://temp', 'r+');
                    if ($cols !== []) {
                        fputcsv($fp, $cols);
                    }
                    foreach ($rows as $r) {
                        fputcsv($fp, array_map(static fn($v) => is_array($v) ? json_encode($v) : $v, $r));
                    }
                    rewind($fp);
                    $content = (string) stream_get_contents($fp);
                    fclose($fp);
                    return ['ok' => true, 'filename' => $table . '.csv', 'mime' => 'text/csv', 'capped' => $capped, 'content' => $content];
                }
                if ($fmt === 'sql') {
                    $lines = ["-- MyStack PHDB SQL Export: `{$table}` (" . count($rows) . " rows" . ($capped ? ', capped at 5000' : '') . ")", "-- Generated: " . gmdate('c'), ''];
                    foreach ($rows as $r) {
                        $cols = implode(', ', array_map(static fn($k) => '`' . str_replace('`', '', (string) $k) . '`', array_keys($r)));
                        $vals = implode(', ', array_map(static function ($v): string {
                            if ($v === null) return 'NULL';
                            if (is_int($v) || is_float($v)) return (string) $v;
                            return "'" . str_replace(["\\", "'", "\r", "\n"], ["\\\\", "''", "\\r", "\\n"], (string) $v) . "'";
                        }, array_values($r)));
                        $lines[] = "INSERT INTO `{$table}` ({$cols}) VALUES ({$vals});";
                    }
                    return ['ok' => true, 'filename' => $table . '.sql', 'mime' => 'text/sql', 'capped' => $capped, 'content' => implode("\n", $lines)];
                }
                return [
                    'ok' => true,
                    'filename' => $table . '.json',
                    'mime' => 'application/json',
                    'capped' => $capped,
                    'content' => json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '[]',
                ];

            case 'phdb_import':
                if (!self::isConfigured()) {
                    return ['ok' => false, 'error' => 'Connect a database first.'];
                }
                $fmt = strtolower(trim((string) ($input['format'] ?? 'json')));
                $payload = trim((string) ($input['content'] ?? ''));
                if ($payload === '') {
                    return ['ok' => false, 'error' => 'Paste or select SQL/JSON data to import.'];
                }
                if ($fmt === 'json') {
                    $table = self::safeIdent((string) ($input['table'] ?? ''));
                    $rows = json_decode($payload, true);
                    if ($table === '' || !is_array($rows) || $rows === []) {
                        return ['ok' => false, 'error' => 'Select target table and provide a valid JSON array of row objects.'];
                    }
                    $ok = PHDB::batchInsert($table, array_values($rows), !empty($input['overwrite']));
                    return ['ok' => (bool) $ok, 'message' => $ok ? 'Imported ' . count($rows) . ' JSON row(s) into `' . $table . '`.' : (PHDB::error() ?: 'JSON batch insert failed.'), 'tables' => self::listObjects($drv)];
                }
                $stmts = self::splitSqlStatements($payload);
                if ($stmts === []) {
                    return ['ok' => false, 'error' => 'No SQL statements found in import payload.'];
                }
                $done = 0;
                $ok = PHDB::transaction(static function () use ($stmts, &$done): bool {
                    foreach ($stmts as $st) {
                        if (PHDB::query($st) === false) {
                            return false;
                        }
                        $done++;
                    }
                    return true;
                });
                return ['ok' => (bool) $ok, 'message' => $ok ? "Executed {$done} SQL statement(s) successfully!" : (PHDB::error() ?: 'SQL import rolled back on error.'), 'tables' => self::listObjects($drv)];

            case 'phdb_relations_erd':
                if (!self::isConfigured()) {
                    return ['ok' => true, 'tables' => [], 'migrations' => []];
                }
                $objs = self::listObjects($drv);
                $erd = [];
                foreach ($objs as $t) {
                    $tName = $t['name'];
                    $erd[] = [
                        'name' => $tName,
                        'type' => $t['type'],
                        'rows' => $t['rows'],
                        'columns' => self::detailedColumns($tName, $drv),
                        'foreign_keys' => $t['type'] === 'view' ? [] : self::foreignKeys($tName, $drv),
                    ];
                }
                $migs = [];
                foreach ($objs as $t) {
                    if ($t['name'] === '_phdb_migrations') {
                        $migs = PHDB::appliedMigrations();
                        break;
                    }
                }
                return ['ok' => true, 'tables' => $erd, 'migrations' => $migs];

            case 'phdb_query_log':
                if (!empty($input['flush'])) {
                    PHDB::flushQueryLog();
                }
                return ['ok' => true, 'query_log' => PHDB::getQueryLog()];

            default:
                return ['ok' => false, 'error' => 'Unknown PHDB Data Studio action: ' . $action];
        }
    }

    public static function markup(string $dataUrl = ''): string
    {
        $ep = htmlspecialchars($dataUrl, ENT_QUOTES, 'UTF-8');
        return <<<HTML
<div id="phdb-studio" data-endpoint="{$ep}">
  <aside class="phdb-side" id="phdb-side">
    <div class="phdb-conn-box">
      <div class="phdb-conn-head">
        <span class="phdb-logo">PHDB // DATA STUDIO</span>
        <span id="phdb-conn-pill" class="phdb-pill warn">Checking...</span>
      </div>
      <div class="phdb-conn-meta" id="phdb-conn-meta">Detecting driver &amp; schema...</div>
      <div class="phdb-conn-actions">
        <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.quickSqlite()">&#9889; 1-Click SQLite</button>
        <button type="button" class="phdb-btn" onclick="PHDBStudio.toggleConnForm()">&#9881; Connect</button>
        <button type="button" class="phdb-btn phdb-btn-sq" onclick="PHDBStudio.refreshAll()" title="Reload Schema">&#8635;</button>
      </div>
      <div id="phdb-conn-form" class="phdb-conn-form" style="display:none">
        <label>Driver
          <select id="phdb-cfg-drv" onchange="PHDBStudio.onDrvChange()">
            <option value="sqlite">SQLite (File)</option>
            <option value="mysqli">MySQL / MariaDB (mysqli)</option>
            <option value="pgsql">PostgreSQL (pgsql)</option>
          </select>
        </label>
        <div id="phdb-cfg-net" style="display:none">
          <div class="phdb-row-2">
            <label>Host <input type="text" id="phdb-cfg-host" value="localhost"></label>
            <label>Port <input type="number" id="phdb-cfg-port" value="3306"></label>
          </div>
          <div class="phdb-row-2">
            <label>User <input type="text" id="phdb-cfg-user" value="root"></label>
            <label>Pass <input type="password" id="phdb-cfg-pass" placeholder="(unchanged)"></label>
          </div>
        </div>
        <label>Database Name / SQLite Path
          <input type="text" id="phdb-cfg-db" value=".mystack/app.sqlite" placeholder=".mystack/app.sqlite">
        </label>
        <button type="button" class="phdb-btn phdb-btn-primary phdb-full" onclick="PHDBStudio.saveConnection()">Test &amp; Save Connection</button>
      </div>
    </div>

    <div class="phdb-tree-bar">
      <input type="search" id="phdb-tbl-search" placeholder="Filter tables / views..." oninput="PHDBStudio.renderTableTree()" autocomplete="off">
      <button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.openNewTableModal()">+ Table</button>
      <button type="button" class="phdb-btn" onclick="PHDBStudio.openViewModal('')" title="Create SQL View">+ View</button>
    </div>
    <div id="phdb-tbl-tree" class="phdb-scroll phdb-tbl-tree"></div>
  </aside>

  <section class="phdb-main">
    <header class="phdb-main-hdr">
      <div class="phdb-hdr-left">
        <button type="button" class="phdb-btn phdb-mob-toggle" onclick="PHDBStudio.toggleSidebar()">&#9776; Tables</button>
        <span class="phdb-tbl-badge" id="phdb-active-tbl-lbl">No Object</span>
        <span class="phdb-stat-pill" id="phdb-stat-rows">0 rows</span>
        <span class="phdb-stat-pill" id="phdb-stat-cols">0 cols</span>
        <span class="phdb-stat-pill" id="phdb-stat-idx">0 idx</span>
      </div>
      <div class="phdb-main-tabs">
        <button type="button" class="phdb-mtab active" data-dtab="browse" onclick="PHDBStudio.switchTab('browse',this)">Browse / Grid</button>
        <button type="button" class="phdb-mtab" data-dtab="structure" onclick="PHDBStudio.switchTab('structure',this)">Structure &amp; FK</button>
        <button type="button" class="phdb-mtab" data-dtab="sql" onclick="PHDBStudio.switchTab('sql',this)">SQL Console</button>
        <button type="button" class="phdb-mtab" data-dtab="erd" onclick="PHDBStudio.switchTab('erd',this)">Relations &amp; Views</button>
        <button type="button" class="phdb-mtab" data-dtab="ops" onclick="PHDBStudio.switchTab('ops',this)">Duplicates, Merge &amp; Ops</button>
      </div>
      <div class="phdb-hdr-right">
        <button type="button" class="phdb-btn" id="phdb-edit-view-btn" style="display:none" onclick="PHDBStudio.openViewModal(PHDBStudio._active())">Edit View</button>
        <button type="button" class="phdb-btn phdb-btn-primary" id="phdb-ins-btn" onclick="PHDBStudio.openRowModal(null)">+ Insert Row</button>
      </div>
    </header>

    <div id="phdb-banner" class="phdb-banner">Ready — Select a table or view on the left panel.</div>

    <!-- Tab 1: Browse / Grid with Multi-Filter, Multi-Sort & Large-Table Hang Protection -->
    <div id="phdb-dtab-browse" class="phdb-dtab active">
      <div class="phdb-grid-toolbar">
        <select id="phdb-search-mode" style="width:128px" title="Search Type">
          <option value="contains">Search: Contains</option>
          <option value="exact">Search: Exact (=)</option>
          <option value="starts">Search: Starts</option>
          <option value="ends">Search: Ends</option>
          <option value="pk">Search: By ID</option>
        </select>
        <input type="search" id="phdb-grid-search" placeholder="Search value..." onkeydown="if(event.key==='Enter')PHDBStudio.loadRows(1)" style="width:170px">
        <button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.addFilterRule()">+ Filter Rule</button>
        <button type="button" class="phdb-btn" onclick="PHDBStudio.addSortRule()">+ Multi-Sort</button>
        <button type="button" class="phdb-btn" onclick="PHDBStudio.toggleColPicker()">Columns</button>
        <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.loadRows(1)">Apply</button>
        <button type="button" class="phdb-btn" onclick="PHDBStudio.clearFilter()">Reset</button>
        <select id="phdb-per-page" onchange="PHDBStudio.loadRows(1)" style="width:92px;margin-left:auto">
          <option value="25">25 rows</option>
          <option value="50" selected>50 rows</option>
          <option value="100">100 rows</option>
          <option value="250">250 rows</option>
          <option value="500">500 rows</option>
        </select>
        <button type="button" class="phdb-btn phdb-btn-danger" id="phdb-del-sel-btn" onclick="PHDBStudio.deleteSelectedRows()">Delete Sel</button>
      </div>
      <div id="phdb-filter-rules" class="phdb-rules-bar" style="display:none"></div>
      <div id="phdb-sort-rules" class="phdb-rules-bar" style="display:none"></div>
      <div id="phdb-col-picker" class="phdb-rules-bar" style="display:none"></div>
      <div class="phdb-sql-strip"><code id="phdb-last-sql">SELECT * FROM ...</code><span id="phdb-last-ms"></span></div>
      <div id="phdb-grid-wrap" class="phdb-scroll phdb-grid-wrap">
        <div class="phdb-empty">Select a table from the left panel to browse &amp; inline-edit data.</div>
      </div>
      <div class="phdb-pager">
        <button type="button" class="phdb-btn" onclick="PHDBStudio.prevPage()">&laquo; Prev</button>
        <span id="phdb-page-lbl">Page 1 of 1 (0 rows)</span>
        <button type="button" class="phdb-btn" onclick="PHDBStudio.nextPage()">Next &raquo;</button>
        <button type="button" class="phdb-btn" onclick="PHDBStudio.loadRows(1, true)" title="Compute exact filtered COUNT(*)">Exact Count</button>
        <span class="phdb-hint">Dbl-click cell: inline edit · Click header: sort · Shift+Click header: multi-sort</span>
      </div>
    </div>

    <!-- Tab 2: Structure, Indexes & Foreign Key Relations -->
    <div id="phdb-dtab-structure" class="phdb-dtab phdb-scroll">
      <div class="phdb-card">
        <div class="phdb-card-hd">
          <h4>Columns Schema</h4>
          <div class="phdb-inline-form">
            <input type="text" id="phdb-addcol-name" placeholder="new_column_name">
            <input type="text" id="phdb-addcol-type" value="text160" placeholder="varchar(160) null / int10">
            <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.addColumn()">+ Add Column</button>
          </div>
        </div>
        <div id="phdb-struct-cols"></div>
      </div>

      <div class="phdb-card">
        <div class="phdb-card-hd">
          <h4>Foreign Key Constraints (Maintain Relations)</h4>
          <div class="phdb-inline-form">
            <select id="phdb-fk-col" style="width:130px"><option value="">Column...</option></select>
            <select id="phdb-fk-reftbl" style="width:130px" onchange="PHDBStudio.onFkRefTableChange()"><option value="">Ref Table...</option></select>
            <input type="text" id="phdb-fk-refcol" value="id" style="width:80px" placeholder="ref col">
            <select id="phdb-fk-del" style="width:105px"><option value="CASCADE">ON DEL: CASCADE</option><option value="RESTRICT">RESTRICT</option><option value="SET NULL">SET NULL</option><option value="NO ACTION">NO ACTION</option></select>
            <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.createFk()">+ Add FK</button>
          </div>
        </div>
        <div id="phdb-struct-fks"></div>
      </div>

      <div class="phdb-card">
        <div class="phdb-card-hd">
          <h4>Indexes &amp; Keys</h4>
          <div class="phdb-inline-form">
            <input type="text" id="phdb-idx-cols" placeholder="col1, col2">
            <input type="text" id="phdb-idx-name" placeholder="index_name (optional)">
            <label class="phdb-chk"><input type="checkbox" id="phdb-idx-uniq"> Unique</label>
            <button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.createIndex()">+ Create Index</button>
          </div>
        </div>
        <div id="phdb-struct-idx"></div>
      </div>

      <div class="phdb-card">
        <div class="phdb-card-hd">
          <h4>MyStack PHDB PHP Schema Code</h4>
          <button type="button" class="phdb-btn" onclick="PHDBStudio.copyPhpSchema()">Copy PHP</button>
        </div>
        <pre id="phdb-php-schema" class="phdb-pre"></pre>
      </div>
    </div>

    <!-- Tab 3: SQL Console -->
    <div id="phdb-dtab-sql" class="phdb-dtab">
      <div class="phdb-sql-top">
        <div class="phdb-sql-toolbar">
          <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.runSql(false)">&#9654; Run SQL (Ctrl+Enter)</button>
          <button type="button" class="phdb-btn" onclick="PHDBStudio.sqlPreset('select')">SELECT *</button>
          <button type="button" class="phdb-btn" onclick="PHDBStudio.sqlPreset('tables')">List Tables</button>
          <button type="button" class="phdb-btn" onclick="PHDBStudio.sqlPreset('count')">Row Count</button>
          <button type="button" class="phdb-btn" onclick="PHDBStudio.loadQueryLog()">Refresh Log</button>
          <input type="text" id="phdb-sql-params" placeholder='Optional Params JSON e.g. ["admin", 1]' style="flex:1;min-width:180px">
        </div>
        <textarea id="phdb-sql-editor" class="phdb-sql-editor" placeholder="Write SQL (SELECT queries auto-capped to 500 rows unless LIMIT given) — Ctrl+Enter to execute." onkeydown="if((event.ctrlKey||event.metaKey)&&event.key==='Enter'){event.preventDefault();PHDBStudio.runSql(false);}"></textarea>
        <div id="phdb-sql-history" class="phdb-history-row"></div>
      </div>
      <div class="phdb-sql-split">
        <div class="phdb-scroll" id="phdb-sql-result"><div class="phdb-empty">SQL query results appear here.</div></div>
        <div class="phdb-scroll phdb-qlog-pane">
          <div class="phdb-card-hd"><strong>PHDB Query Log</strong><button type="button" class="phdb-btn" onclick="PHDBStudio.flushQueryLog()">Clear</button></div>
          <div id="phdb-qlog-list"></div>
        </div>
      </div>
    </div>

    <!-- Tab 4: Relations ERD, Views & Migrations -->
    <div id="phdb-dtab-erd" class="phdb-dtab phdb-scroll">
      <div class="phdb-card-hd" style="margin-bottom:10px">
        <h4 style="margin:0">Visual Database Schema Map (Tables, Views &amp; Foreign Keys)</h4>
        <div class="phdb-inline-form">
          <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.openViewModal('')">+ Create SQL View</button>
          <button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.loadErd()">Refresh ERD</button>
        </div>
      </div>
      <div id="phdb-erd-grid" class="phdb-erd-grid"></div>
      <div class="phdb-card" style="margin-top:12px">
        <h4>Applied Migrations (`_phdb_migrations`)</h4>
        <div id="phdb-mig-list"></div>
      </div>
    </div>

    <!-- Tab 5: Duplicate Finder + Smart Merge, Import/Export & Ops -->
    <div id="phdb-dtab-ops" class="phdb-dtab phdb-scroll">
      <div class="phdb-card">
        <div class="phdb-card-hd">
          <h4>Duplicate Data Finder &amp; Smart Record Merger</h4>
          <div class="phdb-inline-form">
            <select id="phdb-dup-strat" style="width:155px">
              <option value="keep_oldest">Keep Oldest (Lowest ID)</option>
              <option value="keep_newest">Keep Newest (Highest ID)</option>
            </select>
            <label class="phdb-chk"><input type="checkbox" id="phdb-dup-coalesce" checked> Smart Merge Non-Empty Fields</label>
            <label class="phdb-chk"><input type="checkbox" id="phdb-dup-backup" checked> Create Backup Table</label>
            <button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.scanDuplicates()">Scan Duplicates</button>
            <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.mergeDuplicates()">Merge All Duplicates</button>
          </div>
        </div>
        <div class="phdb-muted">Select match columns below (e.g. email, phone, slug) to find duplicate clusters and merge safely in a transaction:</div>
        <div id="phdb-dup-cols" class="phdb-rules-bar" style="display:flex;border-radius:7px;margin-bottom:8px"></div>
        <div id="phdb-dup-results"><div class="phdb-muted">Pick column(s) above and click Scan Duplicates.</div></div>
      </div>

      <div class="phdb-ops-grid">
        <div class="phdb-card">
          <h4>Export Table / View (`PHDB::fast` Streaming)</h4>
          <div class="phdb-row-2" style="margin-bottom:8px">
            <select id="phdb-exp-fmt">
              <option value="sql">SQL Dump (INSERT statements)</option>
              <option value="json">JSON Array</option>
              <option value="csv">CSV Spreadsheet</option>
            </select>
            <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.exportTable()">Generate Export</button>
          </div>
          <textarea id="phdb-exp-out" class="phdb-sql-editor" style="min-height:130px" readonly placeholder="Generated SQL / JSON / CSV output..."></textarea>
          <div class="phdb-conn-actions" style="margin-top:6px">
            <button type="button" class="phdb-btn" onclick="PHDBStudio.copyExport()">Copy</button>
            <button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.downloadExport()">Download File</button>
          </div>
        </div>

        <div class="phdb-card">
          <h4>Import SQL / JSON Batch</h4>
          <div class="phdb-row-2" style="margin-bottom:8px">
            <select id="phdb-imp-fmt">
              <option value="sql">SQL Script (.sql)</option>
              <option value="json">JSON Rows into Active Table</option>
            </select>
            <input type="file" id="phdb-imp-file" accept=".sql,.json,.txt" onchange="PHDBStudio.readImportFile(this)">
          </div>
          <textarea id="phdb-imp-in" class="phdb-sql-editor" style="min-height:130px" placeholder="Paste SQL statements OR JSON array..."></textarea>
          <button type="button" class="phdb-btn phdb-btn-primary phdb-full" style="margin-top:6px" onclick="PHDBStudio.runImport()">Execute Import</button>
        </div>

        <div class="phdb-card">
          <h4>Maintenance &amp; Cleanup</h4>
          <div class="phdb-ops-btns">
            <button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.tableOp('clean_duplicates',false)">Exact Full-Row Dedupe (+ Backup)</button>
            <button type="button" class="phdb-btn" onclick="PHDBStudio.tableOp('clean_empty',false)">Auto Clean Empty/Invalid (+ Backup)</button>
            <button type="button" class="phdb-btn phdb-btn-danger" onclick="PHDBStudio.tableOp('truncate',true)">Truncate Table</button>
            <button type="button" class="phdb-btn phdb-btn-danger" onclick="PHDBStudio.tableOp('drop',true)">Drop Table</button>
          </div>
        </div>

        <div class="phdb-card">
          <h4>Engine Diagnostics (`PHDB::checker`)</h4>
          <pre id="phdb-diag-pre" class="phdb-pre"></pre>
        </div>
      </div>
    </div>
  </section>

  <!-- Insert / Edit / Clone Row Modal -->
  <div id="phdb-row-modal" class="phdb-modal" style="display:none">
    <div class="phdb-modal-box">
      <div class="phdb-modal-hd"><h3 id="phdb-row-modal-title">Insert Row</h3><button type="button" onclick="PHDBStudio.closeModal('phdb-row-modal')">&times;</button></div>
      <div id="phdb-row-modal-body" class="phdb-modal-body phdb-scroll"></div>
      <div class="phdb-modal-ft">
        <button type="button" class="phdb-btn" onclick="PHDBStudio.closeModal('phdb-row-modal')">Cancel</button>
        <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.saveRowModal()">Save Row</button>
      </div>
    </div>
  </div>

  <!-- Create / Sync Table Modal -->
  <div id="phdb-newtbl-modal" class="phdb-modal" style="display:none">
    <div class="phdb-modal-box">
      <div class="phdb-modal-hd"><h3>Visual Table Designer (`PHDB::createTable`)</h3><button type="button" onclick="PHDBStudio.closeModal('phdb-newtbl-modal')">&times;</button></div>
      <div class="phdb-modal-body phdb-scroll">
        <label>Table Name <input type="text" id="phdb-nt-name" placeholder="e.g. products, invoices, orders"></label>
        <div class="phdb-nt-head"><span>Columns (auto-adds `id` PK)</span><button type="button" class="phdb-btn phdb-btn-accent" onclick="PHDBStudio.addNewTableColRow('','text160')">+ Column</button></div>
        <div id="phdb-nt-cols"></div>
        <div class="phdb-nt-opts">
          <label class="phdb-chk"><input type="checkbox" id="phdb-nt-ts" checked> Include `created_at` &amp; `updated_at`</label>
          <label class="phdb-chk"><input type="checkbox" id="phdb-nt-seed" checked> Insert 1 Starter Sample Row</label>
        </div>
      </div>
      <div class="phdb-modal-ft">
        <button type="button" class="phdb-btn" onclick="PHDBStudio.closeModal('phdb-newtbl-modal')">Cancel</button>
        <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.createTableSubmit()">Create / Sync Table</button>
      </div>
    </div>
  </div>

  <!-- Create / Edit SQL View Modal -->
  <div id="phdb-view-modal" class="phdb-modal" style="display:none">
    <div class="phdb-modal-box">
      <div class="phdb-modal-hd"><h3 id="phdb-view-modal-title">Create / Edit SQL View</h3><button type="button" onclick="PHDBStudio.closeModal('phdb-view-modal')">&times;</button></div>
      <div class="phdb-modal-body phdb-scroll">
        <label>View Name <input type="text" id="phdb-vw-name" placeholder="e.g. v_active_orders"></label>
        <label>SELECT Query Definition <textarea id="phdb-vw-sql" class="phdb-sql-editor" style="min-height:140px" placeholder="SELECT * FROM products WHERE ..."></textarea></label>
      </div>
      <div class="phdb-modal-ft">
        <button type="button" class="phdb-btn phdb-btn-danger" id="phdb-vw-drop-btn" style="display:none;margin-right:auto!important" onclick="PHDBStudio.dropView()">Drop View</button>
        <button type="button" class="phdb-btn" onclick="PHDBStudio.closeModal('phdb-view-modal')">Cancel</button>
        <button type="button" class="phdb-btn phdb-btn-primary" onclick="PHDBStudio.saveView()">Save SQL View</button>
      </div>
    </div>
  </div>
</div>
HTML;
    }

    public static function css(): string
    {
        return <<<'CSS'
body.dt-data-active #phmo-dt-main,#phmo-dt-main:has(#pane-data.active){padding:var(--dt-hdr-h,54px) 0 0 0!important;margin:0!important;width:100%!important;max-width:none!important}
#pane-data{height:calc(100vh - var(--dt-hdr-h,54px));height:calc(100dvh - var(--dt-hdr-h,54px));overflow:hidden}
#pane-data.active{display:flex!important;flex-direction:column!important}
#phdb-studio{display:grid;grid-template-columns:280px minmax(0,1fr);flex:1 1 auto;min-height:0;width:100%;height:100%;background:var(--bg);color:var(--text);font-size:12.5px;position:relative}
#phdb-studio *{box-sizing:border-box}
/* Defend against global DevTools button/input/label styles */
#phdb-studio button{margin:0!important;display:inline-flex!important;flex-direction:row!important;align-items:center!important;justify-content:center!important;gap:5px;width:auto!important;min-width:0!important;font-family:inherit;line-height:1.2!important;transform:none!important;white-space:nowrap!important}
#phdb-studio input:not([type="checkbox"]):not([type="radio"]):not([type="file"]),#phdb-studio select,#phdb-studio button.phdb-btn,#phdb-studio button.phdb-mtab{height:32px!important;min-height:32px!important;padding:0 10px!important;margin:0!important;border:1px solid var(--border)!important;border-radius:6px!important;font-size:12px!important;vertical-align:middle!important}
#phdb-studio input:not([type="checkbox"]):not([type="radio"]):not([type="file"]),#phdb-studio select,#phdb-studio textarea{background:var(--bg)!important;color:var(--text)!important}
#phdb-studio input[type="checkbox"],#phdb-studio input[type="radio"]{width:14px!important;height:14px!important;margin:0!important;padding:0!important;flex:0 0 auto!important;vertical-align:middle!important}
#phdb-studio input[type="file"]{padding:4px!important;height:32px!important;font-size:11px!important}
.phdb-side{display:flex;flex-direction:column;min-height:0;background:var(--panel);border-right:1px solid var(--border);overflow:hidden}
.phdb-conn-box{padding:10px;border-bottom:1px solid var(--border);background:var(--panel2);flex:0 0 auto}
.phdb-conn-head{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:4px}
.phdb-logo{font-family:ui-monospace,monospace;font-weight:800;font-size:11.5px;color:var(--accent);letter-spacing:.04em}
.phdb-pill{display:inline-flex;align-items:center;padding:2px 8px;border-radius:999px;font-size:10px;font-weight:700;border:1px solid var(--border)}
.phdb-pill.ok{color:#10b981;border-color:#10b98166;background:rgba(16,185,129,.12)}
.phdb-pill.warn{color:#f59e0b;border-color:#f59e0b66;background:rgba(245,158,11,.12)}
.phdb-pill.bad{color:#f43f5e;border-color:#f43f5e66;background:rgba(244,63,94,.12)}
.phdb-conn-meta{font-size:11px;color:var(--muted);margin-bottom:8px;overflow-wrap:anywhere;line-height:1.35}
.phdb-conn-actions,.phdb-tree-bar,.phdb-row-2{display:flex;gap:6px;align-items:center}
.phdb-conn-actions > .phdb-btn-primary{flex:1!important}
.phdb-btn-sq{width:32px!important;padding:0!important;flex:0 0 32px!important}
.phdb-row-2 > label,.phdb-row-2 > select,.phdb-row-2 > input{flex:1;min-width:0}
.phdb-conn-form{margin-top:8px;padding-top:8px;border-top:1px solid var(--border);display:flex;flex-direction:column;gap:6px}
.phdb-conn-form label,.phdb-modal-body label{display:block;font-size:11px;color:var(--muted);margin:0}
.phdb-conn-form input,.phdb-conn-form select,.phdb-modal-body input:not([type="checkbox"]),.phdb-modal-body select,.phdb-modal-body textarea{width:100%!important;margin-top:3px!important}
.phdb-tree-bar{padding:8px;border-bottom:1px solid var(--border);flex:0 0 auto;background:var(--panel)}
#phdb-studio .phdb-tree-bar input{flex:1!important;min-width:0!important}
.phdb-scroll{overflow:auto;scrollbar-width:thin}
.phdb-tbl-tree{flex:1 1 0%;min-height:0;padding:6px}
.phdb-tree-sec{padding:4px 6px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
#phdb-studio button.phdb-tbl-item{display:flex!important;flex-direction:row!important;align-items:center!important;justify-content:space-between!important;width:100%!important;height:34px!important;min-height:34px!important;padding:0 10px!important;margin-bottom:3px!important;border:1px solid transparent!important;border-radius:7px!important;background:transparent!important;color:var(--text)!important;text-align:left!important;font-size:12px!important;font-weight:600!important}
#phdb-studio button.phdb-tbl-item:hover,#phdb-studio button.phdb-tbl-item.active{background:var(--panel2)!important;border-color:var(--accent)!important;color:var(--accent)!important}
.phdb-tbl-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1;min-width:0}
.phdb-tbl-cnt{flex:0 0 auto;font-size:10.5px;padding:1px 7px;border-radius:999px;background:var(--bg);border:1px solid var(--border);color:var(--muted);font-family:ui-monospace,monospace}
.phdb-tbl-cnt.view{color:#a855f7;border-color:#a855f766}
.phdb-main{display:flex;flex-direction:column;min-width:0;min-height:0;overflow:hidden}
.phdb-main-hdr{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;padding:7px 12px;background:var(--panel);border-bottom:1px solid var(--border);flex:0 0 auto}
.phdb-hdr-left,.phdb-main-tabs,.phdb-hdr-right{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.phdb-mob-toggle{display:none!important}
.phdb-tbl-badge{font-family:ui-monospace,monospace;font-weight:800;font-size:13px;color:var(--accent)}
.phdb-stat-pill{display:inline-flex;align-items:center;height:24px;padding:0 8px;border-radius:999px;border:1px solid var(--border);background:var(--panel2);font-size:11px;color:var(--muted)}
#phdb-studio button.phdb-btn,#phdb-studio button.phdb-mtab{background:var(--panel2);color:var(--text);cursor:pointer;font-weight:600}
#phdb-studio button.phdb-btn:hover,#phdb-studio button.phdb-mtab:hover{border-color:var(--accent)!important;color:var(--accent)!important}
#phdb-studio button.phdb-btn-primary{background:#0284c7!important;border-color:#0284c7!important;color:#fff!important}
#phdb-studio button.phdb-btn-primary:hover{filter:brightness(1.08)!important;color:#fff!important}
#phdb-studio button.phdb-btn-accent{border-color:var(--accent)!important;color:var(--accent)!important}
#phdb-studio button.phdb-btn-danger{border-color:#f43f5e88!important;color:#fb7185!important}
#phdb-studio button.phdb-mtab.active{background:var(--accent)!important;color:#020617!important;border-color:var(--accent)!important}
[data-theme="light"] #phdb-studio button.phdb-mtab.active{color:#ffffff!important}
#phdb-studio button.phdb-full{width:100%!important}
.phdb-banner{padding:5px 12px;font-size:11.5px;font-family:ui-monospace,monospace;background:var(--panel2);border-bottom:1px solid var(--border);color:var(--text);flex:0 0 auto}
.phdb-banner.err{color:#fb7185}
.phdb-dtab{display:none;flex:1 1 0%;min-height:0;flex-direction:column;overflow:hidden}
.phdb-dtab.active{display:flex}
.phdb-dtab.phdb-scroll{display:none;padding:12px}
.phdb-dtab.phdb-scroll.active{display:block;overflow:auto}
.phdb-grid-toolbar{display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding:8px 12px;background:var(--panel);border-bottom:1px solid var(--border);flex:0 0 auto}
.phdb-rules-bar{display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding:6px 12px;background:var(--panel2);border-bottom:1px solid var(--border);flex:0 0 auto}
.phdb-rule-chip{display:inline-flex;align-items:center;gap:4px;padding:3px;border:1px solid var(--border);border-radius:7px;background:var(--panel)}
#phdb-studio .phdb-rule-chip input,#phdb-studio .phdb-rule-chip select,#phdb-studio .phdb-rule-chip button{height:26px!important;min-height:26px!important;font-size:11px!important;padding:0 6px!important}
.phdb-sql-strip{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:4px 12px;background:var(--panel2);border-bottom:1px solid var(--border);font-size:11px;color:var(--muted);flex:0 0 auto}
.phdb-sql-strip code{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;color:var(--accent)}
.phdb-grid-wrap{flex:1 1 0%;min-height:0;background:var(--bg)}
.phdb-table{width:100%;border-collapse:collapse;font-size:12px}
.phdb-table th,.phdb-table td{border-bottom:1px solid var(--border);border-right:1px solid var(--border);padding:5px 8px;text-align:left;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;vertical-align:middle}
.phdb-table th{position:sticky;top:0;z-index:2;background:var(--panel2);color:var(--accent);cursor:pointer;user-select:none;font-size:11px;font-weight:700}
.phdb-table tr:hover td{background:rgba(56,189,248,.06)}
.phdb-cell-null{color:var(--muted);font-style:italic}
.phdb-acts-cell{display:inline-flex;align-items:center;gap:4px}
#phdb-studio button.phdb-cell-act{height:24px!important;min-height:24px!important;padding:0 8px!important;font-size:11px!important;border:1px solid var(--border)!important;border-radius:5px!important;background:var(--panel2)!important;color:var(--text)!important}
#phdb-studio button.phdb-cell-act:hover{border-color:var(--accent)!important;color:var(--accent)!important}
.phdb-inline-ed{width:100%!important;min-width:90px!important;height:26px!important;min-height:26px!important;padding:0 6px!important;border:1px solid var(--accent)!important}
.phdb-pager{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:7px 12px;background:var(--panel);border-top:1px solid var(--border);flex:0 0 auto;font-size:11.5px}
.phdb-hint{margin-left:auto;color:var(--muted);font-size:11px}
.phdb-empty{padding:28px;text-align:center;color:var(--muted)}
.phdb-card{background:var(--panel);border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:12px}
.phdb-card h4{margin:0 0 8px;color:var(--accent);font-size:13px}
.phdb-card-hd{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px}
.phdb-inline-form{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
#phdb-studio .phdb-inline-form input:not([type="checkbox"]){width:140px!important}
.phdb-chk{display:inline-flex!important;flex-direction:row!important;align-items:center!important;gap:5px;font-size:11.5px;color:var(--text)!important;margin:0!important;white-space:nowrap}
.phdb-pre{margin:0;padding:10px;background:var(--bg);border:1px solid var(--border);border-radius:7px;font-family:ui-monospace,monospace;font-size:11.5px;overflow:auto;max-height:260px}
.phdb-sql-top{padding:10px 12px;border-bottom:1px solid var(--border);background:var(--panel);display:flex;flex-direction:column;gap:7px;flex:0 0 auto}
.phdb-sql-toolbar{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.phdb-sql-editor{width:100%!important;height:auto!important;min-height:105px;padding:9px!important;border:1px solid var(--border)!important;border-radius:8px!important;font-family:ui-monospace,monospace!important;font-size:12px!important;line-height:1.45!important;resize:vertical}
.phdb-history-row{display:flex;gap:5px;flex-wrap:wrap;max-height:54px;overflow:auto}
.phdb-sql-split{display:grid;grid-template-columns:minmax(0,1fr) 290px;flex:1 1 0%;min-height:0}
.phdb-qlog-pane{border-left:1px solid var(--border);padding:8px;background:var(--panel)}
.phdb-qlog-item{padding:6px;border:1px solid var(--border);border-radius:6px;margin-bottom:5px;background:var(--bg);font-size:11px}
.phdb-qlog-item code{display:block;word-break:break-all;color:var(--accent);margin-bottom:2px}
.phdb-erd-grid,.phdb-ops-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(275px,1fr));gap:10px}
.phdb-erd-card{background:var(--panel);border:1px solid var(--border);border-radius:10px;overflow:hidden}
.phdb-erd-hd{display:flex;justify-content:space-between;align-items:center;padding:7px 10px;background:var(--panel2);border-bottom:1px solid var(--border);font-weight:700;color:var(--accent)}
.phdb-erd-col{display:flex;justify-content:space-between;padding:4px 10px;border-bottom:1px solid var(--border);font-size:11.5px}
.phdb-erd-fk{padding:5px 10px;font-size:11px;color:#10b981;background:rgba(16,185,129,.08)}
.phdb-ops-btns{display:flex;flex-direction:column;gap:6px}
.phdb-muted{color:var(--muted);font-size:11.5px;margin:0 0 8px}
.phdb-modal{position:fixed;inset:0;z-index:20500;background:rgba(2,6,23,.72);display:flex;align-items:center;justify-content:center;padding:16px}
.phdb-modal-box{width:min(94vw,640px);max-height:88vh;background:var(--panel);border:1px solid var(--accent);border-radius:12px;display:flex;flex-direction:column;overflow:hidden}
.phdb-modal-hd,.phdb-modal-ft{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:var(--panel2);border-bottom:1px solid var(--border)}
.phdb-modal-ft{border-bottom:0;border-top:1px solid var(--border);justify-content:flex-end;gap:8px}
.phdb-modal-hd h3{margin:0;font-size:14px;color:var(--accent)}
.phdb-modal-hd button{background:transparent!important;border:0!important;color:var(--text)!important;font-size:20px!important;cursor:pointer;padding:0 6px!important}
.phdb-modal-body{padding:14px;flex:1 1 auto;min-height:0;display:flex;flex-direction:column;gap:8px}
.phdb-nt-head,.phdb-nt-opts{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.phdb-nt-row{display:grid;grid-template-columns:1fr 135px 32px;gap:6px;align-items:center;margin-bottom:5px}
@media (max-width:960px){
  #phdb-studio{grid-template-columns:1fr}
  .phdb-mob-toggle{display:inline-flex!important}
  .phdb-side{display:none;position:fixed;top:var(--dt-hdr-h,54px);left:0;bottom:0;width:min(86vw,300px);z-index:20200;box-shadow:0 12px 36px rgba(0,0,0,.45)}
  .phdb-side.open{display:flex}
  .phdb-sql-split{grid-template-columns:1fr}
}
CSS;
    }

    public static function script(string $dataUrl = ''): string
    {
        $epJson = json_encode($dataUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $js = <<<'JS'
(function(){
  var EP = __PHDB_EP__;
  var S = {
    booted: false,
    driver: 'mysqli',
    tables: [],
    activeTable: '',
    objectType: 'table',
    info: null,
    pk: 'id',
    cols: [],
    hiddenCols: {},
    filters: [],
    sorts: [],
    page: 1,
    lastPage: 1,
    hasMore: false,
    rows: [],
    history: [],
    modalMode: 'insert',
    modalPkVal: null,
    lastExport: { filename: 'export.sql', mime: 'text/sql', content: '' }
  };

  function esc(v){
    return String(v == null ? '' : v).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
  }
  function setBanner(msg, err){
    var el = document.getElementById('phdb-banner');
    if (!el) return;
    el.textContent = msg;
    el.classList.toggle('err', Boolean(err));
  }
  function post(action, params){
    var b = new URLSearchParams();
    b.set('action', action);
    Object.keys(params || {}).forEach(function(k){
      var v = params[k];
      if (v === undefined || v === null) return;
      b.set(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
    });
    var hdrs = { 'Content-Type': 'application/x-www-form-urlencoded' };
    var m = document.querySelector('meta[name="csrf-token"]');
    if (m && m.content) hdrs['X-CSRF-Token'] = m.content;
    return fetch(EP || window.location.pathname, { method: 'POST', headers: hdrs, body: b.toString() })
      .then(function(r){ return r.text(); })
      .then(function(txt){
        try { return JSON.parse(txt); }
        catch(e){ return { ok: false, error: txt.replace(/<[^>]+>/g,' ').trim().slice(0, 140) || 'Invalid server response' }; }
      });
  }

  window.PHDBStudio = {
    _active: function(){ return S.activeTable; },

    boot: function(){
      if (S.booted) return;
      S.booted = true;
      PHDBStudio.refreshAll();
    },

    toggleSidebar: function(){
      var s = document.getElementById('phdb-side');
      if (s) s.classList.toggle('open');
    },

    refreshAll: function(){
      setBanner('Connecting to database & inspecting schema...', false);
      post('phdb_status', {}).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Failed to inspect PHDB', true);
        S.driver = res.driver || 'mysqli';
        S.tables = res.tables || [];
        var pill = document.getElementById('phdb-conn-pill');
        var meta = document.getElementById('phdb-conn-meta');
        if (pill) {
          pill.className = 'phdb-pill ' + (res.connected ? 'ok' : (res.configured ? 'bad' : 'warn'));
          pill.textContent = res.connected ? (S.driver.toUpperCase() + ' ONLINE') : (res.configured ? 'ERROR' : 'NOT SET');
        }
        if (meta) {
          meta.textContent = res.connected
            ? ((res.version || S.driver) + ' · ' + (res.dbname || '(none)') + ' · ' + (res.latency_ms || 0) + 'ms')
            : (res.error || 'Click 1-Click SQLite or Connect.');
        }
        var dSel = document.getElementById('phdb-cfg-drv');
        if (dSel) { dSel.value = S.driver; PHDBStudio.onDrvChange(); }
        var dbInp = document.getElementById('phdb-cfg-db');
        if (dbInp && res.dbname !== undefined && res.dbname !== '') dbInp.value = res.dbname;
        var hInp = document.getElementById('phdb-cfg-host');
        if (hInp && res.host !== undefined && res.host !== '') hInp.value = res.host;
        var pInp = document.getElementById('phdb-cfg-port');
        if (pInp && res.port) pInp.value = res.port;
        var uInp = document.getElementById('phdb-cfg-user');
        if (uInp && res.username !== undefined && res.username !== '') uInp.value = res.username;
        var pwInp = document.getElementById('phdb-cfg-pass');
        if (pwInp) pwInp.placeholder = res.has_password ? '(unchanged — leave blank)' : '(empty password)';
        var fkRef = document.getElementById('phdb-fk-reftbl');
        if (fkRef) {
          fkRef.innerHTML = '<option value="">Ref Table...</option>' + S.tables.filter(function(t){ return t.type === 'table'; }).map(function(t){ return '<option value="' + esc(t.name) + '">' + esc(t.name) + '</option>'; }).join('');
        }
        var diag = document.getElementById('phdb-diag-pre');
        if (diag) diag.textContent = JSON.stringify({ driver: S.driver, version: res.version, dbname: res.dbname, checker: res.checker, objects: S.tables.length }, null, 2);
        PHDBStudio.renderQueryLogList(res.query_log || []);
        PHDBStudio.renderTableTree();
        if (S.activeTable && S.tables.some(function(t){ return t.name === S.activeTable; })) {
          PHDBStudio.selectTable(S.activeTable);
        } else if (S.tables.length) {
          PHDBStudio.selectTable(S.tables[0].name);
        } else {
          setBanner(res.connected ? 'Connected! Click "+ Table" to create your first table.' : 'Configure database connection in left panel.', !res.connected && res.configured);
        }
      });
    },

    toggleConnForm: function(){
      var el = document.getElementById('phdb-conn-form');
      if (el) el.style.display = el.style.display === 'none' ? 'flex' : 'none';
    },

    onDrvChange: function(){
      var d = (document.getElementById('phdb-cfg-drv') || {}).value || 'sqlite';
      var net = document.getElementById('phdb-cfg-net');
      var port = document.getElementById('phdb-cfg-port');
      var db = document.getElementById('phdb-cfg-db');
      if (net) net.style.display = d === 'sqlite' ? 'none' : 'block';
      if (port && (!port.value || port.value === '3306' || port.value === '5432')) port.value = d === 'pgsql' ? '5432' : '3306';
      if (db) {
        if (d === 'sqlite' && !db.value) db.value = '.mystack/app.sqlite';
        if (d !== 'sqlite' && db.value === '.mystack/app.sqlite') db.value = '';
      }
    },

    quickSqlite: function(){
      setBanner('Initializing zero-config SQLite (.mystack/app.sqlite)...', false);
      post('phdb_connect_save', { driver: 'sqlite', dbname: '.mystack/app.sqlite' }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'SQLite setup failed', true);
        setBanner(res.message || 'SQLite Connected!', false);
        PHDBStudio.refreshAll();
      });
    },

    saveConnection: function(){
      var g = function(id){ return (document.getElementById(id) || {}).value || ''; };
      post('phdb_connect_save', {
        driver: g('phdb-cfg-drv'),
        host: g('phdb-cfg-host'),
        port: g('phdb-cfg-port'),
        username: g('phdb-cfg-user'),
        password: g('phdb-cfg-pass'),
        dbname: g('phdb-cfg-db')
      }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Connection failed', true);
        var f = document.getElementById('phdb-conn-form');
        if (f) f.style.display = 'none';
        setBanner(res.message || 'Connected!', false);
        PHDBStudio.refreshAll();
      });
    },

    renderTableTree: function(){
      var tree = document.getElementById('phdb-tbl-tree');
      if (!tree) return;
      var q = ((document.getElementById('phdb-tbl-search') || {}).value || '').toLowerCase().trim();
      var list = (S.tables || []).filter(function(t){ return !q || t.name.toLowerCase().indexOf(q) >= 0; });
      var tbls = list.filter(function(t){ return t.type !== 'view'; });
      var views = list.filter(function(t){ return t.type === 'view'; });
      var itemHtml = function(t){
        var act = t.name === S.activeTable ? ' active' : '';
        var badge = t.type === 'view' ? '<span class="phdb-tbl-cnt view">VIEW</span>' : '<span class="phdb-tbl-cnt">' + (t.estimated ? '~' : '') + esc(t.rows) + '</span>';
        return '<button type="button" class="phdb-tbl-item' + act + '" onclick="PHDBStudio.selectTable(\'' + esc(t.name) + '\')">'
          + '<span class="phdb-tbl-name">' + esc(t.name) + '</span>' + badge + '</button>';
      };
      var html = '';
      if (tbls.length) html += '<div class="phdb-tree-sec">Tables (' + tbls.length + ')</div>' + tbls.map(itemHtml).join('');
      if (views.length) html += '<div class="phdb-tree-sec" style="margin-top:6px">SQL Views (' + views.length + ')</div>' + views.map(itemHtml).join('');
      tree.innerHTML = html || '<div class="phdb-empty">No tables or views found.</div>';
    },

    selectTable: function(name){
      S.activeTable = name;
      S.page = 1;
      S.filters = [];
      S.sorts = [];
      S.hiddenCols = {};
      var side = document.getElementById('phdb-side');
      if (side) side.classList.remove('open');
      PHDBStudio.renderTableTree();
      post('phdb_table_info', { table: name }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Failed to inspect object', true);
        S.info = res;
        S.objectType = res.object_type || 'table';
        S.pk = res.primary_key || 'id';
        S.cols = res.columns || [];
        document.getElementById('phdb-active-tbl-lbl').textContent = name + (S.objectType === 'view' ? ' [VIEW]' : '');
        document.getElementById('phdb-stat-rows').textContent = (res.estimated ? '~' : '') + (res.rows_count || 0) + ' rows';
        document.getElementById('phdb-stat-cols').textContent = S.cols.length + ' cols';
        document.getElementById('phdb-stat-idx').textContent = (res.indexes || []).length + ' idx';
        var evBtn = document.getElementById('phdb-edit-view-btn');
        var insBtn = document.getElementById('phdb-ins-btn');
        var delSelBtn = document.getElementById('phdb-del-sel-btn');
        if (evBtn) evBtn.style.display = S.objectType === 'view' ? 'inline-flex' : 'none';
        if (insBtn) insBtn.style.display = S.objectType === 'view' ? 'none' : 'inline-flex';
        if (delSelBtn) delSelBtn.style.display = S.objectType === 'view' ? 'none' : 'inline-flex';

        var fkCol = document.getElementById('phdb-fk-col');
        if (fkCol) fkCol.innerHTML = '<option value="">Column...</option>' + S.cols.map(function(c){ return '<option value="' + esc(c.Field) + '">' + esc(c.Field) + '</option>'; }).join('');
        PHDBStudio.renderDupColPicker();
        PHDBStudio.renderColPicker();
        PHDBStudio.renderFilterRules();
        PHDBStudio.renderSortRules();
        PHDBStudio.renderStructure();
        PHDBStudio.loadRows(1);
      });
    },

    switchTab: function(id, btn){
      document.querySelectorAll('#phdb-studio .phdb-mtab').forEach(function(b){ b.classList.toggle('active', b === btn || b.getAttribute('data-dtab') === id); });
      document.querySelectorAll('#phdb-studio .phdb-dtab').forEach(function(p){ p.classList.toggle('active', p.id === 'phdb-dtab-' + id); });
      if (id === 'erd') PHDBStudio.loadErd();
      if (id === 'sql') PHDBStudio.loadQueryLog();
    },

    // --- Multi-Filter, Multi-Sort & Column Picker ---
    addFilterRule: function(){
      if (!S.cols.length) return;
      S.filters.push({ bool: 'AND', col: S.cols[0].Field, op: 'LIKE', val: '' });
      PHDBStudio.renderFilterRules();
    },
    removeFilterRule: function(idx){
      S.filters.splice(idx, 1);
      PHDBStudio.renderFilterRules();
      PHDBStudio.loadRows(1);
    },
    renderFilterRules: function(){
      var bar = document.getElementById('phdb-filter-rules');
      if (!bar) return;
      if (!S.filters.length) { bar.style.display = 'none'; bar.innerHTML = ''; return; }
      bar.style.display = 'flex';
      var ops = [
        ['LIKE','Contains'],['NOT LIKE','Not Contains'],['=','='],['!=','!='],['STARTS','Starts With'],['ENDS','Ends With'],
        ['>','>'],['>=','>='],['<','<'],['<=','<='],['BETWEEN','BETWEEN (a,b)'],['IN','IN (a,b)'],['NOT IN','NOT IN'],['IS NULL','IS NULL'],['IS NOT NULL','NOT NULL'],['EMPTY','Empty'],['NOT EMPTY','Not Empty'],['JSON_KEY','JSON Match']
      ];
      bar.innerHTML = '<span style="font-size:11px;font-weight:700;color:var(--accent)">Filters:</span>' + S.filters.map(function(f, idx){
        var boolSel = idx === 0 ? '' : '<select onchange="PHDBStudio._updF(' + idx + ',\'bool\',this.value)"><option value="AND"' + (f.bool==='AND'?' selected':'') + '>AND</option><option value="OR"' + (f.bool==='OR'?' selected':'') + '>OR</option></select>';
        var colSel = '<select onchange="PHDBStudio._updF(' + idx + ',\'col\',this.value)">' + S.cols.map(function(c){ return '<option value="' + esc(c.Field) + '"' + (f.col===c.Field?' selected':'') + '>' + esc(c.Field) + '</option>'; }).join('') + '</select>';
        var opSel = '<select onchange="PHDBStudio._updF(' + idx + ',\'op\',this.value)">' + ops.map(function(o){ return '<option value="' + o[0] + '"' + (f.op===o[0]?' selected':'') + '>' + o[1] + '</option>'; }).join('') + '</select>';
        var hideVal = f.op === 'IS NULL' || f.op === 'IS NOT NULL' || f.op === 'EMPTY' || f.op === 'NOT EMPTY';
        var valInp = hideVal ? '' : '<input type="text" value="' + esc(f.val) + '" placeholder="value..." oninput="PHDBStudio._updF(' + idx + ',\'val\',this.value)" onkeydown="if(event.key===\'Enter\')PHDBStudio.loadRows(1)">';
        return '<div class="phdb-rule-chip">' + boolSel + colSel + opSel + valInp + '<button type="button" onclick="PHDBStudio.removeFilterRule(' + idx + ')">&times;</button></div>';
      }).join('');
    },
    _updF: function(idx, key, val){ if (S.filters[idx]) { S.filters[idx][key] = val; if (key === 'op') PHDBStudio.renderFilterRules(); } },

    addSortRule: function(){
      if (!S.cols.length) return;
      S.sorts.push({ col: S.cols[0].Field, dir: 'ASC' });
      PHDBStudio.renderSortRules();
    },
    removeSortRule: function(idx){
      S.sorts.splice(idx, 1);
      PHDBStudio.renderSortRules();
      PHDBStudio.loadRows(1);
    },
    renderSortRules: function(){
      var bar = document.getElementById('phdb-sort-rules');
      if (!bar) return;
      if (!S.sorts.length) { bar.style.display = 'none'; bar.innerHTML = ''; return; }
      bar.style.display = 'flex';
      bar.innerHTML = '<span style="font-size:11px;font-weight:700;color:var(--accent)">Sort Order:</span>' + S.sorts.map(function(s, idx){
        var colSel = '<select onchange="PHDBStudio._updS(' + idx + ',\'col\',this.value);PHDBStudio.loadRows(1)">' + S.cols.map(function(c){ return '<option value="' + esc(c.Field) + '"' + (s.col===c.Field?' selected':'') + '>' + esc(c.Field) + '</option>'; }).join('') + '</select>';
        var dirSel = '<select onchange="PHDBStudio._updS(' + idx + ',\'dir\',this.value);PHDBStudio.loadRows(1)"><option value="ASC"' + (s.dir==='ASC'?' selected':'') + '>ASC</option><option value="DESC"' + (s.dir==='DESC'?' selected':'') + '>DESC</option></select>';
        return '<div class="phdb-rule-chip">' + colSel + dirSel + '<button type="button" onclick="PHDBStudio.removeSortRule(' + idx + ')">&times;</button></div>';
      }).join('');
    },
    _updS: function(idx, key, val){ if (S.sorts[idx]) S.sorts[idx][key] = val; },

    toggleColPicker: function(){
      var bar = document.getElementById('phdb-col-picker');
      if (bar) bar.style.display = bar.style.display === 'none' ? 'flex' : 'none';
    },
    renderColPicker: function(){
      var bar = document.getElementById('phdb-col-picker');
      if (!bar) return;
      bar.innerHTML = '<span style="font-size:11px;font-weight:700;color:var(--accent)">Visible Columns:</span>' + S.cols.map(function(c){
        var checked = !S.hiddenCols[c.Field];
        return '<label class="phdb-chk"><input type="checkbox"' + (checked ? ' checked' : '') + ' onchange="PHDBStudio._toggleCol(\'' + esc(c.Field) + '\',this.checked)"> ' + esc(c.Field) + '</label>';
      }).join('');
    },
    _toggleCol: function(col, on){
      if (on) delete S.hiddenCols[col]; else S.hiddenCols[col] = true;
      PHDBStudio.renderGrid();
    },

    loadRows: function(page, exactCount){
      if (!S.activeTable) return;
      S.page = page || S.page || 1;
      var g = function(id){ return (document.getElementById(id) || {}).value || ''; };
      post('phdb_rows', {
        table: S.activeTable,
        page: S.page,
        per_page: g('phdb-per-page') || 50,
        filters: JSON.stringify(S.filters),
        sorts: JSON.stringify(S.sorts),
        search: g('phdb-grid-search'),
        search_mode: g('phdb-search-mode') || 'contains',
        exact_count: exactCount ? 1 : 0
      }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Failed to load rows', true);
        S.rows = res.rows || [];
        S.lastPage = res.last_page || 1;
        S.hasMore = Boolean(res.has_more);
        S.pk = res.primary_key || S.pk;
        document.getElementById('phdb-last-sql').textContent = res.sql || '';
        document.getElementById('phdb-last-ms').textContent = (res.ms || 0) + ' ms';
        var totStr = (res.estimated ? '~' : '') + res.total;
        document.getElementById('phdb-page-lbl').textContent = 'Page ' + res.page + (res.estimated ? '' : (' of ' + res.last_page)) + ' (' + totStr + ' rows)';
        document.getElementById('phdb-stat-rows').textContent = totStr + ' rows';
        PHDBStudio.renderGrid();
        setBanner('Loaded `' + S.activeTable + '` (' + S.rows.length + ' rows shown in ' + (res.ms || 0) + 'ms).', false);
      });
    },

    clearFilter: function(){
      var gs = document.getElementById('phdb-grid-search');
      if (gs) gs.value = '';
      S.filters = [];
      S.sorts = [];
      PHDBStudio.renderFilterRules();
      PHDBStudio.renderSortRules();
      PHDBStudio.loadRows(1);
    },

    sortBy: function(col, addMulti){
      var existing = S.sorts.find(function(s){ return s.col === col; });
      if (addMulti) {
        if (existing) existing.dir = existing.dir === 'ASC' ? 'DESC' : 'ASC';
        else S.sorts.push({ col: col, dir: 'ASC' });
      } else {
        var nextDir = existing && existing.dir === 'ASC' ? 'DESC' : 'ASC';
        S.sorts = [{ col: col, dir: nextDir }];
      }
      PHDBStudio.renderSortRules();
      PHDBStudio.loadRows(1);
    },

    prevPage: function(){ if (S.page > 1) PHDBStudio.loadRows(S.page - 1); },
    nextPage: function(){ if (S.hasMore || S.page < S.lastPage) PHDBStudio.loadRows(S.page + 1); },

    renderGrid: function(){
      var wrap = document.getElementById('phdb-grid-wrap');
      if (!wrap) return;
      if (!S.rows.length) {
        wrap.innerHTML = '<div class="phdb-empty">No rows in `' + esc(S.activeTable) + '` matching current filter.</div>';
        return;
      }
      var allNames = S.cols.length ? S.cols.map(function(c){ return c.Field; }) : Object.keys(S.rows[0]);
      var colNames = allNames.filter(function(c){ return !S.hiddenCols[c]; });
      var isView = S.objectType === 'view';
      var html = '<table class="phdb-table"><thead><tr>'
        + (isView ? '' : '<th style="width:28px"><input type="checkbox" onclick="document.querySelectorAll(\'.phdb-row-chk\').forEach(function(c){c.checked=this.checked;}.bind(this))"></th><th style="width:94px">Actions</th>')
        + colNames.map(function(c){
            var sObj = S.sorts.find(function(s){ return s.col === c; });
            var arrow = sObj ? (sObj.dir === 'ASC' ? ' &#9650;' : ' &#9660;') : '';
            return '<th onclick="PHDBStudio.sortBy(\'' + esc(c) + '\', event.shiftKey)">' + esc(c) + arrow + '</th>';
          }).join('')
        + '</tr></thead><tbody>';
      S.rows.forEach(function(r, idx){
        var pkVal = r[S.pk] !== undefined ? r[S.pk] : '';
        html += '<tr>';
        if (!isView) {
          html += '<td><input type="checkbox" class="phdb-row-chk" value="' + esc(pkVal) + '"></td>'
            + '<td><div class="phdb-acts-cell">'
            + '<button type="button" class="phdb-cell-act" onclick="PHDBStudio.openRowModal(' + idx + ')">Edit</button>'
            + '<button type="button" class="phdb-cell-act" onclick="PHDBStudio.openRowModal(' + idx + ',true)" title="Clone as New Row">Clone</button>'
            + '</div></td>';
        }
        colNames.forEach(function(c){
          var v = r[c];
          var cls = v === null || v === undefined ? ' class="phdb-cell-null"' : '';
          var raw = v === null || v === undefined ? 'NULL' : (typeof v === 'object' ? JSON.stringify(v) : String(v));
          // Cap rendered cell text for huge blobs so DOM stays instantaneous
          var disp = raw.length > 160 ? (raw.slice(0, 157) + '...') : raw;
          html += '<td' + cls + ' data-ridx="' + idx + '" data-col="' + esc(c) + '" ondblclick="PHDBStudio.inlineEdit(this)" title="' + esc(raw.slice(0, 500)) + '">' + esc(disp) + '</td>';
        });
        html += '</tr>';
      });
      html += '</tbody></table>';
      wrap.innerHTML = html;
    },

    inlineEdit: function(td){
      if (S.objectType === 'view' || td.querySelector('input')) return;
      var idx = parseInt(td.getAttribute('data-ridx'), 10);
      var col = td.getAttribute('data-col');
      var row = S.rows[idx];
      if (!row || !col || col === S.pk) return;
      var oldVal = row[col] === null || row[col] === undefined ? '' : String(row[col]);
      var inp = document.createElement('input');
      inp.className = 'phdb-inline-ed';
      inp.value = oldVal;
      td.innerHTML = '';
      td.appendChild(inp);
      inp.focus();
      inp.select();
      var done = false;
      var commit = function(){
        if (done) return;
        done = true;
        var nv = inp.value;
        if (nv === oldVal) { PHDBStudio.renderGrid(); return; }
        var payload = {};
        payload[col] = nv;
        post('phdb_row_update', { table: S.activeTable, pk_col: S.pk, pk_val: row[S.pk], data: JSON.stringify(payload) }).then(function(res){
          if (!res || !res.ok) { setBanner((res && res.error) || 'Update failed', true); PHDBStudio.renderGrid(); return; }
          setBanner(res.message || 'Cell updated!', false);
          PHDBStudio.loadRows(S.page);
        });
      };
      inp.onkeydown = function(e){
        if (e.key === 'Enter') commit();
        if (e.key === 'Escape') { done = true; PHDBStudio.renderGrid(); }
      };
      inp.onblur = commit;
    },

    openRowModal: function(idx, isClone){
      if (!S.activeTable || S.objectType === 'view') return setBanner('Select a writable table first.', true);
      var hasRow = idx !== null && idx !== undefined && S.rows[idx];
      var isEdit = hasRow && !isClone;
      S.modalMode = isEdit ? 'edit' : 'insert';
      var row = hasRow ? S.rows[idx] : {};
      S.modalPkVal = isEdit ? row[S.pk] : null;
      document.getElementById('phdb-row-modal-title').textContent = isEdit
        ? ('Edit `' + S.activeTable + '` (' + S.pk + '=' + S.modalPkVal + ')')
        : (isClone ? ('Clone Row Into `' + S.activeTable + '`') : ('Insert Into `' + S.activeTable + '`'));
      var body = document.getElementById('phdb-row-modal-body');
      body.innerHTML = S.cols.map(function(c){
        var name = c.Field;
        var isAuto = (c.Extra || '').toLowerCase().indexOf('auto_increment') >= 0;
        var val = (hasRow && !(isClone && isAuto)) ? (row[name] === null || row[name] === undefined ? '' : String(row[name])) : '';
        var isNull = hasRow && !isClone && row[name] === null;
        var useTextarea = val.length > 80 || (c.Type || '').toLowerCase().indexOf('text') >= 0 || (c.Type || '').toLowerCase().indexOf('json') >= 0;
        var ctrl = useTextarea
          ? '<textarea class="phdb-rm-val phdb-sql-editor" style="min-height:60px" data-col="' + esc(name) + '">' + esc(val) + '</textarea>'
          : '<input type="text" class="phdb-rm-val" data-col="' + esc(name) + '" value="' + esc(val) + '"' + (isAuto && !isEdit ? ' placeholder="(auto)"' : '') + (isAuto && isEdit ? ' readonly' : '') + '>';
        return '<label>' + esc(name) + ' <small>(' + esc(c.Type || 'text') + (isAuto ? ' · AUTO' : '') + ')</small>'
          + '<div class="phdb-row-2">' + ctrl
          + '<label class="phdb-chk" style="flex:0 0 auto"><input type="checkbox" class="phdb-rm-null" data-col="' + esc(name) + '"' + (isNull ? ' checked' : '') + '>NULL</label></div></label>';
      }).join('');
      document.getElementById('phdb-row-modal').style.display = 'flex';
    },

    saveRowModal: function(){
      var data = {};
      document.querySelectorAll('.phdb-rm-val').forEach(function(inp){
        var col = inp.getAttribute('data-col');
        var isNull = (document.querySelector('.phdb-rm-null[data-col="' + col + '"]') || {}).checked;
        if (inp.readOnly) return;
        if (S.modalMode === 'insert' && inp.placeholder === '(auto)' && inp.value === '') return;
        data[col] = isNull ? null : inp.value;
      });
      if (S.modalMode === 'edit') {
        post('phdb_row_update', { table: S.activeTable, pk_col: S.pk, pk_val: S.modalPkVal, data: JSON.stringify(data) }).then(function(res){
          if (!res || !res.ok) return setBanner((res && res.error) || 'Update failed', true);
          PHDBStudio.closeModal('phdb-row-modal');
          setBanner(res.message || 'Row updated!', false);
          PHDBStudio.loadRows(S.page);
        });
      } else {
        post('phdb_row_insert', { table: S.activeTable, row: JSON.stringify(data) }).then(function(res){
          if (!res || !res.ok) return setBanner((res && res.error) || 'Insert failed', true);
          PHDBStudio.closeModal('phdb-row-modal');
          setBanner(res.message || 'Row inserted!', false);
          PHDBStudio.loadRows(1);
        });
      }
    },

    deleteSelectedRows: function(){
      var ids = Array.from(document.querySelectorAll('.phdb-row-chk:checked')).map(function(c){ return c.value; }).filter(Boolean);
      if (!ids.length) return setBanner('Check at least one row to delete.', true);
      if (!window.confirm('Delete ' + ids.length + ' selected row(s) from `' + S.activeTable + '`?')) return;
      post('phdb_row_delete', { table: S.activeTable, pk_col: S.pk, ids: JSON.stringify(ids) }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Delete failed', true);
        setBanner(res.message || 'Deleted rows.', false);
        PHDBStudio.loadRows(S.page);
      });
    },

    // --- Structure, Indexes & Foreign Key Relations ---
    renderStructure: function(){
      var cWrap = document.getElementById('phdb-struct-cols');
      var fWrap = document.getElementById('phdb-struct-fks');
      var iWrap = document.getElementById('phdb-struct-idx');
      var pre = document.getElementById('phdb-php-schema');
      if (cWrap) {
        cWrap.innerHTML = '<table class="phdb-table"><thead><tr><th>Column</th><th>Type</th><th>Null</th><th>Key</th><th>Default</th><th>Extra</th><th>Action</th></tr></thead><tbody>'
          + (S.cols || []).map(function(c){
              var isPk = c.Key === 'PRI';
              return '<tr><td><strong>' + esc(c.Field) + '</strong></td><td>' + esc(c.Type) + '</td><td>' + esc(c.Null) + '</td><td>' + esc(c.Key) + '</td><td>' + esc(c.Default == null ? 'NULL' : c.Default) + '</td><td>' + esc(c.Extra) + '</td>'
                + '<td>' + (isPk || S.objectType === 'view' ? '' : '<button type="button" class="phdb-cell-act phdb-btn-danger" onclick="PHDBStudio.dropColumn(\'' + esc(c.Field) + '\')">Drop</button>') + '</td></tr>';
            }).join('') + '</tbody></table>';
      }
      if (fWrap) {
        var fks = (S.info && S.info.foreign_keys) || [];
        fWrap.innerHTML = fks.length ? '<table class="phdb-table"><thead><tr><th>Constraint</th><th>Column</th><th>References</th><th>ON DELETE</th><th>ON UPDATE</th><th>Action</th></tr></thead><tbody>'
          + fks.map(function(f){
              return '<tr><td>' + esc(f.name) + '</td><td><strong>' + esc(f.column) + '</strong></td><td>' + esc(f.ref_table + '.' + f.ref_column) + '</td><td>' + esc(f.on_delete) + '</td><td>' + esc(f.on_update) + '</td>'
                + '<td><button type="button" class="phdb-cell-act phdb-btn-danger" onclick="PHDBStudio.dropFk(\'' + esc(f.name) + '\',\'' + esc(f.column) + '\')">Drop FK</button></td></tr>';
            }).join('') + '</tbody></table>' : '<div class="phdb-muted">No foreign key constraints on `' + esc(S.activeTable) + '`.</div>';
      }
      if (iWrap) {
        var idxList = (S.info && S.info.indexes) || [];
        iWrap.innerHTML = idxList.length ? '<table class="phdb-table"><thead><tr><th>Index Name</th><th>Columns</th><th>Unique</th><th>Primary</th><th>Action</th></tr></thead><tbody>'
          + idxList.map(function(x){
              return '<tr><td>' + esc(x.name) + '</td><td>' + esc((x.columns || []).join(', ')) + '</td><td>' + (x.unique ? 'YES' : 'NO') + '</td><td>' + (x.primary ? 'PRI' : '') + '</td>'
                + '<td>' + (x.primary ? '' : '<button type="button" class="phdb-cell-act phdb-btn-danger" onclick="PHDBStudio.dropIndex(\'' + esc(x.name) + '\')">Drop</button>') + '</td></tr>';
            }).join('') + '</tbody></table>' : '<div class="phdb-muted">No secondary indexes defined.</div>';
      }
      if (pre && S.info) pre.textContent = S.info.php_schema || '';
    },

    onFkRefTableChange: function(){
      var rt = (document.getElementById('phdb-fk-reftbl') || {}).value || '';
      if (!rt) return;
      post('phdb_table_info', { table: rt }).then(function(res){
        if (res && res.ok && res.primary_key) {
          var rc = document.getElementById('phdb-fk-refcol');
          if (rc) rc.value = res.primary_key;
        }
      });
    },

    createFk: function(){
      if (!S.activeTable) return;
      var col = (document.getElementById('phdb-fk-col') || {}).value || '';
      var rt = (document.getElementById('phdb-fk-reftbl') || {}).value || '';
      var rc = (document.getElementById('phdb-fk-refcol') || {}).value || 'id';
      var od = (document.getElementById('phdb-fk-del') || {}).value || 'CASCADE';
      post('phdb_fk_op', { table: S.activeTable, op: 'create', column: col, ref_table: rt, ref_column: rc, on_delete: od, on_update: 'CASCADE' }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Failed to add foreign key', true);
        setBanner(res.message || 'Foreign key added!', false);
        PHDBStudio.selectTable(S.activeTable);
      });
    },

    dropFk: function(name, col){
      if (!window.confirm('Drop foreign key on column `' + col + '`?')) return;
      post('phdb_fk_op', { table: S.activeTable, op: 'drop', name: name, column: col }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Drop FK failed', true);
        setBanner(res.message || 'Foreign key dropped.', false);
        PHDBStudio.selectTable(S.activeTable);
      });
    },

    addColumn: function(){
      if (!S.activeTable) return;
      var col = (document.getElementById('phdb-addcol-name') || {}).value || '';
      var type = (document.getElementById('phdb-addcol-type') || {}).value || 'text160';
      post('phdb_alter_col', { table: S.activeTable, op: 'add', column: col, type: type }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Add column failed', true);
        document.getElementById('phdb-addcol-name').value = '';
        setBanner(res.message || 'Column added!', false);
        PHDBStudio.selectTable(S.activeTable);
      });
    },

    dropColumn: function(col){
      if (!window.confirm('Drop column `' + col + '` from `' + S.activeTable + '`? Data in this column will be lost!')) return;
      post('phdb_alter_col', { table: S.activeTable, op: 'drop', column: col, confirm: 1 }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Drop column failed', true);
        setBanner(res.message || 'Column dropped.', false);
        PHDBStudio.selectTable(S.activeTable);
      });
    },

    createIndex: function(){
      if (!S.activeTable) return;
      var cols = (document.getElementById('phdb-idx-cols') || {}).value || '';
      var name = (document.getElementById('phdb-idx-name') || {}).value || '';
      var uniq = (document.getElementById('phdb-idx-uniq') || {}).checked ? 1 : 0;
      post('phdb_index_op', { table: S.activeTable, op: 'create', columns: cols, name: name, unique: uniq }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Create index failed', true);
        document.getElementById('phdb-idx-cols').value = '';
        document.getElementById('phdb-idx-name').value = '';
        setBanner(res.message || 'Index created!', false);
        PHDBStudio.selectTable(S.activeTable);
      });
    },

    dropIndex: function(name){
      if (!window.confirm('Drop index `' + name + '`?')) return;
      post('phdb_index_op', { table: S.activeTable, op: 'drop', name: name }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Drop index failed', true);
        setBanner(res.message || 'Index dropped.', false);
        PHDBStudio.selectTable(S.activeTable);
      });
    },

    copyPhpSchema: function(){
      var txt = (document.getElementById('phdb-php-schema') || {}).textContent || '';
      if (navigator.clipboard && txt) navigator.clipboard.writeText(txt);
      setBanner('Copied PHDB::createTable PHP schema code!', false);
    },

    // --- Visual Table Designer & SQL Views ---
    openNewTableModal: function(){
      var wrap = document.getElementById('phdb-nt-cols');
      if (wrap && !wrap.children.length) {
        PHDBStudio.addNewTableColRow('title', 'text160');
        PHDBStudio.addNewTableColRow('status', 'text50');
        PHDBStudio.addNewTableColRow('amount', 'decimal(10,2)');
      }
      document.getElementById('phdb-newtbl-modal').style.display = 'flex';
    },
    addNewTableColRow: function(name, type){
      var wrap = document.getElementById('phdb-nt-cols');
      if (!wrap) return;
      var row = document.createElement('div');
      row.className = 'phdb-nt-row';
      row.innerHTML = '<input type="text" class="phdb-nt-cn" value="' + esc(name || '') + '" placeholder="column_name">'
        + '<input type="text" class="phdb-nt-ct" value="' + esc(type || 'text160') + '" placeholder="text160 / fk(users.id)">'
        + '<button type="button" class="phdb-btn phdb-btn-danger phdb-btn-sq" onclick="this.parentElement.remove()">&times;</button>';
      wrap.appendChild(row);
    },
    createTableSubmit: function(){
      var tName = ((document.getElementById('phdb-nt-name') || {}).value || '').trim();
      var cols = [];
      document.querySelectorAll('#phdb-nt-cols .phdb-nt-row').forEach(function(r){
        var n = (r.querySelector('.phdb-nt-cn') || {}).value || '';
        var t = (r.querySelector('.phdb-nt-ct') || {}).value || 'text160';
        if (n.trim()) cols.push({ name: n.trim(), type: t.trim() });
      });
      post('phdb_create_table', {
        table: tName,
        columns: JSON.stringify(cols),
        with_timestamps: (document.getElementById('phdb-nt-ts') || {}).checked ? 1 : 0,
        seed_sample: (document.getElementById('phdb-nt-seed') || {}).checked ? 1 : 0
      }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Create table failed', true);
        PHDBStudio.closeModal('phdb-newtbl-modal');
        setBanner(res.message || 'Table created!', false);
        S.activeTable = res.table;
        PHDBStudio.refreshAll();
      });
    },

    openViewModal: function(existingViewName){
      var nameInp = document.getElementById('phdb-vw-name');
      var sqlInp = document.getElementById('phdb-vw-sql');
      var dropBtn = document.getElementById('phdb-vw-drop-btn');
      var isEdit = Boolean(existingViewName && S.objectType === 'view');
      document.getElementById('phdb-view-modal-title').textContent = isEdit ? ('Edit View: ' + existingViewName) : 'Create New SQL View';
      if (dropBtn) dropBtn.style.display = isEdit ? 'inline-flex' : 'none';
      if (isEdit && S.info) {
        if (nameInp) nameInp.value = existingViewName;
        if (sqlInp) sqlInp.value = S.info.view_sql || '';
      } else {
        var baseTbl = S.activeTable || (S.tables[0] ? S.tables[0].name : 'products');
        if (nameInp) nameInp.value = 'v_' + baseTbl + '_summary';
        if (sqlInp) sqlInp.value = 'SELECT * FROM `' + baseTbl + '` ORDER BY id DESC';
      }
      document.getElementById('phdb-view-modal').style.display = 'flex';
    },
    saveView: function(){
      var v = (document.getElementById('phdb-vw-name') || {}).value || '';
      var sql = (document.getElementById('phdb-vw-sql') || {}).value || '';
      post('phdb_view_save', { view: v, select_sql: sql }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Save view failed', true);
        PHDBStudio.closeModal('phdb-view-modal');
        setBanner(res.message || 'View saved!', false);
        S.activeTable = res.view;
        PHDBStudio.refreshAll();
      });
    },
    dropView: function(){
      var v = (document.getElementById('phdb-vw-name') || {}).value || S.activeTable;
      if (!v || !window.confirm('Drop SQL View `' + v + '`?')) return;
      post('phdb_view_drop', { view: v, confirm: 1 }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Drop view failed', true);
        PHDBStudio.closeModal('phdb-view-modal');
        setBanner(res.message || 'View dropped.', false);
        S.activeTable = '';
        PHDBStudio.refreshAll();
      });
    },

    // --- Duplicate Data Finder & Smart Merger ---
    renderDupColPicker: function(){
      var bar = document.getElementById('phdb-dup-cols');
      if (!bar) return;
      bar.innerHTML = S.cols.map(function(c){
        var auto = c.Field === 'email' || c.Field === 'slug' || c.Field === 'phone' || c.Field === 'title';
        return '<label class="phdb-chk"><input type="checkbox" class="phdb-dup-c" value="' + esc(c.Field) + '"' + (auto ? ' checked' : '') + '> ' + esc(c.Field) + '</label>';
      }).join('');
    },
    _dupCols: function(){
      return Array.from(document.querySelectorAll('.phdb-dup-c:checked')).map(function(c){ return c.value; });
    },
    scanDuplicates: function(){
      if (!S.activeTable) return;
      var cols = PHDBStudio._dupCols();
      if (!cols.length) return setBanner('Check at least 1 match column (e.g. email or title).', true);
      post('phdb_dup_scan', { table: S.activeTable, columns: JSON.stringify(cols) }).then(function(res){
        var box = document.getElementById('phdb-dup-results');
        if (!res || !res.ok) { setBanner((res && res.error) || 'Scan failed', true); return; }
        var gs = res.groups || [];
        if (!gs.length) {
          box.innerHTML = '<div class="phdb-muted">No duplicate records found on (' + esc(cols.join(', ')) + '). Clean!</div>';
          return;
        }
        box.innerHTML = '<table class="phdb-table"><thead><tr><th>Duplicate Match Keys</th><th>Count</th><th>Matching Row IDs</th></tr></thead><tbody>'
          + gs.map(function(g){
              return '<tr><td>' + esc(JSON.stringify(g.keys)) + '</td><td><strong>' + esc(g.count) + '</strong></td><td>' + esc((g.ids || []).join(', ')) + '</td></tr>';
            }).join('') + '</tbody></table>';
        setBanner('Found ' + gs.length + ' duplicate group(s) on `' + S.activeTable + '`!', false);
      });
    },
    mergeDuplicates: function(){
      if (!S.activeTable) return;
      var cols = PHDBStudio._dupCols();
      if (!cols.length) return setBanner('Check at least 1 match column first.', true);
      var strat = (document.getElementById('phdb-dup-strat') || {}).value || 'keep_oldest';
      var coalesce = (document.getElementById('phdb-dup-coalesce') || {}).checked ? 1 : 0;
      var backup = (document.getElementById('phdb-dup-backup') || {}).checked ? 1 : 0;
      if (!window.confirm('Merge duplicate groups in `' + S.activeTable + '` on [' + cols.join(', ') + '] using `' + strat + '`?')) return;
      post('phdb_dup_merge', { table: S.activeTable, columns: JSON.stringify(cols), strategy: strat, coalesce_fields: coalesce, create_backup: backup }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Merge failed', true);
        setBanner(res.message || 'Merge complete!', false);
        PHDBStudio.refreshAll();
      });
    },

    // --- SQL Console, ERD, Export/Import ---
    runSql: function(confirmed){
      var sql = (document.getElementById('phdb-sql-editor') || {}).value || '';
      var params = (document.getElementById('phdb-sql-params') || {}).value || '';
      post('phdb_sql_run', { sql: sql, params: params, confirm: confirmed ? 1 : 0 }).then(function(res){
        if (!res) return;
        if (!res.ok && res.needs_confirm && window.confirm(res.error + '\nProceed anyway?')) { PHDBStudio.runSql(true); return; }
        var out = document.getElementById('phdb-sql-result');
        if (!res.ok) {
          setBanner(res.error || 'SQL error', true);
          if (out) out.innerHTML = '<pre class="phdb-pre" style="color:#fb7185">' + esc(res.error || 'Error') + '</pre>';
          return;
        }
        if (S.history.indexOf(sql.trim()) === -1) { S.history.unshift(sql.trim()); S.history = S.history.slice(0, 12); PHDBStudio.renderSqlHistory(); }
        if (res.query_log) PHDBStudio.renderQueryLogList(res.query_log);
        setBanner('Executed ' + (res.statements || 1) + ' statement(s) in ' + (res.ms || 0) + ' ms.', false);
        if (res.is_select && res.rows && res.rows.length) {
          var keys = Object.keys(res.rows[0]);
          out.innerHTML = '<table class="phdb-table"><thead><tr>' + keys.map(function(k){ return '<th>' + esc(k) + '</th>'; }).join('') + '</tr></thead><tbody>'
            + res.rows.map(function(r){ return '<tr>' + keys.map(function(k){ return '<td>' + esc(r[k] == null ? 'NULL' : String(r[k]).slice(0, 180)) + '</td>'; }).join('') + '</tr>'; }).join('') + '</tbody></table>';
        } else if (res.is_select) {
          out.innerHTML = '<div class="phdb-empty">Query succeeded — 0 rows returned (' + (res.ms || 0) + ' ms).</div>';
        } else {
          out.innerHTML = '<div class="phdb-card"><strong>Query OK</strong> · Affected: ' + (res.affected || 0) + ' · Insert ID: ' + esc(res.insert_id || 0) + ' · ' + (res.ms || 0) + ' ms</div>';
          PHDBStudio.refreshAll();
        }
      });
    },
    sqlPreset: function(kind){
      var ed = document.getElementById('phdb-sql-editor');
      if (!ed) return;
      var t = S.activeTable || 'users';
      if (kind === 'select') ed.value = 'SELECT * FROM `' + t + '` LIMIT 50;';
      if (kind === 'count') ed.value = 'SELECT COUNT(*) AS total FROM `' + t + '`;';
      if (kind === 'tables') ed.value = S.driver === 'sqlite' ? "SELECT name, type FROM sqlite_master WHERE type IN ('table','view');" : (S.driver === 'pgsql' ? "SELECT tablename FROM pg_tables WHERE schemaname = current_schema();" : 'SHOW TABLES;');
    },
    renderSqlHistory: function(){
      var h = document.getElementById('phdb-sql-history');
      if (!h) return;
      h.innerHTML = S.history.map(function(q, i){
        return '<button type="button" class="phdb-cell-act" onclick="document.getElementById(\'phdb-sql-editor\').value=PHDBStudio._h(' + i + ')">' + esc(q.slice(0, 40)) + '</button>';
      }).join('');
    },
    _h: function(i){ return S.history[i] || ''; },
    loadQueryLog: function(){ post('phdb_query_log', {}).then(function(res){ if (res && res.ok) PHDBStudio.renderQueryLogList(res.query_log || []); }); },
    flushQueryLog: function(){ post('phdb_query_log', { flush: 1 }).then(function(res){ if (res && res.ok) PHDBStudio.renderQueryLogList([]); }); },
    renderQueryLogList: function(log){
      var el = document.getElementById('phdb-qlog-list');
      if (!el) return;
      el.innerHTML = (log || []).slice().reverse().map(function(item){
        return '<div class="phdb-qlog-item"><code>' + esc(item.sql) + '</code><span>' + esc(item.driver) + ' · ' + esc(item.ms) + 'ms · params:' + esc(item.params_count) + '</span></div>';
      }).join('') || '<div class="phdb-muted">No recorded queries in current session.</div>';
    },
    loadErd: function(){
      post('phdb_relations_erd', {}).then(function(res){
        if (!res || !res.ok) return;
        var grid = document.getElementById('phdb-erd-grid');
        if (grid) {
          grid.innerHTML = (res.tables || []).map(function(t){
            var cols = (t.columns || []).map(function(c){
              return '<div class="phdb-erd-col"><span>' + (c.Key === 'PRI' ? '&#128273; ' : '') + esc(c.Field) + '</span><span class="phdb-muted">' + esc(c.Type) + '</span></div>';
            }).join('');
            var fks = (t.foreign_keys || []).map(function(f){
              return '<div class="phdb-erd-fk">' + esc(f.column) + ' &rarr; ' + esc(f.ref_table) + '.' + esc(f.ref_column) + ' (' + esc(f.on_delete) + ')</div>';
            }).join('');
            return '<div class="phdb-erd-card"><div class="phdb-erd-hd"><span>' + esc(t.name) + (t.type === 'view' ? ' [VIEW]' : '') + '</span><small>' + esc(t.rows) + ' rows</small></div>' + cols + fks + '</div>';
          }).join('') || '<div class="phdb-empty">No tables or views yet.</div>';
        }
        var ml = document.getElementById('phdb-mig-list');
        if (ml) {
          var migs = res.migrations || [];
          ml.innerHTML = migs.length ? '<table class="phdb-table"><thead><tr><th>ID</th><th>Migration</th><th>Batch</th><th>Applied At</th></tr></thead><tbody>'
            + migs.map(function(m){ return '<tr><td>' + esc(m.id) + '</td><td>' + esc(m.migration) + '</td><td>' + esc(m.batch) + '</td><td>' + esc(m.applied_at) + '</td></tr>'; }).join('') + '</tbody></table>'
            : '<div class="phdb-muted">No tracked PHDB migrations applied yet.</div>';
        }
      });
    },
    exportTable: function(){
      if (!S.activeTable) return setBanner('Select a table/view first.', true);
      var fmt = (document.getElementById('phdb-exp-fmt') || {}).value || 'sql';
      post('phdb_export', { table: S.activeTable, format: fmt }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Export failed', true);
        S.lastExport = res;
        var ta = document.getElementById('phdb-exp-out');
        if (ta) ta.value = res.content || '';
        setBanner('Exported `' + res.filename + '`' + (res.capped ? ' (capped at 5000 rows for browser safety)' : '') + '!', false);
      });
    },
    copyExport: function(){
      var v = (document.getElementById('phdb-exp-out') || {}).value || '';
      if (navigator.clipboard && v) navigator.clipboard.writeText(v);
      setBanner('Copied export content to clipboard.', false);
    },
    downloadExport: function(){
      var ta = document.getElementById('phdb-exp-out');
      var txt = (ta && ta.value) || S.lastExport.content || '';
      if (!txt) return setBanner('Generate an export first.', true);
      var blob = new Blob([txt], { type: S.lastExport.mime || 'text/plain' });
      var a = document.createElement('a');
      a.href = URL.createObjectURL(blob);
      a.download = S.lastExport.filename || 'export.txt';
      a.click();
    },
    readImportFile: function(inp){
      var f = inp && inp.files && inp.files[0];
      if (!f) return;
      var reader = new FileReader();
      reader.onload = function(){ var el = document.getElementById('phdb-imp-in'); if (el) el.value = reader.result || ''; };
      reader.readAsText(f);
    },
    runImport: function(){
      var fmt = (document.getElementById('phdb-imp-fmt') || {}).value || 'sql';
      var content = (document.getElementById('phdb-imp-in') || {}).value || '';
      post('phdb_import', { table: S.activeTable, format: fmt, content: content, overwrite: 1 }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Import failed', true);
        setBanner(res.message || 'Import complete!', false);
        PHDBStudio.refreshAll();
      });
    },
    tableOp: function(op, confirmNeeded){
      if (!S.activeTable) return setBanner('Select a table first.', true);
      if (confirmNeeded && !window.confirm('Run `' + op + '` on `' + S.activeTable + '`? This cannot be undone!')) return;
      post('phdb_table_op', { table: S.activeTable, op: op, confirm: 1 }).then(function(res){
        if (!res || !res.ok) return setBanner((res && res.error) || 'Operation failed', true);
        setBanner(res.message || 'Done!', false);
        if (op === 'drop') S.activeTable = '';
        PHDBStudio.refreshAll();
      });
    },
    closeModal: function(id){
      var el = document.getElementById(id);
      if (el) el.style.display = 'none';
    }
  };

  window.addEventListener('phdb:open', function(){ PHDBStudio.boot(); });
})();
JS;
        return '<script>' . str_replace('__PHDB_EP__', $epJson, $js) . '</script>';
    }
}
?>
<?php

/**
 * ============================================================================
 * Class: PHMO
 * Title: Monitoring & Observability
 * ============================================================================
 * 
 * Enterprise-grade observability tools. Tracks request/trace IDs, generates structured JSON logs, exposes health/ready probes, gathers metrics, and powers the debug dashboard.
 * 
 * Features:
 * - Request and trace ID injection.
 * - Structured JSON logging for external ingestion.
 * - Health (`/health`) and Readiness (`/ready`) probes.
 * - Latency, error metrics, and interactive dashboard.
 * 
 * Usage Example:
 * ```php
 * PHMO::configure(['enabled' => true]);
 * PHMO::registerRoutes(); // Exposes /health & /ready
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */
final class PHMO
{
    private const RETENTION_DAYS = 90;
    private static array $config = [];
    private static bool $configured = false;
    private static bool $routesRegistered = false;
    private static bool $dashboardRegistered = false;
    private static bool $shutdownRegistered = false;
    private static array $devtoolsConfigs = [];
    private static array $devtoolsRoutesBound = [];
    private static float $startedAt = 0.0;
    private static string $requestId = '';
    private static string $traceId = '';

    public static function configure(array $options = []): array
    {
        $defaults = [
            'enabled' => false,
            'health_route' => '/health',
            'ready_route' => '/ready',
            'require_database' => false,
            'request_logging' => true,
            'retention_days' => self::RETENTION_DAYS,
            'max_file_bytes' => 10 * 1024 * 1024,
            'log_directory' => dirname(__DIR__) . DIRECTORY_SEPARATOR . '.mystack',
        ];

        self::$config = array_replace($defaults, $options);
        self::$config['enabled'] = (bool) self::$config['enabled'];
        self::$config['require_database'] = (bool) self::$config['require_database'];
        self::$config['request_logging'] = (bool) self::$config['request_logging'];
        // PHMO always keeps the latest 90 UTC calendar days.
        self::$config['retention_days'] = self::RETENTION_DAYS;
        self::$config['max_file_bytes'] = max(1024 * 1024, min(100 * 1024 * 1024, (int) self::$config['max_file_bytes']));
        self::$config['health_route'] = self::route((string) self::$config['health_route'], '/health');
        self::$config['ready_route'] = self::route((string) self::$config['ready_route'], '/ready');
        self::$configured = true;

        if (self::$config['enabled']) {
            self::initializeRequest();
        }

        return self::$config;
    }

    public static function config(): array
    {
        return self::$configured ? self::$config : self::configure();
    }

    public static function requestId(): string
    {
        if (self::$requestId === '') {
            self::initializeRequest();
        }
        return self::$requestId;
    }

    public static function traceId(): string
    {
        if (self::$traceId === '') {
            self::initializeRequest();
        }
        return self::$traceId;
    }

    public static function isProbeRequest(): bool
    {
        $cfg = self::config();
        if (!$cfg['enabled']) {
            return false;
        }
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
        $basePath = class_exists('PHRO', false) && method_exists('PHRO', 'root')
            ? (string) (parse_url((string) PHRO::root(), PHP_URL_PATH) ?: '')
            : '';
        if ($basePath !== '' && $basePath !== '/' && str_starts_with($path, rtrim($basePath, '/') . '/')) {
            $path = substr($path, strlen(rtrim($basePath, '/'))) ?: '/';
        }
        $path = '/' . trim($path, '/');
        return in_array($path, [$cfg['health_route'], $cfg['ready_route']], true);
    }

    public static function registerRoutes(): void
    {
        $cfg = self::config();
        if (!$cfg['enabled'] || self::$routesRegistered || !class_exists('PHRO')) {
            return;
        }

        PHRO::get($cfg['health_route'], static function () {
            self::respond(false);
        })->name('phmo.health')
            ->header('Cache-Control', 'no-store, private')
            ->disallow();

        PHRO::get($cfg['ready_route'], static function () {
            self::respond(true);
        })->name('phmo.ready')
            ->header('Cache-Control', 'no-store, private')
            ->disallow();

        self::$routesRegistered = true;
    }

    /**
     * Builds a bounded log report suitable for dashboards and local tooling.
     */
    public static function report(
        ?string $date = null,
        int $limit = 500,
        string $level = '',
        string $search = ''
    ): array {
        $date = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : gmdate('Y-m-d');
        $limit = max(25, min(2000, $limit));
        $level = strtolower(trim($level));
        $allowedLevels = ['debug', 'info', 'notice', 'warning', 'error', 'critical'];
        if (!in_array($level, $allowedLevels, true)) {
            $level = '';
        }
        $search = trim($search);
        $records = [];
        $levels = array_fill_keys($allowedLevels, 0);
        $events = [];
        $issues = [];
        $total = 0;
        $requestFailures = 0;

        foreach (self::logFiles($date) as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            while (($line = fgets($handle)) !== false) {
                $record = json_decode($line, true);
                if (!is_array($record)) {
                    continue;
                }
                $total++;
                $recordLevel = strtolower((string) ($record['level'] ?? 'info'));
                $recordEvent = (string) ($record['event'] ?? 'application.event');
                $context = is_array($record['context'] ?? null) ? $record['context'] : [];
                $levels[$recordLevel] = ($levels[$recordLevel] ?? 0) + 1;
                $events[$recordEvent] = ($events[$recordEvent] ?? 0) + 1;
                if ((int) ($context['status'] ?? 0) >= 400) {
                    $requestFailures++;
                }

                if (in_array($recordLevel, ['warning', 'error', 'critical'], true)) {
                    $error = is_array($context['error'] ?? null) ? $context['error'] : [];
                    $message = (string) ($context['message'] ?? $error['message'] ?? $recordEvent);
                    $errorFile = (string) ($context['file'] ?? $error['file'] ?? '');
                    $errorLine = (int) ($context['line'] ?? $error['line'] ?? 0);
                    $issueKey = hash('sha256', $recordLevel . '|' . $recordEvent . '|' . $message . '|' . $errorFile . '|' . $errorLine);
                    if (!isset($issues[$issueKey])) {
                        $issues[$issueKey] = [
                            'level' => $recordLevel,
                            'event' => $recordEvent,
                            'message' => $message,
                            'file' => $errorFile,
                            'line' => $errorLine,
                            'count' => 0,
                            'last_seen' => (string) ($record['timestamp'] ?? ''),
                        ];
                    }
                    $issues[$issueKey]['count']++;
                    $issues[$issueKey]['last_seen'] = (string) ($record['timestamp'] ?? '');
                }

                $matchesLevel = $level === '' || $recordLevel === $level;
                $matchesSearch = $search === ''
                    || stripos((string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $search) !== false;
                if ($matchesLevel && $matchesSearch) {
                    $records[] = $record;
                    if (count($records) > $limit) {
                        array_shift($records);
                    }
                }
            }
            fclose($handle);
        }

        arsort($events);
        usort($issues, static fn(array $left, array $right): int =>
            ($right['count'] <=> $left['count']) ?: strcmp($right['last_seen'], $left['last_seen'])
        );

        return [
            'date' => $date,
            'total' => $total,
            'problems' => array_sum(array_intersect_key($levels, array_flip(['warning', 'error', 'critical']))),
            'request_failures' => $requestFailures,
            'levels' => $levels,
            'events' => array_slice($events, 0, 12, true),
            'issues' => array_slice($issues, 0, 100),
            'records' => array_reverse($records),
            'filters' => ['level' => $level, 'search' => $search, 'limit' => $limit],
        ];
    }

    public static function health(bool $withDependencies = false): array
    {
        $checks = [];
        $ready = true;

        if ($withDependencies) {
            $phls = class_exists('PHLS') ? PHLS::checker(false) : ['status' => false];
            $database = class_exists('PHDB') && method_exists('PHDB', 'checker')
                ? PHDB::checker()
                : ['status' => false, 'configured' => false];

            $dbConfigured = array_key_exists('configured', $database)
                ? (bool) $database['configured']
                : (bool) ($database['status'] ?? false);
            $requireDb = !empty(self::config()['require_database']) || $dbConfigured;
            $database['configured'] = $dbConfigured;
            $database['required'] = $requireDb;

            $checks = [
                'phls' => self::publicCheck($phls),
                'database' => self::publicCheck($database),
            ];
            $dbReady = !$requireDb || (bool) ($database['status'] ?? false);
            $ready = (bool) ($phls['status'] ?? false) && $dbReady;
        }

        return [
            'status' => $ready ? 'ok' : 'not_ready',
            'ready' => $ready,
            'time' => gmdate('c'),
            'request_id' => self::requestId(),
            'trace_id' => self::traceId(),
            'checks' => $checks,
        ];
    }

    /**
     * Returns today's request metrics by reading PHMO's own structured logs.
     * It performs no writes and is deliberately not exposed as a public route.
     */
    public static function metrics(?string $date = null): array
    {
        $date = $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : gmdate('Y-m-d');
        $files = self::logFiles($date);
        $requests = 0;
        $errors = 0;
        $latencies = [];

        foreach ($files as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }
            while (($line = fgets($handle)) !== false) {
                $record = json_decode($line, true);
                if (!is_array($record) || ($record['event'] ?? '') !== 'request.completed') {
                    continue;
                }
                $requests++;
                $status = (int) ($record['context']['status'] ?? 0);
                if ($status >= 500) {
                    $errors++;
                }
                $latencies[] = (float) ($record['context']['latency_ms'] ?? 0);
            }
            fclose($handle);
        }

        sort($latencies, SORT_NUMERIC);
        $average = $latencies ? array_sum($latencies) / count($latencies) : 0.0;
        $p95Index = $latencies ? (int) ceil(count($latencies) * 0.95) - 1 : 0;

        return [
            'date' => $date,
            'requests' => $requests,
            'errors' => $errors,
            'error_rate' => $requests > 0 ? round(($errors / $requests) * 100, 4) : 0.0,
            'latency_ms' => [
                'average' => round($average, 2),
                'p95' => round($latencies[$p95Index] ?? 0, 2),
                'max' => round($latencies ? max($latencies) : 0, 2),
            ],
        ];
    }

    public static function log(string $level, string $event, array $context = []): bool
    {
        $cfg = self::config();
        if (!$cfg['enabled']) {
            return false;
        }

        $level = strtolower(trim($level));
        if (!in_array($level, ['debug', 'info', 'notice', 'warning', 'error', 'critical'], true)) {
            $level = 'info';
        }

        $record = [
            'timestamp' => gmdate('c'),
            'level' => $level,
            'event' => preg_replace('/[^a-z0-9._-]+/i', '.', trim($event)) ?: 'application.event',
            'request_id' => self::requestId(),
            'trace_id' => self::traceId(),
            'context' => self::sanitize($context),
        ];
        $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return false;
        }

        try {
            $file = self::logFile();
            $lock = @fopen(dirname($file) . DIRECTORY_SEPARATOR . '.phmo.lock', 'c');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                if (is_resource($lock)) {
                    fclose($lock);
                }
                return false;
            }
            try {
                self::rotate($file);
                $written = @file_put_contents($file, $json . PHP_EOL, FILE_APPEND | LOCK_EX);
                if ($written !== false) {
                    @chmod($file, 0640);
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            self::prune();
            return $written !== false;
        } catch (\Throwable $ignored) {
            return false;
        }
    }

    private static function initializeRequest(): void
    {
        if (self::$startedAt <= 0) {
            self::$startedAt = isset($_SERVER['REQUEST_TIME_FLOAT'])
                ? (float) $_SERVER['REQUEST_TIME_FLOAT']
                : microtime(true);
        }

        if (self::$requestId === '') {
            $incoming = trim((string) ($_SERVER['HTTP_X_REQUEST_ID'] ?? ''));
            self::$requestId = self::validId($incoming, 8, 128) ? $incoming : bin2hex(random_bytes(16));
        }

        if (self::$traceId === '') {
            $traceParent = trim((string) ($_SERVER['HTTP_TRACEPARENT'] ?? ''));
            if (preg_match('/^[\da-f]{2}-([\da-f]{32})-[\da-f]{16}-[\da-f]{2}$/i', $traceParent, $match)
                && $match[1] !== str_repeat('0', 32)) {
                self::$traceId = strtolower($match[1]);
            } else {
                self::$traceId = bin2hex(random_bytes(16));
            }
        }

        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('X-Request-ID: ' . self::$requestId);
            header('X-Trace-ID: ' . self::$traceId);
        }

        if (!self::$shutdownRegistered) {
            register_shutdown_function([self::class, 'finishRequest']);
            self::$shutdownRegistered = true;
        }
    }

    public static function finishRequest(): void
    {
        $cfg = self::config();
        if (!$cfg['enabled'] || !$cfg['request_logging'] || PHP_SAPI === 'cli') {
            return;
        }

        $status = http_response_code();
        if (!is_int($status) || $status < 100) {
            $status = 200;
        }
        $lastError = error_get_last();
        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];
        if (is_array($lastError) && in_array((int) ($lastError['type'] ?? 0), $fatalTypes, true)) {
            $status = max(500, $status);
        }

        self::log($status >= 500 ? 'error' : 'info', 'request.completed', [
            'method' => strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            'path' => parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/',
            'status' => $status,
            'latency_ms' => round((microtime(true) - self::$startedAt) * 1000, 2),
            'memory_peak_bytes' => memory_get_peak_usage(true),
            'fatal' => $status >= 500 && is_array($lastError),
            'error' => $status >= 500 && is_array($lastError) ? [
                'type' => (int) ($lastError['type'] ?? 0),
                'message' => (string) ($lastError['message'] ?? 'Fatal PHP error'),
                'file' => (string) ($lastError['file'] ?? ''),
                'line' => (int) ($lastError['line'] ?? 0),
            ] : null,
        ]);
    }

    private static function renderDashboard(bool $emitHeaders = true, ?array $precomputedMetrics = null): string
    {
        $date = trim((string) ($_GET['date'] ?? gmdate('Y-m-d')));
        $level = trim((string) ($_GET['level'] ?? ''));
        $search = trim((string) ($_GET['search'] ?? ''));
        $limit = (int) ($_GET['limit'] ?? 500);
        $report = self::report($date, $limit, $level, $search);
        $metrics = ($precomputedMetrics !== null && $report['date'] === gmdate('Y-m-d'))
            ? $precomputedMetrics
            : self::metrics($report['date']);
        $escape = static fn($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $levelOptions = '<option value="">All levels</option>';
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $option) {
            $selected = $report['filters']['level'] === $option ? ' selected' : '';
            $levelOptions .= '<option value="' . $option . '"' . $selected . '>' . ucfirst($option) . '</option>';
        }
        $limitOptions = '';
        foreach ([100, 250, 500, 1000, 2000] as $option) {
            $selected = $report['filters']['limit'] === $option ? ' selected' : '';
            $limitOptions .= '<option value="' . $option . '"' . $selected . '>' . $option . '</option>';
        }
        if (!in_array($report['filters']['limit'], [100, 250, 500, 1000, 2000], true)) {
            $limitOptions = '<option value="' . (int) $report['filters']['limit'] . '" selected>'
                . (int) $report['filters']['limit'] . '</option>' . $limitOptions;
        }

        $issueRows = '';
        $issueCards = '';
        foreach ($report['issues'] as $issue) {
            $location = $issue['file'] !== ''
                ? $escape($issue['file']) . ($issue['line'] > 0 ? ':' . $issue['line'] : '')
                : 'No source location recorded';
            $issueRows .= '<tr><td><span class="badge ' . $escape($issue['level']) . '">'
                . $escape($issue['level']) . '</span></td><td><strong>' . $escape($issue['message'])
                . '</strong><small>' . $escape($issue['event']) . '</small></td><td><code>' . $location
                . '</code></td><td class="number">' . (int) $issue['count'] . '</td><td>'
                . $escape($issue['last_seen']) . '</td></tr>';
            $issueCards .= '<article class="issue-card"><div class="issue-card-head"><span class="badge '
                . $escape($issue['level']) . '">' . $escape($issue['level']) . '</span><strong class="issue-count">×'
                . (int) $issue['count'] . '</strong></div><h3>' . $escape($issue['message'])
                . '</h3><small>' . $escape($issue['event']) . '</small><dl><div><dt>File and line</dt><dd><code>'
                . $location . '</code></dd></div><div><dt>Last seen</dt><dd>'
                . $escape($issue['last_seen']) . '</dd></div></dl></article>';
        }
        if ($issueRows === '') {
            $issueRows = '<tr><td colspan="5" class="empty">No warning, error, or critical log found.</td></tr>';
            $issueCards = '<div class="empty">No warning, error, or critical log found.</div>';
        }

        $pageSize = 20;
        $totalRecords = count($report['records']);
        $initialSlice = array_slice($report['records'], 0, $pageSize);
        $recordRows = '';
        foreach ($initialSlice as $record) {
            $context = is_array($record['context'] ?? null) ? $record['context'] : [];
            $error = is_array($context['error'] ?? null) ? $context['error'] : [];
            $file = (string) ($context['file'] ?? $error['file'] ?? '');
            $line = (int) ($context['line'] ?? $error['line'] ?? 0);
            $location = $file !== '' ? $file . ($line > 0 ? ':' . $line : '') : '—';
            $json = json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $recordRows .= '<tr><td>' . $escape($record['timestamp'] ?? '') . '</td><td><span class="badge '
                . $escape($record['level'] ?? 'info') . '">' . $escape($record['level'] ?? 'info')
                . '</span></td><td><strong>' . $escape($record['event'] ?? '') . '</strong><small>request '
                . $escape($record['request_id'] ?? '') . ' · trace ' . $escape($record['trace_id'] ?? '')
                . '</small></td><td><code>' . $escape($location) . '</code></td><td><details><summary>Details</summary><pre>'
                . $escape($json === false ? '{}' : $json) . '</pre></details></td></tr>';
        }
        if ($recordRows === '') {
            $recordRows = '<tr><td colspan="5" class="empty">No log matches the selected filters.</td></tr>';
        }
        $initRecordsJson = json_encode(
            $report['records'],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
        if ($initRecordsJson === false) {
            $initRecordsJson = '[]';
        }
        $initShownEnd = count($initialSlice);
        $initShownStart = $initShownEnd > 0 ? 1 : 0;
        $initTotalPages = max(1, (int) ceil($totalRecords / $pageSize));

        $eventRows = '';
        foreach ($report['events'] as $event => $count) {
            $eventRows .= '<li><code>' . $escape($event) . '</code><strong>' . (int) $count . '</strong></li>';
        }
        if ($eventRows === '') {
            $eventRows = '<li class="empty">No event recorded.</li>';
        }

        if ($emitHeaders && !headers_sent()) {
            header_remove('Cache-Control');
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store, private, max-age=0, must-revalidate', true);
            header('Pragma: no-cache');
            header('X-Robots-Tag: noindex, nofollow, noarchive');
            header("Content-Security-Policy: default-src 'none'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; connect-src 'self' https://ntfy.sh https://cdn.jsdelivr.net https://globe.gl; img-src 'self' data: https:; form-action 'self'; base-uri 'none'; frame-ancestors 'self'");
        }

        $dateValue = $escape($report['date']);
        $searchValue = $escape($report['filters']['search']);
        $generated = $escape(gmdate('Y-m-d H:i:s') . ' UTC');
        $total = (int) $report['total'];
        $problems = (int) $report['problems'];
        $failures = (int) $report['request_failures'];
        $requests = (int) ($metrics['requests'] ?? 0);
        $errorRate = $escape($metrics['error_rate'] ?? 0);
        $average = $escape($metrics['latency_ms']['average'] ?? 0);
        $p95 = $escape($metrics['latency_ms']['p95'] ?? 0);

        $dashScopeCss = '';
        if ($emitHeaders) {
            $dashScopeCss = ":root{color-scheme:dark;--bg:#070b14;--panel:#111827;--line:#263247;--text:#e5edf8;--muted:#8da0b8;--blue:#60a5fa;--green:#34d399;--yellow:#fbbf24;--red:#fb7185}*{box-sizing:border-box}body{margin:0;background:radial-gradient(circle at top,#13213a 0,#070b14 42%);color:var(--text);font:14px/1.5 Inter,ui-sans-serif,system-ui,-apple-system,\"Segoe UI\",sans-serif}";
        } else {
            $dashScopeCss = "#pane-monitor{--bg:#070b14;--panel:#111827;--line:#263247;--text:#e5edf8;--muted:#8da0b8;--blue:#60a5fa;--green:#34d399;--yellow:#fbbf24;--red:#fb7185;color:var(--text);font:14px/1.5 Inter,ui-sans-serif,system-ui,-apple-system,\"Segoe UI\",sans-serif}#pane-monitor *{box-sizing:border-box}";
        }
        $dashBodyCss = ".wrap{width:min(1500px,calc(100% - 32px));margin:auto;padding:28px 0 60px}header{display:flex;align-items:end;justify-content:space-between;gap:20px;margin-bottom:20px}h1{margin:0;font-size:30px;letter-spacing:-.03em}h1 span{color:var(--blue)}.muted,small{display:block;color:var(--muted)}.cards{display:grid;grid-template-columns:repeat(6,minmax(140px,1fr));gap:12px}.card,.panel{background:rgba(17,24,39,.88);border:1px solid var(--line);box-shadow:0 18px 45px rgba(0,0,0,.22);border-radius:15px}.card{padding:16px}.card strong{display:block;font-size:25px;margin-top:5px}.card.problem strong{color:var(--red)}.card.good strong{color:var(--green)}form{display:grid;grid-template-columns:160px 160px minmax(220px,1fr) 110px auto;gap:10px;margin:18px 0}.input,button{border:1px solid var(--line);border-radius:10px;background:#0b1220;color:var(--text);padding:11px 12px}button{cursor:pointer;background:#2563eb;border-color:#3b82f6;font-weight:700}.grid{display:grid;grid-template-columns:minmax(0,3fr) minmax(250px,1fr);gap:14px}.panel{overflow:hidden;margin-top:14px}.panel h2{font-size:16px;margin:0;padding:15px 17px;border-bottom:1px solid var(--line)}.scroll{overflow:auto;max-height:560px}table{width:100%;border-collapse:collapse;min-width:900px}th,td{text-align:left;padding:11px 13px;border-bottom:1px solid rgba(38,50,71,.72);vertical-align:top}th{position:sticky;top:0;background:#172033;color:#aebdd0;font-size:12px;text-transform:uppercase;z-index:1}.badge{display:inline-block;padding:3px 8px;border-radius:999px;background:#243047;font-size:11px;text-transform:uppercase;font-weight:800}.badge.warning{color:#111827;background:var(--yellow)}.badge.error,.badge.critical{color:#fff;background:#be123c}.badge.info{color:#07111f;background:var(--blue)}.badge.notice{color:#07111f;background:#a78bfa}.badge.debug{color:#07111f;background:#94a3b8}.number{text-align:center;font-size:18px;font-weight:800}code{overflow-wrap:anywhere;color:#bfd7f5}details{min-width:105px}summary{cursor:pointer;color:var(--blue)}pre{white-space:pre-wrap;word-break:break-word;max-width:700px;color:#cbd5e1;background:#050914;border:1px solid var(--line);padding:12px;border-radius:8px}.events{list-style:none;padding:5px 15px 14px;margin:0}.events li{display:flex;justify-content:space-between;gap:12px;padding:10px 2px;border-bottom:1px solid var(--line)}.empty{text-align:center;color:var(--muted);padding:28px}@media(max-width:1000px){.cards{grid-template-columns:repeat(3,1fr)}.grid{grid-template-columns:1fr}form{grid-template-columns:1fr 1fr}.search{grid-column:1/-1}}@media(max-width:600px){.wrap{width:min(100% - 18px,1500px);padding-top:18px}header{align-items:start;flex-direction:column}.cards{grid-template-columns:1fr 1fr}form{grid-template-columns:1fr}.search{grid-column:auto}}.panel,.grid{min-width:0}.scroll{max-width:100%}.problem-desktop{display:none}.problem-cards{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;padding:14px;max-height:640px;overflow:auto}.issue-card{min-width:0;padding:14px;background:#0b1220;border:1px solid var(--line);border-radius:12px}.issue-card-head{display:flex;align-items:center;justify-content:space-between;gap:12px}.issue-count{color:var(--red);font-size:16px}.issue-card h3{margin:10px 0 3px;font-size:15px;line-height:1.4;overflow-wrap:anywhere}.issue-card dl{display:grid;gap:9px;margin:13px 0 0}.issue-card dl div{min-width:0}.issue-card dt{color:var(--muted);font-size:11px;text-transform:uppercase;letter-spacing:.04em}.issue-card dd{min-width:0;margin:2px 0 0;overflow-wrap:anywhere}@media(max-width:1000px){.grid{grid-template-columns:minmax(0,1fr)}}@media(max-width:760px){.problem-cards{grid-template-columns:minmax(0,1fr);gap:10px;padding:12px}}@media(max-width:600px){.cards{grid-template-columns:repeat(2,minmax(0,1fr))}form{grid-template-columns:minmax(0,1fr)}}";
        if (!$emitHeaders) {
            $dashBodyCss = (string) preg_replace_callback('/((?:^|\}|\{)\s*)([^{}@]+)\{/', static function (array $m): string {
                $parts = array_map(static function (string $part): string {
                    $part = trim($part);
                    return $part === '' ? '' : '#pane-monitor ' . $part;
                }, explode(',', $m[2]));
                return $m[1] . implode(',', array_filter($parts, static fn(string $s): bool => $s !== '')) . '{';
            }, $dashBodyCss);
        }
        $html = <<<HTML
<style>
{$dashScopeCss}{$dashBodyCss}</style>
<main class="wrap">
<header><div><h1><span>PHMO</span> Monitor</h1><p class="muted">Debug-only structured logs, failures and request performance.</p></div><span class="muted" id="phmo-mon-generated">Generated {$generated}</span></header>
<section class="cards">
<article class="card"><span class="muted">Log records</span><strong id="phmo-val-total">{$total}</strong></article>
<article class="card problem"><span class="muted">Problems</span><strong id="phmo-val-problems">{$problems}</strong></article>
<article class="card"><span class="muted">HTTP ≥ 400</span><strong id="phmo-val-failures">{$failures}</strong></article>
<article class="card good"><span class="muted">Requests</span><strong id="phmo-val-requests">{$requests}</strong></article>
<article class="card"><span class="muted">Error rate</span><strong id="phmo-val-error-rate">{$errorRate}%</strong></article>
<article class="card"><span class="muted">Latency avg / p95</span><strong id="phmo-val-latency">{$average} / {$p95}</strong><small>milliseconds</small></article>
</section>
<form id="phmo-monitor-filter-form" method="post"><input class="input" type="date" name="date" id="phmo-f-date" value="{$dateValue}"><select class="input" name="level" id="phmo-f-level">{$levelOptions}</select><input class="input search" name="search" id="phmo-f-search" value="{$searchValue}" placeholder="Search message, event, file, request ID…"><select class="input" name="limit" id="phmo-f-limit">{$limitOptions}</select><button type="submit" id="phmo-f-submit">Apply filters</button></form>
<section class="grid"><article class="panel"><h2>Problem groups</h2><div class="scroll problem-desktop"><table><thead><tr><th>Level</th><th>Problem</th><th>File and line</th><th>Count</th><th>Last seen</th></tr></thead><tbody id="phmo-issue-rows">{$issueRows}</tbody></table></div><div class="problem-cards" id="phmo-issue-cards">{$issueCards}</div></article><aside class="panel"><h2>Top events</h2><ul class="events" id="phmo-event-rows">{$eventRows}</ul></aside></section>
<section class="panel"><h2>Recent structured records</h2><div class="scroll"><table><thead><tr><th>Time</th><th>Level</th><th>Event / IDs</th><th>File and line</th><th>Context</th></tr></thead><tbody id="phmo-record-rows">{$recordRows}</tbody></table></div><div class="phmo-pagination" id="phmo-rec-pager"><span class="phmo-page-info" id="phmo-rec-info">Showing {$initShownStart}–{$initShownEnd} of {$totalRecords}</span><div class="phmo-page-controls"><label class="phmo-per-page">Rows <select id="phmo-rec-size" class="input"><option value="10">10</option><option value="20" selected>20</option><option value="50">50</option><option value="100">100</option></select></label><button type="button" class="phmo-pg-btn" id="phmo-pg-prev">Prev</button><span class="phmo-pg-num" id="phmo-rec-page-label">1 / {$initTotalPages}</span><button type="button" class="phmo-pg-btn" id="phmo-pg-next">Next</button></div></div></section>
</main>
<script id="phmo-init-records" type="application/json">{$initRecordsJson}</script>
<script>
(() => {
  var initEl = document.getElementById('phmo-init-records');
  var allRecords = [];
  try { allRecords = JSON.parse(initEl ? initEl.textContent : '[]') || []; } catch (_) { allRecords = []; }
  var currentPage = 1;
  var pageSize = 20;

  var esc = function (v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
    });
  };

  function renderRecordsPage() {
    var tbody = document.getElementById('phmo-record-rows');
    var info = document.getElementById('phmo-rec-info');
    var lbl = document.getElementById('phmo-rec-page-label');
    var prevBtn = document.getElementById('phmo-pg-prev');
    var nextBtn = document.getElementById('phmo-pg-next');
    if (!tbody) return;

    var total = allRecords.length;
    var totalPages = Math.max(1, Math.ceil(total / pageSize));
    if (currentPage > totalPages) currentPage = totalPages;
    if (currentPage < 1) currentPage = 1;

    var startIdx = (currentPage - 1) * pageSize;
    var slice = allRecords.slice(startIdx, startIdx + pageSize);

    if (slice.length === 0) {
      tbody.innerHTML = '<tr><td colspan="5" class="empty">No log matches the selected filters.</td></tr>';
    } else {
      tbody.innerHTML = slice.map(function (rec) {
        var ctx = rec && typeof rec.context === 'object' && rec.context !== null ? rec.context : {};
        var err = ctx && typeof ctx.error === 'object' && ctx.error !== null ? ctx.error : {};
        var file = String(ctx.file || err.file || '');
        var line = Number(ctx.line || err.line || 0);
        var loc = file !== '' ? (file + (line > 0 ? ':' + line : '')) : '—';
        var lvl = String(rec.level || 'info');
        var json = '{}';
        try { json = JSON.stringify(ctx, null, 2) || '{}'; } catch (_) {}
        return '<tr><td>' + esc(rec.timestamp || '') + '</td>'
          + '<td><span class="badge ' + esc(lvl) + '">' + esc(lvl) + '</span></td>'
          + '<td><strong>' + esc(rec.event || '') + '</strong><small>request ' + esc(rec.request_id || '') + ' · trace ' + esc(rec.trace_id || '') + '</small></td>'
          + '<td><code>' + esc(loc) + '</code></td>'
          + '<td><details><summary>Details</summary><pre>' + esc(json) + '</pre></details></td></tr>';
      }).join('');
    }

    var shownStart = slice.length > 0 ? (startIdx + 1) : 0;
    var shownEnd = startIdx + slice.length;
    if (info) info.textContent = 'Showing ' + shownStart + '–' + shownEnd + ' of ' + total;
    if (lbl) lbl.textContent = currentPage + ' / ' + totalPages;
    if (prevBtn) prevBtn.disabled = currentPage <= 1;
    if (nextBtn) nextBtn.disabled = currentPage >= totalPages;
  }

  function renderMonitorReport(payload) {
    if (!payload || !payload.report) return;
    var rep = payload.report;
    var met = payload.metrics || {};
    var genEl = document.getElementById('phmo-mon-generated');
    if (genEl && payload.generated) genEl.textContent = 'Generated ' + payload.generated;

    var setText = function (id, val) {
      var el = document.getElementById(id);
      if (el) el.textContent = String(val);
    };
    setText('phmo-val-total', rep.total ?? 0);
    setText('phmo-val-problems', rep.problems ?? 0);
    setText('phmo-val-failures', rep.request_failures ?? 0);
    setText('phmo-val-requests', met.requests ?? 0);
    setText('phmo-val-error-rate', (met.error_rate ?? 0) + '%');
    var lat = met.latency_ms || {};
    setText('phmo-val-latency', (lat.average ?? 0) + ' / ' + (lat.p95 ?? 0));

    var issues = Array.isArray(rep.issues) ? rep.issues : [];
    var issueTbody = document.getElementById('phmo-issue-rows');
    var issueCardsEl = document.getElementById('phmo-issue-cards');
    if (issues.length === 0) {
      if (issueTbody) issueTbody.innerHTML = '<tr><td colspan="5" class="empty">No warning, error, or critical log found.</td></tr>';
      if (issueCardsEl) issueCardsEl.innerHTML = '<div class="empty">No warning, error, or critical log found.</div>';
    } else {
      if (issueTbody) {
        issueTbody.innerHTML = issues.map(function (it) {
          var loc = it.file ? (it.file + (Number(it.line) > 0 ? ':' + it.line : '')) : 'No source location recorded';
          return '<tr><td><span class="badge ' + esc(it.level) + '">' + esc(it.level) + '</span></td>'
            + '<td><strong>' + esc(it.message) + '</strong><small>' + esc(it.event) + '</small></td>'
            + '<td><code>' + esc(loc) + '</code></td>'
            + '<td class="number">' + esc(it.count) + '</td>'
            + '<td>' + esc(it.last_seen) + '</td></tr>';
        }).join('');
      }
      if (issueCardsEl) {
        issueCardsEl.innerHTML = issues.map(function (it) {
          var loc = it.file ? (it.file + (Number(it.line) > 0 ? ':' + it.line : '')) : 'No source location recorded';
          return '<article class="issue-card"><div class="issue-card-head"><span class="badge ' + esc(it.level) + '">' + esc(it.level) + '</span><strong class="issue-count">×' + esc(it.count) + '</strong></div>'
            + '<h3>' + esc(it.message) + '</h3><small>' + esc(it.event) + '</small>'
            + '<dl><div><dt>File and line</dt><dd><code>' + esc(loc) + '</code></dd></div>'
            + '<div><dt>Last seen</dt><dd>' + esc(it.last_seen) + '</dd></div></dl></article>';
        }).join('');
      }
    }

    var evList = document.getElementById('phmo-event-rows');
    var events = rep.events && typeof rep.events === 'object' ? Object.entries(rep.events) : [];
    if (evList) {
      evList.innerHTML = events.length === 0
        ? '<li class="empty">No event recorded.</li>'
        : events.map(function (pair) {
            return '<li><code>' + esc(pair[0]) + '</code><strong>' + esc(pair[1]) + '</strong></li>';
          }).join('');
    }

    allRecords = Array.isArray(rep.records) ? rep.records : [];
    currentPage = 1;
    renderRecordsPage();
  }

  var sizeSel = document.getElementById('phmo-rec-size');
  var prevBtn = document.getElementById('phmo-pg-prev');
  var nextBtn = document.getElementById('phmo-pg-next');
  if (sizeSel) sizeSel.addEventListener('change', function () {
    pageSize = Math.max(10, parseInt(sizeSel.value, 10) || 20);
    currentPage = 1;
    renderRecordsPage();
  });
  if (prevBtn) prevBtn.addEventListener('click', function () {
    if (currentPage > 1) { currentPage--; renderRecordsPage(); }
  });
  if (nextBtn) nextBtn.addEventListener('click', function () {
    var totalPages = Math.max(1, Math.ceil(allRecords.length / pageSize));
    if (currentPage < totalPages) { currentPage++; renderRecordsPage(); }
  });

  var form = document.getElementById('phmo-monitor-filter-form');
  var submitBtn = document.getElementById('phmo-f-submit');
  if (form) {
    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      if (submitBtn) { submitBtn.disabled = true; submitBtn.textContent = 'Applying...'; }
      try {
        var fd = new URLSearchParams();
        fd.set('action', 'monitor_filter');
        fd.set('date', (document.getElementById('phmo-f-date') || {}).value || '');
        fd.set('level', (document.getElementById('phmo-f-level') || {}).value || '');
        fd.set('search', (document.getElementById('phmo-f-search') || {}).value || '');
        fd.set('limit', (document.getElementById('phmo-f-limit') || {}).value || '500');
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        var headers = { 'Content-Type': 'application/x-www-form-urlencoded' };
        if (csrfMeta && csrfMeta.content) headers['X-CSRF-Token'] = csrfMeta.content;
        var res = await fetch(window.location.pathname, { method: 'POST', headers: headers, body: fd.toString() });
        var data = await res.json();
        if (data && data.ok) renderMonitorReport(data);
      } catch (err) {
        console.error('Monitor filter request failed:', err);
      } finally {
        if (submitBtn) { submitBtn.disabled = false; submitBtn.textContent = 'Apply filters'; }
      }
    });
  }

  renderRecordsPage();
})();
</script>
HTML;
        return $html;
    }

    private static function debugMode(): bool
    {
        return class_exists('PHDE') && method_exists('PHDE', 'isDebug') && PHDE::isDebug();
    }

    private static function respond(bool $withDependencies): void
    {
        $payload = self::health($withDependencies);
        http_response_code($payload['ready'] ? 200 : 503);
        header_remove('Cache-Control');
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private, max-age=0, must-revalidate', true);
        header('Pragma: no-cache');
        header('Expires: 0');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function publicCheck(array $check): array
    {
        $result = ['status' => (bool) ($check['status'] ?? false)];
        if (array_key_exists('configured', $check)) {
            $result['configured'] = (bool) $check['configured'];
        }
        if (array_key_exists('required', $check)) {
            $result['required'] = (bool) $check['required'];
        }
        if (isset($check['driver'])) {
            $result['driver'] = (string) $check['driver'];
        }
        if (isset($check['latency_ms'])) {
            $result['latency_ms'] = (float) $check['latency_ms'];
        }
        if (isset($check['integrity'])) {
            $result['integrity'] = (string) $check['integrity'];
        }
        return $result;
    }

    private static function logFile(): string
    {
        $directory = (string) self::$config['log_directory'];
        if (!is_dir($directory) && !@mkdir($directory, 0750, true) && !is_dir($directory)) {
            throw new \RuntimeException('PHMO log directory could not be created.');
        }
        self::protectLogDirectory($directory);
        return rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '.phmo-' . gmdate('Y-m-d') . '.log';
    }

    /**
     * Adds an Apache-level deny rule beside the logs. Existing protection is
     * preserved; PHMO only creates the guard when it is missing.
     */
    private static function protectLogDirectory(string $directory): void
    {
        $guard = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '.htaccess';
        if (is_file($guard)) {
            return;
        }

        $rules = "<IfModule mod_authz_core.c>\n"
            . "    Require all denied\n"
            . "</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n"
            . "    Order allow,deny\n"
            . "    Deny from all\n"
            . "</IfModule>\n"
            . "Options -Indexes\n";
        $handle = @fopen($guard, 'x');
        if ($handle === false) {
            return;
        }
        try {
            @flock($handle, LOCK_EX);
            @fwrite($handle, $rules);
            @fflush($handle);
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
        @chmod($guard, 0640);
    }

    private static function logFiles(string $date): array
    {
        $directory = rtrim((string) self::config()['log_directory'], '/\\');
        if (!is_dir($directory)) {
            return [];
        }
        $files = glob($directory . DIRECTORY_SEPARATOR . '.phmo-' . $date . '*.log');
        return is_array($files) ? $files : [];
    }

    private static function rotate(string $file): void
    {
        clearstatcache(true, $file);
        if (!is_file($file) || (int) (@filesize($file) ?: 0) < (int) self::$config['max_file_bytes']) {
            return;
        }

        $directory = dirname($file);
        $base = basename($file, '.log');
        for ($index = 1; $index <= 999; $index++) {
            $target = $directory . DIRECTORY_SEPARATOR . $base . '.' . $index . '.log';
            if (!file_exists($target)) {
                if (!@rename($file, $target)) {
                    error_log('[PHMO] Unable to rotate log file: ' . basename($file));
                }
                return;
            }
        }
        error_log('[PHMO] Log rotation segment limit reached for: ' . basename($file));
    }

    private static function prune(): void
    {
        $directory = rtrim((string) self::$config['log_directory'], '/\\');
        $resolvedDirectory = realpath($directory);
        if ($resolvedDirectory === false) {
            return;
        }

        $marker = $resolvedDirectory . DIRECTORY_SEPARATOR . '.phmo-prune';
        $markerExisted = is_file($marker);
        $markerHandle = @fopen($marker, 'c+');
        if ($markerHandle === false || !@flock($markerHandle, LOCK_EX | LOCK_NB)) {
            if (is_resource($markerHandle)) {
                @fclose($markerHandle);
            }
            return;
        }

        try {
            clearstatcache(true, $marker);
            $utcToday = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
            if ($markerExisted && (int) (@filemtime($marker) ?: 0) >= $utcToday->getTimestamp()) {
                return;
            }

            $cutoffDate = $utcToday->modify('-' . (self::RETENTION_DAYS - 1) . ' days')->format('Y-m-d');
            $cleanupSucceeded = true;
            $files = glob($resolvedDirectory . DIRECTORY_SEPARATOR . '.phmo-*.log');
            foreach (is_array($files) ? $files : [] as $file) {
                $resolvedFile = realpath($file);
                if ($resolvedFile === false
                    || dirname($resolvedFile) !== $resolvedDirectory
                    || !preg_match('/^\.phmo-(\d{4}-\d{2}-\d{2})(?:\.\d+)?\.log$/', basename($resolvedFile), $match)) {
                    continue;
                }
                if ($match[1] < $cutoffDate && !@unlink($resolvedFile)) {
                    $cleanupSucceeded = false;
                }
            }

            if ($cleanupSucceeded) {
                @ftruncate($markerHandle, 0);
                @rewind($markerHandle);
                @fwrite($markerHandle, gmdate('c'));
                @fflush($markerHandle);
                @touch($marker);
                @chmod($marker, 0600);
            }
        } finally {
            @flock($markerHandle, LOCK_UN);
            @fclose($markerHandle);
        }
    }

    private static function sanitize($value, ?string $key = null, int $depth = 0)
    {
        if ($depth > 5) {
            return '[depth-limit]';
        }
        if ($key !== null && preg_match('/pass(word)?|secret|token|authorization|cookie|api.?key|private.?key/i', $key)) {
            return '[redacted]';
        }
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $itemKey => $itemValue) {
                $clean[$itemKey] = self::sanitize($itemValue, is_string($itemKey) ? $itemKey : null, $depth + 1);
            }
            return $clean;
        }
        if (is_object($value)) {
            return self::sanitize(get_object_vars($value), $key, $depth + 1);
        }
        if (is_string($value)) {
            return function_exists('mb_substr') ? mb_substr($value, 0, 4096) : substr($value, 0, 4096);
        }
        return is_scalar($value) || $value === null ? $value : gettype($value);
    }

    private static function validId(string $value, int $minimum, int $maximum): bool
    {
        $length = strlen($value);
        return $length >= $minimum
            && $length <= $maximum
            && preg_match('/^[A-Za-z0-9._:-]+$/', $value) === 1;
    }

    private static function route(string $route, string $fallback): string
    {
        $route = '/' . trim($route, '/');
        return preg_match('~^/[a-z0-9/_-]+$~i', $route) ? $route : $fallback;
    }

    /**
     * Unified Sci-Fi DevTools Hub (Overview, Monitor, API Bar, CDN, LiveMap).
     *
     * @param string $route Endpoint route path (default '/devtool').
     * @param string|array|null $password Optional access password (required for UI + POST when set), or legacy options array.
     * @param bool|null $enabled Manual on/off override when PHDE::debug(false); when PHDE::debug(true), enabled by default.
     * @param array $options Additional optional settings.
     */
    public static function devtools(
        string $route = '/devtool',
        string|array|null $password = null,
        ?bool $enabled = null,
        array $options = []
    ): void {
        if (!class_exists('PHRO')) {
            return;
        }
        $route = self::route($route, '/devtool');
        if (is_array($password)) {
            $options = array_replace($password, $options);
            $passStr = (string) ($options['password'] ?? '');
            $explicitEnabled = array_key_exists('enabled', $options) ? (bool) $options['enabled'] : $enabled;
        } else {
            $passStr = (string) ($password ?? ($options['password'] ?? ''));
            $explicitEnabled = $enabled !== null
                ? $enabled
                : (array_key_exists('enabled', $options) ? (bool) $options['enabled'] : null);
        }

        self::$devtoolsConfigs[$route] = [
            'password' => $passStr,
            'enabled' => $explicitEnabled,
            'options' => $options,
        ];

        $isDebugBoot = class_exists('PHDE') && PHDE::isDebug();
        $enabledBoot = $isDebugBoot ? ($explicitEnabled !== false) : ($explicitEnabled === true);
        if ($enabledBoot) {
            if (!self::config()['enabled']) {
                self::configure(array_replace(self::config(), ['enabled' => true]));
            }
            self::registerRoutes();
            if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && (string) ($_GET['action'] ?? $_POST['action'] ?? '') === '') {
                $reqPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
                $dtBase = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
                $dtFull = $dtBase . '/' . ltrim($route, '/');
                $isDevtoolsVisit = ($reqPath !== '' && (str_starts_with(rtrim($reqPath, '/'), rtrim($dtFull, '/')) || rtrim($reqPath, '/') === rtrim($route, '/')));
                if (!$isDevtoolsVisit) {
                    self::recordLiveMapTraffic(
                        $route,
                        is_array($options['livemap_skip'] ?? null) ? $options['livemap_skip'] : [],
                        (int) ($options['livemap_limit'] ?? 10),
                        (int) ($options['livemap_time'] ?? 60 * 24)
                    );
                }
            }
        }

        if (!empty(self::$devtoolsRoutesBound[$route])) {
            return;
        }
        self::$devtoolsRoutesBound[$route] = true;

        $checkAuth = static function () use ($route): array {
            $cfg = self::$devtoolsConfigs[$route] ?? ['password' => '', 'enabled' => null, 'options' => []];
            $isDebug = class_exists('PHDE') && PHDE::isDebug();
            $explicit = $cfg['enabled'] ?? null;
            $active = $isDebug ? ($explicit !== false) : ($explicit === true);
            if (!$active) {
                http_response_code(404);
                echo 'Not Found';
                exit;
            }
            $pass = (string) ($cfg['password'] ?? '');
            $sessionKey = 'phmo_devtools_auth_' . md5($route);
            $sigKey = 'phmo_devtools_sig_' . md5($route);
            if ($pass !== '') {
                if (session_status() !== PHP_SESSION_ACTIVE) {
                    @session_start();
                }
                $expectedSig = hash('sha256', $pass);
                $headerPass = (string) ($_SERVER['HTTP_X_DEVTOOLS_PASS'] ?? '');
                $postPass = isset($_POST['phmo_pass']) ? (string) $_POST['phmo_pass'] : '';
                if ($headerPass !== '') {
                    if (hash_equals($pass, $headerPass)) {
                        if (session_status() === PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
                            @session_regenerate_id(true);
                        }
                        $_SESSION[$sessionKey] = true;
                        $_SESSION[$sigKey] = $expectedSig;
                        $_SESSION['phmo_devtools_unlocked'] = true;
                        return ['ok' => true, 'error' => '', 'isDebug' => $isDebug, 'hasPassword' => true];
                    }
                    $_SESSION['phmo_devtools_unlocked'] = false;
                    return ['ok' => false, 'error' => 'INVALID_ACCESS_KEY', 'isDebug' => $isDebug, 'hasPassword' => true];
                }
                if ($postPass !== '') {
                    if (hash_equals($pass, $postPass)) {
                        if (session_status() === PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') {
                            @session_regenerate_id(true);
                        }
                        $_SESSION[$sessionKey] = true;
                        $_SESSION[$sigKey] = $expectedSig;
                        $_SESSION['phmo_devtools_unlocked'] = true;
                        return ['ok' => true, 'error' => '', 'isDebug' => $isDebug, 'hasPassword' => true];
                    }
                    $_SESSION['phmo_devtools_unlocked'] = false;
                    return ['ok' => false, 'error' => 'INVALID_ACCESS_KEY', 'isDebug' => $isDebug, 'hasPassword' => true];
                }
                if (
                    empty($_SESSION[$sessionKey])
                    || empty($_SESSION[$sigKey])
                    || !hash_equals($expectedSig, (string) $_SESSION[$sigKey])
                ) {
                    $_SESSION['phmo_devtools_unlocked'] = false;
                    return ['ok' => false, 'error' => '', 'isDebug' => $isDebug, 'hasPassword' => true];
                }
                $_SESSION['phmo_devtools_unlocked'] = true;
            }
            return ['ok' => true, 'error' => '', 'isDebug' => $isDebug, 'hasPassword' => ($pass !== '')];
        };

        $collectOverview = static function () use ($route): array {
            $isDebug = class_exists('PHDE') && PHDE::isDebug();
            $today = gmdate('Y-m-d');
            $health = method_exists(self::class, 'health') ? self::health(true) : ['status' => 'unknown', 'ready' => false, 'checks' => []];
            $metrics = method_exists(self::class, 'metrics') ? self::metrics($today) : [];
            $rep = method_exists(self::class, 'report') ? self::report($today, 25) : ['total' => 0, 'problems' => 0, 'request_failures' => 0];
            $phevCfg = class_exists('PHEV') ? PHEV::clientConfig() : ['enabled' => false, 'transport' => null];
            $phfyCfg = class_exists('PHFY') && method_exists('PHFY', 'config') ? PHFY::config() : ['enabled' => false];
            $phroRoutes = class_exists('PHRO') && method_exists('PHRO', 'routes') ? PHRO::routes() : [];

            $scanStats = static function (string $dir): array {
                if ($dir === '' || !is_dir($dir)) {
                    return ['exists' => false, 'writable' => false, 'files' => 0, 'bytes' => 0];
                }
                $files = 0;
                $bytes = 0;
                $items = @scandir($dir);
                if (is_array($items)) {
                    foreach ($items as $name) {
                        if ($name === '.' || $name === '..') {
                            continue;
                        }
                        $p = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
                        if (is_file($p)) {
                            $files++;
                            $bytes += (int) (@filesize($p) ?: 0);
                        } elseif (is_dir($p)) {
                            $files++;
                        }
                    }
                }
                return ['exists' => true, 'writable' => is_writable($dir), 'files' => $files, 'bytes' => $bytes];
            };

            $rootDir = dirname(__DIR__);
            $cssDir = class_exists('DIR') ? (string) DIR::path('css') : ($rootDir . '/src/css');
            $jsDir = class_exists('DIR') ? (string) DIR::path('js') : ($rootDir . '/src/js');
            $cacheRoot = class_exists('DIR') ? (string) DIR::path('cache') : ($rootDir . '/src/cache');
            $mystackDir = (string) (self::config()['log_directory'] ?? ($rootDir . '/.mystack'));

            $storage = [
                '.mystack (Logs & SQLite)' => $scanStats($mystackDir),
                'src/cache/css' => $scanStats(rtrim($cacheRoot, '/\\') . DIRECTORY_SEPARATOR . 'css'),
                'src/cache/js' => $scanStats(rtrim($cacheRoot, '/\\') . DIRECTORY_SEPARATOR . 'js'),
                'src/cache/php' => $scanStats(rtrim($cacheRoot, '/\\') . DIRECTORY_SEPARATOR . 'php'),
            ];

            $installedPkgs = [];
            foreach ([$jsDir, $cssDir] as $assetDir) {
                $dirs = ($assetDir !== '' && is_dir($assetDir)) ? (glob(rtrim($assetDir, '/\\') . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: []) : [];
                foreach ($dirs as $d) {
                    $bn = basename($d);
                    if ($bn !== '' && !in_array($bn, $installedPkgs, true)) {
                        $installedPkgs[] = $bn;
                    }
                }
            }

            $livemapRaw = class_exists('PHLS') && method_exists('PHLS', 'get') ? PHLS::get('livemap') : [];
            $livemapCount = is_array($livemapRaw) ? count($livemapRaw) : 0;

            $routeList = [];
            foreach (is_array($phroRoutes) ? $phroRoutes : [] as $r) {
                $rArr = is_array($r) ? $r : (is_object($r) ? get_object_vars($r) : []);
                $robots = $rArr['robots']['rule'] ?? ($rArr['robots'] ?? 'Allow');
                if (is_array($robots)) {
                    $robots = (string) ($robots['rule'] ?? 'Allow');
                }
                $routeList[] = [
                    'method' => strtoupper((string) ($rArr['method'] ?? 'GET')),
                    'url' => (string) ($rArr['url'] ?? '/'),
                    'link' => (string) ($rArr['link'] ?? ($rArr['url'] ?? '/')),
                    'name' => (string) ($rArr['name'] ?? ''),
                    'robots' => (string) $robots,
                ];
            }

            $exts = [];
            foreach (['json', 'openssl', 'pdo_sqlite', 'mysqli', 'curl', 'mbstring', 'gd', 'Zend OPcache', 'zlib', 'zip', 'intl', 'fileinfo'] as $ext) {
                $exts[$ext === 'Zend OPcache' ? 'opcache' : $ext] = extension_loaded($ext);
            }

            $coreClasses = ['PHRO', 'PHMO', 'PHPB', 'PHDE', 'PHDB', 'PHLS', 'PHCD', 'PHRQ', 'PHML', 'PHCS', 'PHJS', 'PHUI', 'PHEV', 'PHFY', 'PHJT', 'PHCO', 'PHTM'];
            $loadedModules = [];
            foreach ($coreClasses as $cls) {
                if (class_exists($cls, false)) {
                    $loadedModules[] = $cls;
                }
            }

            $diskFree = @disk_free_space($rootDir);
            $diskTotal = @disk_total_space($rootDir);
            $basePathVal = class_exists('PHCO') ? ((string) PHCO::path() ?: '/') : '/';
            $serverSoft = (string) ($_SERVER['SERVER_SOFTWARE'] ?? (PHP_SAPI === 'cli' ? 'PHP CLI' : PHP_SAPI));

            return [
                'ok' => true,
                'generated' => gmdate('Y-m-d H:i:s') . ' UTC',
                'debug' => $isDebug,
                'php' => PHP_VERSION,
                'os' => PHP_OS_FAMILY,
                'sapi' => PHP_SAPI,
                'server_software' => $serverSoft,
                'base_path' => $basePathVal,
                'request_id' => self::requestId(),
                'trace_id' => self::traceId(),
                'timezone' => date_default_timezone_get(),
                'memory_limit' => (string) ini_get('memory_limit'),
                'memory_mb' => round(memory_get_usage(true) / 1048576, 2),
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
                'upload_max' => (string) ini_get('upload_max_filesize'),
                'post_max' => (string) ini_get('post_max_size'),
                'max_exec' => (string) ini_get('max_execution_time') . 's',
                'disk_free_gb' => is_numeric($diskFree) ? round(((float) $diskFree) / 1073741824, 2) : null,
                'disk_total_gb' => is_numeric($diskTotal) ? round(((float) $diskTotal) / 1073741824, 2) : null,
                'db_driver' => class_exists('PHDB') ? (PHDB::$driver ?: 'mysqli') : 'N/A',
                'https' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443'),
                'session_active' => session_status() === PHP_SESSION_ACTIVE,
                'phmo_enabled' => (bool) (self::config()['enabled'] ?? false),
                'phev' => $phevCfg,
                'phfy_enabled' => !empty($phfyCfg['enabled']),
                'phfy_project' => (string) ($phfyCfg['project'] ?? 'mystack'),
                'ip' => class_exists('PHRO') ? (string) PHRO::getUserIP() : '',
                'health' => $health,
                'metrics' => $metrics,
                'log_total' => (int) ($rep['total'] ?? 0),
                'log_problems' => (int) ($rep['problems'] ?? 0),
                'log_failures' => (int) ($rep['request_failures'] ?? 0),
                'livemap_count' => $livemapCount,
                'packages' => $installedPkgs,
                'storage' => $storage,
                'extensions' => $exts,
                'modules' => $loadedModules,
                'routes' => $routeList,
                'routes_count' => count($routeList),
            ];
        };

        $handleData = static function () use ($checkAuth, $collectOverview): void {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            $auth = $checkAuth();
            if (!$auth['ok']) {
                http_response_code(403);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'error' => !empty($auth['error']) ? $auth['error'] : 'Password required']);
                exit;
            }
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, private');
            header("Content-Security-Policy: default-src 'self' 'unsafe-inline' data: https://ntfy.sh; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self' https://ntfy.sh;");
            $action = (string) ($_REQUEST['action'] ?? $_GET['action'] ?? 'overview');
            $isDebug = $auth['isDebug'];

            if ($action === 'monitor_filter') {
                $date = trim((string) ($_POST['date'] ?? $_REQUEST['date'] ?? gmdate('Y-m-d')));
                $level = trim((string) ($_POST['level'] ?? $_REQUEST['level'] ?? ''));
                $search = trim((string) ($_POST['search'] ?? $_REQUEST['search'] ?? ''));
                $limit = (int) ($_POST['limit'] ?? $_REQUEST['limit'] ?? 500);
                $report = self::report($date, $limit, $level, $search);
                $metrics = self::metrics($report['date']);
                echo json_encode([
                    'ok' => true,
                    'generated' => gmdate('Y-m-d H:i:s') . ' UTC',
                    'report' => $report,
                    'metrics' => $metrics,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                exit;
            }
            if ($action === 'monitor') {
                $health = method_exists(self::class, 'health') ? self::health() : ['status' => 'ok'];
                $metrics = method_exists(self::class, 'metrics') ? self::metrics() : [];
                echo json_encode(['ok' => true, 'health' => $health, 'metrics' => $metrics], JSON_UNESCAPED_SLASHES);
                exit;
            }
            if ($action === 'routes') {
                $routes = method_exists('PHRO', 'routes') ? PHRO::routes() : [];
                echo json_encode(['ok' => true, 'routes' => $routes], JSON_UNESCAPED_SLASHES);
                exit;
            }
            if ($action === 'cdn') {
                $cssDir = class_exists('DIR') ? DIR::path('css') : '';
                $jsDir = class_exists('DIR') ? DIR::path('js') : '';
                $css = ($cssDir && is_dir($cssDir)) ? array_values(array_diff(scandir($cssDir) ?: [], ['.', '..'])) : [];
                $js = ($jsDir && is_dir($jsDir)) ? array_values(array_diff(scandir($jsDir) ?: [], ['.', '..'])) : [];
                echo json_encode(['ok' => true, 'css' => $css, 'js' => $js], JSON_UNESCAPED_SLASHES);
                exit;
            }
            if ($action === 'livemap') {
                echo json_encode([
                    'ok' => true,
                    'ip' => PHRO::getUserIP(),
                    'host' => $_SERVER['HTTP_HOST'] ?? 'localhost',
                    'time' => date('Y-m-d H:i:s'),
                    'phev' => class_exists('PHEV') ? PHEV::clientConfig() : ['enabled' => false],
                ], JSON_UNESCAPED_SLASHES);
                exit;
            }
            if ($action === 'builder_preview' && class_exists('PHPB')) {
                header('Content-Type: text/html; charset=UTF-8');
                header("Content-Security-Policy: default-src 'self' 'unsafe-inline' 'unsafe-eval' data: blob: https:; img-src 'self' data: blob: https:;");
                echo PHPB::renderPreview(array_merge($_GET, $_POST));
                exit;
            }
            if (str_starts_with($action, 'builder_') && class_exists('PHPB')) {
                echo json_encode(
                    PHPB::handleApi($action, array_merge($_GET, $_POST)),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                exit;
            }
            if (str_starts_with($action, 'phdb_') && class_exists('PHDB') && method_exists('PHDB', 'studioHandler')) {
                echo json_encode(
                    PHDB::studioHandler(array_merge($_GET, $_POST)),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                exit;
            }
            if (str_starts_with($action, 'phai_') && class_exists('PHAI') && method_exists('PHAI', 'studioHandler')) {
                echo json_encode(
                    PHAI::studioHandler(array_merge($_GET, $_POST)),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                exit;
            }
            if (str_starts_with($action, 'phwk_') && class_exists('PHWK') && method_exists('PHWK', 'studioHandler')) {
                echo json_encode(
                    PHWK::studioHandler(array_merge($_GET, $_POST)),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                exit;
            }
            if (str_starts_with($action, 'phem_') && class_exists('PHEM_Studio') && method_exists('PHEM_Studio', 'studioHandler')) {
                echo json_encode(
                    PHEM_Studio::studioHandler(array_merge($_GET, $_POST)),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                exit;
            }
            if (str_starts_with($action, 'phpa_') && class_exists('PHPA') && method_exists('PHPA', 'studioHandler')) {
                echo json_encode(
                    PHPA::studioHandler(array_merge($_GET, $_POST)),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                );
                exit;
            }
            echo json_encode($collectOverview(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        };

        $render = static function () use ($route, $checkAuth, $handleData, $collectOverview): void {
            if (($_GET[''] ?? '') === 'livemap' || isset($_GET['action'])) {
                if (($_GET[''] ?? '') === 'livemap') {
                    $_REQUEST['action'] = 'livemap';
                }
                $handleData();
                exit;
            }
            $auth = $checkAuth();
            $errKey = 'phmo_devtools_err_' . md5($route);
            $flashErr = '';
            if (empty($auth['error']) && session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION[$errKey])) {
                $flashErr = (string) $_SESSION[$errKey];
                unset($_SESSION[$errKey]);
            }
            $lockErr = !empty($auth['error']) ? (string) $auth['error'] : $flashErr;
            if (!$auth['ok']) {
                http_response_code(401);
                header('Cache-Control: no-store, private');
                header("Content-Security-Policy: default-src 'self' 'unsafe-inline' data: https://ntfy.sh; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; connect-src 'self' https://ntfy.sh;");
                $csrfInput = class_exists('PHRO') && method_exists('PHRO', 'csrfField') ? PHRO::csrfField() : '';
                $errHtml = $lockErr !== '' ? '<div class="err">' . htmlspecialchars($lockErr, ENT_QUOTES, 'UTF-8') . '</div>' : '';
                echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>PHMO // AUTH</title><style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#030712;color:#38bdf8;font-family:ui-monospace,monospace}form{width:min(90vw,360px);padding:2rem;border:1px solid #0ea5e955;border-radius:14px;background:#0f172a}input{width:100%;box-sizing:border-box;padding:.75rem;margin:.75rem 0;border:1px solid #0ea5e966;border-radius:8px;background:#020617;color:#e0f2fe;font:inherit}button{width:100%;padding:.75rem;border:0;border-radius:8px;background:#0284c7;color:#fff;font-weight:700;cursor:pointer}.err{color:#f43f5e;font-size:.85rem;margin-bottom:.5rem}</style></head><body><form method="POST"><div>MYSTACK // DEVTOOLS</div>' . $errHtml . $csrfInput . '<input type="password" name="phmo_pass" placeholder="Enter Access Key" required autofocus><button type="submit">UNLOCK DEVTOOLS</button></form></body></html>';
                exit;
            }
            $csrfMeta = class_exists('PHRO') && method_exists('PHRO', 'getToken')
                ? '<meta name="csrf-token" content="' . htmlspecialchars(PHRO::getToken(), ENT_QUOTES, 'UTF-8') . '">' . "\n"
                : '';
            $base = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
            $dataUrl = htmlspecialchars($base . $route, ENT_QUOTES, 'UTF-8');
            $ov = $collectOverview();
            $debugState = $auth['isDebug'] ? 'ONLINE' : 'MANUAL';
            $phpVer = $ov['php'];
            $mem = $ov['memory_limit'];
            $dbDriver = $ov['db_driver'];
            $phevCfg = is_array($ov['phev']) ? $ov['phev'] : ['enabled' => false, 'transport' => null];
            $phevLabel = !empty($phevCfg['enabled']) ? (string) ($phevCfg['transport'] ?? 'ON') : 'LOCAL';
            $ip = htmlspecialchars((string) $ov['ip'], ENT_QUOTES, 'UTF-8');
            $ovReady = !empty($ov['health']['ready']);
            $ovPhlsOk = !empty($ov['health']['checks']['phls']['status']);
            $ovDbOk = !empty($ov['health']['checks']['database']['status']);
            $ovDbConfigured = !empty($ov['health']['checks']['database']['configured']);
            $ovDbLat = $ov['health']['checks']['database']['latency_ms'] ?? null;
            $ovReq = (int) ($ov['metrics']['requests'] ?? 0);
            $ovErrRate = (float) ($ov['metrics']['error_rate'] ?? 0);
            $ovAvgLat = (float) ($ov['metrics']['latency_ms']['average'] ?? 0);
            $ovP95Lat = (float) ($ov['metrics']['latency_ms']['p95'] ?? 0);
            $ovPkgCount = count($ov['packages']);
            header('Cache-Control: no-store, private');
            header("Content-Security-Policy: default-src 'self' 'unsafe-inline' data: blob: https:; script-src 'self' 'unsafe-inline' 'unsafe-eval' blob: https://cdn.jsdelivr.net https://cdn.tailwindcss.com https://static.cloudflareinsights.com; worker-src 'self' blob: https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: blob: https:; font-src 'self' data: https:; connect-src 'self' ws: wss: http: https:;");
            ?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<script>try{var _pt=localStorage.getItem('phmo_theme')||sessionStorage.getItem('phmo_theme');if(_pt==='light'||_pt==='dark'){document.documentElement.setAttribute('data-theme',_pt);}}catch(e){}</script>
<?= $csrfMeta ?>
<title>MYSTACK // DEVTOOLS</title>
<meta name="icon" content="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAABIAAAASCAMAAABhEH5lAAAB3VBMVEVHcEydiSEAAAChNxsbCQSQfR9HGwi+RCELBALApykQEAepOh2xPR6wmCVVMw7cTiWGdB14KhUAAABkWBd5aRu+QiDVSSPPtCqUMxrGRSG5QB+GfEaJMBg+NQZ/KhOtn02okiTWUi2YNhvAQiC+QyLAmildURVfEADWh3G9fG1pXBjEqihNRBOELxikORyKbR29pCcuKQ2QPxrrWCjxZirx0ij63R/jUSZ/jKv94B44PWPpaiqircLoVCbuZChgao7vYSnuzymUnbjqei/Iw4OPl5/glCOWp8bzthitv9nsxCn11yXE0t+KmbyOm7OHjaNzf6Lk6vLatyayvNLxbzrByNN3gqakuNjlxyy1rZJbZo+5qDjobjrpyizfwiyanLGWiJWGfFm9jDd6a2rddR/dvx2UbVL340Oqm3y2eCbtzSBue53akx311xZ+h56bizvx1i6/p3fzpS7qqhq5vszshi5OV4GhmaW0oYW2sr7Fj331glGbrc3xbDLKaENpc5jGmIzSn5bbhmXQ3OmqUkKur76Hb32zblc/RWx6em5UWn3jyivpyyvUwU1teJu/dV3JwHXCw7jcdU3rzxuQkorb0Hnx1B6wq3RgZ4DErC5tcoDgtCrLZTmAd0vjXybI0qtxAAAAM3RSTlMAtQJvD50l1wjYFYKX2j7+jVcBb3zc+PpY8KzqRjA188Twh73N11Ea59tk90p1r6zjM6B1d64/AAABMUlEQVQY02MQUhJlBwNVTjBg5WBg4DE3BgFrL1MQiGUECnGbm5g4O1uXBnl7ZVmaxbIyMTAwA4Wsc9w8it0yUy3NIgQYGBgk+B1CqotyvT1SktItzeJEgEIyYiEN5RWFkRlpya4uBUFaQCE5xUY/e/8S/zwLK3t3F3E1oBCbRqBNgFNoqE22VYCnjzwfUEhdM96iJswn0LPMyt3XT1oWKMSi0tIaXt8c7BvVEe6az8sGFOJQNq5rCwu26Yvq6ox25OUCCjFJ2dY2VSY42U+Z2GtmqsACFGLgsY2pau93mhE9dUK3I8g/IB/Z2dlNip8VOX2yWQ/IPyAfOZiYxCRYWCROg/gH6CNJfltjhzmJc2c6xmkLg4U4+HT1RMXmzRY3YBTR4WKAAg42QSN9YUOwbQwA5ztHGpIVCvUAAAAASUVORK5CYII=">
<meta name="description" content="MYSTACK // DEVTOOLS">
<meta name="author" content="sakibweb">
<link rel="icon" href="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAABIAAAASCAMAAABhEH5lAAAB3VBMVEVHcEydiSEAAAChNxsbCQSQfR9HGwi+RCELBALApykQEAepOh2xPR6wmCVVMw7cTiWGdB14KhUAAABkWBd5aRu+QiDVSSPPtCqUMxrGRSG5QB+GfEaJMBg+NQZ/KhOtn02okiTWUi2YNhvAQiC+QyLAmildURVfEADWh3G9fG1pXBjEqihNRBOELxikORyKbR29pCcuKQ2QPxrrWCjxZirx0ij63R/jUSZ/jKv94B44PWPpaiqircLoVCbuZChgao7vYSnuzymUnbjqei/Iw4OPl5/glCOWp8bzthitv9nsxCn11yXE0t+KmbyOm7OHjaNzf6Lk6vLatyayvNLxbzrByNN3gqakuNjlxyy1rZJbZo+5qDjobjrpyizfwiyanLGWiJWGfFm9jDd6a2rddR/dvx2UbVL340Oqm3y2eCbtzSBue53akx311xZ+h56bizvx1i6/p3fzpS7qqhq5vszshi5OV4GhmaW0oYW2sr7Fj331glGbrc3xbDLKaENpc5jGmIzSn5bbhmXQ3OmqUkKur76Hb32zblc/RWx6em5UWn3jyivpyyvUwU1teJu/dV3JwHXCw7jcdU3rzxuQkorb0Hnx1B6wq3RgZ4DErC5tcoDgtCrLZTmAd0vjXybI0qtxAAAAM3RSTlMAtQJvD50l1wjYFYKX2j7+jVcBb3zc+PpY8KzqRjA188Twh73N11Ea59tk90p1r6zjM6B1d64/AAABMUlEQVQY02MQUhJlBwNVTjBg5WBg4DE3BgFrL1MQiGUECnGbm5g4O1uXBnl7ZVmaxbIyMTAwA4Wsc9w8it0yUy3NIgQYGBgk+B1CqotyvT1SktItzeJEgEIyYiEN5RWFkRlpya4uBUFaQCE5xUY/e/8S/zwLK3t3F3E1oBCbRqBNgFNoqE22VYCnjzwfUEhdM96iJswn0LPMyt3XT1oWKMSi0tIaXt8c7BvVEe6az8sGFOJQNq5rCwu26Yvq6ox25OUCCjFJ2dY2VSY42U+Z2GtmqsACFGLgsY2pau93mhE9dUK3I8g/IB/Z2dlNip8VOX2yWQ/IPyAfOZiYxCRYWCROg/gH6CNJfltjhzmJc2c6xmkLg4U4+HT1RMXmzRY3YBTR4WKAAg42QSN9YUOwbQwA5ztHGpIVCvUAAAAASUVORK5CYII=">
<style id="phmo-dt-base">
:root{color-scheme:dark;--bg:#030712;--panel:#0b1220;--panel2:#111a2e;--border:#1e293b;--line:#1e293b;--accent:#00f0ff;--text:#e2e8f0;--muted:#94a3b8;--glow:0 0 18px rgba(0,240,255,.22)}
[data-theme="light"]{color-scheme:light;--bg:#f1f5f9;--panel:#ffffff;--panel2:#e2e8f0;--border:#cbd5e1;--line:#cbd5e1;--accent:#0284c7;--text:#0f172a;--muted:#475569;--glow:0 4px 16px rgba(2,132,199,.12)}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--text);font-family:system-ui,-apple-system,sans-serif;min-height:100vh;display:flex;flex-direction:column}
.grid-bg{position:fixed;inset:0;pointer-events:none;background-image:linear-gradient(var(--border) 1px,transparent 1px),linear-gradient(90deg,var(--border) 1px,transparent 1px);background-size:36px 36px;opacity:.22;z-index:0}
#phmo-dt-header{position:fixed;top:0;left:0;right:0;width:100%;min-height:54px;z-index:9999;display:flex;align-items:center;justify-content:space-between;gap:.75rem;padding:.5rem 1.25rem;background:rgba(11,18,32,.18);backdrop-filter:blur(22px) saturate(180%);-webkit-backdrop-filter:blur(22px) saturate(180%);border-bottom:1px solid var(--border);box-shadow:var(--glow);flex-wrap:nowrap}
#phmo-dt-header .brand{display:inline-flex;align-items:center;gap:.65rem;font-family:ui-monospace,monospace;font-weight:800;letter-spacing:.05em;color:var(--accent);white-space:nowrap;flex:0 0 auto}
.pulse{width:10px;height:10px;border-radius:50%;background:#10b981;box-shadow:0 0 10px #10b981;animation:pulse 1.6s infinite;flex:0 0 auto}
@keyframes pulse{0%,100%{transform:scale(1);opacity:1}50%{transform:scale(1.4);opacity:.5}}
#phmo-dt-header .dt-tabs{display:flex;align-items:center;justify-content:center;gap:.4rem;overflow-x:auto;padding:.15rem 0;margin:0;flex:1 1 auto;min-width:0;scrollbar-width:none}
#phmo-dt-header .dt-tabs::-webkit-scrollbar{display:none}
#phmo-dt-header .dt-tab,#phmo-dt-header .dt-btn{display:inline-flex;flex-direction:row;align-items:center;justify-content:center;margin:0;padding:.45rem .85rem;border:1px solid var(--border);border-radius:8px;background:transparent;color:var(--text);cursor:pointer;font-weight:600;font-size:.84rem;line-height:1.2;white-space:nowrap;flex:0 0 auto;transition:all .2s}
#phmo-dt-header .dt-btn{background:rgba(15,23,42,.35)}
#phmo-dt-header .dt-tab:hover,#phmo-dt-header .dt-tab.active,#phmo-dt-header .dt-btn:hover{border-color:var(--accent);color:var(--accent);box-shadow:var(--glow)}
#phmo-dt-main{position:relative;z-index:1;flex:1;width:100%;max-width:none;padding:4.5rem 1rem 1.25rem;margin:0}
.pane{display:none;animation:fadeUp .25s ease}.pane.active{display:block}
@keyframes fadeUp{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:translateY(0)}}
#pane-overview .cards{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:1rem;margin-bottom:1rem}
#pane-overview .card{background:var(--panel);border:1px solid var(--border);border-radius:12px;padding:1.1rem;box-shadow:var(--glow)}
#pane-overview .card small{color:var(--muted);font-family:ui-monospace,monospace;text-transform:uppercase;font-size:.72rem}
#pane-overview .card strong{display:block;margin-top:.4rem;font-size:1.15rem;color:var(--accent);font-family:ui-monospace,monospace;overflow-wrap:anywhere}
.bar{display:flex;gap:.5rem;margin-bottom:.75rem;flex-wrap:wrap}
input,select{padding:.5rem .75rem;border:1px solid var(--border);border-radius:8px;background:var(--panel);color:var(--text);font:inherit}
pre{background:var(--panel);border:1px solid var(--border);border-radius:12px;padding:1rem;overflow:auto;font-family:ui-monospace,monospace;font-size:.85rem;line-height:1.5;max-height:65vh}
</style>
</head>
<body>
<div class="grid-bg"></div>
<header id="phmo-dt-header">
  <div class="brand"><span class="pulse"></span> MYSTACK // DEVTOOLS</div>
  <nav class="dt-tabs" aria-label="DevTools Navigation">
    <button type="button" class="dt-tab active" data-pane="overview" onclick="openTab('overview',this)">Overview</button>
    <button type="button" class="dt-tab" data-pane="monitor" onclick="openTab('monitor',this)">Monitor</button>
    <button type="button" class="dt-tab" data-pane="livemap" onclick="openTab('livemap',this)">LiveMap</button>
    <button type="button" class="dt-tab" data-pane="apibar" onclick="openTab('apibar',this)">APIbar</button>
    <button type="button" class="dt-tab" data-pane="cdn" onclick="openTab('cdn',this)">CDN</button>
    <button type="button" class="dt-tab" data-pane="builder" onclick="openTab('builder',this)">Builder</button>
    <button type="button" class="dt-tab" data-pane="mail" onclick="openTab('mail',this)">Mail</button>
    <button type="button" class="dt-tab" data-pane="data" onclick="openTab('data',this)">Data</button>
    <button type="button" class="dt-tab" data-pane="pay" onclick="openTab('pay',this)">Pay</button>
    <button type="button" class="dt-tab" data-pane="ai" onclick="openTab('ai',this)">AI</button>
    <button type="button" class="dt-tab" data-pane="worker" onclick="openTab('worker',this)">Worker</button>
  </nav>
  <div class="dt-actions" style="display:flex;align-items:center;gap:.45rem;flex:0 0 auto">
    <button type="button" class="dt-btn" id="phmo-theme-btn" onclick="toggleTheme()">Light / Dark</button>
    <?php if (!empty($auth['hasPassword'])): ?>
    <button type="button" class="dt-btn" id="phmo-lock-btn" onclick="lockDevtools()" title="Lock DevTools">Lock</button>
    <?php endif; ?>
  </div>
</header>
<main id="phmo-dt-main">
  <section id="pane-overview" class="pane active">
    <div class="ov-top">
      <div>
        <h2>System &amp; Framework Overview</h2>
        <span class="ov-sub" id="ov-generated">Snapshot: <?= htmlspecialchars($ov['generated'], ENT_QUOTES, 'UTF-8') ?></span>
      </div>
      <div class="ov-actions">
        <button type="button" class="btn ov-btn-primary" id="ov-refresh-btn" onclick="refreshOverview()">Refresh Snapshot</button>
        <button type="button" class="btn" onclick="openTabById('monitor')">Open Monitor</button>
        <button type="button" class="btn" onclick="openTabById('livemap')">LiveMap</button>
        <button type="button" class="btn" onclick="openTabById('apibar')">APIbar</button>
        <button type="button" class="btn" onclick="openTabById('cdn')">CDN</button>
        <button type="button" class="btn" onclick="openTabById('builder')">Builder</button>
        <button type="button" class="btn" onclick="openTabById('mail')">Mail</button>
        <button type="button" class="btn" onclick="openTabById('data')">Data</button>
        <button type="button" class="btn" onclick="openTabById('pay')">Pay</button>
        <button type="button" class="btn" onclick="openTabById('ai')">AI</button>
        <button type="button" class="btn" onclick="openTabById('worker')">Worker</button>
      </div>
    </div>

    <div class="cards">
      <div class="card"><small>Debug State</small><strong id="ov-k-debug"><?= $debugState ?></strong><span class="ov-meta"><?= $ov['https'] ? 'HTTPS' : 'HTTP' ?> · <?= htmlspecialchars($ov['timezone'], ENT_QUOTES, 'UTF-8') ?></span></div>
      <div class="card"><small>Readiness (/ready)</small><strong id="ov-k-ready" class="<?= $ovReady ? 'ov-ok' : 'ov-warn' ?>"><?= $ovReady ? 'READY' : 'DEGRADED' ?></strong><span class="ov-meta" id="ov-k-ready-sub">PHLS <?= $ovPhlsOk ? 'OK' : 'ERR' ?> · DB <?= $ovDbOk ? 'OK' : ($ovDbConfigured ? 'ERR' : 'OFF') ?></span></div>
      <div class="card"><small>Today Traffic</small><strong id="ov-k-req"><?= $ovReq ?> req</strong><span class="ov-meta" id="ov-k-req-sub">Err <?= $ovErrRate ?>% · Avg <?= $ovAvgLat ?>ms (p95 <?= $ovP95Lat ?>ms)</span></div>
      <div class="card"><small>Logs &amp; Issues</small><strong id="ov-k-logs"><?= (int) $ov['log_total'] ?> logs</strong><span class="ov-meta" id="ov-k-logs-sub"><?= (int) $ov['log_problems'] ?> problems · <?= (int) $ov['log_failures'] ?> HTTP ≥ 400</span></div>
      <div class="card"><small>Memory Used</small><strong id="ov-k-mem"><?= $ov['memory_mb'] ?> MB</strong><span class="ov-meta">Limit <?= htmlspecialchars((string) $mem, ENT_QUOTES, 'UTF-8') ?> · Peak <?= $ov['peak_memory_mb'] ?> MB</span></div>
      <div class="card"><small>Routes &amp; LiveMap</small><strong id="ov-k-routes"><?= (int) $ov['routes_count'] ?> routes</strong><span class="ov-meta" id="ov-k-lm">LiveMap buffer: <?= (int) $ov['livemap_count'] ?></span></div>
      <div class="card"><small>CDN Assets</small><strong id="ov-k-cdn"><?= $ovPkgCount ?> packages</strong><span class="ov-meta">PHP <?= htmlspecialchars($phpVer, ENT_QUOTES, 'UTF-8') ?> (<?= htmlspecialchars($ov['sapi'], ENT_QUOTES, 'UTF-8') ?>)</span></div>
      <div class="card"><small>Client &amp; Transport</small><strong><?= $ip ?></strong><span class="ov-meta">DB <?= htmlspecialchars((string) $dbDriver, ENT_QUOTES, 'UTF-8') ?> · Realtime <?= htmlspecialchars($phevLabel, ENT_QUOTES, 'UTF-8') ?></span></div>
    </div>

    <div class="ov-grid">
      <div class="ov-panel">
        <div class="ov-panel-head"><h3>Health, Services &amp; Storage</h3></div>
        <div class="ov-panel-body">
          <div class="ov-kv-list">
            <div class="ov-kv"><span>PHLS Local State</span><span class="ov-pill <?= $ovPhlsOk ? 'ok' : 'bad' ?>"><?= $ovPhlsOk ? 'OK (sqlite)' : 'ERROR' ?></span></div>
            <div class="ov-kv"><span>PHDB Database (<?= htmlspecialchars((string) $dbDriver, ENT_QUOTES, 'UTF-8') ?>)</span><span class="ov-pill <?= $ovDbOk ? 'ok' : ($ovDbConfigured ? 'bad' : 'muted') ?>"><?= $ovDbOk ? 'CONNECTED' : ($ovDbConfigured ? 'ERROR' : 'NOT CONFIGURED') ?><?= $ovDbLat !== null ? ' · ' . htmlspecialchars((string) $ovDbLat, ENT_QUOTES, 'UTF-8') . 'ms' : '' ?></span></div>
            <div class="ov-kv"><span>PHMO Observability</span><span class="ov-pill <?= $ov['phmo_enabled'] ? 'ok' : 'bad' ?>"><?= $ov['phmo_enabled'] ? 'ENABLED' : 'OFF' ?></span></div>
            <div class="ov-kv"><span>PHFY Notification (<?= htmlspecialchars($ov['phfy_project'], ENT_QUOTES, 'UTF-8') ?>)</span><span class="ov-pill <?= $ov['phfy_enabled'] ? 'ok' : 'muted' ?>"><?= $ov['phfy_enabled'] ? 'ENABLED' : 'OFF' ?></span></div>
            <div class="ov-kv"><span>PHEV Realtime</span><span class="ov-pill <?= !empty($phevCfg['enabled']) ? 'ok' : 'muted' ?>"><?= htmlspecialchars($phevLabel, ENT_QUOTES, 'UTF-8') ?></span></div>
            <div class="ov-kv"><span>PHP Session</span><span class="ov-pill <?= $ov['session_active'] ? 'ok' : 'muted' ?>"><?= $ov['session_active'] ? 'ACTIVE' : 'STATELESS' ?></span></div>
          </div>
          <h4 class="ov-mini-title">Storage &amp; Cache Directories</h4>
          <div class="ov-kv-list">
            <?php foreach ($ov['storage'] as $dirLabel => $st): ?>
            <div class="ov-kv">
              <span><code><?= htmlspecialchars($dirLabel, ENT_QUOTES, 'UTF-8') ?></code></span>
              <span class="ov-meta"><?= (int) $st['files'] ?> items · <?= round(((float) $st['bytes']) / 1024, 1) ?> KB · <b class="<?= $st['writable'] ? 'ov-ok' : 'ov-warn' ?>"><?= $st['writable'] ? 'Writable' : ($st['exists'] ? 'Read-only' : 'Missing') ?></b></span>
            </div>
            <?php endforeach; ?>
            <?php if ($ov['disk_free_gb'] !== null): ?>
            <div class="ov-kv"><span>Host Disk Space</span><span class="ov-meta"><?= $ov['disk_free_gb'] ?> GB free<?= $ov['disk_total_gb'] !== null ? ' / ' . $ov['disk_total_gb'] . ' GB total' : '' ?></span></div>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="ov-panel">
        <div class="ov-panel-head"><h3>PHP Profile, Modules &amp; CDN</h3></div>
        <div class="ov-panel-body">
          <div class="ov-kv-list">
            <div class="ov-kv"><span>OS / SAPI</span><span class="ov-meta"><?= htmlspecialchars($ov['os'] . ' · ' . $ov['sapi'], ENT_QUOTES, 'UTF-8') ?></span></div>
            <div class="ov-kv"><span>Server / Base Path</span><span class="ov-meta"><code><?= htmlspecialchars($ov['base_path'], ENT_QUOTES, 'UTF-8') ?></code> · <?= htmlspecialchars($ov['server_software'], ENT_QUOTES, 'UTF-8') ?></span></div>
            <div class="ov-kv"><span>Upload / Post / Timeout</span><span class="ov-meta"><?= htmlspecialchars($ov['upload_max'] . ' / ' . $ov['post_max'] . ' / ' . $ov['max_exec'], ENT_QUOTES, 'UTF-8') ?></span></div>
            <div class="ov-kv"><span>Request / Trace ID</span><span class="ov-meta"><code><?= htmlspecialchars(substr((string) $ov['request_id'], 0, 12) . ' / ' . substr((string) $ov['trace_id'], 0, 12), ENT_QUOTES, 'UTF-8') ?></code></span></div>
          </div>
          <h4 class="ov-mini-title">Loaded Framework Modules (<?= count($ov['modules']) ?>)</h4>
          <div class="ov-tags">
            <?php foreach ($ov['modules'] as $modName): ?>
            <span class="ov-pill info"><?= htmlspecialchars($modName, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endforeach; ?>
          </div>
          <h4 class="ov-mini-title">PHP Extensions</h4>
          <div class="ov-tags">
            <?php foreach ($ov['extensions'] as $extName => $loaded): ?>
            <span class="ov-pill <?= $loaded ? 'ok' : 'muted' ?>"><?= htmlspecialchars($extName, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endforeach; ?>
          </div>
          <h4 class="ov-mini-title">Installed CDN Packages (<?= $ovPkgCount ?>)</h4>
          <div class="ov-tags" id="ov-pkg-list">
            <?php if (empty($ov['packages'])): ?>
              <span class="ov-meta">No local CDN packages installed yet.</span>
              <button type="button" class="ov-test-btn" onclick="openTabById('cdn')">Open CDN Manager</button>
            <?php else: ?>
              <?php foreach (array_slice($ov['packages'], 0, 16) as $pkgName): ?>
                <span class="ov-pill info"><?= htmlspecialchars($pkgName, ENT_QUOTES, 'UTF-8') ?></span>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <div class="ov-panel ov-routes-panel">
      <div class="ov-panel-head">
        <h3>Registered Routes (<span id="ov-route-count"><?= (int) $ov['routes_count'] ?></span>)</h3>
        <input type="search" id="ov-route-search" placeholder="Filter routes by path, method, name..." oninput="filterOverviewRoutes(this.value)">
      </div>
      <div class="ov-table-wrap">
        <table class="ov-table">
          <thead><tr><th>Method</th><th>Path</th><th>Name</th><th>Robots</th><th>Action</th></tr></thead>
          <tbody id="ov-route-rows">
            <?php foreach ($ov['routes'] as $rt): ?>
            <?php
              $m = htmlspecialchars($rt['method'], ENT_QUOTES, 'UTF-8');
              $u = htmlspecialchars($rt['url'], ENT_QUOTES, 'UTF-8');
              $lnk = htmlspecialchars($rt['link'], ENT_QUOTES, 'UTF-8');
              $nm = htmlspecialchars($rt['name'] !== '' ? $rt['name'] : '—', ENT_QUOTES, 'UTF-8');
              $rb = htmlspecialchars($rt['robots'], ENT_QUOTES, 'UTF-8');
            ?>
            <tr>
              <td><span class="ov-pill method-<?= strtolower($m) ?>"><?= $m ?></span></td>
              <td><code><?= $u ?></code></td>
              <td><?= $nm ?></td>
              <td><span class="ov-meta"><?= $rb ?></span></td>
              <td><button type="button" class="ov-test-btn" data-method="<?= $m ?>" data-url="<?= $lnk ?>" onclick="testRouteInApiBar(this)">Test in APIbar</button></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </section>
  <section id="pane-monitor" class="pane"><?php echo self::renderDashboard(false, is_array($ov['metrics'] ?? null) ? $ov['metrics'] : null); ?></section>
  <section id="pane-livemap" class="pane"><?php echo PHRQ::livemap("ui"); ?></section>
  <section id="pane-apibar" class="pane"><?php echo PHDE::apibar(true); ?></section>
  <section id="pane-cdn" class="pane"><?php echo class_exists('PHCD') && method_exists('PHCD', 'renderWebUI') ? PHCD::renderWebUI($route . '?action=cdn') : ''; ?></section>
  <section id="pane-builder" class="pane"><?php echo class_exists('PHPB') ? PHPB::studioMarkup($dataUrl) : ''; ?></section>
  <section id="pane-mail" class="pane"><?php echo (class_exists('PHEM_Studio') && method_exists('PHEM_Studio', 'studioMarkup')) ? PHEM_Studio::studioMarkup($dataUrl) : ''; ?></section>
  <section id="pane-data" class="pane"><?php echo (class_exists('PHDB') && method_exists('PHDB', 'studioMarkup')) ? PHDB::studioMarkup($dataUrl) : ''; ?></section>
  <section id="pane-ai" class="pane"><?php echo (class_exists('PHAI') && method_exists('PHAI', 'studioMarkup')) ? PHAI::studioMarkup($dataUrl) : ''; ?></section>
  <section id="pane-worker" class="pane"><?php echo (class_exists('PHWK') && method_exists('PHWK', 'studioMarkup')) ? PHWK::studioMarkup($dataUrl) : ''; ?></section>
  <section id="pane-pay" class="pane"><?php echo (class_exists('PHPA') && method_exists('PHPA', 'studioMarkup')) ? PHPA::studioMarkup($dataUrl) : ''; ?></section>
</main>
<style id="phmo-dt-overrides">
:root{color-scheme:dark;--bg:#030712;--panel:#0b1220;--panel2:#111a2e;--border:#1e293b;--line:#1e293b;--accent:#00f0ff;--text:#e2e8f0;--muted:#94a3b8;--ok:#10b981;--warn:#f59e0b;--bad:#ef4444;--glow:0 0 18px rgba(0,240,255,.22)}
[data-theme="light"]{color-scheme:light;--bg:#f1f5f9;--panel:#ffffff;--panel2:#e2e8f0;--border:#cbd5e1;--line:#cbd5e1;--accent:#0284c7;--text:#0f172a;--muted:#475569;--ok:#059669;--warn:#d97706;--bad:#dc2626;--glow:0 4px 16px rgba(2,132,199,.12)}
html,body{max-width:none!important;width:100%!important;height:auto!important;min-height:100vh!important;margin:0!important;padding:0!important;overflow-x:clip!important;overflow-y:auto!important;background:var(--bg)!important;color:var(--text)!important;font-family:system-ui,-apple-system,sans-serif!important;display:flex!important;flex-direction:column!important;scrollbar-width:thin!important;scrollbar-color:#334155 transparent!important}
html[data-theme="light"],html[data-theme="light"] body{color-scheme:light!important;scrollbar-color:#cbd5e1 transparent!important}
html::-webkit-scrollbar,body::-webkit-scrollbar{width:7px!important;height:7px!important}
html::-webkit-scrollbar-track,body::-webkit-scrollbar-track{background:transparent!important}
html::-webkit-scrollbar-thumb,body::-webkit-scrollbar-thumb{background:#334155!important;border-radius:999px!important}
html[data-theme="light"]::-webkit-scrollbar-thumb,html[data-theme="light"] body::-webkit-scrollbar-thumb{background:#cbd5e1!important}

/* Shell sticky/fixed translucent glass header */
#phmo-dt-header{position:fixed!important;top:0!important;left:0!important;right:0!important;width:100%!important;min-height:54px!important;z-index:9999!important;display:flex!important;flex-direction:row!important;align-items:center!important;justify-content:space-between!important;gap:.75rem!important;padding:.5rem 1.25rem!important;margin:0!important;background:rgba(11,18,32,.18)!important;backdrop-filter:blur(22px) saturate(180%)!important;-webkit-backdrop-filter:blur(22px) saturate(180%)!important;border-bottom:1px solid var(--border)!important;box-shadow:var(--glow)!important;flex-wrap:nowrap!important}
[data-theme="light"] #phmo-dt-header{background:rgba(255,255,255,.28)!important;border-bottom-color:rgba(148,163,184,.45)!important}
#phmo-dt-header .brand{display:inline-flex!important;align-items:center!important;gap:.55rem!important;margin:0!important;padding:0!important;white-space:nowrap!important;flex:0 0 auto!important;color:var(--accent)!important}
#phmo-dt-header .dt-tabs{display:flex!important;flex-direction:row!important;align-items:center!important;justify-content:center!important;gap:.4rem!important;margin:0!important;padding:.15rem 0!important;overflow-x:auto!important;flex:1 1 auto!important;min-width:0!important}
#phmo-dt-header .dt-tab,#phmo-dt-header .dt-btn{display:inline-flex!important;flex-direction:row!important;align-items:center!important;justify-content:center!important;margin:0!important;padding:.44rem .82rem!important;border:1px solid var(--border)!important;border-radius:8px!important;background:transparent!important;color:var(--text)!important;cursor:pointer!important;font-weight:600!important;font-size:.82rem!important;line-height:1.2!important;white-space:nowrap!important;flex:0 0 auto!important}
#phmo-dt-header .dt-btn{background:rgba(15,23,42,.35)!important}
[data-theme="light"] #phmo-dt-header .dt-btn{background:rgba(255,255,255,.58)!important;color:var(--text)!important}
#phmo-dt-header .dt-tab:hover,#phmo-dt-header .dt-tab.active,#phmo-dt-header .dt-btn:hover{border-color:var(--accent)!important;color:var(--accent)!important;box-shadow:var(--glow)!important}
#phmo-dt-main{position:relative!important;z-index:1!important;flex:1!important;width:100%!important;max-width:none!important;margin:0!important;padding:4.5rem 1rem 1.25rem!important}
body.phem-fs-active #phmo-dt-main{z-index:30000!important}
body.phem-fs-active #phmo-dt-header{opacity:0!important;pointer-events:none!important;z-index:-1!important}
/* Prevent unscoped Monitor table/cell CSS from leaking into Email Studio Stage */
#phem-studio .phem-st-inner table{width:100%!important;min-width:0!important;max-width:100%!important;border-collapse:collapse!important}
#phem-studio .phem-st-inner th,#phem-studio .phem-st-inner td{min-width:0!important;border-bottom-width:0;padding:revert}

/* Neutralize global PHRQ button rule on non-LiveMap panes */
#pane-overview button,#pane-monitor button,#pane-apibar button,#pane-cdn button{display:inline-flex!important;flex-direction:row!important;align-items:center!important;justify-content:center!important;margin-top:0!important}

/* Overview isolation + rich panels + light/dark themes */
#pane-overview .ov-top{display:flex!important;align-items:center!important;justify-content:space-between!important;gap:.85rem!important;flex-wrap:wrap!important;margin-bottom:1rem!important}
#pane-overview .ov-top h2{margin:0!important;font-size:clamp(1.15rem,2vw,1.45rem)!important;color:var(--text)!important}
#pane-overview .ov-sub,#pane-overview .ov-meta{color:var(--muted)!important;font-size:.8rem!important;display:block!important;margin-top:.2rem!important}
#pane-overview .ov-actions{display:flex!important;align-items:center!important;gap:.45rem!important;flex-wrap:wrap!important}
#pane-overview .ov-actions .btn{background:var(--panel)!important;border:1px solid var(--border)!important;color:var(--text)!important;border-radius:8px!important;padding:.48rem .92rem!important;font-size:.84rem!important;font-weight:600!important;cursor:pointer!important;text-decoration:none!important}
#pane-overview .ov-actions .btn:not(.ov-btn-primary):hover{border-color:var(--accent)!important;color:var(--accent)!important}
#pane-overview .ov-actions .ov-btn-primary,#pane-overview .ov-btn-primary{background:#0284c7!important;border-color:#0284c7!important;color:#ffffff!important}
#pane-overview .ov-actions .ov-btn-primary:hover,#pane-overview .ov-btn-primary:hover{background:#0369a1!important;border-color:#0369a1!important;color:#ffffff!important}
#pane-overview .cards{display:grid!important;grid-template-columns:repeat(4,minmax(0,1fr))!important;gap:.85rem!important;margin-bottom:1rem!important}
#pane-overview .card{background:var(--panel)!important;border:1px solid var(--border)!important;border-radius:12px!important;padding:1rem!important;box-shadow:var(--glow)!important}
#pane-overview .card small{color:var(--muted)!important}
#pane-overview .card strong{color:var(--accent)!important;margin:.25rem 0 0!important}
#pane-overview .card strong.ov-ok,#pane-overview .ov-ok{color:#10b981!important}
#pane-overview .card strong.ov-warn,#pane-overview .ov-warn{color:#f59e0b!important}
#pane-overview .ov-grid{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:1rem!important;margin-bottom:1rem!important}
#pane-overview .ov-panel{background:var(--panel)!important;border:1px solid var(--border)!important;border-radius:12px!important;overflow:hidden!important;box-shadow:var(--glow)!important}
#pane-overview .ov-panel-head{display:flex!important;align-items:center!important;justify-content:space-between!important;gap:.75rem!important;flex-wrap:wrap!important;padding:.85rem 1.05rem!important;border-bottom:1px solid var(--border)!important;background:var(--panel2)!important}
#pane-overview .ov-panel-head h3{margin:0!important;font-size:.95rem!important;color:var(--text)!important}
#pane-overview .ov-panel-body{padding:.95rem 1.05rem!important}
#pane-overview .ov-mini-title{margin:.95rem 0 .45rem!important;font-size:.76rem!important;text-transform:uppercase!important;letter-spacing:.05em!important;color:var(--accent)!important}
#pane-overview .ov-kv-list{display:flex!important;flex-direction:column!important;gap:.45rem!important}
#pane-overview .ov-kv{display:flex!important;align-items:center!important;justify-content:space-between!important;gap:.75rem!important;flex-wrap:wrap!important;padding:.45rem 0!important;border-bottom:1px solid var(--border)!important;font-size:.86rem!important}
#pane-overview .ov-kv:last-child{border-bottom:0!important}
#pane-overview .ov-kv code{color:var(--accent)!important;font-family:ui-monospace,monospace!important;font-size:.82rem!important}
#pane-overview .ov-tags{display:flex!important;flex-wrap:wrap!important;gap:.4rem!important}
#pane-overview .ov-pill{display:inline-flex!important;align-items:center!important;padding:3px 9px!important;border-radius:999px!important;font-size:.74rem!important;font-weight:700!important;border:1px solid transparent!important;white-space:nowrap!important}
#pane-overview .ov-pill.ok{background:rgba(16,185,129,.16)!important;color:#10b981!important;border-color:rgba(16,185,129,.35)!important}
#pane-overview .ov-pill.warn{background:rgba(245,158,11,.16)!important;color:#f59e0b!important;border-color:rgba(245,158,11,.35)!important}
#pane-overview .ov-pill.bad{background:rgba(239,68,68,.16)!important;color:#f43f5e!important;border-color:rgba(239,68,68,.35)!important}
#pane-overview .ov-pill.info{background:rgba(56,189,248,.16)!important;color:var(--accent)!important;border-color:rgba(56,189,248,.35)!important}
#pane-overview .ov-pill.muted{background:rgba(148,163,184,.14)!important;color:var(--muted)!important;border-color:var(--border)!important}
#pane-overview .ov-pill.method-get{background:rgba(236,72,153,.16)!important;color:#f472b6!important}
#pane-overview .ov-pill.method-post{background:rgba(37,99,235,.2)!important;color:#60a5fa!important}
#pane-overview .ov-pill.method-put,#pane-overview .ov-pill.method-patch{background:rgba(16,185,129,.18)!important;color:#34d399!important}
#pane-overview .ov-pill.method-delete{background:rgba(239,68,68,.18)!important;color:#fb7185!important}
#pane-overview #ov-route-search{min-width:min(100%,260px)!important;padding:.45rem .75rem!important;font-size:.84rem!important}
#pane-overview .ov-table-wrap{overflow:auto!important;max-height:380px!important;scrollbar-width:thin!important}
#pane-overview .ov-table{width:100%!important;border-collapse:collapse!important;min-width:640px!important}
#pane-overview .ov-table th,#pane-overview .ov-table td{text-align:left!important;padding:.65rem .95rem!important;border-bottom:1px solid var(--border)!important;font-size:.85rem!important}
#pane-overview .ov-table th{position:sticky!important;top:0!important;background:var(--panel2)!important;color:var(--muted)!important;font-size:.75rem!important;text-transform:uppercase!important;z-index:1!important}
#pane-overview .ov-table td code{color:var(--accent)!important;font-family:ui-monospace,monospace!important}
#pane-overview .ov-test-btn{padding:.35rem .7rem!important;border-radius:7px!important;border:1px solid var(--border)!important;background:var(--bg)!important;color:var(--text)!important;font-size:.78rem!important;font-weight:600!important;cursor:pointer!important}
#pane-overview .ov-test-btn:hover{border-color:var(--accent)!important;color:var(--accent)!important}
[data-theme="light"] #pane-overview .ov-panel,[data-theme="light"] #pane-overview .card{background:#ffffff!important;border-color:#cbd5e1!important;box-shadow:0 2px 10px rgba(15,23,42,.05)!important}
[data-theme="light"] #pane-overview .ov-panel-head,[data-theme="light"] #pane-overview .ov-table th{background:#f8fafc!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-overview .ov-pill.method-get{color:#be185d!important}
[data-theme="light"] #pane-overview .ov-pill.method-post{color:#1d4ed8!important}
[data-theme="light"] #pane-overview .ov-pill.method-put,[data-theme="light"] #pane-overview .ov-pill.method-patch{color:#047857!important}
[data-theme="light"] #pane-overview .ov-pill.method-delete{color:#be123c!important}
[data-theme="light"] #pane-overview .ov-test-btn,[data-theme="light"] #pane-overview .ov-actions .btn{background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important;box-shadow:0 1px 3px rgba(15,23,42,.06)!important}
[data-theme="light"] #pane-overview .ov-actions .btn:not(.ov-btn-primary):hover{border-color:#0284c7!important;color:#0284c7!important}
[data-theme="light"] #pane-overview .ov-actions .ov-btn-primary{background:#0284c7!important;border-color:#0284c7!important;color:#ffffff!important}
[data-theme="light"] #pane-overview .ov-actions .ov-btn-primary:hover{background:#0369a1!important;border-color:#0369a1!important;color:#ffffff!important}
[data-theme="light"] #pane-overview #ov-route-search{background:#ffffff!important;color:#0f172a!important;border:1px solid #cbd5e1!important;border-radius:8px!important}
[data-theme="light"] #pane-overview .ov-kv span,[data-theme="light"] #pane-overview .ov-table td{color:#0f172a!important}
@media (max-width:1024px){#pane-overview .cards{grid-template-columns:repeat(2,minmax(0,1fr))!important}}
@media (max-width:900px){#pane-overview .ov-grid{grid-template-columns:1fr!important}}
@media (max-width:520px){#pane-overview .cards{grid-template-columns:1fr!important}}

/* Monitor pane isolation + complete light/dark themes + pagination + responsive */
#pane-monitor{color:var(--text)!important}
#pane-monitor .wrap{width:min(1500px,100%)!important;padding:8px 2px 32px!important;color:var(--text)!important}
#pane-monitor header{position:relative!important;top:auto!important;left:auto!important;right:auto!important;z-index:1!important;background:transparent!important;border-bottom:1px solid var(--border)!important;padding:0 0 12px!important;box-shadow:none!important}
#pane-monitor h1{color:var(--text)!important;text-align:left!important;font-size:clamp(1.45rem,2.6vw,1.9rem)!important;margin:0!important}
#pane-monitor h1 span{color:var(--accent)!important}
#pane-monitor .panel,#pane-monitor .table-wrap,#pane-monitor pre{overflow-x:auto!important}
#pane-monitor .scroll,#pane-monitor .problem-cards,#pane-monitor pre{scrollbar-width:thin!important;scrollbar-color:#334155 transparent!important}
#pane-monitor .scroll::-webkit-scrollbar,#pane-monitor .problem-cards::-webkit-scrollbar,#pane-monitor pre::-webkit-scrollbar{width:6px!important;height:6px!important}
#pane-monitor .scroll::-webkit-scrollbar-thumb,#pane-monitor .problem-cards::-webkit-scrollbar-thumb,#pane-monitor pre::-webkit-scrollbar-thumb{background:#334155!important;border-radius:999px!important}
#pane-monitor .card,#pane-monitor .panel{background:var(--panel)!important;border:1px solid var(--border)!important;color:var(--text)!important}
#pane-monitor .issue-card{background:var(--panel2)!important;border:1px solid var(--border)!important;color:var(--text)!important}
#pane-monitor td,#pane-monitor strong,#pane-monitor h2,#pane-monitor h3,#pane-monitor p,#pane-monitor dd,#pane-monitor li{color:var(--text)!important}
#pane-monitor .card.problem strong,#pane-monitor .issue-count{color:#fb7185!important}
#pane-monitor .card.good strong{color:#34d399!important}
#pane-monitor code,#pane-monitor summary{color:#7dd3fc!important}
#pane-monitor #phmo-monitor-filter-form button[type="submit"]{background:#0284c7!important;color:#ffffff!important;border:1px solid #0284c7!important;font-weight:700!important}
#pane-monitor #phmo-monitor-filter-form button[type="submit"]:hover{background:#0369a1!important}
#pane-monitor #phmo-monitor-filter-form button[type="submit"]:disabled{opacity:.65!important;cursor:wait!important}
#pane-monitor .phmo-pagination{display:flex!important;align-items:center!important;justify-content:space-between!important;gap:12px!important;flex-wrap:wrap!important;padding:12px 16px!important;border-top:1px solid var(--border)!important;background:var(--panel2)!important}
#pane-monitor .phmo-page-info,#pane-monitor .phmo-pg-num,#pane-monitor .phmo-per-page{font-size:13px!important;color:var(--muted)!important;display:inline-flex!important;align-items:center!important;gap:6px!important}
#pane-monitor .phmo-page-controls{display:flex!important;align-items:center!important;gap:8px!important;flex-wrap:wrap!important}
#pane-monitor #phmo-rec-size{padding:5px 8px!important;border-radius:7px!important;font-size:13px!important}
#pane-monitor .phmo-pg-btn{padding:6px 12px!important;border-radius:7px!important;border:1px solid var(--border)!important;background:var(--panel)!important;color:var(--text)!important;font-size:13px!important;font-weight:600!important}
#pane-monitor .phmo-pg-btn:hover:not(:disabled){border-color:var(--accent)!important;color:var(--accent)!important}
#pane-monitor .phmo-pg-btn:disabled{opacity:.45!important;cursor:not-allowed!important}

/* Monitor Light Theme explicit contrast */
[data-theme="light"] #pane-monitor,[data-theme="light"] #pane-monitor .wrap,[data-theme="light"] #pane-monitor h1,[data-theme="light"] #pane-monitor h2,[data-theme="light"] #pane-monitor h3,[data-theme="light"] #pane-monitor td,[data-theme="light"] #pane-monitor strong,[data-theme="light"] #pane-monitor p,[data-theme="light"] #pane-monitor dd,[data-theme="light"] #pane-monitor li{color:#0f172a!important}
[data-theme="light"] #pane-monitor h1 span,[data-theme="light"] #pane-monitor summary{color:#0284c7!important}
[data-theme="light"] #pane-monitor code{color:#0369a1!important;background:#e0f2fe!important;padding:2px 6px!important;border-radius:5px!important}
[data-theme="light"] #pane-monitor .card,[data-theme="light"] #pane-monitor .panel{background:#ffffff!important;border-color:#cbd5e1!important;box-shadow:0 2px 10px rgba(15,23,42,.06)!important}
[data-theme="light"] #pane-monitor .issue-card,[data-theme="light"] #pane-monitor .phmo-pagination{background:#f8fafc!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-monitor .card.problem strong,[data-theme="light"] #pane-monitor .issue-count{color:#dc2626!important}
[data-theme="light"] #pane-monitor .card.good strong{color:#059669!important}
[data-theme="light"] #pane-monitor th{background:#f1f5f9!important;color:#334155!important;border-bottom:1px solid #cbd5e1!important}
[data-theme="light"] #pane-monitor td,[data-theme="light"] #pane-monitor .events li,[data-theme="light"] #pane-monitor .panel h2{border-color:#e2e8f0!important}
[data-theme="light"] #pane-monitor .muted,[data-theme="light"] #pane-monitor small,[data-theme="light"] #pane-monitor dt,[data-theme="light"] #pane-monitor .label,[data-theme="light"] #pane-monitor .sub,[data-theme="light"] #pane-monitor .phmo-page-info,[data-theme="light"] #pane-monitor .phmo-pg-num,[data-theme="light"] #pane-monitor .phmo-per-page{color:#475569!important}
[data-theme="light"] #pane-monitor .pill,[data-theme="light"] #pane-monitor input,[data-theme="light"] #pane-monitor select,[data-theme="light"] #pane-monitor option,[data-theme="light"] #pane-monitor pre,[data-theme="light"] #pane-monitor .issue-raw,[data-theme="light"] #pane-monitor .bar-track{color-scheme:light!important;background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-monitor input::placeholder{color:#64748b!important}
[data-theme="light"] #pane-monitor pre{background:#f8fafc!important}
[data-theme="light"] #pane-monitor .phmo-pg-btn{background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-monitor .phmo-pg-btn:hover:not(:disabled){border-color:#0284c7!important;color:#0284c7!important}
[data-theme="light"] #pane-monitor .badge.info{background:#dbeafe!important;color:#1e40af!important}
[data-theme="light"] #pane-monitor .badge.warning{background:#fef3c7!important;color:#92400e!important}
[data-theme="light"] #pane-monitor .badge.error,[data-theme="light"] #pane-monitor .badge.critical{background:#ffe4e6!important;color:#be123c!important}
[data-theme="light"] #pane-monitor .badge.notice{background:#ede9fe!important;color:#5b21b6!important}
[data-theme="light"] #pane-monitor .badge.debug{background:#e2e8f0!important;color:#334155!important}
[data-theme="light"] #pane-monitor .scroll,[data-theme="light"] #pane-monitor .problem-cards,[data-theme="light"] #pane-monitor pre{scrollbar-color:#cbd5e1 transparent!important}
[data-theme="light"] #pane-monitor .scroll::-webkit-scrollbar-thumb,[data-theme="light"] #pane-monitor .problem-cards::-webkit-scrollbar-thumb,[data-theme="light"] #pane-monitor pre::-webkit-scrollbar-thumb{background:#cbd5e1!important}

/* API Bar pane isolation: full viewport, no page scroll, comfortable dark & light themes */
body.dt-apibar-active{height:100vh!important;height:100dvh!important;overflow:hidden!important}
body.dt-apibar-active #phmo-dt-main,#phmo-dt-main:has(#pane-apibar.active){padding:var(--dt-hdr-h,56px) 0 0 0!important;margin:0!important;width:100%!important;max-width:none!important;overflow:hidden!important}
#pane-apibar{color-scheme:dark!important;width:100%!important;height:calc(100vh - var(--dt-hdr-h,56px))!important;height:calc(100dvh - var(--dt-hdr-h,56px))!important;min-height:0!important;overflow:hidden!important;background:#080e1a!important;color:#e2e8f0!important}
#pane-apibar *{scrollbar-width:thin!important;scrollbar-color:#334155 transparent!important}
#pane-apibar *::-webkit-scrollbar{width:6px!important;height:6px!important}
#pane-apibar *::-webkit-scrollbar-track{background:transparent!important}
#pane-apibar *::-webkit-scrollbar-thumb{background:#334155!important;border-radius:999px!important}
#pane-apibar *::-webkit-scrollbar-thumb:hover{background:#475569!important}
#pane-apibar.active{display:flex!important;flex-direction:column-reverse!important}
#pane-apibar #top-resizer,#pane-apibar #open-button,#pane-apibar #api-bar-controls{display:none!important}
#pane-apibar #api-bar{position:relative!important;top:auto!important;bottom:auto!important;left:auto!important;right:auto!important;flex:1 1 46%!important;min-height:0!important;height:auto!important;max-height:none!important;width:100%!important;display:flex!important;flex-direction:column!important;background:#080e1a!important;color:#e2e8f0!important;border:none!important;border-bottom:1px solid #1e293b!important;border-radius:0!important;box-shadow:none!important;overflow:visible!important;resize:none!important;z-index:3!important}
#pane-apibar #api-bar-header{flex:0 0 auto!important;position:relative!important;cursor:default!important;padding:8px 14px!important;background:#0f172a!important;border-bottom:1px solid #1e293b!important}
#pane-apibar #api-bar-title{position:relative!important;width:100%!important;justify-content:space-between!important;flex-wrap:wrap!important;gap:10px!important;padding:0!important}
#pane-apibar #left-title a{color:#38bdf8!important;font-size:14px!important}
#pane-apibar .input-container{flex:1 1 auto!important;min-width:0!important;gap:6px!important;align-items:center!important;justify-content:flex-end!important}
#pane-apibar .grouped-button{display:flex!important;flex-wrap:nowrap!important;flex:1 1 280px!important;min-width:0!important;gap:0!important}
#pane-apibar .grouped-button input{flex:1 1 auto!important;min-width:0!important;min-height:34px!important;padding:0 10px!important;border-radius:6px 0 0 6px!important;background:#090f1d!important;color:#e2e8f0!important;border:1px solid #334155!important}
#pane-apibar .grouped-button button{flex:0 0 auto!important;border-radius:0 6px 6px 0!important;padding:0 10px!important;min-height:34px!important;background:#1e293b!important;color:#e2e8f0!important;border:1px solid #334155!important;border-left:0!important}
#pane-apibar #method-select,#pane-apibar #custom-method-input,#pane-apibar #body-type-select{min-height:34px!important;padding:0 10px!important;background:#090f1d!important;color:#e2e8f0!important;border:1px solid #334155!important;border-radius:6px!important;cursor:pointer!important}
#pane-apibar #send-button{min-height:34px!important;padding:0 16px!important;border:1px solid #0284c7!important;border-radius:6px!important;background:#0284c7!important;color:#ffffff!important;font-weight:700!important}
#pane-apibar #send-button:hover{background:#0369a1!important}
#pane-apibar #url-dropdown{z-index:60!important;max-height:min(62vh,360px)!important;background:#0f172a!important;border:1px solid #334155!important;border-radius:10px!important;box-shadow:0 16px 36px rgba(0,0,0,.45)!important;padding:0!important}
#pane-apibar #url-dropdown .api-dd-head{background:#172033!important;border-bottom:1px solid #1e293b!important}
#pane-apibar #url-dropdown .api-dd-search{background:#090f1d!important;color:#e2e8f0!important;border:1px solid #334155!important}
#pane-apibar #url-dropdown .dropdown-option{padding:9px 12px!important;color:#e2e8f0!important;border-bottom:1px solid #1e293b!important;cursor:pointer!important}
#pane-apibar #url-dropdown .dropdown-option:hover{background:rgba(56,189,248,.12)!important}
#pane-apibar #api-bar-content{flex:1 1 auto!important;min-height:0!important;display:flex!important;align-items:stretch!important;gap:8px!important;padding:10px 14px!important;background:#080e1a!important;overflow:hidden!important}
#pane-apibar #api-bar-content .api-section{flex:1 1 0!important;min-width:0!important;min-height:0!important;height:100%!important;overflow-y:auto!important;margin:0!important;padding:10px 12px!important;background:#0f172a!important;border:1px solid #1e293b!important;border-radius:8px!important;color:#e2e8f0!important}
#pane-apibar .api-section h3{color:#38bdf8!important;margin:0 0 8px!important;font-size:12px!important;letter-spacing:.05em!important;text-transform:uppercase!important}
#pane-apibar .body-header{margin-block-start:0!important;margin-bottom:8px!important;gap:8px!important}
#pane-apibar .key-value-pair{gap:6px!important;margin-bottom:6px!important;align-items:center!important}
#pane-apibar .api-section input,#pane-apibar .api-section textarea{min-height:30px!important;padding:4px 8px!important;margin-bottom:0!important;background:#090f1d!important;color:#e2e8f0!important;border:1px solid #334155!important;border-radius:6px!important;font-size:12.5px!important}
#pane-apibar .add-button{margin-top:6px!important;padding:5px 10px!important;font-size:12px!important}
#pane-apibar .remove-event{height:30px!important;min-width:30px!important;flex:0 0 30px!important}
#pane-apibar .add-button,#pane-apibar .remove-event,#pane-apibar #result-actions button{background:#1e293b!important;color:#e2e8f0!important;border:1px solid #334155!important;border-radius:6px!important}
#pane-apibar .resizer{width:4px!important;background:#1e293b!important;border-radius:4px!important;flex:0 0 auto!important}
#pane-apibar .resizer:hover{background:#38bdf8!important}
#pane-apibar #result{flex:1 1 54%!important;min-height:0!important;display:flex!important;flex-direction:column!important;overflow:hidden!important;padding:0!important;background:#080e1a!important;z-index:1!important}
#pane-apibar #result h1{flex:0 0 auto!important;display:flex!important;flex-direction:row!important;align-items:center!important;justify-content:flex-start!important;gap:10px!important;flex-wrap:wrap!important;margin:0!important;padding:7px 14px!important;font-size:13.5px!important;font-weight:700!important;background:#0f172a!important;color:#e2e8f0!important;border-bottom:1px solid #1e293b!important}
#pane-apibar #result h1 > div{display:inline-flex!important;flex-direction:row!important;align-items:center!important;gap:6px!important;margin:0!important}
#pane-apibar #result ms,#pane-apibar #result dt{font-size:12px!important;font-weight:600!important;padding:2px 8px!important;border-radius:999px!important;background:rgba(56,189,248,.14)!important;color:#38bdf8!important;font-family:ui-monospace,monospace!important}
#pane-apibar #result small{font-size:12px!important;font-weight:600!important;color:#94a3b8!important;margin:0!important;font-family:ui-monospace,monospace!important}
#pane-apibar #result-actions{margin-left:auto!important;display:inline-flex!important;align-items:center!important;gap:6px!important}
#pane-apibar #api-result-content{flex:1 1 auto!important;min-height:0!important;height:auto!important;display:flex!important;align-items:stretch!important;gap:8px!important;padding:10px 14px!important;background:#080e1a!important;overflow:hidden!important}
#pane-apibar #headerArea,#pane-apibar #bodyArea{flex:1 1 0!important;min-width:0!important;min-height:0!important;height:100%!important;display:flex!important;flex-direction:column!important;overflow:hidden!important;margin:0!important;padding:10px 12px!important;background:#0f172a!important;border:1px solid #1e293b!important;border-radius:8px!important}
#pane-apibar .result-pair{flex:1 1 auto!important;min-height:0!important;margin:0!important;display:flex!important}
#pane-apibar #result-header,#pane-apibar #result-output{flex:1 1 auto!important;width:100%!important;min-height:0!important;max-height:none!important;height:100%!important;margin:0!important;padding:10px!important;overflow:auto!important;background:#090f1d!important;color:#cbd5e1!important;border:1px solid #1e293b!important;border-radius:6px!important;white-space:pre-wrap!important;word-break:break-word!important;font-size:12.5px!important;line-height:1.5!important}

/* Comfortable Light Theme for API Bar (match higher ID specificity cleanly) */
[data-theme="light"] #pane-apibar{color-scheme:light!important}
[data-theme="light"] #pane-apibar *{scrollbar-color:#cbd5e1 transparent!important}
[data-theme="light"] #pane-apibar *::-webkit-scrollbar-thumb{background:#cbd5e1!important}
[data-theme="light"] #pane-apibar *::-webkit-scrollbar-thumb:hover{background:#94a3b8!important}
[data-theme="light"] #pane-apibar,[data-theme="light"] #pane-apibar #api-bar,[data-theme="light"] #pane-apibar #result,[data-theme="light"] #pane-apibar #api-bar-content,[data-theme="light"] #pane-apibar #api-result-content{background:#f1f5f9!important;color:#0f172a!important}
[data-theme="light"] #pane-apibar #api-bar{border-bottom-color:#cbd5e1!important}
[data-theme="light"] #pane-apibar #api-bar-header,[data-theme="light"] #pane-apibar #result h1,[data-theme="light"] #pane-apibar #api-bar-content .api-section,[data-theme="light"] #pane-apibar #headerArea,[data-theme="light"] #pane-apibar #bodyArea{background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important;box-shadow:0 1px 4px rgba(15,23,42,.05)!important}
[data-theme="light"] #pane-apibar #left-title a,[data-theme="light"] #pane-apibar .api-section h3{color:#0284c7!important}
[data-theme="light"] #pane-apibar #result ms,[data-theme="light"] #pane-apibar #result dt{background:#e0f2fe!important;color:#0369a1!important}
[data-theme="light"] #pane-apibar #result small{color:#475569!important}
[data-theme="light"] #pane-apibar .grouped-button input,[data-theme="light"] #pane-apibar #method-select,[data-theme="light"] #pane-apibar #custom-method-input,[data-theme="light"] #pane-apibar #body-type-select,[data-theme="light"] #pane-apibar #method-select option,[data-theme="light"] #pane-apibar #body-type-select option,[data-theme="light"] #pane-apibar .api-section input,[data-theme="light"] #pane-apibar .api-section textarea,[data-theme="light"] #pane-apibar #result-header,[data-theme="light"] #pane-apibar #result-output{color-scheme:light!important;background:#f8fafc!important;color:#0f172a!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-apibar input::placeholder,[data-theme="light"] #pane-apibar textarea::placeholder{color:#64748b!important}
[data-theme="light"] #pane-apibar .grouped-button button,[data-theme="light"] #pane-apibar .add-button,[data-theme="light"] #pane-apibar #result-actions button,[data-theme="light"] #pane-apibar .remove-event{background:#e2e8f0!important;color:#0f172a!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-apibar .grouped-button button:hover,[data-theme="light"] #pane-apibar .add-button:hover,[data-theme="light"] #pane-apibar #result-actions button:hover{background:#cbd5e1!important}
[data-theme="light"] #pane-apibar #send-button{background:#0284c7!important;color:#ffffff!important;border-color:#0284c7!important}
[data-theme="light"] #pane-apibar .resizer{background:#cbd5e1!important}
[data-theme="light"] #pane-apibar .resizer:hover{background:#0284c7!important}
[data-theme="light"] #pane-apibar #url-dropdown{background:#ffffff!important;border-color:#cbd5e1!important;box-shadow:0 14px 32px rgba(15,23,42,.14)!important}
[data-theme="light"] #pane-apibar #url-dropdown .api-dd-head{background:#f8fafc!important;border-bottom-color:#e2e8f0!important}
[data-theme="light"] #pane-apibar #url-dropdown .api-dd-search{background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-apibar #url-dropdown .api-dd-count,[data-theme="light"] #pane-apibar #url-dropdown .api-dd-short,[data-theme="light"] #pane-apibar #url-dropdown .api-dd-empty{color:#64748b!important}
[data-theme="light"] #pane-apibar #url-dropdown .api-dd-method{background:#e0f2fe!important;color:#0369a1!important}
[data-theme="light"] #pane-apibar #url-dropdown .api-dd-method.m-post{background:#d1fae5!important;color:#047857!important}
[data-theme="light"] #pane-apibar #url-dropdown .api-dd-method.m-put,[data-theme="light"] #pane-apibar #url-dropdown .api-dd-method.m-patch{background:#fef3c7!important;color:#b45309!important}
[data-theme="light"] #pane-apibar #url-dropdown .api-dd-method.m-delete{background:#ffe4e6!important;color:#be123c!important}
[data-theme="light"] #pane-apibar #url-dropdown .dropdown-option{color:#0f172a!important;border-bottom-color:#e2e8f0!important}
[data-theme="light"] #pane-apibar #url-dropdown .dropdown-option:hover{background:#f0f9ff!important}

/* CDN pane isolation + light/dark theme + bottom footer + modal popup + responsive */
#pane-cdn{max-width:1200px!important;margin:0 auto!important;width:100%!important;color:var(--text)!important}
#pane-cdn.active{display:flex!important;flex-direction:column!important;min-height:calc(100vh - var(--dt-hdr-h,56px) - 1.5rem)!important;min-height:calc(100dvh - var(--dt-hdr-h,56px) - 1.5rem)!important}
#pane-cdn > h1{color:var(--text)!important;margin:.15rem 0 .85rem!important;font-size:clamp(1.35rem,2.6vw,1.85rem)!important;font-weight:800!important;letter-spacing:-.01em!important;text-align:center!important}
#pane-cdn .phcd-toolbar{margin:0 auto 1rem!important;width:100%!important;gap:.5rem!important}
#pane-cdn .phcd-toolbar button{background:var(--panel)!important;color:var(--text)!important;border:1px solid var(--border)!important;border-radius:8px!important;padding:.48rem .95rem!important;font-size:.85rem!important;font-weight:600!important}
#pane-cdn .phcd-toolbar button:hover{border-color:var(--accent)!important;color:var(--accent)!important}
#pane-cdn .phcd-status{color:var(--muted)!important;font-size:.85rem!important}
#pane-cdn .phcd-status[data-state="ok"]{color:#10b981!important}
#pane-cdn .phcd-status[data-state="error"]{color:#ef4444!important}
#pane-cdn .tabs{display:flex!important;flex-direction:row!important;flex-wrap:wrap!important;justify-content:center!important;gap:6px!important;padding:5px!important;background:var(--panel)!important;border:1px solid var(--border)!important;border-radius:11px!important;margin:0 0 1rem!important;backdrop-filter:none!important}
#pane-cdn .tab{flex:1 1 120px!important;display:inline-flex!important;flex-direction:row!important;align-items:center!important;justify-content:center!important;margin:0!important;padding:.62rem 1rem!important;border:0!important;border-bottom:0!important;border-radius:7px!important;background:transparent!important;color:var(--muted)!important;font-weight:600!important;font-size:.9rem!important;transition:all .18s ease!important}
#pane-cdn .tab:hover{color:var(--text)!important;background:rgba(148,163,184,.14)!important}
#pane-cdn .tab.active{background:#0284c7!important;color:#ffffff!important;box-shadow:0 2px 10px rgba(2,132,199,.25)!important}
#pane-cdn .search-box{margin:0 0 1rem!important}
#pane-cdn .search-box input{width:100%!important;max-width:640px!important;padding:.72rem 1rem!important;border:1px solid var(--border)!important;border-radius:10px!important;background:var(--panel)!important;color:var(--text)!important;font-size:.95rem!important}
#pane-cdn .search-box input:focus{border-color:var(--accent)!important;outline:none!important;box-shadow:var(--glow)!important}
#pane-cdn #search-tab,#pane-cdn #installed-tab,#pane-cdn #update-tab{margin-bottom:1.5rem!important;backdrop-filter:none!important}
#pane-cdn .results,#pane-cdn .installed-packages,#pane-cdn .update-packages{margin-top:.5rem!important;gap:.65rem!important}
#pane-cdn .result-item,#pane-cdn .installed-item,#pane-cdn .update-item{background:var(--panel)!important;color:var(--text)!important;border:1px solid var(--border)!important;border-radius:10px!important;padding:.85rem 1rem!important;gap:.75rem!important;transition:border-color .18s,transform .18s!important;backdrop-filter:none!important}
#pane-cdn .result-item:hover,#pane-cdn .installed-item:hover,#pane-cdn .update-item:hover{transform:translateY(-2px)!important;border-color:var(--accent)!important}
#pane-cdn .result-item strong,#pane-cdn .installed-item strong,#pane-cdn .update-item strong{color:var(--accent)!important;font-size:.95rem!important}
#pane-cdn .phcd-empty{justify-content:center!important;color:var(--muted)!important;text-align:center!important}
#pane-cdn .result-item button,#pane-cdn .installed-item button,#pane-cdn .update-item button{padding:.48rem .95rem!important;border:1px solid #0284c7!important;border-radius:7px!important;background:#0284c7!important;color:#ffffff!important;font-size:.84rem!important;font-weight:600!important;margin:0!important}
#pane-cdn .result-item button:hover,#pane-cdn .installed-item button:hover,#pane-cdn .update-item button:hover{background:#0369a1!important}
#pane-cdn .result-item button:disabled,#pane-cdn .installed-item button:disabled,#pane-cdn .update-item button:disabled{opacity:.65!important;cursor:wait!important}
#pane-cdn .footer{position:relative!important;bottom:auto!important;left:auto!important;width:100%!important;margin-top:auto!important;padding:12px 16px!important;border-radius:10px!important;background:var(--panel)!important;color:var(--muted)!important;border:1px solid var(--border)!important;text-align:center!important;font-size:.86rem!important;backdrop-filter:none!important}
#pane-cdn .modal{position:fixed!important;inset:0!important;z-index:10050!important;padding:1rem!important;background:rgba(2,6,23,.65)!important;backdrop-filter:blur(8px)!important;align-items:center!important;justify-content:center!important}
#pane-cdn .modal-content{padding:0!important;margin:auto!important;background:var(--panel)!important;color:var(--text)!important;border:1px solid var(--border)!important;border-radius:14px!important;max-width:520px!important;width:100%!important;max-height:82vh!important;display:flex!important;flex-direction:column!important;overflow:hidden!important;text-align:left!important;box-shadow:0 20px 50px rgba(0,0,0,.38)!important}
#pane-cdn .modal-header{position:relative!important;padding:14px 18px!important;margin:0!important;background:var(--panel2)!important;border-bottom:1px solid var(--border)!important;text-align:left!important}
#pane-cdn .modal-header h2{margin:0!important;font-size:1.05rem!important;color:var(--text)!important}
#pane-cdn #modal-details-modal-content,#pane-cdn #modal-versions-modal-content{padding:16px 18px!important;margin:0!important;overflow-y:auto!important;color:var(--text)!important;line-height:1.6!important}
#pane-cdn #modal-details-modal-content p{margin:0 0 .5rem!important;overflow-wrap:anywhere!important}
#pane-cdn .modal-footer{padding:12px 18px!important;margin:0!important;background:var(--panel2)!important;border-top:1px solid var(--border)!important;display:flex!important;justify-content:flex-end!important;gap:.5rem!important}
#pane-cdn .modal-footer button{margin:0!important;padding:.48rem 1.1rem!important;border-radius:7px!important;background:#0284c7!important;color:#ffffff!important;border:1px solid #0284c7!important;font-weight:600!important}
#pane-cdn .toast{z-index:10060!important;bottom:20px!important;right:20px!important;padding:.72rem 1.15rem!important;border-radius:9px!important;background:var(--panel)!important;color:var(--text)!important;border:1px solid var(--border)!important;box-shadow:0 12px 30px rgba(0,0,0,.28)!important;font-weight:600!important}
[data-theme="light"] #pane-cdn{color:#0f172a!important}
[data-theme="light"] #pane-cdn .tabs{background:#e2e8f0!important;border-color:#cbd5e1!important}
[data-theme="light"] #pane-cdn .tab{color:#334155!important}
[data-theme="light"] #pane-cdn .tab:hover{color:#0f172a!important;background:rgba(255,255,255,.55)!important}
[data-theme="light"] #pane-cdn .tab.active{background:#0284c7!important;color:#ffffff!important}
[data-theme="light"] #pane-cdn .result-item,[data-theme="light"] #pane-cdn .installed-item,[data-theme="light"] #pane-cdn .update-item,[data-theme="light"] #pane-cdn .footer,[data-theme="light"] #pane-cdn .modal-content,[data-theme="light"] #pane-cdn .toast,[data-theme="light"] #pane-cdn .phcd-toolbar button{background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important;box-shadow:0 2px 8px rgba(15,23,42,.05)!important}
[data-theme="light"] #pane-cdn .modal-header,[data-theme="light"] #pane-cdn .modal-footer{background:#f8fafc!important;border-color:#cbd5e1!important;color:#0f172a!important}
[data-theme="light"] #pane-cdn .result-item strong,[data-theme="light"] #pane-cdn .installed-item strong,[data-theme="light"] #pane-cdn .update-item strong{color:#0284c7!important}
[data-theme="light"] #pane-cdn .search-box input,[data-theme="light"] #pane-cdn input,[data-theme="light"] #pane-cdn select,[data-theme="light"] #pane-cdn pre,[data-theme="light"] #pane-cdn textarea{background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important}

/* LiveMap pane isolation: viewport-full edge-to-edge with header clearance */
body.dt-livemap-active #phmo-dt-main,#phmo-dt-main:has(#pane-livemap.active){padding:0!important;margin:0!important;width:100%!important;max-width:none!important}
[data-theme="light"] body.dt-livemap-active #phmo-dt-header{background:rgba(241,245,249,.78)!important}
#pane-livemap{--dt-lm-side:clamp(210px,22%,320px);position:relative!important;width:100%!important;height:100vh!important;height:100dvh!important;min-height:100vh!important;overflow:hidden!important;border-radius:0!important;border:none!important;margin:0!important;background:#030712!important;color:#f8fafc!important}
#pane-livemap.active{display:block!important}
#pane-livemap #map{position:absolute!important;inset:0!important;width:100%!important;height:100%!important;z-index:1!important}
#pane-livemap .sidebar{position:absolute!important;top:var(--dt-hdr-h,56px)!important;bottom:0!important;left:0!important;width:var(--dt-lm-side)!important;z-index:5!important;overflow-y:auto!important}
#pane-livemap .details{position:absolute!important;top:var(--dt-hdr-h,56px)!important;bottom:0!important;right:0!important;width:var(--dt-lm-side)!important;z-index:5!important;overflow-y:auto!important}
#pane-livemap .header{position:absolute!important;top:calc(var(--dt-hdr-h,56px) + 10px)!important;left:calc(var(--dt-lm-side) + 12px)!important;right:calc(var(--dt-lm-side) + 12px)!important;width:auto!important;margin:0!important;z-index:6!important;flex-wrap:wrap!important}
#pane-livemap .footer{position:absolute!important;bottom:12px!important;left:calc(var(--dt-lm-side) + 12px)!important;right:calc(var(--dt-lm-side) + 12px)!important;width:auto!important;margin:0!important;z-index:6!important;flex-wrap:wrap!important}
#pane-livemap .header button,#pane-livemap .footer button,#pane-livemap .modal button{display:inline-flex!important;flex-direction:row!important;align-items:center!important;margin-top:0!important}
#pane-livemap .sidebar button{display:flex!important;flex-direction:column!important;width:100%!important;margin-top:8px!important}
#pane-livemap #settingsModal{position:fixed!important;top:var(--dt-hdr-h,56px)!important;left:0!important;right:0!important;bottom:0!important;height:calc(100vh - var(--dt-hdr-h,56px))!important;height:calc(100dvh - var(--dt-hdr-h,56px))!important;z-index:10080!important;padding:12px!important;box-sizing:border-box!important}
#pane-livemap #settingsModal .modal-content{width:min(94vw,560px)!important;max-width:calc(100vw - 24px)!important;max-height:100%!important;padding:0!important;display:flex!important;flex-direction:column!important;overflow:hidden!important}
#pane-livemap #settingsModal #settingsForm{display:flex!important;flex-direction:column!important;flex:1 1 auto!important;min-height:0!important;overflow:hidden!important;gap:0!important;margin:0!important;grid-template-columns:none!important}
#pane-livemap #settingsModal .lm-settings-body{flex:1 1 auto!important;min-height:0!important;overflow-y:auto!important;overflow-x:hidden!important}
#pane-livemap #settingsModal .lm-grid{display:grid!important;grid-template-columns:repeat(2,minmax(0,1fr))!important;gap:10px 12px!important}
@media (max-width:640px){#pane-livemap #settingsModal .lm-grid{grid-template-columns:1fr!important}}

<?php echo class_exists('PHPB') ? PHPB::studioCss() : ''; ?>
<?php echo (class_exists('PHDB') && method_exists('PHDB', 'studioCss')) ? PHDB::studioCss() : ''; ?>
<?php echo (class_exists('PHAI') && method_exists('PHAI', 'studioCss')) ? PHAI::studioCss() : ''; ?>
<?php echo (class_exists('PHWK') && method_exists('PHWK', 'studioCss')) ? PHWK::studioCss() : ''; ?>
<?php echo (class_exists('PHEM_Studio') && method_exists('PHEM_Studio', 'studioCss')) ? PHEM_Studio::studioCss() : ''; ?>
<?php echo (class_exists('PHPA') && method_exists('PHPA', 'studioCss')) ? PHPA::studioCss() : ''; ?>

/* Tablet & Mobile Responsiveness */
@media (max-width:900px){
  #pane-livemap{height:auto!important;min-height:100dvh!important;overflow:visible!important;display:none!important}
  #pane-livemap.active{display:flex!important;flex-direction:column!important;gap:.75rem!important;padding:calc(var(--dt-hdr-h,56px) + .75rem) .75rem .85rem!important}
  #pane-livemap .header,#pane-livemap .footer,#pane-livemap .sidebar,#pane-livemap .details{position:relative!important;top:auto!important;bottom:auto!important;left:auto!important;right:auto!important;width:100%!important;min-width:0!important;max-height:none!important;margin:0!important}
  #pane-livemap .header{order:1!important}
  #pane-livemap #map{order:2!important;position:relative!important;inset:auto!important;width:100%!important;height:clamp(300px,52dvh,480px)!important;min-height:300px!important;border-radius:10px!important;overflow:hidden!important}
  #pane-livemap .footer{order:3!important}
  #pane-livemap .sidebar{order:4!important;max-height:320px!important}
  #pane-livemap .details{order:5!important}
}
@media (max-width:768px){
  #phmo-dt-header{flex-wrap:wrap!important;padding:.5rem .75rem!important;gap:.5rem!important}
  #phmo-dt-header .brand{order:1;font-size:.86rem!important}
  #phmo-dt-header .dt-actions{order:2}
  #phmo-dt-header .dt-btn{padding:.38rem .7rem!important;font-size:.78rem!important}
  #phmo-dt-header .dt-tabs{order:3;flex:1 0 100%!important;justify-content:flex-start!important;padding-top:.2rem!important}
  #phmo-dt-main{padding:6.4rem .65rem 1rem!important}
  body.dt-livemap-active #phmo-dt-main,#phmo-dt-main:has(#pane-livemap.active){padding:0!important}
  #pane-apibar.active{height:auto!important;min-height:calc(100dvh - var(--dt-hdr-h,88px))!important;overflow:visible!important}
  body.dt-apibar-active{height:auto!important;overflow-y:auto!important}
  body.dt-apibar-active #phmo-dt-main,#phmo-dt-main:has(#pane-apibar.active){padding:var(--dt-hdr-h,92px) 0 0 0!important}
  #pane-apibar #api-bar,#pane-apibar #result{flex:none!important;height:auto!important}
  #pane-apibar #api-bar-header{padding:8px 10px!important}
  #pane-apibar #api-bar-content,#pane-apibar #api-result-content{flex-direction:column!important;gap:8px!important;padding:8px 10px!important;height:auto!important;overflow:visible!important}
  #pane-apibar #api-bar-content .api-section,#pane-apibar #headerArea,#pane-apibar #bodyArea{flex:none!important;height:auto!important;min-height:130px!important}
  #pane-apibar #result-header,#pane-apibar #result-output{min-height:150px!important;max-height:320px!important;height:auto!important}
  #pane-apibar .resizer{display:none!important}
  #pane-apibar .input-container{width:100%!important;justify-content:stretch!important}
  #pane-apibar .grouped-button{flex:1 1 100%!important}
  #pane-apibar #url-dropdown{left:0!important;right:0!important;width:100%!important}
  #pane-cdn .tabs{flex-direction:row!important}
  #pane-cdn .tab{flex:1 1 auto!important;padding:.52rem .65rem!important;font-size:.84rem!important}
  #pane-cdn .result-item,#pane-cdn .installed-item,#pane-cdn .update-item{flex-direction:column!important;align-items:stretch!important}
  #pane-cdn .result-item-buttons,#pane-cdn .installed-item-buttons,#pane-cdn .update-item-buttons{width:100%!important;justify-content:stretch!important}
  #pane-cdn .result-item button,#pane-cdn .installed-item button,#pane-cdn .update-item button{flex:1 1 120px!important;width:auto!important;margin:0!important}
  #pane-cdn .modal-content{width:95%!important;margin:auto!important}
}
</style>
<script>
function syncDtHeaderHeight(){
  var hdr=document.getElementById('phmo-dt-header');
  if(hdr){document.documentElement.style.setProperty('--dt-hdr-h',hdr.offsetHeight+'px');}
}
window.addEventListener('resize',syncDtHeaderHeight);
syncDtHeaderHeight();
var DT_TAB_KEY='phmo_dt_tab:'+window.location.pathname;
function openTab(id,btn,skipSave){
  var pane=document.getElementById('pane-'+id);
  if(!pane){id='overview';pane=document.getElementById('pane-overview');}
  if(!btn){btn=document.querySelector('#phmo-dt-header .dt-tab[data-pane="'+id+'"]');}
  document.querySelectorAll('#phmo-dt-header .dt-tab').forEach(function(b){b.classList.remove('active');});
  document.querySelectorAll('#phmo-dt-main > .pane').forEach(function(p){p.classList.remove('active');});
  if(btn)btn.classList.add('active');
  if(pane)pane.classList.add('active');
  document.body.classList.toggle('dt-livemap-active',id==='livemap');
  document.body.classList.toggle('dt-apibar-active',id==='apibar');
  document.body.classList.toggle('dt-builder-active',id==='builder');
  document.body.classList.toggle('dt-mail-active',id==='mail');
  document.body.classList.toggle('dt-data-active',id==='data');
  document.body.classList.toggle('dt-ai-active',id==='ai');
  document.body.classList.toggle('dt-worker-active',id==='worker');
  document.body.classList.toggle('dt-pay-active',id==='pay');
  if(!skipSave){
    try{localStorage.setItem(DT_TAB_KEY,id);localStorage.setItem('phmo_dt_tab',id);}catch(e){}
    try{sessionStorage.setItem(DT_TAB_KEY,id);}catch(e){}
    try{if(history&&history.replaceState){history.replaceState(null,'','#tab='+encodeURIComponent(id));}}catch(e){}
  }
  syncDtHeaderHeight();
  window.dispatchEvent(new CustomEvent('phrq:livemap-active',{detail:{active:id==='livemap'}}));
  if(id==='livemap'){
    setTimeout(function(){window.dispatchEvent(new Event('resize'));},60);
  }
  if(id==='cdn'){
    window.dispatchEvent(new CustomEvent('phcd:refresh'));
  }
  if(id==='builder'){
    window.dispatchEvent(new CustomEvent('phpb:open'));
  }
  if(id==='mail'){
    window.dispatchEvent(new CustomEvent('phem:open'));
  }
  if(id==='data'){
    window.dispatchEvent(new CustomEvent('phdb:open'));
  }
  if(id==='ai'){
    window.dispatchEvent(new CustomEvent('phai:open'));
  }
  if(id==='worker'){
    window.dispatchEvent(new CustomEvent('phwk:open'));
  }
  if(id==='pay'){
    window.dispatchEvent(new CustomEvent('phpa:open'));
  }
}
function syncThemeBtn(t){
  var b=document.getElementById('phmo-theme-btn');
  if(b){
    b.textContent=(t==='light'?'Mode: Light':'Mode: Dark');
    b.setAttribute('title','Theme '+t+' — Click to toggle Light / Dark');
  }
}
var __phmoLockTheme=false;
function applyThemeState(t,persist){
  var theme=(t==='light')?'light':'dark';
  document.documentElement.setAttribute('data-theme',theme);
  document.documentElement.classList.remove('light','dark');
  document.documentElement.classList.add(theme);
  if(persist){
    try{localStorage.setItem('phmo_theme',theme);}catch(e){}
    try{sessionStorage.setItem('phmo_theme',theme);}catch(e){}
    try{if(window.APP&&window.APP.theme&&typeof window.APP.theme.set==='function'&&!__phmoLockTheme){__phmoLockTheme=true;window.APP.theme.set(theme,false);__phmoLockTheme=false;}}catch(e){__phmoLockTheme=false;}
  }
  syncThemeBtn(theme);
  window.dispatchEvent(new CustomEvent('phmo:theme',{detail:{theme:theme}}));
}
function toggleTheme(){
  var h=document.documentElement;
  var cur=h.getAttribute('data-theme')==='light'?'light':'dark';
  applyThemeState(cur==='dark'?'light':'dark',true);
}
function syncSavedDtTheme(){
  if(__phmoLockTheme)return;
  var saved=null;
  try{saved=localStorage.getItem('phmo_theme')||sessionStorage.getItem('phmo_theme');}catch(e){}
  if(saved==='light'||saved==='dark'){
    if(document.documentElement.getAttribute('data-theme')!==saved){
      __phmoLockTheme=true;
      try{if(window.APP&&window.APP.theme&&typeof window.APP.theme.set==='function'){window.APP.theme.set(saved,false);}}catch(e){}
      applyThemeState(saved,false);
      __phmoLockTheme=false;
    }else{
      syncThemeBtn(saved);
    }
  }
}
document.addEventListener('theme:changed',function(){syncSavedDtTheme();});
function openTabById(id){
  var btn=document.querySelector('#phmo-dt-header .dt-tab[data-pane="'+id+'"]');
  openTab(id,btn);
}
function filterOverviewRoutes(q){
  var term=String(q||'').trim().toLowerCase();
  var rows=document.querySelectorAll('#ov-route-rows tr');
  var shown=0;
  rows.forEach(function(tr){
    var match=!term||tr.textContent.toLowerCase().indexOf(term)!==-1;
    tr.style.display=match?'':'none';
    if(match)shown++;
  });
  var cnt=document.getElementById('ov-route-count');
  if(cnt)cnt.textContent=String(shown);
}
function testRouteInApiBar(btn){
  var method=(btn.getAttribute('data-method')||'GET').toUpperCase();
  var url=btn.getAttribute('data-url')||'/';
  openTabById('apibar');
  var urlInput=document.getElementById('url-input');
  var methodSel=document.getElementById('method-select');
  var customMethod=document.getElementById('custom-method-input');
  if(urlInput){urlInput.value=url;}
  if(methodSel){
    var opts=Array.from(methodSel.options).map(function(o){return o.value;});
    if(opts.indexOf(method)!==-1){
      methodSel.value=method;
      if(customMethod)customMethod.style.display='none';
    }else{
      methodSel.value='CUSTOM';
      if(customMethod){customMethod.style.display='';customMethod.value=method;}
    }
  }
}
function refreshOverview(){
  var btn=document.getElementById('ov-refresh-btn');
  if(btn){btn.disabled=true;btn.textContent='Refreshing...';}
  var csrf=document.querySelector('meta[name="csrf-token"]');
  var hdrs={'Content-Type':'application/x-www-form-urlencoded'};
  if(csrf&&csrf.content)hdrs['X-CSRF-Token']=csrf.content;
  fetch(window.location.pathname,{method:'POST',headers:hdrs,body:'action=overview'})
    .then(function(r){return r.json();})
    .then(function(d){
      if(!d||!d.ok)return;
      var setT=function(id,val){var el=document.getElementById(id);if(el)el.textContent=val;};
      setT('ov-generated','Snapshot: '+(d.generated||''));
      setT('ov-k-debug',d.debug?'ONLINE':'MANUAL');
      var ready=Boolean(d.health&&d.health.ready);
      var rEl=document.getElementById('ov-k-ready');
      if(rEl){rEl.textContent=ready?'READY':'DEGRADED';rEl.className=ready?'ov-ok':'ov-warn';}
      var phlsOk=Boolean(d.health&&d.health.checks&&d.health.checks.phls&&d.health.checks.phls.status);
      var dbCheck=(d.health&&d.health.checks&&d.health.checks.database)||{};
      var dbOk=Boolean(dbCheck.status);
      var dbCfg=Boolean(dbCheck.configured);
      setT('ov-k-ready-sub','PHLS '+(phlsOk?'OK':'ERR')+' · DB '+(dbOk?'OK':(dbCfg?'ERR':'OFF')));
      var m=d.metrics||{},lat=m.latency_ms||{};
      setT('ov-k-req',(m.requests||0)+' req');
      setT('ov-k-req-sub','Err '+(m.error_rate||0)+'% · Avg '+(lat.average||0)+'ms (p95 '+(lat.p95||0)+'ms)');
      setT('ov-k-logs',(d.log_total||0)+' logs');
      setT('ov-k-logs-sub',(d.log_problems||0)+' problems · '+(d.log_failures||0)+' HTTP >= 400');
      setT('ov-k-mem',(d.memory_mb||0)+' MB');
      setT('ov-k-routes',(d.routes_count||0)+' routes');
      setT('ov-k-lm','LiveMap buffer: '+(d.livemap_count||0));
      setT('ov-k-cdn',(Array.isArray(d.packages)?d.packages.length:0)+' packages');
    })
    .catch(function(){})
    .finally(function(){if(btn){btn.disabled=false;btn.textContent='Refresh Snapshot';}});
}
function lockDevtools(){
  var csrf=document.querySelector('meta[name="csrf-token"]');
  var hdrs={'Content-Type':'application/x-www-form-urlencoded'};
  if(csrf&&csrf.content)hdrs['X-CSRF-Token']=csrf.content;
  fetch(window.location.pathname,{method:'POST',headers:hdrs,body:'action=lock'}).then(function(){window.location.reload();}).catch(function(){window.location.reload();});
}
</script>
<?php echo class_exists('PHPB') ? PHPB::studioScript($dataUrl) : ''; ?>
<?php echo (class_exists('PHDB') && method_exists('PHDB', 'studioScript')) ? PHDB::studioScript($dataUrl) : ''; ?>
<?php echo (class_exists('PHAI') && method_exists('PHAI', 'studioScript')) ? PHAI::studioScript($dataUrl) : ''; ?>
<?php echo (class_exists('PHWK') && method_exists('PHWK', 'studioScript')) ? PHWK::studioScript($dataUrl) : ''; ?>
<?php echo (class_exists('PHEM_Studio') && method_exists('PHEM_Studio', 'studioScript')) ? PHEM_Studio::studioScript($dataUrl) : ''; ?>
<?php echo (class_exists('PHPA') && method_exists('PHPA', 'studioScript')) ? PHPA::studioScript($dataUrl) : ''; ?>
<script>
(function(){
  try{
    var _savedTheme=localStorage.getItem('phmo_theme')||sessionStorage.getItem('phmo_theme');
    var _curTheme=(_savedTheme==='light'||_savedTheme==='dark')?_savedTheme:(document.documentElement.getAttribute('data-theme')||'dark');
    applyThemeState(_curTheme,false);
    if(window.APP&&typeof window.APP.ready==='function'){window.APP.ready(syncSavedDtTheme);}
    window.addEventListener('DOMContentLoaded',syncSavedDtTheme);
    window.addEventListener('load',syncSavedDtTheme);
  }catch(e){}
  try{
    var _hm=(window.location.hash||'').match(/tab=([a-z0-9_-]+)/i);
    var _savedTab=(_hm&&_hm[1])||localStorage.getItem(DT_TAB_KEY)||localStorage.getItem('phmo_dt_tab')||sessionStorage.getItem(DT_TAB_KEY)||'overview';
    if(!document.getElementById('pane-'+_savedTab)){_savedTab='overview';}
    if(_savedTab&&_savedTab!=='overview'){openTab(_savedTab,null,true);}
    else{try{if(history&&history.replaceState&&!window.location.hash){history.replaceState(null,'','#tab=overview');}}catch(e){}}
  }catch(e){}
})();
</script>
</body>
</html>
            <?php
            exit;
        };
        PHRO::get($route, $render);
        PHRO::post($route, static function () use ($route, $checkAuth, $render, $handleData): void {
            $action = (string) ($_GET['action'] ?? $_POST['action'] ?? '');
            if (isset($_POST['phmo_pass']) && $action === '') {
                $auth = $checkAuth();
                $errKey = 'phmo_devtools_err_' . md5($route);
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    if (!$auth['ok'] && !empty($auth['error']) && session_status() === PHP_SESSION_ACTIVE) {
                        $_SESSION[$errKey] = $auth['error'];
                    } elseif ($auth['ok'] && session_status() === PHP_SESSION_ACTIVE) {
                        unset($_SESSION[$errKey]);
                    }
                    $base = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
                    $target = $base . $route;
                    if (session_status() === PHP_SESSION_ACTIVE) {
                        @session_write_close();
                    }
                    header('Location: ' . $target, true, 303);
                    exit;
                }
                $render();
                return;
            }
            $auth = $checkAuth();
            if (!$auth['ok']) {
                http_response_code(403);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'error' => !empty($auth['error']) ? $auth['error'] : 'Password required']);
                exit;
            }
            if ($action === 'lock') {
                $cfg = self::$devtoolsConfigs[$route] ?? [];
                $pass = (string) ($cfg['password'] ?? '');
                $sessionKey = 'phmo_devtools_auth_' . md5($route);
                $sigKey = 'phmo_devtools_sig_' . md5($route);
                if ($pass !== '' && session_status() === PHP_SESSION_ACTIVE) {
                    unset($_SESSION[$sessionKey], $_SESSION[$sigKey]);
                }
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => true, 'locked' => true]);
                exit;
            }
            if ($action === 'cdn' && class_exists('PHCD') && method_exists('PHCD', 'handleRequest')) {
                PHCD::handleRequest();
                exit;
            }
            if (($action === 'livemap' || $action === '') && class_exists('PHRQ') && method_exists('PHRQ', 'livemap')) {
                echo PHRQ::livemap('data');
                exit;
            }
            $handleData();
        })->allow();
    }

    private static function redactSensitiveUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        $qPos = strpos($url, '?');
        if ($qPos === false) {
            return $url;
        }
        $path = substr($url, 0, $qPos);
        $query = substr($url, $qPos + 1);
        parse_str($query, $params);
        if (!is_array($params) || $params === []) {
            return $url;
        }
        $sensitive = [
            'key', 'secret', 'token', 'code', 'password', 'pass', 'phmo_pass',
            'auth', 'signature', 'sig', 'apikey', 'api_key', 'access_token',
            'refresh_token', 'id_token', 'client_secret', 'state', 'nonce',
        ];
        foreach ($params as $k => &$v) {
            if (is_string($k) && in_array(strtolower($k), $sensitive, true)) {
                $v = '[REDACTED]';
            }
        }
        unset($v);
        return $path . '?' . http_build_query($params);
    }

    private static function recordLiveMapTraffic(string $url = '/devtool', array $skipList = [], int $limit = 10, int $time = 1440): void
    {
        static $recorded = false;
        if ($recorded || !class_exists('PHRO') || !class_exists('PHRQ') || !class_exists('PHLS')) {
            return;
        }
        $recorded = true;

        $url = '/' . trim($url, '/') ?: '/';
        $limit = max(1, min(500, $limit));
        $time = max(1, min(60 * 24 * 30, $time));

        PHRO::track(true);
        $footprint = PHRO::footprint();
        if (!is_array($footprint)) {
            $footprint = [];
        }
        $hostInfo = PHRQ::liveMapHostInfo();
        if (!is_array($hostInfo)) {
            $hostInfo = [];
        }
        $skip = false;

        $parsedRoot = parse_url((string) PHRO::root());
        $rootUrl = rtrim((string) (is_array($parsedRoot) ? ($parsedRoot['path'] ?? '') : ''), '/');
        $requestUri = (string) ($footprint['REQUEST_URI'] ?? '/');
        $nowURL = parse_url($requestUri, PHP_URL_PATH) ?: '/';
        if ($rootUrl !== '' && str_starts_with($nowURL, $rootUrl)) {
            $nowURL = substr($nowURL, strlen($rootUrl)) ?: '/';
        }

        foreach ($skipList as $method => $skipUrl) {
            $skipPath = parse_url((string) $skipUrl, PHP_URL_PATH) ?: '/';
            if ($rootUrl !== '' && str_starts_with($skipPath, $rootUrl)) {
                $skipPath = substr($skipPath, strlen($rootUrl)) ?: '/';
            }
            $skipPath = '/' . trim($skipPath, '/') ?: '/';
            if (strtoupper((string) ($footprint['REQUEST_METHOD'] ?? 'GET')) === strtoupper((string) $method) && $skipPath === ('/' . trim($nowURL, '/'))) {
                $skip = true;
                break;
            }
        }

        if ($skip === false) {
            $reqFloat = $footprint['requestFLOAT'] ?? $footprint['REQUEST_TIME_FLOAT'] ?? null;
            $data = [
                'hostIP' => $footprint['hostIP'] ?? ($hostInfo['hostIP'] ?? null),
                'hostLat' => $footprint['hostLat'] ?? ($hostInfo['hostLat'] ?? null),
                'hostLon' => $footprint['hostLon'] ?? ($hostInfo['hostLon'] ?? null),
                'hostCountryCode' => $footprint['hostCountryCode'] ?? ($hostInfo['hostCountryCode'] ?? null),
                'hostCountry' => $footprint['hostCountry'] ?? ($hostInfo['hostCountry'] ?? null),
                'hostCity' => $footprint['hostCity'] ?? ($hostInfo['hostCity'] ?? null),
                'hostArea' => $footprint['hostArea'] ?? ($hostInfo['hostArea'] ?? null),
                'hostIsp' => $footprint['hostIsp'] ?? ($hostInfo['hostIsp'] ?? null),
                'hostOrg' => $footprint['hostOrg'] ?? ($hostInfo['hostOrg'] ?? null),
                'hostAs' => $footprint['hostAs'] ?? ($hostInfo['hostAs'] ?? null),
                'hostVpn' => $footprint['hostVpn'] ?? ($hostInfo['hostVpn'] ?? null),
                'clientPlatform' => $footprint['clientPlatform'] ?? $footprint['clientXPlatform'] ?? null,
                'clientBrowser' => $footprint['clientBrowser'] ?? $footprint['clientXBrowser'] ?? null,
                'clientIP' => $footprint['clientIP'] ?? $footprint['clientXIP'] ?? null,
                'clientLat' => $footprint['clientLat'] ?? $footprint['clientXLat'] ?? null,
                'clientLon' => $footprint['clientLon'] ?? $footprint['clientXLon'] ?? null,
                'clientCountryCode' => $footprint['clientCountryCode'] ?? $footprint['clientXCountryCode'] ?? null,
                'clientCountry' => $footprint['clientCountry'] ?? $footprint['clientXCountry'] ?? null,
                'clientCity' => $footprint['clientCity'] ?? $footprint['clientXCity'] ?? null,
                'clientArea' => $footprint['clientArea'] ?? $footprint['clientXArea'] ?? null,
                'clientIsp' => $footprint['clientIsp'] ?? $footprint['clientXIsp'] ?? null,
                'clientVpn' => $footprint['clientProxy'] ?? $footprint['clientXProxy'] ?? null,
                'clientDevice' => $footprint['clientDevice'] ?? null,
                'clientIs_desktop' => $footprint['clientDesktop'] ?? null,
                'clientIs_mobile' => $footprint['clientMobile'] ?? null,
                'requestMETHOD' => $footprint['requestMETHOD'] ?? $footprint['REQUEST_METHOD'] ?? null,
                'requestURL' => self::redactSensitiveUrl((string) ($footprint['requestURL'] ?? $footprint['REQUEST_URI'] ?? '')),
                'netkey' => $footprint['clientNetkey'] ?? null,
                'devicekey' => $footprint['clientDevicekey'] ?? null,
                'requestTime' => $footprint['requestTime'] ?? $footprint['REQUEST_TIME'] ?? null,
                'requestFLOAT' => $reqFloat,
                'datetime' => $reqFloat !== null ? date('Y-m-d H:i:s', (int) $reqFloat) : null,
            ];

            PHLS::limitizer('livemap', $data, $limit, $time);
        }
    }
}
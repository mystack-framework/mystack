<?php

/**
 * ============================================================================
 * Library: PHWK — Worker, Queue, System Cron, Web Cron & cron-job.org Engine
 * ============================================================================
 *
 * Zero-dependency background job worker, priority queue manager, 5-field
 * cron scheduler, automatic execute-by-request runner, secret-protected
 * Web Cron endpoint, and official cron-job.org REST API client.
 *
 * Unified Storage: `.mystack/console.sqlite` (WAL + atomic BEGIN IMMEDIATE,
 * backward-compatible with `mystack queue:work` and `mystack schedule:*`).
 *
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */

/**
 * Standard 5-field cron expression and interval evaluator + cron-job.org mapper.
 */
final class PHWK_CronExpr
{
    private const ALIASES = [
        '@yearly' => '0 0 1 1 *',
        '@annually' => '0 0 1 1 *',
        '@monthly' => '0 0 1 * *',
        '@weekly' => '0 0 * * 0',
        '@daily' => '0 0 * * *',
        'daily' => '0 0 * * *',
        '@midnight' => '0 0 * * *',
        '@hourly' => '0 * * * *',
        'hourly' => '0 * * * *',
        '@every_minute' => '* * * * *',
        'every-minute' => '* * * * *',
        '* * * * *' => '* * * * *',
    ];

    /**
     * Validate a cron expression, named alias, or `@every:N` interval (seconds).
     */
    public static function isValid(string $expr): bool
    {
        $expr = trim($expr);
        if ($expr === '') {
            return false;
        }
        if (preg_match('/^@every:(\d+)$/', $expr, $m) === 1) {
            return (int) $m[1] >= 1 && (int) $m[1] <= 31536000;
        }
        $norm = self::normalizeAlias($expr);
        $parts = preg_split('/\s+/', $norm) ?: [];
        if (count($parts) !== 5) {
            return false;
        }
        $bounds = [[0, 59], [0, 23], [1, 31], [1, 12], [0, 6]];
        foreach ($parts as $idx => $field) {
            if (self::expandField($field, $bounds[$idx][0], $bounds[$idx][1], $idx === 4) === null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Determine whether a schedule expression is due to run at `$now`.
     */
    public static function isDue(string $expr, int $lastRun, ?int $now = null, ?string $tz = null): bool
    {
        $expr = trim($expr);
        $now = $now ?? time();
        if ($expr === '') {
            return false;
        }

        if (preg_match('/^@every:(\d+)$/', $expr, $m) === 1) {
            $sec = max(1, (int) $m[1]);
            return $lastRun <= ($now - $sec);
        }

        $norm = self::normalizeAlias($expr);
        $parts = preg_split('/\s+/', $norm) ?: [];
        if (count($parts) !== 5) {
            return false;
        }

        $tzObj = null;
        if ($tz !== null && $tz !== '') {
            try {
                $tzObj = new \DateTimeZone($tz);
            } catch (\Throwable) {
                $tzObj = null;
            }
        }
        if ($tzObj === null) {
            $tzObj = new \DateTimeZone(date_default_timezone_get() ?: 'UTC');
        }

        $dt = (new \DateTimeImmutable('@' . $now))->setTimezone($tzObj);
        $minuteSlot = (int) floor(((int) $dt->getTimestamp()) / 60);
        if ($lastRun > 0) {
            $lastSlot = (int) floor($lastRun / 60);
            if ($lastSlot >= $minuteSlot) {
                return false;
            }
        }

        $min = (int) $dt->format('i');
        $hr = (int) $dt->format('G');
        $mday = (int) $dt->format('j');
        $mon = (int) $dt->format('n');
        $wday = (int) $dt->format('w');

        $mSet = self::expandField($parts[0], 0, 59, false);
        $hSet = self::expandField($parts[1], 0, 23, false);
        $dSet = self::expandField($parts[2], 1, 31, false);
        $moSet = self::expandField($parts[3], 1, 12, false);
        $wSet = self::expandField($parts[4], 0, 6, true);
        if ($mSet === null || $hSet === null || $dSet === null || $moSet === null || $wSet === null) {
            return false;
        }

        return in_array($min, $mSet, true)
            && in_array($hr, $hSet, true)
            && in_array($mday, $dSet, true)
            && in_array($mon, $moSet, true)
            && in_array($wday, $wSet, true);
    }

    /**
     * Convert any expression to cron-job.org `JobSchedule` payload arrays.
     *
     * @return array{timezone:string,minutes:array<int,int>,hours:array<int,int>,mdays:array<int,int>,months:array<int,int>,wdays:array<int,int>}
     */
    public static function toCronJobOrgSchedule(string $expr, ?string $tz = null): array
    {
        $tz = ($tz !== null && $tz !== '') ? $tz : (date_default_timezone_get() ?: 'UTC');
        $expr = trim($expr);
        if (preg_match('/^@every:(\d+)$/', $expr, $m) === 1) {
            $mins = max(1, min(59, (int) ceil(((int) $m[1]) / 60)));
            $expr = $mins <= 1 ? '* * * * *' : '*/' . $mins . ' * * * *';
        } else {
            $expr = self::normalizeAlias($expr);
        }

        $parts = preg_split('/\s+/', $expr) ?: [];
        if (count($parts) !== 5) {
            $parts = ['*', '*', '*', '*', '*'];
        }

        $toField = static function (string $f, int $min, int $max, bool $isWday): array {
            if ($f === '*') {
                return [-1];
            }
            $vals = self::expandField($f, $min, $max, $isWday);
            return ($vals === null || $vals === [] || count($vals) === ($max - $min + 1)) ? [-1] : $vals;
        };

        return [
            'timezone' => $tz,
            'expiresAt' => 0,
            'minutes' => $toField($parts[0], 0, 59, false),
            'hours' => $toField($parts[1], 0, 23, false),
            'mdays' => $toField($parts[2], 1, 31, false),
            'months' => $toField($parts[3], 1, 12, false),
            'wdays' => $toField($parts[4], 0, 6, true),
        ];
    }

    private static function normalizeAlias(string $expr): string
    {
        $k = strtolower(trim($expr));
        return self::ALIASES[$k] ?? trim($expr);
    }

    /**
     * @return array<int,int>|null
     */
    private static function expandField(string $field, int $min, int $max, bool $isWday): ?array
    {
        $field = trim($field);
        if ($field === '') {
            return null;
        }
        $out = [];
        foreach (explode(',', $field) as $segment) {
            $segment = trim($segment);
            if ($segment === '') {
                return null;
            }
            $step = 1;
            if (str_contains($segment, '/')) {
                $pair = explode('/', $segment, 2);
                $segment = trim($pair[0]);
                if (!ctype_digit(trim($pair[1])) || (int) $pair[1] < 1) {
                    return null;
                }
                $step = (int) $pair[1];
            }
            if ($segment === '*') {
                for ($v = $min; $v <= $max; $v += $step) {
                    $out[$v] = $v;
                }
                continue;
            }
            if (str_contains($segment, '-')) {
                $range = explode('-', $segment, 2);
                if (!ctype_digit(trim($range[0])) || !ctype_digit(trim($range[1]))) {
                    return null;
                }
                $start = (int) $range[0];
                $end = (int) $range[1];
                if ($isWday && $end === 7) {
                    $end = 6;
                    $out[0] = 0;
                }
                if ($start < $min || $end > $max || $start > $end) {
                    return null;
                }
                for ($v = $start; $v <= $end; $v += $step) {
                    $out[$v] = $v;
                }
                continue;
            }
            if (!ctype_digit($segment)) {
                return null;
            }
            $val = (int) $segment;
            if ($isWday && $val === 7) {
                $val = 0;
            }
            if ($val < $min || $val > $max) {
                return null;
            }
            $out[$val] = $val;
        }
        ksort($out);
        return array_values($out);
    }
}

/**
 * Fluent schedule registration descriptor returned by `PHWK::cron()` / `PHWK::every()`.
 */
final class PHWK_Schedule
{
    private string $name;

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    /** Prevent overlapping execution for at least `$lockSeconds`. */
    public function withoutOverlapping(int $lockSeconds = 300): self
    {
        PHWK::updateMemoryScheduleMeta($this->name, ['overlap_sec' => max(5, $lockSeconds)]);
        return $this;
    }

    /** Set an explicit IANA timezone for 5-field cron matching. */
    public function timezone(string $tz): self
    {
        PHWK::updateMemoryScheduleMeta($this->name, ['timezone' => $tz]);
        return $this;
    }

    /** Enable or disable this schedule dynamically. */
    public function enabled(bool $enabled = true): self
    {
        PHWK::updateMemoryScheduleMeta($this->name, ['enabled' => $enabled]);
        return $this;
    }

    /** Persist this schedule target (for string/array/URL targets) into SQLite. */
    public function persist(): self
    {
        PHWK::persistMemorySchedule($this->name);
        return $this;
    }
}

/**
 * Built-in zero-dependency REST API client for `https://api.cron-job.org`.
 */
final class PHWK_CronJobOrg
{
    public const API_BASE = 'https://api.cron-job.org';

    private string $apiKey;
    private int $timeout;

    public function __construct(?string $apiKey = null, int $timeout = 15)
    {
        $this->apiKey = trim((string) ($apiKey ?? PHWK::getCronJobOrgKey()));
        $this->timeout = max(3, min(30, $timeout));
    }

    /** List all cron jobs configured in the cron-job.org account. */
    public function listJobs(): array
    {
        return $this->request('GET', '/jobs');
    }

    /** Retrieve full details for one cron-job.org job ID. */
    public function getJob(int $jobId): array
    {
        return $this->request('GET', '/jobs/' . max(1, $jobId));
    }

    /** Create a new cron-job.org HTTP job using either `schedule` array or `cron` string. */
    public function createJob(array $spec): array
    {
        $url = trim((string) ($spec['url'] ?? ''));
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'status' => 400, 'error' => 'A valid target URL is required.'];
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return ['ok' => false, 'status' => 400, 'error' => 'Only http/https URLs are allowed.'];
        }

        $cronExpr = (string) ($spec['cron'] ?? '* * * * *');
        $tz = isset($spec['timezone']) ? (string) $spec['timezone'] : null;
        $schedule = is_array($spec['schedule'] ?? null)
            ? $spec['schedule']
            : PHWK_CronExpr::toCronJobOrgSchedule($cronExpr, $tz);

        $job = [
            'url' => $url,
            'title' => (string) ($spec['title'] ?? 'MyStack PHWK Web Cron'),
            'enabled' => array_key_exists('enabled', $spec) ? (bool) $spec['enabled'] : true,
            'saveResponses' => array_key_exists('saveResponses', $spec) ? (bool) $spec['saveResponses'] : true,
            'requestTimeout' => max(1, min(30, (int) ($spec['requestTimeout'] ?? 30))),
            'requestMethod' => (int) ($spec['requestMethod'] ?? 0), // 0 = GET, 1 = POST
            'schedule' => $schedule,
        ];
        if (!empty($spec['headers']) && is_array($spec['headers'])) {
            $job['extendedData'] = ['headers' => $spec['headers']];
        }
        return $this->request('PUT', '/jobs', ['job' => $job]);
    }

    /** Partially update an existing cron-job.org job ID. */
    public function updateJob(int $jobId, array $patch): array
    {
        if (isset($patch['cron']) && !isset($patch['schedule'])) {
            $patch['schedule'] = PHWK_CronExpr::toCronJobOrgSchedule(
                (string) $patch['cron'],
                isset($patch['timezone']) ? (string) $patch['timezone'] : null
            );
            unset($patch['cron'], $patch['timezone']);
        }
        return $this->request('PATCH', '/jobs/' . max(1, $jobId), ['job' => $patch]);
    }

    /** Enable or pause a cron-job.org job ID. */
    public function enableJob(int $jobId, bool $enabled = true): array
    {
        return $this->updateJob($jobId, ['enabled' => $enabled]);
    }

    /** Permanently delete a cron-job.org job ID. */
    public function deleteJob(int $jobId): array
    {
        return $this->request('DELETE', '/jobs/' . max(1, $jobId));
    }

    /** Fetch execution history items for a cron-job.org job ID. */
    public function history(int $jobId): array
    {
        return $this->request('GET', '/jobs/' . max(1, $jobId) . '/history');
    }

    /** Fetch detailed headers, body and timing for one history identifier. */
    public function historyItem(int $jobId, string $identifier): array
    {
        $safeId = rawurlencode(trim($identifier));
        return $this->request('GET', '/jobs/' . max(1, $jobId) . '/history/' . $safeId);
    }

    /**
     * Find an existing job pointing to the same URL or create one automatically.
     */
    public function syncWebCron(?string $url = null, string $cronExpr = '* * * * *', array $options = []): array
    {
        $targetUrl = trim((string) ($url ?: PHWK::webCronUrl()));
        if ($targetUrl === '' || !filter_var($targetUrl, FILTER_VALIDATE_URL)) {
            return ['ok' => false, 'status' => 400, 'error' => 'A valid public Web Cron URL is required.'];
        }
        $list = $this->listJobs();
        if (empty($list['ok'])) {
            return $list;
        }
        $jobs = $list['data']['jobs'] ?? [];
        $matchedId = null;
        $normTarget = strtok($targetUrl, '?');
        foreach ($jobs as $j) {
            if (!is_array($j)) {
                continue;
            }
            $jUrl = (string) ($j['url'] ?? '');
            if ($jUrl === $targetUrl || strtok($jUrl, '?') === $normTarget) {
                $matchedId = (int) ($j['jobId'] ?? 0);
                break;
            }
        }
        if ($matchedId > 0) {
            $res = $this->updateJob($matchedId, [
                'url' => $targetUrl,
                'title' => (string) ($options['title'] ?? 'MyStack PHWK Web Cron'),
                'cron' => $cronExpr,
                'enabled' => $options['enabled'] ?? true,
                'timezone' => $options['timezone'] ?? null,
            ]);
            $res['action'] = 'updated';
            $res['jobId'] = $matchedId;
            return $res;
        }
        $res = $this->createJob(array_merge($options, [
            'url' => $targetUrl,
            'cron' => $cronExpr,
        ]));
        $res['action'] = 'created';
        if (isset($res['data']['jobId'])) {
            $res['jobId'] = (int) $res['data']['jobId'];
        }
        return $res;
    }

    /**
     * Execute an authenticated HTTPS request against `https://api.cron-job.org`.
     */
    public function request(string $method, string $path, array $body = []): array
    {
        if ($this->apiKey === '') {
            return ['ok' => false, 'status' => 401, 'error' => 'cron-job.org API key is not configured. Call PHWK::saveCronJobOrgKey() or pass the key.'];
        }

        $method = strtoupper(trim($method));
        $path = '/' . ltrim($path, '/');
        $url = self::API_BASE . $path;
        $jsonBody = ($body !== [] || in_array($method, ['PUT', 'PATCH', 'POST'], true))
            ? json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : '';

        if (is_callable(PHWK::$cronJobOrgTransport)) {
            return (PHWK::$cronJobOrgTransport)($method, $url, $jsonBody, $this->apiKey);
        }

        $headers = [
            'Authorization: Bearer ' . $this->apiKey,
            'Accept: application/json',
            'User-Agent: MyStack-PHWK/1.0',
        ];
        if ($jsonBody !== '' && $method !== 'GET' && $method !== 'DELETE') {
            $headers[] = 'Content-Type: application/json';
        }

        $raw = false;
        $code = 0;
        $err = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => min(8, $this->timeout),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            if ($jsonBody !== '' && $method !== 'GET' && $method !== 'DELETE') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonBody);
            }
            $raw = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($raw === false) {
                $err = curl_error($ch);
            }
            curl_close($ch);
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => ($method !== 'GET' && $method !== 'DELETE') ? $jsonBody : '',
                    'timeout' => $this->timeout,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer' => true,
                    'verify_peer_name' => true,
                ],
            ]);
            $raw = @file_get_contents($url, false, $ctx);
            if (isset($http_response_header) && is_array($http_response_header)) {
                foreach ($http_response_header as $hLine) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $hLine, $hm)) {
                        $code = (int) $hm[1];
                    }
                }
            }
            if ($raw === false) {
                $err = 'HTTP stream request failed.';
            }
        }

        if ($raw === false) {
            return ['ok' => false, 'status' => $code, 'error' => $err !== '' ? $err : 'Request failed.'];
        }
        $decoded = trim((string) $raw) !== '' ? json_decode((string) $raw, true) : [];
        if (!is_array($decoded)) {
            $decoded = ['raw' => (string) $raw];
        }
        $ok = $code >= 200 && $code < 300;
        return [
            'ok' => $ok,
            'status' => $code,
            'data' => $decoded,
            'error' => $ok ? null : ($decoded['message'] ?? $decoded['error'] ?? ('HTTP ' . $code)),
        ];
    }
}

/**
 * Core MyStack Background Worker, Priority Queue, System Cron & Web Cron Facade.
 */
final class PHWK
{
    /** @var callable|null Optional mock transport for testing cron-job.org calls deterministically. */
    public static $cronJobOrgTransport = null;

    /** @var array<string,mixed> */
    private static array $config = [
        'enabled' => true,
        'on_request' => true,
        'request_mode' => 'auto', // auto | flush | spawn | inline
        'request_max_jobs' => 2,
        'request_budget_ms' => 1500,
        'request_cooldown_sec' => 15,
        'web_cron_enabled' => true,
        'web_cron_route' => '',
        'secret' => '',
        'allow_ips' => [],
        'queues' => ['high', 'default', 'mail', 'ai', 'low'],
        'default_tries' => 3,
        'default_timeout' => 300,
        'backoff' => 'exponential', // exponential | linear | fixed
        'retention_runs' => 500,
        'db_path' => '',
    ];

    private static bool $booted = false;
    private static bool $shutdownRegistered = false;
    private static bool $webCronRouteMounted = false;
    private static ?\PDO $pdo = null;
    private static string $pdoPath = '';

    /** @var array<string,callable> */
    private static array $handlers = [];

    /** @var array<int,callable> */
    private static array $beforeHooks = [];

    /** @var array<int,callable> */
    private static array $afterHooks = [];

    /** @var array<int,callable> */
    private static array $failedHooks = [];

    /** @var array<int,array{cb:callable,payload:array}> */
    private static array $deferred = [];

    /** @var array<string,array<string,mixed>> */
    private static array $memorySchedules = [];

    private static bool $inTick = false;

    /**
     * Configure PHWK runtime settings cleanly (merges with defaults and persists toggleable metadata when needed).
     */
    public static function configure(array $options = []): array
    {
        foreach ($options as $k => $v) {
            if (array_key_exists($k, self::$config)) {
                if ($k === 'queues' && is_string($v)) {
                    $v = array_values(array_filter(array_map('trim', explode(',', $v))));
                }
                self::$config[$k] = $v;
            }
        }
        if (isset($options['db_path'])) {
            self::disconnect();
        }
        if (isset($options['secret']) && is_string($options['secret']) && trim($options['secret']) !== '') {
            self::setMeta('web_cron_secret', trim($options['secret']));
        }
        if (isset($options['cronjob_org_key']) && is_string($options['cronjob_org_key'])) {
            self::saveCronJobOrgKey($options['cronjob_org_key']);
        }
        self::boot();
        return self::config();
    }

    /**
     * Resolve the default project-scoped Web Cron route (`/{PHCO::pre()}phwk/cron`).
     */
    public static function defaultWebCronRoute(): string
    {
        $prefix = (class_exists('PHCO', false) && method_exists('PHCO', 'pre'))
            ? (string) PHCO::pre()
            : 'root_';
        $prefix = strtolower((string) preg_replace('/[^a-z0-9_]/i', '', $prefix));
        if ($prefix === '' || $prefix === '_') {
            $prefix = 'root_';
        }
        if (!str_ends_with($prefix, '_')) {
            $prefix .= '_';
        }
        return '/' . $prefix . 'phwk/cron';
    }

    /**
     * Return effective runtime configuration (merged with persisted DevTools settings).
     */
    public static function config(): array
    {
        $cfg = self::$config;
        if ($cfg['db_path'] === '') {
            $cfg['db_path'] = self::resolveDbPath();
        }
        if (is_file($cfg['db_path'])) {
            $saved = self::getMetaJson('phwk_settings');
            if (is_array($saved)) {
                foreach (['on_request', 'request_mode', 'request_max_jobs', 'request_budget_ms', 'request_cooldown_sec', 'web_cron_enabled', 'web_cron_route'] as $k) {
                    if (array_key_exists($k, $saved)) {
                        $cfg[$k] = $saved[$k];
                    }
                }
            }
        }
        $routeRaw = trim((string) ($cfg['web_cron_route'] ?? ''));
        if ($routeRaw === '' || $routeRaw === '/_phwk/cron' || $routeRaw === '_phwk/cron') {
            $cfg['web_cron_route'] = self::defaultWebCronRoute();
        } else {
            $cfg['web_cron_route'] = '/' . ltrim($routeRaw, '/');
        }
        $cfg['queues'] = is_array($cfg['queues']) && $cfg['queues'] !== [] ? array_values($cfg['queues']) : ['high', 'default', 'mail', 'ai', 'low'];
        return $cfg;
    }

    /**
     * Toggle automatic Execute-by-Request execution cleanly.
     */
    public static function enableOnRequest(bool $enabled = true): void
    {
        self::$config['on_request'] = $enabled;
        $saved = self::getMetaJson('phwk_settings') ?? [];
        $saved['on_request'] = $enabled;
        self::setMeta('phwk_settings', json_encode($saved, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Register PHWK shutdown hook for automatic Execute-by-Request on web traffic (skips CLI).
     */
    public static function boot(): void
    {
        if (!self::$booted) {
            self::$booted = true;
            // Register built-in framework handlers lazily inside dispatch
        }
        if (!self::$shutdownRegistered && PHP_SAPI !== 'cli') {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'onShutdown']);
        }
    }

    /**
     * Return resolved `.mystack/console.sqlite` path.
     */
    public static function resolveDbPath(): string
    {
        if (self::$config['db_path'] !== '') {
            return (string) self::$config['db_path'];
        }
        $root = class_exists('DIR', false) ? rtrim((string) DIR::getRootDir(), "/\\") : getcwd();
        return str_replace('\\', '/', (string) $root) . '/.mystack/console.sqlite';
    }

    /**
     * Open unified SQLite connection in WAL mode with backward-compatible column upgrades.
     */
    public static function db(): \PDO
    {
        $path = self::resolveDbPath();
        if (self::$pdo instanceof \PDO && self::$pdoPath === $path && is_file($path)) {
            return self::$pdo;
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create PHWK storage directory: ' . $dir);
        }
        $pdo = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_TIMEOUT => 5,
        ]);
        $pdo->exec('PRAGMA busy_timeout = 5000;');
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA synchronous = NORMAL;');
        $pdo->exec('PRAGMA temp_store = MEMORY;');

        // Base tables compatible 100% with mystack CLI MyStackQueueScheduler
        $pdo->exec('CREATE TABLE IF NOT EXISTS jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job TEXT NOT NULL,
            payload TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT "pending",
            attempts INTEGER NOT NULL DEFAULT 0,
            max_attempts INTEGER NOT NULL DEFAULT 3,
            available_at INTEGER NOT NULL,
            reserved_at INTEGER,
            completed_at INTEGER,
            error TEXT,
            created_at INTEGER NOT NULL
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS jobs_status_available ON jobs(status, available_at)');

        $pdo->exec('CREATE TABLE IF NOT EXISTS schedules (
            name TEXT PRIMARY KEY,
            expression TEXT NOT NULL,
            command TEXT NOT NULL,
            enabled INTEGER NOT NULL DEFAULT 1,
            last_run INTEGER,
            created_at INTEGER NOT NULL
        )');

        // Additive backward-compatible columns
        self::ensureColumns($pdo, 'jobs', [
            'queue' => 'TEXT NOT NULL DEFAULT "default"',
            'priority' => 'INTEGER NOT NULL DEFAULT 100',
            'batch_id' => 'TEXT DEFAULT NULL',
            'timeout' => 'INTEGER NOT NULL DEFAULT 300',
            'worker_id' => 'TEXT DEFAULT NULL',
            'updated_at' => 'INTEGER DEFAULT NULL',
        ]);
        $pdo->exec('CREATE INDEX IF NOT EXISTS jobs_queue_prio ON jobs(status, queue, priority, available_at, id)');

        self::ensureColumns($pdo, 'schedules', [
            'kind' => 'TEXT NOT NULL DEFAULT "cli"',
            'target' => 'TEXT DEFAULT NULL',
            'timezone' => 'TEXT DEFAULT NULL',
            'overlap_sec' => 'INTEGER NOT NULL DEFAULT 120',
            'locked_until' => 'INTEGER NOT NULL DEFAULT 0',
            'run_count' => 'INTEGER NOT NULL DEFAULT 0',
            'last_status' => 'TEXT DEFAULT NULL',
            'last_duration_ms' => 'REAL DEFAULT NULL',
        ]);

        // Extended worker telemetry, batches, results, metadata, and run logs
        $pdo->exec('CREATE TABLE IF NOT EXISTS phwk_meta (
            key TEXT PRIMARY KEY,
            value TEXT NOT NULL,
            updated_at INTEGER NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS phwk_workers (
            id TEXT PRIMARY KEY,
            pid INTEGER NOT NULL DEFAULT 0,
            host TEXT NOT NULL DEFAULT "",
            queues TEXT NOT NULL DEFAULT "default",
            status TEXT NOT NULL DEFAULT "idle",
            current_job_id INTEGER DEFAULT NULL,
            processed INTEGER NOT NULL DEFAULT 0,
            failed INTEGER NOT NULL DEFAULT 0,
            memory_mb REAL NOT NULL DEFAULT 0,
            started_at INTEGER NOT NULL,
            heartbeat_at INTEGER NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS phwk_batches (
            id TEXT PRIMARY KEY,
            name TEXT NOT NULL DEFAULT "batch",
            total_jobs INTEGER NOT NULL DEFAULT 0,
            pending_jobs INTEGER NOT NULL DEFAULT 0,
            failed_jobs INTEGER NOT NULL DEFAULT 0,
            completed_jobs INTEGER NOT NULL DEFAULT 0,
            then_job TEXT DEFAULT NULL,
            then_payload TEXT DEFAULT NULL,
            created_at INTEGER NOT NULL,
            finished_at INTEGER DEFAULT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS phwk_results (
            job_id INTEGER PRIMARY KEY,
            status TEXT NOT NULL,
            result TEXT DEFAULT NULL,
            duration_ms REAL NOT NULL DEFAULT 0,
            finished_at INTEGER NOT NULL
        )');
        $pdo->exec('CREATE TABLE IF NOT EXISTS phwk_runs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL,
            ref TEXT NOT NULL,
            status TEXT NOT NULL,
            trigger_source TEXT NOT NULL DEFAULT "cli",
            duration_ms REAL NOT NULL DEFAULT 0,
            output TEXT DEFAULT NULL,
            created_at INTEGER NOT NULL
        )');
        $pdo->exec('CREATE INDEX IF NOT EXISTS phwk_runs_kind_time ON phwk_runs(kind, created_at DESC)');

        self::$pdo = $pdo;
        self::$pdoPath = $path;
        return $pdo;
    }

    /** Close cached SQLite handle cleanly (useful during CLI cleanup/tests). */
    public static function disconnect(): void
    {
        self::$pdo = null;
        self::$pdoPath = '';
    }

    /**
     * Register a named worker handler so jobs can be queued cleanly without serializing closures.
     */
    public static function register(string $name, callable $handler): void
    {
        $key = trim($name);
        if ($key === '') {
            throw new \InvalidArgumentException('Handler name cannot be empty.');
        }
        self::$handlers[$key] = $handler;
    }

    /** Register a lifecycle hook run before each job executes. */
    public static function before(callable $hook): void
    {
        self::$beforeHooks[] = $hook;
    }

    /** Register a lifecycle hook run after each job succeeds. */
    public static function after(callable $hook): void
    {
        self::$afterHooks[] = $hook;
    }

    /** Register a lifecycle hook invoked when a job fails or moves to dead-letter. */
    public static function onFailed(callable $hook): void
    {
        self::$failedHooks[] = $hook;
    }

    /**
     * Queue a background job into `.mystack/console.sqlite` and return its numeric Job ID.
     *
     * Supports:
     * - Registered handler names (`PHWK::register('resize', ...)`)
     * - Job class names implementing `::handle(array $payload)` (`app/*Job.php`)
     * - `['ClassName', 'methodName']` static or instance method pairs
     */
    public static function push(string|array $job, array $payload = [], array $options = []): int
    {
        $jobSpec = self::normalizeJobTarget($job);
        $now = time();
        $delay = max(0, (int) ($options['delay'] ?? 0));
        $tries = max(1, min(100, (int) ($options['tries'] ?? self::$config['default_tries'])));
        $queue = self::cleanQueue((string) ($options['queue'] ?? 'default'));
        $priority = max(1, min(1000, (int) ($options['priority'] ?? 100)));
        $timeout = max(5, min(3600, (int) ($options['timeout'] ?? self::$config['default_timeout'])));
        $batchId = isset($options['batch_id']) && $options['batch_id'] !== '' ? (string) $options['batch_id'] : null;

        if (!empty($options['chain']) && is_array($options['chain'])) {
            $payload['__phwk_chain'] = $options['chain'];
        }

        $pdo = self::db();
        $stmt = $pdo->prepare('INSERT INTO jobs(job, payload, status, attempts, max_attempts, available_at, created_at, queue, priority, batch_id, timeout, updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            $jobSpec,
            json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'pending',
            0,
            $tries,
            $now + $delay,
            $now,
            $queue,
            $priority,
            $batchId,
            $timeout,
            $now,
        ]);
        return (int) $pdo->lastInsertId();
    }

    /** Schedule a job after `$delaySeconds` delay. */
    public static function later(int $delaySeconds, string|array $job, array $payload = [], array $options = []): int
    {
        $options['delay'] = max(0, $delaySeconds);
        return self::push($job, $payload, $options);
    }

    /** Alias of `PHWK::push()` for intuitive async dispatch. */
    public static function async(string|array $job, array $payload = [], array $options = []): int
    {
        return self::push($job, $payload, $options);
    }

    /**
     * Defer an in-memory closure/callback to execute right after the HTTP response finishes.
     * Useful when you have an inline closure that does not require durable SQLite persistence.
     */
    public static function defer(callable $callback, array $payload = []): void
    {
        self::boot();
        if (PHP_SAPI === 'cli') {
            $callback($payload);
            return;
        }
        self::$deferred[] = ['cb' => $callback, 'payload' => $payload];
    }

    /**
     * Queue sequential chained jobs so Step N+1 dispatches cleanly after Step N succeeds.
     *
     * @param array<int,array{job:string|array,payload?:array,options?:array}|string> $steps
     * @return array{ok:bool,first_job_id:int,steps:int}
     */
    public static function chain(array $steps, array $options = []): array
    {
        $normalized = [];
        foreach ($steps as $step) {
            if (is_string($step)) {
                $normalized[] = ['job' => $step, 'payload' => [], 'options' => $options];
            } elseif (is_array($step) && isset($step['job'])) {
                $normalized[] = [
                    'job' => self::normalizeJobTarget($step['job']),
                    'payload' => is_array($step['payload'] ?? null) ? $step['payload'] : [],
                    'options' => is_array($step['options'] ?? null) ? array_merge($options, $step['options']) : $options,
                ];
            } elseif (is_array($step) && count($step) === 2 && is_string($step[0]) && is_string($step[1])) {
                $normalized[] = ['job' => self::normalizeJobTarget($step), 'payload' => [], 'options' => $options];
            }
        }
        if ($normalized === []) {
            return ['ok' => false, 'first_job_id' => 0, 'steps' => 0];
        }
        $first = array_shift($normalized);
        $opts = $first['options'];
        if ($normalized !== []) {
            $opts['chain'] = $normalized;
        }
        $firstId = self::push($first['job'], $first['payload'], $opts);
        return ['ok' => true, 'first_job_id' => $firstId, 'steps' => 1 + count($normalized)];
    }

    /**
     * Queue a tracked batch of jobs with progress counters and optional `then` completion job.
     *
     * @param array<int,array{job:string|array,payload?:array,options?:array}|string> $jobs
     * @return array{ok:bool,batch_id:string,total:int,job_ids:array<int,int>}
     */
    public static function batch(array $jobs, array $options = []): array
    {
        $batchId = 'b_' . bin2hex(random_bytes(8));
        $name = trim((string) ($options['name'] ?? 'batch'));
        $thenJob = isset($options['then']) ? self::normalizeJobTarget($options['then']) : null;
        $thenPayload = is_array($options['then_payload'] ?? null)
            ? json_encode($options['then_payload'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : null;

        $pdo = self::db();
        $pdo->beginTransaction();
        $ids = [];
        try {
            $stmt = $pdo->prepare('INSERT INTO phwk_batches(id, name, total_jobs, pending_jobs, failed_jobs, completed_jobs, then_job, then_payload, created_at) VALUES(?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$batchId, $name !== '' ? $name : 'batch', count($jobs), count($jobs), 0, 0, $thenJob, $thenPayload, time()]);

            foreach ($jobs as $item) {
                if (is_string($item)) {
                    $ids[] = self::push($item, [], array_merge($options, ['batch_id' => $batchId]));
                } elseif (is_array($item) && isset($item['job'])) {
                    $jOpts = is_array($item['options'] ?? null) ? array_merge($options, $item['options']) : $options;
                    $jOpts['batch_id'] = $batchId;
                    $ids[] = self::push($item['job'], is_array($item['payload'] ?? null) ? $item['payload'] : [], $jOpts);
                }
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['ok' => true, 'batch_id' => $batchId, 'total' => count($ids), 'job_ids' => $ids];
    }

    /**
     * Queue an asynchronous AI request (supports offline `PHAI::local()` or `PHAI::cluster()`) without blocking HTTP users.
     * Fetch output via `PHWK::result($jobId)` or `PHWK::status($jobId)`.
     */
    public static function ai(string|array $promptOrSpec, array $options = []): int
    {
        $spec = is_array($promptOrSpec)
            ? array_merge($promptOrSpec, $options)
            : array_merge($options, ['prompt' => $promptOrSpec]);
        $queue = (string) ($spec['queue'] ?? 'ai');
        unset($spec['queue']);
        return self::push('phwk.ai', $spec, ['queue' => $queue, 'priority' => (int) ($options['priority'] ?? 40), 'tries' => (int) ($options['tries'] ?? 2)]);
    }

    /**
     * Queue an SSRF-safe HTTPS webhook delivery with automatic retries.
     */
    public static function webhook(string $url, array $payload = [], array $options = []): int
    {
        $spec = [
            'url' => $url,
            'payload' => $payload,
            'method' => strtoupper((string) ($options['method'] ?? 'POST')),
            'headers' => is_array($options['headers'] ?? null) ? $options['headers'] : [],
            'timeout' => max(2, min(30, (int) ($options['timeout'] ?? 10))),
            'allow_private' => !empty($options['allow_private']),
            'allow_http' => !empty($options['allow_http']),
        ];
        return self::push('phwk.webhook', $spec, ['queue' => (string) ($options['queue'] ?? 'default'), 'priority' => (int) ($options['priority'] ?? 60), 'tries' => (int) ($options['tries'] ?? 3)]);
    }

    /**
     * Queue an SMTP email via `PHEM::queue()` on the unified `.mystack/console.sqlite` queue.
     */
    public static function mail(string $from, string $name, mixed $to, mixed $cc, mixed $bcc, string $subject, string $message, int $delay = 0, int $tries = 3): array
    {
        if (!class_exists('PHEM') || !method_exists('PHEM', 'queue')) {
            return ['status' => false, 'message' => 'PHEM library is unavailable.'];
        }
        return PHEM::queue($from, $name, $to, $cc, $bcc, $subject, $message, $delay, $tries);
    }

    /**
     * Register a fluent PHP cron schedule (`* * * * *`, 5-field cron, `@hourly`, `@daily`, `@every:60`).
     */
    public static function cron(string $name, string $expression, string|array|callable $handler, array $options = []): PHWK_Schedule
    {
        $clean = self::cleanScheduleName($name);
        if (!PHWK_CronExpr::isValid($expression)) {
            throw new \InvalidArgumentException("Invalid PHWK cron expression '{$expression}' for '{$clean}'.");
        }
        self::$memorySchedules[$clean] = [
            'name' => $clean,
            'expression' => trim($expression),
            'handler' => $handler,
            'enabled' => array_key_exists('enabled', $options) ? (bool) $options['enabled'] : true,
            'timezone' => isset($options['timezone']) ? (string) $options['timezone'] : null,
            'overlap_sec' => max(5, (int) ($options['overlap_sec'] ?? 120)),
        ];
        self::boot();
        return new PHWK_Schedule($clean);
    }

    /**
     * Register a fluent interval schedule running every `$seconds` seconds.
     */
    public static function every(string $name, int $seconds, string|array|callable $handler, array $options = []): PHWK_Schedule
    {
        $sec = max(1, min(31536000, $seconds));
        return self::cron($name, '@every:' . $sec, $handler, $options);
    }

    /** Update in-memory schedule metadata cleanly from `PHWK_Schedule`. */
    public static function updateMemoryScheduleMeta(string $name, array $patch): void
    {
        if (!isset(self::$memorySchedules[$name])) {
            return;
        }
        self::$memorySchedules[$name] = array_merge(self::$memorySchedules[$name], $patch);
    }

    /** Persist a named in-memory schedule into `.mystack/console.sqlite` if its handler is serializable (`php` / `url` / `cli`). */
    public static function persistMemorySchedule(string $name): bool
    {
        if (!isset(self::$memorySchedules[$name])) {
            return false;
        }
        $s = self::$memorySchedules[$name];
        $h = $s['handler'];
        if ($h instanceof \Closure) {
            return false;
        }
        $target = is_array($h) ? self::normalizeJobTarget($h) : (string) $h;
        $kind = preg_match('#^https?://#i', $target) === 1 ? 'url' : 'php';
        self::saveSchedule($s['name'], $s['expression'], $target, [
            'kind' => $kind,
            'timezone' => $s['timezone'],
            'overlap_sec' => $s['overlap_sec'],
            'enabled' => $s['enabled'],
        ]);
        return true;
    }

    /**
     * Persist or update a cron schedule inside `.mystack/console.sqlite` (`schedules` table).
     */
    public static function saveSchedule(string $name, string $expression, string $target, array $options = []): array
    {
        $clean = self::cleanScheduleName($name);
        if (!PHWK_CronExpr::isValid($expression)) {
            return ['ok' => false, 'error' => "Invalid cron expression: {$expression}"];
        }
        $target = trim($target);
        if ($target === '') {
            return ['ok' => false, 'error' => 'Schedule target/command cannot be empty.'];
        }
        $kind = strtolower(trim((string) ($options['kind'] ?? 'cli')));
        if (!in_array($kind, ['cli', 'php', 'url', 'ai'], true)) {
            $kind = 'cli';
        }
        $enabled = array_key_exists('enabled', $options) ? (!empty($options['enabled']) ? 1 : 0) : 1;
        $tz = isset($options['timezone']) && trim((string) $options['timezone']) !== '' ? trim((string) $options['timezone']) : null;
        $overlap = max(5, min(86400, (int) ($options['overlap_sec'] ?? 120)));

        $pdo = self::db();
        $stmt = $pdo->prepare('INSERT INTO schedules(name, expression, command, enabled, created_at, kind, target, timezone, overlap_sec) VALUES(?,?,?,?,?,?,?,?,?)
            ON CONFLICT(name) DO UPDATE SET expression=excluded.expression, command=excluded.command, enabled=excluded.enabled, kind=excluded.kind, target=excluded.target, timezone=excluded.timezone, overlap_sec=excluded.overlap_sec');
        $stmt->execute([$clean, trim($expression), $target, $enabled, time(), $kind, $target, $tz, $overlap]);

        return ['ok' => true, 'name' => $clean, 'expression' => trim($expression), 'kind' => $kind, 'target' => $target, 'enabled' => $enabled === 1];
    }

    /** Remove a persisted cron schedule by name. */
    public static function removeSchedule(string $name): bool
    {
        $pdo = self::db();
        $stmt = $pdo->prepare('DELETE FROM schedules WHERE name = ?');
        $stmt->execute([$name]);
        unset(self::$memorySchedules[$name]);
        return $stmt->rowCount() > 0;
    }

    /** List both persisted SQLite schedules and runtime-registered PHP schedules. */
    public static function listSchedules(): array
    {
        $pdo = self::db();
        $rows = $pdo->query('SELECT * FROM schedules ORDER BY name')->fetchAll();
        $seen = [];
        foreach ($rows as &$r) {
            $r['source'] = 'sqlite';
            $r['due'] = !empty($r['enabled']) && PHWK_CronExpr::isDue((string) $r['expression'], (int) ($r['last_run'] ?? 0), null, $r['timezone'] ?? null);
            $seen[(string) $r['name']] = true;
        }
        unset($r);
        foreach (self::$memorySchedules as $name => $ms) {
            if (isset($seen[$name])) {
                continue;
            }
            $lastRun = (int) (self::getMeta('mem_sched_last_' . $name) ?: 0);
            $rows[] = [
                'name' => $name,
                'expression' => $ms['expression'],
                'command' => is_string($ms['handler']) ? $ms['handler'] : (is_array($ms['handler']) ? self::normalizeJobTarget($ms['handler']) : 'Closure'),
                'kind' => 'php_runtime',
                'enabled' => $ms['enabled'] ? 1 : 0,
                'last_run' => $lastRun ?: null,
                'timezone' => $ms['timezone'],
                'overlap_sec' => $ms['overlap_sec'],
                'source' => 'runtime',
                'due' => $ms['enabled'] && PHWK_CronExpr::isDue((string) $ms['expression'], $lastRun, null, $ms['timezone']),
            ];
        }
        return $rows;
    }

    /**
     * Evaluate Cron expression due status cleanly.
     */
    public static function cronDue(string $expression, int $lastRun, ?int $now = null, ?string $tz = null): bool
    {
        return PHWK_CronExpr::isDue($expression, $lastRun, $now, $tz);
    }

    /**
     * Run all due persisted + runtime cron schedules atomically with overlap protection.
     */
    public static function runSchedules(bool $force = false, int $timeout = 300, string $triggerSource = 'cron', string $onlyName = ''): array
    {
        $pdo = self::db();
        $now = time();
        $ran = [];

        // 1. Persisted schedules in `.mystack/console.sqlite`
        $rows = $pdo->query('SELECT * FROM schedules WHERE enabled=1 ORDER BY name')->fetchAll();
        foreach ($rows as $row) {
            $name = (string) $row['name'];
            if ($onlyName !== '' && $name !== $onlyName) {
                continue;
            }
            $expr = (string) $row['expression'];
            $lastRun = (int) ($row['last_run'] ?? 0);
            $tz = isset($row['timezone']) ? (string) $row['timezone'] : null;
            if (!$force && !PHWK_CronExpr::isDue($expr, $lastRun, $now, $tz)) {
                continue;
            }

            $overlap = max(5, (int) ($row['overlap_sec'] ?? 120));
            $lockUntil = $now + $overlap;
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                $chk = $pdo->prepare('SELECT last_run, locked_until FROM schedules WHERE name=? AND enabled=1');
                $chk->execute([$name]);
                $fresh = $chk->fetch();
                if (!$fresh || (!$force && ((int) $fresh['locked_until'] > $now || !PHWK_CronExpr::isDue($expr, (int) ($fresh['last_run'] ?? 0), $now, $tz)))) {
                    $pdo->exec('COMMIT');
                    continue;
                }
                $claim = $pdo->prepare('UPDATE schedules SET locked_until=?, last_run=? WHERE name=?');
                $claim->execute([$lockUntil, $now, $name]);
                $pdo->exec('COMMIT');
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK');
                }
                continue;
            }

            $t0 = microtime(true);
            $status = 'ok';
            $outText = '';
            try {
                $kind = (string) ($row['kind'] ?? 'cli');
                $target = trim((string) (($row['target'] ?? '') !== '' ? $row['target'] : $row['command']));
                $res = self::executeScheduleTarget($kind, $target, $timeout);
                $status = !empty($res['ok']) ? 'ok' : 'error';
                $outText = (string) ($res['output'] ?? '');
            } catch (\Throwable $e) {
                $status = 'error';
                $outText = $e->getMessage();
            }
            $durMs = round((microtime(true) - $t0) * 1000, 2);

            $upd = $pdo->prepare('UPDATE schedules SET locked_until=0, run_count=run_count+1, last_status=?, last_duration_ms=? WHERE name=?');
            $upd->execute([$status, $durMs, $name]);
            self::recordRun('cron', $name, $status, $triggerSource, $durMs, $outText);
            $ran[] = ['name' => $name, 'status' => $status, 'duration_ms' => $durMs, 'output' => $outText];
        }

        // 2. Runtime PHP fluent schedules (`PHWK::cron()` / `PHWK::every()`)
        foreach (self::$memorySchedules as $name => $ms) {
            if ($onlyName !== '' && $name !== $onlyName) {
                continue;
            }
            if (empty($ms['enabled'])) {
                continue;
            }
            $metaKey = 'mem_sched_last_' . $name;
            $lockKey = 'mem_sched_lock_' . $name;
            $lastRun = (int) (self::getMeta($metaKey) ?: 0);
            if (!$force && !PHWK_CronExpr::isDue((string) $ms['expression'], $lastRun, $now, $ms['timezone'])) {
                continue;
            }
            $lockOwner = bin2hex(random_bytes(6));
            if (!$force && !self::acquireLock($lockKey, (int) ($ms['overlap_sec'] ?? 120), $lockOwner)) {
                continue;
            }
            self::setMeta($metaKey, (string) $now);
            $t0 = microtime(true);
            $status = 'ok';
            $outText = '';
            try {
                $res = self::invokeCallableTarget($ms['handler'], []);
                $outText = is_scalar($res) ? (string) $res : (is_array($res) ? (json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '') : 'ok');
            } catch (\Throwable $e) {
                $status = 'error';
                $outText = $e->getMessage();
            } finally {
                if (!$force) {
                    self::releaseLock($lockKey, $lockOwner);
                }
            }
            $durMs = round((microtime(true) - $t0) * 1000, 2);
            self::recordRun('cron_runtime', $name, $status, $triggerSource, $durMs, $outText);
            $ran[] = ['name' => $name, 'status' => $status, 'duration_ms' => $durMs, 'output' => $outText];
        }

        return $ran;
    }

    /**
     * Reclaim stale running jobs whose reservation exceeded `$timeoutSeconds`.
     */
    public static function reclaimStale(int $timeoutSeconds = 900): int
    {
        $pdo = self::db();
        $cutoff = time() - max(30, $timeoutSeconds);
        $stmt = $pdo->prepare('UPDATE jobs SET status="pending", available_at=?, reserved_at=NULL, worker_id=NULL, error=? WHERE status="running" AND reserved_at>0 AND reserved_at < ?');
        $stmt->execute([time(), "Reclaimed stale reservation (> {$timeoutSeconds}s)", $cutoff]);
        return $stmt->rowCount();
    }

    /**
     * Execute one bounded pass of due schedules + pending queued jobs cleanly.
     * Used by Execute-by-Request, Web Cron URL, System Cron CLI, and DevTools "Run Tick".
     */
    public static function tick(array $options = []): array
    {
        if (self::$inTick) {
            return ['ok' => true, 'skipped' => 'reentrant', 'processed' => 0, 'ran_schedules' => []];
        }
        self::$inTick = true;
        $t0 = microtime(true);
        try {
            $limit = max(0, min(50, (int) ($options['limit'] ?? 5)));
            $budgetMs = max(50, min(60000, (int) ($options['budget_ms'] ?? 5000)));
            $source = (string) ($options['source'] ?? 'tick');
            $mode = strtolower((string) ($options['mode'] ?? 'all')); // all | cron | queue
            $queues = isset($options['queue']) ? self::parseQueues($options['queue']) : self::$config['queues'];
            $reclaimed = self::reclaimStale((int) ($options['stale_timeout'] ?? 900));

            $ranSchedules = [];
            if ($mode === 'all' || $mode === 'cron') {
                $cooldown = (int) ($options['skip_schedules_within_sec'] ?? 0);
                $runSchedNow = true;
                if ($cooldown > 0 && empty($options['force_cron'])) {
                    $lastTick = (int) (self::getMeta('last_schedule_tick_at') ?: 0);
                    if ($lastTick > (time() - $cooldown)) {
                        $runSchedNow = false;
                    }
                }
                if ($runSchedNow) {
                    self::setMeta('last_schedule_tick_at', (string) time());
                    $ranSchedules = self::runSchedules(!empty($options['force_cron']), (int) ($options['cron_timeout'] ?? 120), $source);
                }
            }

            $processed = 0;
            $failed = 0;
            $jobs = [];
            if (($mode === 'all' || $mode === 'queue') && $limit > 0) {
                $workerId = 'tick_' . substr(bin2hex(random_bytes(4)), 0, 8);
                while ($processed < $limit) {
                    if (((microtime(true) - $t0) * 1000) >= $budgetMs) {
                        break;
                    }
                    $job = self::reserveNext($queues, $workerId);
                    if ($job === null) {
                        break;
                    }
                    $res = self::executeReservedJob($job, $workerId, $source);
                    $processed++;
                    if (empty($res['ok'])) {
                        $failed++;
                    }
                    $jobs[] = $res;
                }
            }

            return [
                'ok' => true,
                'source' => $source,
                'mode' => $mode,
                'reclaimed' => $reclaimed,
                'ran_schedules' => $ranSchedules,
                'processed' => $processed,
                'failed' => $failed,
                'jobs' => $jobs,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
                'counts' => self::counts(),
            ];
        } finally {
            self::$inTick = false;
        }
    }

    /**
     * Run a dedicated background worker loop (`--once` or `--daemon` mode) with heartbeat & safety caps.
     */
    public static function work(array $options = []): array
    {
        $daemon = !empty($options['daemon']);
        $maxJobs = max(1, min(10000, (int) ($options['max_jobs'] ?? ($options['limit'] ?? ($daemon ? 500 : 1)))));
        $maxMemMb = max(32, min(4096, (int) ($options['max_memory'] ?? 256)));
        $sleepSec = max(1, min(60, (int) ($options['sleep'] ?? 2)));
        $runSchedules = !array_key_exists('with_schedules', $options) || !empty($options['with_schedules']);
        $queues = isset($options['queue']) ? self::parseQueues($options['queue']) : self::$config['queues'];

        $workerId = 'wrk_' . bin2hex(random_bytes(5));
        $pid = function_exists('getmypid') ? (int) getmypid() : 0;
        $host = gethostname() ?: 'localhost';
        $startedAt = time();
        $processed = 0;
        $failed = 0;
        $reclaimed = self::reclaimStale(max(60, (int) ($options['timeout'] ?? 900)));

        self::upsertWorker($workerId, $pid, $host, implode(',', $queues), 'idle', null, 0, 0, $startedAt);
        $lastSchedCheck = 0;

        try {
            while ($processed < $maxJobs) {
                $memMb = round(memory_get_usage(true) / 1048576, 2);
                if ($memMb >= $maxMemMb) {
                    break;
                }
                if ($runSchedules && (time() - $lastSchedCheck) >= 30) {
                    $lastSchedCheck = time();
                    self::runSchedules(false, 300, 'worker:' . $workerId);
                }

                $job = self::reserveNext($queues, $workerId);
                if ($job === null) {
                    self::upsertWorker($workerId, $pid, $host, implode(',', $queues), 'idle', null, $processed, $failed, $startedAt);
                    if (!$daemon) {
                        break;
                    }
                    sleep($sleepSec);
                    continue;
                }

                self::upsertWorker($workerId, $pid, $host, implode(',', $queues), 'busy', (int) $job['id'], $processed, $failed, $startedAt);
                $res = self::executeReservedJob($job, $workerId, 'worker:' . $workerId);
                $processed++;
                if (empty($res['ok'])) {
                    $failed++;
                }
                self::upsertWorker($workerId, $pid, $host, implode(',', $queues), 'idle', null, $processed, $failed, $startedAt);

                if (!$daemon && $processed >= $maxJobs) {
                    break;
                }
            }
        } finally {
            self::upsertWorker($workerId, $pid, $host, implode(',', $queues), 'stopped', null, $processed, $failed, $startedAt);
        }

        return [
            'ok' => true,
            'worker_id' => $workerId,
            'processed' => $processed,
            'failed' => $failed,
            'reclaimed' => $reclaimed,
            'memory_mb' => round(memory_get_usage(true) / 1048576, 2),
            'queue' => self::counts(),
        ];
    }

    /**
     * Configure & register an explicit Web Cron URL endpoint (`/cron`, `/{PHCO::pre()}phwk/cron`, etc.).
     */
    public static function webCron(string $route = '', array $options = []): void
    {
        $route = '/' . ltrim(trim($route), '/');
        if ($route === '/') {
            $route = self::defaultWebCronRoute();
        }
        self::$config['web_cron_enabled'] = true;
        self::$config['web_cron_route'] = $route;
        if (isset($options['secret']) && is_string($options['secret']) && trim($options['secret']) !== '') {
            self::setMeta('web_cron_secret', trim($options['secret']));
            self::$config['secret'] = trim($options['secret']);
        }
        if (isset($options['allow_ips']) && is_array($options['allow_ips'])) {
            self::$config['allow_ips'] = $options['allow_ips'];
        }
        $saved = self::getMetaJson('phwk_settings') ?? [];
        $saved['web_cron_enabled'] = true;
        $saved['web_cron_route'] = $route;
        self::setMeta('phwk_settings', json_encode($saved, JSON_UNESCAPED_SLASHES));
        self::mountWebCronRoute($route, $options);
    }

    /**
     * Auto-mount configured Web Cron URL during `PHRO::listen()` when Web Cron is enabled and a secret exists.
     */
    public static function registerRoutes(): int
    {
        if (self::$webCronRouteMounted || !class_exists('PHRO', false)) {
            return 0;
        }
        $cfg = self::config();
        if (empty($cfg['enabled']) || empty($cfg['web_cron_enabled'])) {
            return 0;
        }
        $secret = self::resolveWebCronSecret(false);
        if ($secret === '') {
            return 0;
        }
        $route = '/' . ltrim((string) ($cfg['web_cron_route'] ?: self::defaultWebCronRoute()), '/');
        self::mountWebCronRoute($route, []);
        return 1;
    }

    /**
     * Handle an incoming HTTP Web Cron trigger (`?key=...` or `Authorization: Bearer ...` or `X-PHWK-Key`).
     */
    public static function handleWebCron(array $options = []): array
    {
        $expected = (string) ($options['secret'] ?? self::resolveWebCronSecret(false));
        if (strlen($expected) < 12) {
            return ['ok' => false, 'http_status' => 403, 'error' => 'Web Cron secret is not configured.'];
        }

        $allowIps = is_array($options['allow_ips'] ?? null) && $options['allow_ips'] !== []
            ? $options['allow_ips']
            : (is_array(self::$config['allow_ips']) ? self::$config['allow_ips'] : []);
        if ($allowIps !== []) {
            $clientIp = class_exists('PHRO', false) ? PHRO::getUserIP() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            if (!in_array($clientIp, $allowIps, true)) {
                return ['ok' => false, 'http_status' => 403, 'error' => 'IP address is not allowlisted.'];
            }
        }

        $provided = self::extractProvidedSecret($options);
        if ($provided === '' || !hash_equals($expected, $provided)) {
            return ['ok' => false, 'http_status' => 403, 'error' => 'Invalid Web Cron key.'];
        }

        $lockOwner = bin2hex(random_bytes(6));
        if (!self::acquireLock('webcron_tick_lock', 25, $lockOwner)) {
            return ['ok' => true, 'http_status' => 200, 'busy' => true, 'message' => 'Another Web Cron tick is already running.'];
        }

        try {
            $mode = strtolower(trim((string) ($_GET['mode'] ?? $_POST['mode'] ?? ($options['mode'] ?? 'all'))));
            $limit = max(1, min(30, (int) ($_GET['limit'] ?? $_POST['limit'] ?? ($options['limit'] ?? 10))));
            $forceCron = !empty($_GET['force']) || !empty($_POST['force']) || !empty($options['force']);
            $res = self::tick([
                'mode' => in_array($mode, ['all', 'cron', 'queue'], true) ? $mode : 'all',
                'limit' => $limit,
                'budget_ms' => max(1000, min(25000, (int) ($options['budget_ms'] ?? 15000))),
                'force_cron' => $forceCron,
                'source' => 'webcron',
            ]);
            $res['http_status'] = 200;
            return $res;
        } finally {
            self::releaseLock('webcron_tick_lock', $lockOwner);
        }
    }

    /**
     * Get, set, or cryptographically generate the Web Cron secret key (stored in `.mystack/console.sqlite`).
     */
    public static function secret(?string $newSecret = null, bool $regenerate = false): string
    {
        if ($newSecret !== null) {
            $clean = trim($newSecret);
            if (strlen($clean) < 12) {
                throw new \InvalidArgumentException('Web Cron secret must be at least 12 characters.');
            }
            self::setMeta('web_cron_secret', $clean);
            self::$config['secret'] = $clean;
            return $clean;
        }
        if ($regenerate) {
            $gen = 'phwk_' . bin2hex(random_bytes(20));
            self::setMeta('web_cron_secret', $gen);
            self::$config['secret'] = $gen;
            return $gen;
        }
        return self::resolveWebCronSecret(true);
    }

    /** Return full ready-to-call Web Cron URL for external services like `cron-job.org`. */
    public static function webCronUrl(?string $baseUrl = null): string
    {
        $cfg = self::config();
        $route = '/' . ltrim((string) ($cfg['web_cron_route'] ?: self::defaultWebCronRoute()), '/');
        $secret = self::resolveWebCronSecret(true);
        $base = $baseUrl !== null ? rtrim($baseUrl, '/') : '';
        if ($base === '' && class_exists('PHRO', false)) {
            $base = rtrim((string) PHRO::root(), '/');
        }
        if ($base === '' && class_exists('PHCO', false)) {
            $base = rtrim((string) PHCO::path(), '/');
        }
        return $base . $route . '?key=' . rawurlencode($secret);
    }

    /**
     * Execute-by-Request shutdown handler: runs non-blocking after response flush on HTTP requests when work exists.
     */
    public static function onShutdown(): void
    {
        if (PHP_SAPI === 'cli' || self::$inTick) {
            return;
        }
        $cfg = self::config();
        if (empty($cfg['enabled']) || empty($cfg['on_request'])) {
            return;
        }
        $status = http_response_code();
        if (is_int($status) && $status >= 500) {
            return;
        }
        $lastErr = error_get_last();
        if (is_array($lastErr) && in_array((int) ($lastErr['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            return;
        }
        if (self::isExcludedRequestUri()) {
            return;
        }
        if (self::$deferred === [] && !self::hasWorkFast((int) $cfg['request_cooldown_sec'])) {
            return;
        }

        @ignore_user_abort(true);
        self::finishClientConnection();

        $deferredList = self::$deferred;
        self::$deferred = [];
        foreach ($deferredList as $d) {
            try {
                ($d['cb'])($d['payload']);
            } catch (\Throwable $e) {
                error_log('PHWK deferred callback error: ' . $e->getMessage());
            }
        }

        if (!self::hasWorkFast((int) $cfg['request_cooldown_sec'])) {
            return;
        }

        $cfg = self::config();
        $mode = strtolower((string) ($cfg['request_mode'] ?? 'auto'));
        $hasFastFinish = function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
        $isDefaultDb = empty(self::$config['db_path']);
        $hasRuntimeCallbacks = self::$handlers !== [] || self::$memorySchedules !== [];

        if ($mode === 'spawn' && self::spawnBackgroundTick()) {
            return;
        }
        if ($mode === 'auto' && !$hasFastFinish && !$hasRuntimeCallbacks && $isDefaultDb && self::spawnBackgroundTick()) {
            return;
        }

        $lockOwner = bin2hex(random_bytes(5));
        if (!self::acquireLock('request_tick_lock', 20, $lockOwner)) {
            return;
        }
        try {
            @set_time_limit(30);
            self::tick([
                'mode' => 'all',
                'limit' => max(1, (int) ($cfg['request_max_jobs'] ?? 2)),
                'budget_ms' => max(200, (int) ($cfg['request_budget_ms'] ?? 1500)),
                'skip_schedules_within_sec' => max(0, (int) ($cfg['request_cooldown_sec'] ?? 15)),
                'source' => 'request',
            ]);
        } catch (\Throwable $e) {
            error_log('PHWK onShutdown tick error: ' . $e->getMessage());
        } finally {
            self::releaseLock('request_tick_lock', $lockOwner);
        }
    }

    /**
     * Get the `cron-job.org` REST API client bound to saved or provided API key.
     */
    public static function cronJobOrg(?string $apiKey = null): PHWK_CronJobOrg
    {
        return new PHWK_CronJobOrg($apiKey);
    }

    /** Persist the `cron-job.org` API key in `.mystack/console.sqlite` (never logged). */
    public static function saveCronJobOrgKey(string $apiKey): bool
    {
        $clean = trim($apiKey);
        if ($clean === '') {
            self::deleteMeta('cronjob_org_api_key');
            return true;
        }
        $stored = (class_exists('PHED', false) && method_exists('PHED', 'encrypt'))
            ? 'enc:' . PHED::encrypt($clean)
            : $clean;
        return self::setMeta('cronjob_org_api_key', $stored);
    }

    /** Retrieve stored `cron-job.org` API key (decrypting automatically if encrypted). */
    public static function getCronJobOrgKey(): string
    {
        $val = self::getMeta('cronjob_org_api_key');
        if ($val === '') {
            return '';
        }
        if (str_starts_with($val, 'enc:') && class_exists('PHED', false) && method_exists('PHED', 'decrypt')) {
            try {
                return (string) PHED::decrypt(substr($val, 4));
            } catch (\Throwable) {
                return '';
            }
        }
        return $val;
    }

    /** Check whether a cron-job.org API key is saved without exposing it. */
    public static function hasCronJobOrgKey(): bool
    {
        return self::getCronJobOrgKey() !== '';
    }

    /**
     * Generate copy-ready System Cron (crontab, systemd timer, or Windows schtasks) commands.
     */
    public static function systemCronCommand(string $mode = 'crontab'): string
    {
        $root = class_exists('DIR', false) ? rtrim((string) DIR::getRootDir(), "/\\") : (getcwd() ?: '.');
        $root = str_replace('\\', '/', $root);
        $php = self::resolvePhpCliBinary();
        $m = strtolower(trim($mode));
        if ($m === 'systemd') {
            return "[Unit]\nDescription=MyStack PHWK Dedicated Worker\n\n[Service]\nWorkingDirectory={$root}\nExecStart={$php} {$root}/mystack worker:work --daemon --sleep=2\nRestart=always\nRestartSec=3\n";
        }
        if ($m === 'windows') {
            $winRoot = str_replace('/', '\\', $root);
            $winPhp = str_replace('/', '\\', $php);
            return "schtasks /Create /SC MINUTE /MO 1 /TN \"MyStack-PHWK-Cron\" /TR \"cmd /c cd /d {$winRoot} && \\\"{$winPhp}\\\" mystack worker:tick\" /F";
        }
        if ($m === 'worker') {
            return "cd {$root} && {$php} mystack worker:work --daemon --queue=high,default,mail,ai,low --sleep=2";
        }
        return "* * * * * cd {$root} && {$php} mystack worker:tick >> /dev/null 2>&1";
    }

    /**
     * Query aggregate queue/schedule/worker status OR one specific Job ID + result.
     */
    public static function status(?int $jobId = null): array
    {
        $pdo = self::db();
        if ($jobId !== null) {
            $stmt = $pdo->prepare('SELECT * FROM jobs WHERE id = ?');
            $stmt->execute([$jobId]);
            $job = $stmt->fetch();
            if (!$job) {
                return ['ok' => false, 'found' => false, 'id' => $jobId];
            }
            $res = self::result($jobId);
            return [
                'ok' => true,
                'found' => true,
                'job' => $job,
                'result' => $res,
            ];
        }

        $cfg = self::config();
        return [
            'ok' => true,
            'storage' => self::resolveDbPath(),
            'counts' => self::counts(),
            'queues' => self::queueBreakdown(),
            'schedules' => count(self::listSchedules()),
            'active_workers' => count(self::listWorkers(true)),
            'on_request' => !empty($cfg['on_request']),
            'web_cron_enabled' => !empty($cfg['web_cron_enabled']),
            'web_cron_route' => (string) ($cfg['web_cron_route'] ?: self::defaultWebCronRoute()),
            'cronjob_org_configured' => self::hasCronJobOrgKey(),
        ];
    }

    /** Return stored execution result & timing for a completed/failed job ID. */
    public static function result(int $jobId): ?array
    {
        $pdo = self::db();
        $stmt = $pdo->prepare('SELECT * FROM phwk_results WHERE job_id = ?');
        $stmt->execute([$jobId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $decoded = is_string($row['result']) ? json_decode($row['result'], true) : null;
        $row['decoded'] = json_last_error() === JSON_ERROR_NONE ? $decoded : $row['result'];
        return $row;
    }

    /** Return tracked batch progress (0..100%) and summary. */
    public static function batchStatus(string $batchId): ?array
    {
        $pdo = self::db();
        $stmt = $pdo->prepare('SELECT * FROM phwk_batches WHERE id = ?');
        $stmt->execute([$batchId]);
        $b = $stmt->fetch();
        if (!$b) {
            return null;
        }
        $tot = max(1, (int) $b['total_jobs']);
        $done = (int) $b['completed_jobs'] + (int) $b['failed_jobs'];
        $b['progress'] = (int) min(100, round(($done / $tot) * 100));
        return $b;
    }

    /** Return status counts (`pending`, `running`, `completed`, `failed`). */
    public static function counts(): array
    {
        $rows = self::db()->query('SELECT status, COUNT(*) total FROM jobs GROUP BY status')->fetchAll();
        $counts = ['pending' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0];
        foreach ($rows as $r) {
            $counts[(string) $r['status']] = (int) $r['total'];
        }
        return $counts;
    }

    /** Retry one failed job ID or `'all'` failed jobs. */
    public static function retry(int|string $idOrAll = 'all'): int
    {
        $pdo = self::db();
        if ($idOrAll === 'all') {
            $stmt = $pdo->prepare('UPDATE jobs SET status="pending", attempts=0, error=NULL, available_at=?, reserved_at=NULL, worker_id=NULL WHERE status="failed"');
            $stmt->execute([time()]);
            return $stmt->rowCount();
        }
        $id = (int) $idOrAll;
        $stmt = $pdo->prepare('UPDATE jobs SET status="pending", attempts=0, error=NULL, available_at=?, reserved_at=NULL, worker_id=NULL WHERE id=? AND status="failed"');
        $stmt->execute([time(), $id]);
        return $stmt->rowCount();
    }

    /** Delete one job row and its stored result cleanly. */
    public static function forget(int $jobId): bool
    {
        $pdo = self::db();
        $pdo->prepare('DELETE FROM phwk_results WHERE job_id = ?')->execute([$jobId]);
        $stmt = $pdo->prepare('DELETE FROM jobs WHERE id = ?');
        $stmt->execute([$jobId]);
        return $stmt->rowCount() > 0;
    }

    /** Flush finished/failed/completed/runs/all job history safely. */
    public static function flush(string $scope = 'finished'): int
    {
        $pdo = self::db();
        $scope = strtolower(trim($scope));
        if ($scope === 'runs') {
            return (int) $pdo->exec('DELETE FROM phwk_runs');
        }
        if ($scope === 'failed') {
            return (int) $pdo->exec('DELETE FROM jobs WHERE status="failed"');
        }
        if ($scope === 'completed') {
            $pdo->exec('DELETE FROM phwk_results WHERE status="ok"');
            return (int) $pdo->exec('DELETE FROM jobs WHERE status="completed"');
        }
        if ($scope === 'all') {
            $pdo->exec('DELETE FROM phwk_results');
            $pdo->exec('DELETE FROM phwk_batches');
            $pdo->exec('DELETE FROM phwk_runs');
            return (int) $pdo->exec('DELETE FROM jobs');
        }
        $pdo->exec('DELETE FROM phwk_results');
        return (int) $pdo->exec('DELETE FROM jobs WHERE status IN ("completed","failed")');
    }

    /** List queued jobs filtered by status or queue. */
    public static function listJobs(string $status = '', int $limit = 50, string $queue = ''): array
    {
        $pdo = self::db();
        $where = [];
        $params = [];
        if ($status !== '') {
            $where[] = 'j.status = ?';
            $params[] = $status;
        }
        if ($queue !== '') {
            $where[] = 'j.queue = ?';
            $params[] = $queue;
        }
        $sql = 'SELECT j.*, r.duration_ms, r.result FROM jobs j LEFT JOIN phwk_results r ON r.job_id = j.id';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY j.id DESC LIMIT ' . max(1, min(300, $limit));
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** List dedicated worker instances and heartbeats (optionally only active within 120s). */
    public static function listWorkers(bool $onlyActive = false): array
    {
        $pdo = self::db();
        if ($onlyActive) {
            $stmt = $pdo->prepare('SELECT * FROM phwk_workers WHERE status != "stopped" AND heartbeat_at >= ? ORDER BY heartbeat_at DESC');
            $stmt->execute([time() - 120]);
            return $stmt->fetchAll();
        }
        return $pdo->query('SELECT * FROM phwk_workers ORDER BY heartbeat_at DESC LIMIT 50')->fetchAll();
    }

    /** List recent job and cron execution history rows. */
    public static function listRuns(int $limit = 50, string $kind = ''): array
    {
        $pdo = self::db();
        if ($kind !== '') {
            $stmt = $pdo->prepare('SELECT * FROM phwk_runs WHERE kind = ? ORDER BY id DESC LIMIT ' . max(1, min(300, $limit)));
            $stmt->execute([$kind]);
            return $stmt->fetchAll();
        }
        return $pdo->query('SELECT * FROM phwk_runs ORDER BY id DESC LIMIT ' . max(1, min(300, $limit)))->fetchAll();
    }

    // ------------------------------------------------------------------------
    // DevTools Studio Delegates (`PHMO` Worker Tab)
    // ------------------------------------------------------------------------

    /** Dispatch authenticated DevTools `phwk_*` actions cleanly. */
    public static function studioHandler(array $input): array
    {
        return PHWK_Studio::handle($input);
    }

    /** Render DevTools `Worker` tab HTML markup. */
    public static function studioMarkup(string $dataUrl = ''): string
    {
        return PHWK_Studio::markup($dataUrl);
    }

    /** Render scoped DevTools `Worker` CSS. */
    public static function studioCss(): string
    {
        return PHWK_Studio::css();
    }

    /** Render DevTools `Worker` JS controller. */
    public static function studioScript(string $dataUrl = ''): string
    {
        return PHWK_Studio::script($dataUrl);
    }

    // ------------------------------------------------------------------------
    // Internal Execution, Locking & Connection Helpers
    // ------------------------------------------------------------------------

    private static function queueBreakdown(): array
    {
        $rows = self::db()->query('SELECT queue, status, COUNT(*) total FROM jobs GROUP BY queue, status')->fetchAll();
        $out = [];
        foreach ($rows as $r) {
            $q = (string) ($r['queue'] ?: 'default');
            $st = (string) $r['status'];
            if (!isset($out[$q])) {
                $out[$q] = ['pending' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0];
            }
            $out[$q][$st] = (int) $r['total'];
        }
        return $out;
    }

    private static function ensureColumns(\PDO $pdo, string $table, array $columns): void
    {
        $existing = [];
        foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $col) {
            $existing[(string) $col['name']] = true;
        }
        foreach ($columns as $name => $ddl) {
            if (!isset($existing[$name])) {
                $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $name . ' ' . $ddl);
            }
        }
    }

    private static function normalizeJobTarget(string|array $job): string
    {
        if (is_array($job)) {
            if (count($job) >= 2 && is_string($job[0]) && is_string($job[1])) {
                return trim($job[0]) . '::' . trim($job[1]);
            }
            throw new \InvalidArgumentException('Array job target must be [ClassName::class, "method"].');
        }
        $clean = trim($job);
        if ($clean === '' || str_contains($clean, "\0")) {
            throw new \InvalidArgumentException('Invalid job target.');
        }
        return $clean;
    }

    private static function cleanQueue(string $q): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_.-]+/', '_', trim($q));
        return ($clean !== null && $clean !== '') ? substr($clean, 0, 48) : 'default';
    }

    private static function cleanScheduleName(string $name): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9_.-]+/', '_', trim($name));
        if ($clean === null || $clean === '' || preg_match('/^[a-zA-Z0-9]/', $clean) !== 1) {
            throw new \InvalidArgumentException('Invalid schedule name.');
        }
        return substr($clean, 0, 64);
    }

    private static function parseQueues(string|array $q): array
    {
        $list = is_array($q) ? $q : explode(',', $q);
        $out = [];
        foreach ($list as $item) {
            $c = self::cleanQueue((string) $item);
            if ($c !== '') {
                $out[] = $c;
            }
        }
        return $out !== [] ? array_values(array_unique($out)) : ['default'];
    }

    /**
     * Atomically reserve the next due job respecting `$queues` priority order (`BEGIN IMMEDIATE`).
     */
    private static function reserveNext(array $queues, string $workerId): ?array
    {
        $pdo = self::db();
        $now = time();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $job = null;
            foreach ($queues as $q) {
                $stmt = $pdo->prepare('SELECT * FROM jobs WHERE status="pending" AND queue=? AND available_at <= ? ORDER BY priority ASC, id ASC LIMIT 1');
                $stmt->execute([$q, $now]);
                $candidate = $stmt->fetch();
                if ($candidate) {
                    $job = $candidate;
                    break;
                }
            }
            if (!$job && $queues === self::$config['queues']) {
                // Fallback for jobs pushed into custom queue names not in default priority list
                $stmt = $pdo->prepare('SELECT * FROM jobs WHERE status="pending" AND available_at <= ? ORDER BY priority ASC, id ASC LIMIT 1');
                $stmt->execute([$now]);
                $job = $stmt->fetch() ?: null;
            }
            if (!$job) {
                $pdo->exec('COMMIT');
                return null;
            }
            $upd = $pdo->prepare('UPDATE jobs SET status="running", reserved_at=?, attempts=attempts+1, worker_id=?, updated_at=? WHERE id=? AND status="pending"');
            $upd->execute([$now, $workerId, $now, $job['id']]);
            $pdo->exec('COMMIT');
            return $upd->rowCount() === 1 ? $job : null;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            return null;
        }
    }

    private static function executeReservedJob(array $job, string $workerId, string $source): array
    {
        $pdo = self::db();
        $id = (int) $job['id'];
        $target = (string) $job['job'];
        $payload = json_decode((string) ($job['payload'] ?? '{}'), true);
        if (!is_array($payload)) {
            $payload = [];
        }
        $chain = is_array($payload['__phwk_chain'] ?? null) ? $payload['__phwk_chain'] : null;
        unset($payload['__phwk_chain']);

        foreach (self::$beforeHooks as $hook) {
            try {
                $hook($job, $payload);
            } catch (\Throwable) {
            }
        }

        $t0 = microtime(true);
        try {
            $result = self::dispatchJobTarget($target, $payload);
            $durMs = round((microtime(true) - $t0) * 1000, 2);
            $now = time();

            $pdo->prepare('UPDATE jobs SET status="completed", completed_at=?, error=NULL, updated_at=? WHERE id=?')->execute([$now, $now, $id]);
            $resStr = is_string($result) ? $result : (json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
            $pdo->prepare('INSERT INTO phwk_results(job_id, status, result, duration_ms, finished_at) VALUES(?,?,?,?,?)
                ON CONFLICT(job_id) DO UPDATE SET status=excluded.status, result=excluded.result, duration_ms=excluded.duration_ms, finished_at=excluded.finished_at')
                ->execute([$id, 'ok', $resStr, $durMs, $now]);

            self::recordRun('job', $target . '#' . $id, 'ok', $source, $durMs, substr($resStr, 0, 1200));

            if ($chain !== null && $chain !== []) {
                $next = array_shift($chain);
                if (is_array($next) && isset($next['job'])) {
                    $nextPayload = is_array($next['payload'] ?? null) ? $next['payload'] : [];
                    $nextPayload['__prev_result'] = $result;
                    $nextOpts = is_array($next['options'] ?? null) ? $next['options'] : [];
                    if ($chain !== []) {
                        $nextOpts['chain'] = $chain;
                    }
                    self::push($next['job'], $nextPayload, $nextOpts);
                }
            }

            if (!empty($job['batch_id'])) {
                self::advanceBatch((string) $job['batch_id'], true);
            }

            foreach (self::$afterHooks as $hook) {
                try {
                    $hook($job, $result);
                } catch (\Throwable) {
                }
            }

            return ['ok' => true, 'id' => $id, 'job' => $target, 'duration_ms' => $durMs, 'result' => $result];
        } catch (\Throwable $e) {
            $durMs = round((microtime(true) - $t0) * 1000, 2);
            $attempt = (int) ($job['attempts'] ?? 0) + 1;
            $maxAttempts = max(1, (int) ($job['max_attempts'] ?? 3));
            $failed = $attempt >= $maxAttempts;
            $delay = self::computeBackoff($attempt);
            $now = time();
            $errMsg = substr($e->getMessage(), 0, 2000);

            $pdo->prepare('UPDATE jobs SET status=?, available_at=?, reserved_at=NULL, worker_id=NULL, error=?, updated_at=? WHERE id=?')
                ->execute([$failed ? 'failed' : 'pending', $failed ? $now : ($now + $delay), $errMsg, $now, $id]);

            if ($failed) {
                $pdo->prepare('INSERT INTO phwk_results(job_id, status, result, duration_ms, finished_at) VALUES(?,?,?,?,?)
                    ON CONFLICT(job_id) DO UPDATE SET status=excluded.status, result=excluded.result, duration_ms=excluded.duration_ms, finished_at=excluded.finished_at')
                    ->execute([$id, 'failed', $errMsg, $durMs, $now]);
                if (!empty($job['batch_id'])) {
                    self::advanceBatch((string) $job['batch_id'], false);
                }
                foreach (self::$failedHooks as $hook) {
                    try {
                        $hook($job, $e);
                    } catch (\Throwable) {
                    }
                }
            }
            self::recordRun('job', $target . '#' . $id, $failed ? 'failed' : 'retry', $source, $durMs, $errMsg);
            return ['ok' => false, 'id' => $id, 'job' => $target, 'failed' => $failed, 'attempt' => $attempt, 'error' => $errMsg];
        }
    }

    private static function computeBackoff(int $attempt): int
    {
        $strategy = strtolower((string) (self::$config['backoff'] ?? 'exponential'));
        if ($strategy === 'fixed') {
            return 10;
        }
        if ($strategy === 'linear') {
            return min(300, max(5, $attempt * 15));
        }
        return min(300, 2 ** min(8, max(1, $attempt)));
    }

    private static function advanceBatch(string $batchId, bool $succeeded): void
    {
        $pdo = self::db();
        $col = $succeeded ? 'completed_jobs' : 'failed_jobs';
        $b = null;
        $shouldDispatchThen = false;
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $pdo->prepare("UPDATE phwk_batches SET pending_jobs = MAX(0, pending_jobs - 1), {$col} = {$col} + 1 WHERE id = ?")->execute([$batchId]);
            $stmt = $pdo->prepare('SELECT * FROM phwk_batches WHERE id = ?');
            $stmt->execute([$batchId]);
            $b = $stmt->fetch();
            if ($b && (int) $b['pending_jobs'] === 0 && empty($b['finished_at'])) {
                $pdo->prepare('UPDATE phwk_batches SET finished_at = ? WHERE id = ? AND finished_at IS NULL')->execute([time(), $batchId]);
                $shouldDispatchThen = !empty($b['then_job']);
            }
            $pdo->exec('COMMIT');
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
        if ($shouldDispatchThen && is_array($b)) {
            $tp = json_decode((string) ($b['then_payload'] ?? '{}'), true);
            if (!is_array($tp)) {
                $tp = [];
            }
            $tp['batch'] = $b;
            self::push((string) $b['then_job'], $tp);
        }
    }

    /**
     * Dispatch validated registered handler, built-in framework task, or `app/*Job.php` class.
     */
    private static function dispatchJobTarget(string $target, array $payload): mixed
    {
        // 1. Named registered callable
        if (isset(self::$handlers[$target])) {
            return self::invokeCallableTarget(self::$handlers[$target], $payload);
        }

        // 2. Built-in first-class framework handlers
        if ($target === 'phwk.ai') {
            return self::handleBuiltinAiJob($payload);
        }
        if ($target === 'phwk.webhook') {
            return self::handleBuiltinWebhookJob($payload);
        }
        if ($target === 'phwk.mail' || $target === 'PHEM_MailQueueHandler') {
            return self::handleBuiltinMailJob($payload);
        }
        if ($target === 'phwk.command') {
            $cmd = trim((string) ($payload['command'] ?? ''));
            if ($cmd === '') {
                throw new \InvalidArgumentException('phwk.command requires a non-empty command.');
            }
            $res = self::executeCliCommand($cmd, (int) ($payload['timeout'] ?? 120));
            if (empty($res['ok'])) {
                throw new \RuntimeException('CLI command failed: ' . ($res['output'] ?? ''));
            }
            return $res;
        }

        // 3. Explicit Class::method callables (strictly validated)
        if (str_contains($target, '::')) {
            [$cls, $method] = explode('::', $target, 2);
            self::autoloadAppClass($cls);
            if (!class_exists($cls) || !method_exists($cls, $method)) {
                throw new \RuntimeException("Job target {$target} not found.");
            }
            $ref = new \ReflectionMethod($cls, $method);
            if (!$ref->isPublic()) {
                throw new \RuntimeException("Job method {$target} must be public.");
            }
            return $ref->isStatic() ? $cls::$method($payload) : (new $cls())->$method($payload);
        }

        // 4. Conventional Job class implementing handle($payload) or run($payload)
        self::autoloadAppClass($target);
        if (class_exists($target)) {
            $method = method_exists($target, 'handle') ? 'handle' : (method_exists($target, 'run') ? 'run' : '');
            if ($method !== '') {
                $ref = new \ReflectionMethod($target, $method);
                if (!$ref->isPublic()) {
                    throw new \RuntimeException("Job method {$target}::{$method} must be public.");
                }
                return $ref->isStatic() ? $target::$method($payload) : (new $target())->$method($payload);
            }
        }

        throw new \RuntimeException("Unregistered or unavailable job target '{$target}'.");
    }

    private static function invokeCallableTarget(mixed $handler, array $payload): mixed
    {
        if ($handler instanceof \Closure) {
            return $handler($payload);
        }
        if (is_string($handler)) {
            return self::dispatchJobTarget($handler, $payload);
        }
        if (is_array($handler)) {
            return self::dispatchJobTarget(self::normalizeJobTarget($handler), $payload);
        }
        if (is_callable($handler)) {
            return $handler($payload);
        }
        throw new \RuntimeException('Invalid callable target.');
    }

    private static function autoloadAppClass(string $class): void
    {
        $safe = basename(str_replace('\\', '/', trim($class)));
        if ($safe === '' || class_exists($class, false)) {
            return;
        }
        $root = class_exists('DIR', false) ? rtrim((string) DIR::getRootDir(), "/\\") : getcwd();
        $appFile = str_replace('\\', '/', (string) $root) . '/app/' . $safe . '.php';
        if (is_file($appFile)) {
            require_once $appFile;
        }
    }

    private static function handleBuiltinAiJob(array $payload): array
    {
        if (!class_exists('PHAI')) {
            throw new \RuntimeException('PHAI library is unavailable.');
        }
        $mode = strtolower(trim((string) ($payload['mode'] ?? 'local')));
        $prompt = (string) ($payload['prompt'] ?? ($payload['query'] ?? ''));
        $ns = (string) ($payload['namespace'] ?? 'default');
        $sess = (string) ($payload['session'] ?? 'phwk_ai');

        if ($mode === 'cluster' || $mode === 'cloud') {
            $res = PHAI::cluster($prompt, is_array($payload['options'] ?? null) ? $payload['options'] : []);
            $reply = (string) ($res['choices'][0]['message']['content'] ?? ($res['error'] ?? ''));
            return ['mode' => 'cluster', 'provider' => $res['provider'] ?? null, 'reply' => $reply, 'raw' => $res];
        }
        if ($mode === 'refit') {
            $res = PHAI::local($ns)->fit();
            return ['mode' => 'refit', 'namespace' => $ns, 'result' => $res];
        }
        $ai = PHAI::local($ns);
        if ($prompt === '') {
            throw new \InvalidArgumentException('PHWK AI job requires a non-empty prompt.');
        }
        $res = $ai->reply($prompt, $sess, is_array($payload['options'] ?? null) ? $payload['options'] : []);
        return ['mode' => 'local', 'namespace' => $ns, 'reply' => (string) ($res['reply'] ?? ''), 'intent' => $res['intent'] ?? null, 'confidence' => $res['confidence'] ?? null, 'raw' => $res];
    }

    private static function handleBuiltinWebhookJob(array $spec): array
    {
        $url = trim((string) ($spec['url'] ?? ''));
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new \InvalidArgumentException('Invalid webhook URL.');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $allowHttp = !empty($spec['allow_http']);
        if ($scheme !== 'https' && !($scheme === 'http' && $allowHttp)) {
            throw new \RuntimeException('Webhook URL must use HTTPS (or explicit allow_http).');
        }
        if (empty($spec['allow_private'])) {
            if ($host === '' || $host === 'localhost') {
                throw new \RuntimeException('Webhook target resolves to a blocked private/reserved IP range.');
            }
            $ips = [];
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $ips[] = $host;
            } else {
                foreach ((array) @dns_get_record($host, DNS_A | DNS_AAAA) as $rec) {
                    $ipVal = $rec['ip'] ?? $rec['ipv6'] ?? null;
                    if (is_string($ipVal)) $ips[] = $ipVal;
                }
                if ($ips === []) {
                    $ips = (array) @gethostbynamel($host);
                }
            }
            if ($ips === []) {
                throw new \RuntimeException('Webhook target hostname could not be resolved.');
            }
            foreach (array_unique($ips) as $resolvedIp) {
                if (filter_var($resolvedIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                    throw new \RuntimeException('Webhook target resolves to a blocked private/reserved IP range.');
                }
            }
        }

        $method = strtoupper((string) ($spec['method'] ?? 'POST'));
        $timeout = max(2, min(30, (int) ($spec['timeout'] ?? 10)));
        $body = json_encode($spec['payload'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type: application/json', 'User-Agent: MyStack-PHWK-Webhook/1.0'];
        foreach ((array) ($spec['headers'] ?? []) as $hk => $hv) {
            $line = is_string($hk) ? "{$hk}: {$hv}" : (string) $hv;
            $cleanLine = preg_replace('/[\r\n]+/', '', $line);
            if ($cleanLine !== '') {
                $headers[] = $cleanLine;
            }
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);
            if ($method !== 'GET' && $method !== 'HEAD') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = $resp === false ? curl_error($ch) : '';
            curl_close($ch);
            if ($resp === false || $code >= 400 || $code === 0) {
                throw new \RuntimeException("Webhook failed (HTTP {$code}): " . ($err ?: substr((string) $resp, 0, 200)));
            }
            return ['status' => $code, 'response' => substr((string) $resp, 0, 500)];
        }

        $ctx = stream_context_create([
            'http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body, 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ((array) ($http_response_header ?? []) as $hl) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $hl, $hm)) {
                $code = (int) $hm[1];
            }
        }
        if ($resp === false || $code >= 400 || $code === 0) {
            throw new \RuntimeException("Webhook stream failed (HTTP {$code}).");
        }
        return ['status' => $code, 'response' => substr((string) $resp, 0, 500)];
    }

    private static function handleBuiltinMailJob(array $payload): array
    {
        if (!class_exists('PHEM') || !method_exists('PHEM', 'queueSend')) {
            throw new \RuntimeException('PHEM library is unavailable.');
        }
        $res = PHEM::queueSend($payload);
        if (empty($res['status'])) {
            throw new \RuntimeException((string) ($res['message'] ?? 'PHEM queued mail delivery failed.'));
        }
        return $res;
    }

    private static function executeScheduleTarget(string $kind, string $target, int $timeout): array
    {
        if ($kind === 'php' || $kind === 'ai') {
            $res = self::dispatchJobTarget($kind === 'ai' ? 'phwk.ai' : $target, $kind === 'ai' ? ['prompt' => $target] : []);
            $out = is_scalar($res) ? (string) $res : (json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'ok');
            return ['ok' => true, 'output' => $out];
        }
        if ($kind === 'url') {
            $res = self::handleBuiltinWebhookJob(['url' => $target, 'method' => 'GET', 'timeout' => min(30, $timeout)]);
            return ['ok' => true, 'output' => json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'ok'];
        }
        return self::executeCliCommand($target, $timeout);
    }

    private static function executeCliCommand(string $command, int $timeout): array
    {
        if (!function_exists('proc_open')) {
            return ['ok' => false, 'output' => 'proc_open is unavailable on this PHP host; use kind=php or kind=url for shared hosting.'];
        }
        $root = class_exists('DIR', false) ? rtrim((string) DIR::getRootDir(), "/\\") : (getcwd() ?: '.');
        $cliFile = str_replace('\\', '/', $root) . '/mystack';
        if (!is_file($cliFile)) {
            return ['ok' => false, 'output' => 'mystack CLI entrypoint not found.'];
        }
        $parts = str_getcsv($command, ' ');
        $parts = array_values(array_filter(array_map('strval', $parts), static fn($p) => $p !== ''));
        if ($parts === [] || str_starts_with($parts[0], 'schedule:') || str_starts_with($parts[0], 'worker:')) {
            // Prevent recursive scheduler loops
            if (in_array($parts[0] ?? '', ['schedule:run', 'schedule:work', 'worker:tick', 'worker:work'], true)) {
                return ['ok' => false, 'output' => 'Recursive scheduler command blocked: ' . ($parts[0] ?? '')];
            }
        }
        $phpCli = self::resolvePhpCliBinary();
        $cmd = array_merge([$phpCli, $cliFile], $parts);
        $pipes = [];
        $proc = @proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            return ['ok' => false, 'output' => 'Unable to spawn CLI process.'];
        }
        foreach ($pipes as $p) {
            stream_set_blocking($p, false);
        }
        $out = '';
        $start = microtime(true);
        while (true) {
            $st = proc_get_status($proc);
            foreach ($pipes as $p) {
                $out .= (string) stream_get_contents($p);
            }
            if (empty($st['running'])) {
                break;
            }
            if ((microtime(true) - $start) > $timeout) {
                proc_terminate($proc);
                foreach ($pipes as $p) {
                    fclose($p);
                }
                proc_close($proc);
                return ['ok' => false, 'output' => trim($out) . "\nTimed out after {$timeout}s."];
            }
            usleep(20000);
        }
        foreach ($pipes as $p) {
            $out .= (string) stream_get_contents($p);
            fclose($p);
        }
        $code = proc_close($proc);
        return ['ok' => $code === 0, 'exit_code' => $code, 'output' => trim(substr($out, 0, 2000))];
    }

    private static function mountWebCronRoute(string $route, array $options): void
    {
        if (self::$webCronRouteMounted || !class_exists('PHRO', false)) {
            return;
        }
        self::$webCronRouteMounted = true;
        $handler = static function () use ($options): void {
            while (ob_get_level() > 0) {
                @ob_end_clean();
            }
            $res = PHWK::handleWebCron($options);
            $code = (int) ($res['http_status'] ?? (!empty($res['ok']) ? 200 : 403));
            unset($res['http_status']);
            if (!headers_sent()) {
                http_response_code($code);
                header('Content-Type: application/json; charset=UTF-8');
                header('Cache-Control: no-store, private');
            }
            echo json_encode($res, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        };
        PHRO::get($route, $handler)->name('phwk.webcron')->header('Cache-Control', 'no-store, private')->allow();
        PHRO::post($route, $handler)->name('phwk.webcron.post')->header('Cache-Control', 'no-store, private')->disallow();
    }

    private static function resolveWebCronSecret(bool $autoCreate): string
    {
        if (self::$config['secret'] !== '') {
            return trim((string) self::$config['secret']);
        }
        $dbPath = self::resolveDbPath();
        if (!is_file($dbPath) && !$autoCreate) {
            return '';
        }
        $saved = self::getMeta('web_cron_secret');
        if ($saved !== '') {
            self::$config['secret'] = $saved;
            return $saved;
        }
        if (!$autoCreate) {
            return '';
        }
        $gen = 'phwk_' . bin2hex(random_bytes(20));
        self::setMeta('web_cron_secret', $gen);
        self::$config['secret'] = $gen;
        return $gen;
    }

    private static function extractProvidedSecret(array $options): string
    {
        $auth = trim((string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
        if (stripos($auth, 'Bearer ') === 0) {
            return trim(substr($auth, 7));
        }
        $hdr = trim((string) ($_SERVER['HTTP_X_PHWK_KEY'] ?? ''));
        if ($hdr !== '') {
            return $hdr;
        }
        $q = (string) ($_GET['key'] ?? $_GET['token'] ?? $_POST['key'] ?? $_POST['token'] ?? ($options['provided'] ?? ''));
        return trim($q);
    }

    private static function isExcludedRequestUri(): bool
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?: '/'));
        $cfg = self::config();
        $defaultRoute = self::defaultWebCronRoute();
        $webCronRoute = '/' . ltrim((string) ($cfg['web_cron_route'] ?: $defaultRoute), '/');
        $routeBase = preg_replace('#/cron$#', '/', $defaultRoute);
        $projPre = '';
        if (class_exists('PHCO', false) && method_exists('PHCO', 'pre')) {
            $projPre = strtolower((string) preg_replace('/[^a-z0-9]/i', '', rtrim((string) PHCO::pre(), '_')));
        }
        $projPre = ($projPre !== '' ? $projPre : 'root') . '_';
        if (
            $path === $webCronRoute
            || str_ends_with($path, $webCronRoute)
            || ($routeBase !== '/' && str_contains($path, $routeBase))
            || preg_match('#/[a-z0-9]+_ph(?:wk|js|fy)(?:/|$)#i', $path) === 1
        ) {
            return true;
        }
        foreach (['/app.js', '/sw.js', '/favicon.', '/src/cache/', '/sitemap.xml', '/robots.txt', '/manifest.json', '/' . $projPre . 'phjs/', '/' . $projPre . 'phfy/'] as $prefix) {
            if (str_contains($path, $prefix)) {
                return true;
            }
        }
        $act = (string) ($_REQUEST['action'] ?? '');
        if ($act !== '' && (str_starts_with($act, 'phwk_') || str_starts_with($act, 'phai_') || str_starts_with($act, 'phdb_') || str_starts_with($act, 'builder_') || str_starts_with($act, 'monitor') || $act === 'livemap')) {
            return true;
        }
        return false;
    }

    private static function hasWorkFast(int $cooldownSec = 15): bool
    {
        if (self::$memorySchedules !== []) {
            $now = time();
            foreach (self::$memorySchedules as $name => $ms) {
                if (!empty($ms['enabled'])) {
                    $last = is_file(self::resolveDbPath()) ? (int) (self::getMeta('mem_sched_last_' . $name) ?: 0) : 0;
                    if (PHWK_CronExpr::isDue((string) $ms['expression'], $last, $now, $ms['timezone'])) {
                        return true;
                    }
                }
            }
        }
        $dbPath = self::resolveDbPath();
        if (!is_file($dbPath)) {
            return false;
        }
        try {
            $pdo = self::db();
            $hasPending = (bool) $pdo->query('SELECT 1 FROM jobs WHERE status="pending" AND available_at <= ' . time() . ' LIMIT 1')->fetchColumn();
            if ($hasPending) {
                return true;
            }
            $lastTick = (int) (self::getMeta('last_schedule_tick_at') ?: 0);
            if ($lastTick <= (time() - max(1, $cooldownSec))) {
                return (bool) $pdo->query('SELECT 1 FROM schedules WHERE enabled=1 LIMIT 1')->fetchColumn();
            }
            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function finishClientConnection(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            @session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
            return;
        }
        if (function_exists('litespeed_finish_request')) {
            @litespeed_finish_request();
            return;
        }
        if (!headers_sent()) {
            @header('Connection: close');
        }
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @flush();
    }

    private static function resolvePhpCliBinary(): string
    {
        if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY !== '') {
            return PHP_BINARY;
        }
        $candidates = [];
        if (defined('PHP_BINDIR') && PHP_BINDIR !== '') {
            $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . (stripos(PHP_OS_FAMILY, 'Windows') === 0 ? 'php.exe' : 'php');
        }
        if (defined('PHP_BINARY') && PHP_BINARY !== '') {
            $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . (stripos(PHP_OS_FAMILY, 'Windows') === 0 ? 'php.exe' : 'php');
            if (!str_contains(strtolower(basename(PHP_BINARY)), 'fpm') && !str_contains(strtolower(basename(PHP_BINARY)), 'httpd')) {
                $candidates[] = PHP_BINARY;
            }
        }
        $obRaw = trim((string) @ini_get('open_basedir'));
        $obPaths = $obRaw !== '' ? array_filter(explode(PATH_SEPARATOR, $obRaw), static fn($p) => $p !== '') : [];
        foreach ($candidates as $bin) {
            if ($bin === '') continue;
            if ($obPaths !== []) {
                $allowed = false;
                $binNorm = str_replace('\\', '/', $bin);
                foreach ($obPaths as $obp) {
                    $obNorm = rtrim(str_replace('\\', '/', $obp), '/') . '/';
                    if (str_starts_with($binNorm, $obNorm) || $binNorm === rtrim($obNorm, '/')) {
                        $allowed = true;
                        break;
                    }
                }
                if (!$allowed) continue;
            }
            if (@is_file($bin)) {
                return $bin;
            }
        }
        return 'php';
    }

    private static function spawnBackgroundTick(): bool
    {
        if (!function_exists('popen') && !function_exists('proc_open')) {
            return false;
        }
        $root = class_exists('DIR', false) ? rtrim((string) DIR::getRootDir(), "/\\") : (getcwd() ?: '.');
        $cliFile = str_replace('\\', '/', $root) . '/mystack';
        if (!is_file($cliFile)) {
            return false;
        }
        $php = self::resolvePhpCliBinary();
        if (stripos(PHP_OS_FAMILY, 'Windows') === 0 && function_exists('popen')) {
            $cmd = 'start /B "" "' . str_replace('"', '', $php) . '" "' . str_replace('/', '\\', $cliFile) . '" worker:tick > NUL 2>&1';
            $h = @popen($cmd, 'r');
            if (is_resource($h)) {
                @pclose($h);
                return true;
            }
            return false;
        }
        if (function_exists('exec')) {
            $cmd = escapeshellarg($php) . ' ' . escapeshellarg($cliFile) . ' worker:tick > /dev/null 2>&1 &';
            @exec($cmd);
            return true;
        }
        return false;
    }

    private static function acquireLock(string $name, int $ttlSec, string $owner): bool
    {
        $pdo = self::db();
        $now = time();
        $exp = $now + max(5, $ttlSec);
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $row = $pdo->prepare('SELECT value, updated_at FROM phwk_meta WHERE key = ?');
            $row->execute(['lock_' . $name]);
            $cur = $row->fetch();
            if ($cur) {
                $parts = explode('|', (string) $cur['value'], 2);
                $curExp = (int) ($parts[0] ?? 0);
                if ($curExp > $now) {
                    $pdo->exec('COMMIT');
                    return false;
                }
            }
            $up = $pdo->prepare('INSERT INTO phwk_meta(key, value, updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value, updated_at=excluded.updated_at');
            $up->execute(['lock_' . $name, $exp . '|' . $owner, $now]);
            $pdo->exec('COMMIT');
            return true;
        } catch (\Throwable) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            return false;
        }
    }

    private static function releaseLock(string $name, string $owner): void
    {
        try {
            $pdo = self::db();
            $pdo->prepare('DELETE FROM phwk_meta WHERE key = ? AND value LIKE ?')->execute(['lock_' . $name, '%|' . $owner]);
        } catch (\Throwable) {
        }
    }

    private static function upsertWorker(string $id, int $pid, string $host, string $queues, string $status, ?int $jobId, int $processed, int $failed, int $startedAt): void
    {
        try {
            $pdo = self::db();
            $mem = round(memory_get_usage(true) / 1048576, 2);
            $stmt = $pdo->prepare('INSERT INTO phwk_workers(id, pid, host, queues, status, current_job_id, processed, failed, memory_mb, started_at, heartbeat_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?)
                ON CONFLICT(id) DO UPDATE SET status=excluded.status, current_job_id=excluded.current_job_id, processed=excluded.processed, failed=excluded.failed, memory_mb=excluded.memory_mb, heartbeat_at=excluded.heartbeat_at');
            $stmt->execute([$id, $pid, $host, $queues, $status, $jobId, $processed, $failed, $mem, $startedAt, time()]);
        } catch (\Throwable) {
        }
    }

    private static function recordRun(string $kind, string $ref, string $status, string $source, float $durMs, string $output): void
    {
        try {
            $pdo = self::db();
            $stmt = $pdo->prepare('INSERT INTO phwk_runs(kind, ref, status, trigger_source, duration_ms, output, created_at) VALUES(?,?,?,?,?,?,?)');
            $stmt->execute([$kind, substr($ref, 0, 120), $status, substr($source, 0, 48), $durMs, substr($output, 0, 1500), time()]);
            $cap = max(50, (int) (self::$config['retention_runs'] ?? 500));
            $pdo->exec("DELETE FROM phwk_runs WHERE id NOT IN (SELECT id FROM phwk_runs ORDER BY id DESC LIMIT {$cap})");
        } catch (\Throwable) {
        }
    }

    private static function getMeta(string $key): string
    {
        try {
            $stmt = self::db()->prepare('SELECT value FROM phwk_meta WHERE key = ?');
            $stmt->execute([$key]);
            $v = $stmt->fetchColumn();
            return $v === false ? '' : (string) $v;
        } catch (\Throwable) {
            return '';
        }
    }

    private static function getMetaJson(string $key): ?array
    {
        $raw = self::getMeta($key);
        if ($raw === '') {
            return null;
        }
        $dec = json_decode($raw, true);
        return is_array($dec) ? $dec : null;
    }

    private static function setMeta(string $key, string $value): bool
    {
        $stmt = self::db()->prepare('INSERT INTO phwk_meta(key, value, updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value, updated_at=excluded.updated_at');
        return $stmt->execute([$key, $value, time()]);
    }

    private static function deleteMeta(string $key): void
    {
        self::db()->prepare('DELETE FROM phwk_meta WHERE key = ?')->execute([$key]);
    }
}

/**
 * DevTools `Worker` Studio UI & Handlers (`PHWK_Studio`) for PHMO Integration.
 */
final class PHWK_Studio
{
    public static function handle(array $input): array
    {
        $hasDevtoolsSession = !empty($_SESSION['phmo_devtools_unlocked']);
        if (!$hasDevtoolsSession && is_array($_SESSION ?? null)) {
            foreach ($_SESSION as $sKey => $sVal) {
                if (is_string($sKey) && str_starts_with($sKey, 'phmo_devtools_auth_') && !empty($sVal)) {
                    $hasDevtoolsSession = true;
                    break;
                }
            }
        }
        if (class_exists('PHDE', false) && !PHDE::isDebug() && !$hasDevtoolsSession) {
            return ['ok' => false, 'error' => 'Worker Studio requires debug mode or unlocked DevTools.'];
        }
        $action = (string) ($input['action'] ?? 'phwk_overview');
        try {
            switch ($action) {
                case 'phwk_overview':
                    return self::overviewPayload();

                case 'phwk_save_settings':
                    $saved = [
                        'on_request' => filter_var($input['on_request'] ?? true, FILTER_VALIDATE_BOOLEAN),
                        'request_mode' => in_array((string) ($input['request_mode'] ?? 'auto'), ['auto', 'flush', 'spawn', 'inline'], true) ? (string) $input['request_mode'] : 'auto',
                        'request_max_jobs' => max(1, min(20, (int) ($input['request_max_jobs'] ?? 2))),
                        'request_budget_ms' => max(200, min(15000, (int) ($input['request_budget_ms'] ?? 1500))),
                        'request_cooldown_sec' => max(1, min(3600, (int) ($input['request_cooldown_sec'] ?? 15))),
                        'web_cron_enabled' => filter_var($input['web_cron_enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
                        'web_cron_route' => '/' . ltrim(trim((string) ($input['web_cron_route'] ?? '')) ?: ltrim(PHWK::defaultWebCronRoute(), '/'), '/'),
                    ];
                    $stmt = PHWK::db()->prepare('INSERT INTO phwk_meta(key, value, updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value, updated_at=excluded.updated_at');
                    $stmt->execute(['phwk_settings', json_encode($saved, JSON_UNESCAPED_SLASHES), time()]);
                    PHWK::configure($saved);
                    return array_merge(['ok' => true, 'message' => 'PHWK settings saved.'], self::overviewPayload());

                case 'phwk_regen_secret':
                    $custom = trim((string) ($input['secret'] ?? ''));
                    $secret = $custom !== '' ? PHWK::secret($custom, false) : PHWK::secret(null, true);
                    return array_merge(['ok' => true, 'secret' => $secret, 'web_cron_url' => PHWK::webCronUrl()], self::overviewPayload());

                case 'phwk_tick':
                    $mode = (string) ($input['mode'] ?? 'all');
                    $limit = max(1, min(25, (int) ($input['limit'] ?? 5)));
                    $force = !empty($input['force']);
                    $res = PHWK::tick(['mode' => $mode, 'limit' => $limit, 'force_cron' => $force, 'source' => 'studio']);
                    return array_merge($res, ['overview' => self::overviewPayload()]);

                case 'phwk_push_test':
                    $kind = (string) ($input['kind'] ?? 'phwk.ai');
                    $payloadRaw = trim((string) ($input['payload'] ?? ''));
                    $payload = $payloadRaw !== '' ? (json_decode($payloadRaw, true) ?? []) : [];
                    if ($kind === 'phwk.ai' && !isset($payload['prompt'])) {
                        $payload['prompt'] = trim((string) ($input['prompt'] ?? 'Hello from PHWK background worker!'));
                    }
                    $queue = trim((string) ($input['queue'] ?? 'default')) ?: 'default';
                    $delay = max(0, (int) ($input['delay'] ?? 0));
                    $id = PHWK::push($kind, is_array($payload) ? $payload : [], ['queue' => $queue, 'delay' => $delay]);
                    return ['ok' => true, 'job_id' => $id, 'overview' => self::overviewPayload()];

                case 'phwk_retry':
                    $id = (string) ($input['id'] ?? 'all');
                    $n = PHWK::retry($id === 'all' ? 'all' : (int) $id);
                    return ['ok' => true, 'retried' => $n, 'overview' => self::overviewPayload()];

                case 'phwk_forget':
                    $ok = PHWK::forget((int) ($input['id'] ?? 0));
                    return ['ok' => $ok, 'overview' => self::overviewPayload()];

                case 'phwk_flush':
                    $scope = (string) ($input['scope'] ?? 'finished');
                    $n = PHWK::flush($scope);
                    return ['ok' => true, 'deleted' => $n, 'overview' => self::overviewPayload()];

                case 'phwk_schedule_save':
                    $res = PHWK::saveSchedule(
                        (string) ($input['name'] ?? ''),
                        (string) ($input['expression'] ?? '* * * * *'),
                        (string) ($input['target'] ?? ''),
                        [
                            'kind' => (string) ($input['kind'] ?? 'cli'),
                            'timezone' => (string) ($input['timezone'] ?? ''),
                            'overlap_sec' => (int) ($input['overlap_sec'] ?? 120),
                            'enabled' => !array_key_exists('enabled', $input) || filter_var($input['enabled'], FILTER_VALIDATE_BOOLEAN),
                        ]
                    );
                    return array_merge($res, ['overview' => self::overviewPayload()]);

                case 'phwk_schedule_remove':
                    $ok = PHWK::removeSchedule((string) ($input['name'] ?? ''));
                    return ['ok' => $ok, 'overview' => self::overviewPayload()];

                case 'phwk_cronorg_save_key':
                    $key = trim((string) ($input['api_key'] ?? ''));
                    PHWK::saveCronJobOrgKey($key);
                    return ['ok' => true, 'has_key' => PHWK::hasCronJobOrgKey(), 'overview' => self::overviewPayload()];

                case 'phwk_cronorg_list':
                    $k = trim((string) ($input['api_key'] ?? '')) ?: null;
                    return PHWK::cronJobOrg($k)->listJobs();

                case 'phwk_cronorg_sync':
                    $k = trim((string) ($input['api_key'] ?? '')) ?: null;
                    $url = trim((string) ($input['url'] ?? '')) ?: PHWK::webCronUrl();
                    $expr = trim((string) ($input['cron'] ?? '* * * * *')) ?: '* * * * *';
                    $title = trim((string) ($input['title'] ?? 'MyStack PHWK Web Cron'));
                    return PHWK::cronJobOrg($k)->syncWebCron($url, $expr, ['title' => $title]);

                case 'phwk_cronorg_toggle':
                    $k = trim((string) ($input['api_key'] ?? '')) ?: null;
                    return PHWK::cronJobOrg($k)->enableJob((int) ($input['job_id'] ?? 0), filter_var($input['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN));

                case 'phwk_cronorg_delete':
                    $k = trim((string) ($input['api_key'] ?? '')) ?: null;
                    return PHWK::cronJobOrg($k)->deleteJob((int) ($input['job_id'] ?? 0));

                case 'phwk_cronorg_history':
                    $k = trim((string) ($input['api_key'] ?? '')) ?: null;
                    return PHWK::cronJobOrg($k)->history((int) ($input['job_id'] ?? 0));

                case 'phwk_job_detail':
                    return PHWK::status((int) ($input['id'] ?? 0));

                case 'phwk_work_once':
                    $limit = max(1, min(20, (int) ($input['limit'] ?? 5)));
                    $res = PHWK::work(['limit' => $limit, 'with_schedules' => true]);
                    return array_merge($res, ['overview' => self::overviewPayload()]);

                case 'phwk_schedule_toggle':
                    $name = trim((string) ($input['name'] ?? ''));
                    $en = !empty($input['enabled']) ? 1 : 0;
                    $stmt = PHWK::db()->prepare('UPDATE schedules SET enabled = ? WHERE name = ?');
                    $stmt->execute([$en, $name]);
                    return ['ok' => $stmt->rowCount() > 0, 'overview' => self::overviewPayload()];

                case 'phwk_schedule_run_one':
                    $name = trim((string) ($input['name'] ?? ''));
                    $ran = PHWK::runSchedules(true, 120, 'studio:manual:' . $name, $name);
                    return ['ok' => true, 'ran' => $ran, 'overview' => self::overviewPayload()];

                case 'phwk_test_cron_expr':
                    $expr = trim((string) ($input['expression'] ?? '* * * * *'));
                    $tz = trim((string) ($input['timezone'] ?? '')) ?: (date_default_timezone_get() ?: 'UTC');
                    $valid = PHWK_CronExpr::isValid($expr);
                    $dueNow = $valid ? PHWK_CronExpr::isDue($expr, 0, time(), $tz) : false;
                    $cj = $valid ? PHWK_CronExpr::toCronJobOrgSchedule($expr, $tz) : null;
                    $nextMatches = [];
                    if ($valid) {
                        $cursor = (int) (floor(time() / 60) * 60);
                        for ($i = 0; $i < 1440 && count($nextMatches) < 5; $i++) {
                            $ts = $cursor + ($i * 60);
                            if (PHWK_CronExpr::isDue($expr, $ts - 60, $ts, $tz)) {
                                $dt = (new \DateTimeImmutable('@' . $ts))->setTimezone(new \DateTimeZone($tz));
                                $nextMatches[] = $dt->format('Y-m-d H:i P');
                            }
                        }
                    }
                    return ['ok' => true, 'expression' => $expr, 'timezone' => $tz, 'valid' => $valid, 'due_now' => $dueNow, 'next_runs' => $nextMatches, 'cron_job_org' => $cj];

                case 'phwk_self_test':
                    return self::runSelfTest((string) ($input['scope'] ?? 'all'));

                default:
                    return ['ok' => false, 'error' => 'Unknown PHWK studio action: ' . $action];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private static function overviewPayload(): array
    {
        $cfg = PHWK::config();
        $secret = PHWK::secret(null, false);
        $key = PHWK::getCronJobOrgKey();
        $masked = $key !== '' ? (substr($key, 0, 4) . str_repeat('*', max(4, strlen($key) - 8)) . substr($key, -4)) : '';
        return [
            'ok' => true,
            'config' => $cfg,
            'web_cron_url' => PHWK::webCronUrl(),
            'web_cron_secret_masked' => substr($secret, 0, 8) . '...' . substr($secret, -4),
            'counts' => PHWK::counts(),
            'jobs' => PHWK::listJobs('', 40),
            'schedules' => PHWK::listSchedules(),
            'workers' => PHWK::listWorkers(false),
            'runs' => PHWK::listRuns(30),
            'cronjob_org_configured' => $key !== '',
            'cronjob_org_masked' => $masked,
            'system_commands' => [
                'crontab' => PHWK::systemCronCommand('crontab'),
                'worker' => PHWK::systemCronCommand('worker'),
                'systemd' => PHWK::systemCronCommand('systemd'),
                'windows' => PHWK::systemCronCommand('windows'),
            ],
        ];
    }

    private static function runSelfTest(string $scope = 'all'): array
    {
        $scope = strtolower(trim($scope));
        $checks = [];
        $tStart = microtime(true);
        $savedCfg = PHWK::config();
        $tmpDb = sys_get_temp_dir() . '/phwk_ui_selftest_' . bin2hex(random_bytes(4)) . '.sqlite';

        $addCheck = static function (string $key, string $title, bool $ok, string $detail, float $t0) use (&$checks): void {
            $checks[] = [
                'key' => $key,
                'name' => $title,
                'ok' => $ok,
                'detail' => $detail,
                'ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
        };

        try {
            PHWK::configure(['db_path' => $tmpDb, 'secret' => 'ui_self_test_secret_123456']);

            if ($scope === 'all' || $scope === 'request') {
                $t0 = microtime(true);
                PHWK::register('ui_test.req', static fn(array $p): array => ['handled' => true, 'tag' => $p['tag'] ?? '']);
                $jid = PHWK::push('ui_test.req', ['tag' => 'auto_req']);
                $tickRes = PHWK::tick(['mode' => 'all', 'limit' => 2, 'source' => 'request']);
                $res = PHWK::result($jid);
                $ok = !empty($savedCfg['on_request']) && ($tickRes['processed'] ?? 0) === 1 && ($res['decoded']['tag'] ?? '') === 'auto_req';
                $addCheck('request', 'Execute-by-Request Pipeline', $ok, 'on_request=' . (!empty($savedCfg['on_request']) ? 'ON' : 'OFF') . ', mode=' . ($savedCfg['request_mode'] ?? 'auto') . ', processed=' . ($tickRes['processed'] ?? 0), $t0);
            }

            if ($scope === 'all' || $scope === 'worker') {
                $t0 = microtime(true);
                $seq = [];
                PHWK::register('ui_test.seq', static function (array $p) use (&$seq): array {
                    $seq[] = $p['q'] ?? '';
                    return ['q' => $p['q'] ?? ''];
                });
                PHWK::push('ui_test.seq', ['q' => 'low'], ['queue' => 'low']);
                PHWK::push('ui_test.seq', ['q' => 'high'], ['queue' => 'high']);
                $w = PHWK::work(['limit' => 5]);
                $ok = ($w['processed'] ?? 0) === 2 && $seq === ['high', 'low'];
                $addCheck('worker', 'Dedicated Priority Worker', $ok, 'order=' . implode(' -> ', $seq) . ', mem=' . ($w['memory_mb'] ?? 0) . ' MB', $t0);
            }

            if ($scope === 'all' || $scope === 'cron') {
                $t0 = microtime(true);
                $dueOk = PHWK_CronExpr::isDue('*/5 * * * *', 0, strtotime('2026-12-10 10:05:00 UTC'), 'UTC')
                    && !PHWK_CronExpr::isDue('*/5 * * * *', 0, strtotime('2026-12-10 10:02:00 UTC'), 'UTC');
                $map = PHWK_CronExpr::toCronJobOrgSchedule('0 */6 * * 1-5', 'Asia/Dhaka');
                $ok = $dueOk && ($map['hours'] ?? []) === [0, 6, 12, 18] && ($map['wdays'] ?? []) === [1, 2, 3, 4, 5];
                $addCheck('cron', '5-Field Cron Parser & TZ Mapper', $ok, '5-field step/weekday + cron-job.org matrix verified', $t0);
            }

            if ($scope === 'all' || $scope === 'webcron') {
                $t0 = microtime(true);
                $bad = PHWK::handleWebCron(['provided' => 'wrong_key']);
                $good = PHWK::handleWebCron(['provided' => 'ui_self_test_secret_123456', 'limit' => 1]);
                $ok = ($bad['http_status'] ?? 0) === 403 && ($good['http_status'] ?? 0) === 200;
                $addCheck('webcron', 'Web Cron Security & Dispatch', $ok, 'wrong_key->HTTP 403, valid_key->HTTP 200', $t0);
            }

            if ($scope === 'all' || $scope === 'ai') {
                $t0 = microtime(true);
                $aiId = PHWK::ai('ping', ['namespace' => 'default']);
                PHWK::work(['queue' => 'ai', 'limit' => 1]);
                $aiRes = PHWK::result($aiId);
                $ok = ($aiRes['status'] ?? '') === 'ok' && isset($aiRes['decoded']['reply']);
                $addCheck('ai', 'Async Offline AI Queue (PHWK::ai)', $ok, 'reply="' . substr((string) ($aiRes['decoded']['reply'] ?? ''), 0, 60) . '"', $t0);
            }

            if ($scope === 'cronjob_org') {
                $t0 = microtime(true);
                $hasKey = PHWK::hasCronJobOrgKey();
                if ($hasKey) {
                    $cj = PHWK::cronJobOrg()->listJobs();
                    $addCheck('cronjob_org', 'cron-job.org Live API', !empty($cj['ok']), !empty($cj['ok']) ? ('Connected, jobs=' . count($cj['data']['jobs'] ?? [])) : (string) ($cj['error'] ?? 'HTTP error'), $t0);
                } else {
                    $addCheck('cronjob_org', 'cron-job.org API', true, 'Skipped live HTTP (save API key first to test remote account)', $t0);
                }
            }
        } finally {
            PHWK::disconnect();
            PHWK::configure([
                'db_path' => (string) ($savedCfg['db_path'] ?? ''),
                'on_request' => !empty($savedCfg['on_request']),
                'secret' => (string) ($savedCfg['secret'] ?? ''),
            ]);
            @unlink($tmpDb);
            @unlink($tmpDb . '-wal');
            @unlink($tmpDb . '-shm');
        }

        $passedCount = count(array_filter($checks, static fn(array $c): bool => !empty($c['ok'])));
        return [
            'ok' => $passedCount === count($checks),
            'passed' => $passedCount,
            'total' => count($checks),
            'duration_ms' => round((microtime(true) - $tStart) * 1000, 2),
            'checks' => $checks,
        ];
    }

    public static function markup(string $dataUrl = ''): string
    {
        $ep = htmlspecialchars($dataUrl, ENT_QUOTES, 'UTF-8');
        $defRoute = htmlspecialchars(PHWK::defaultWebCronRoute(), ENT_QUOTES, 'UTF-8');
        return <<<HTML
<div id="phwk-studio" data-endpoint="{$ep}">
  <div class="phwk-head">
    <div>
      <h3>PHWK // Background Worker, System Cron, Web Cron &amp; cron-job.org</h3>
      <span class="phwk-muted">Unified SQLite WAL Queue (<code>.mystack/console.sqlite</code>) · Execute-by-Request · Dedicated Worker · Cron Engine</span>
    </div>
    <div class="phwk-head-actions">
      <button type="button" class="phwk-btn phwk-btn-primary" onclick="PHWKStudio.runSelfTest('all')">&#129514; Run Test Suite</button>
      <button type="button" class="phwk-btn phwk-btn-accent" onclick="PHWKStudio.runTick('all', false)">&#9654; Run Tick Now</button>
      <button type="button" class="phwk-btn" onclick="PHWKStudio.runWorkOnce()">&#9881; Dedicated Worker (1 Pass)</button>
      <button type="button" class="phwk-btn" onclick="PHWKStudio.runTick('cron', true)">&#9889; Force Due Crons</button>
      <button type="button" class="phwk-btn" onclick="PHWKStudio.refresh()">&#8635; Refresh</button>
    </div>
  </div>

  <div id="phwk-banner" class="phwk-banner">Loading Worker, Cron &amp; Queue telemetry...</div>
  <div id="phwk-kpis" class="phwk-kpis"></div>

  <div class="phwk-grid-2">
    <!-- Panel 1: Execute by Request + Web Cron URL -->
    <div class="phwk-card">
      <div class="phwk-card-hd">
        <h4>1. Execute by Request &amp; Execute by URL (Web Cron)</h4>
        <span id="phwk-req-badge" class="phwk-pill ok">Request Auto: ON</span>
      </div>
      <div class="phwk-stack">
        <div class="phwk-toggles">
          <label class="phwk-chk"><input type="checkbox" id="phwk-cfg-onreq" checked><span>Execute by Request ON (runs automatically after <code>index.php</code> responses)</span></label>
          <label class="phwk-chk"><input type="checkbox" id="phwk-cfg-webcron" checked><span>Enable Secret Web Cron URL Route (<code>{$defRoute}</code>)</span></label>
        </div>
        <div class="phwk-row-3">
          <label class="phwk-lbl">Request Mode
            <select id="phwk-cfg-rmode">
              <option value="auto">auto (FastCGI / Detached Spawn)</option>
              <option value="flush">flush (In-Process Post-Flush)</option>
              <option value="spawn">spawn (Detached CLI Child)</option>
              <option value="inline">inline (Strict Inline Tick)</option>
            </select>
          </label>
          <label class="phwk-lbl">Max Jobs / Request<input type="number" id="phwk-cfg-maxjobs" value="2" min="1" max="20"></label>
          <label class="phwk-lbl">Cron Cooldown (sec)<input type="number" id="phwk-cfg-cooldown" value="15" min="1" max="3600"></label>
        </div>
        <div class="phwk-row-2">
          <label class="phwk-lbl">Web Cron Route<input type="text" id="phwk-cfg-route" value="{$defRoute}"></label>
          <label class="phwk-lbl">Budget (ms)<input type="number" id="phwk-cfg-budget" value="1500" min="200" max="15000"></label>
        </div>
        <div class="phwk-row-actions">
          <button type="button" class="phwk-btn phwk-btn-primary" onclick="PHWKStudio.saveSettings()">&#10004; Save Execution Mode</button>
          <button type="button" class="phwk-btn" onclick="PHWKStudio.regenSecret()">&#128273; Rotate Secret Key</button>
        </div>
        <label class="phwk-lbl">Secret Web Cron URL (call from cPanel, Uptime monitor or cron-job.org)
          <div class="phwk-inline">
            <input type="text" id="phwk-webcron-url" readonly onclick="this.select()">
            <button type="button" class="phwk-btn" onclick="PHWKStudio.copyEl('phwk-webcron-url')">Copy URL</button>
            <button type="button" class="phwk-btn phwk-btn-accent" onclick="PHWKStudio.testWebCron()">Test URL</button>
          </div>
        </label>
      </div>
    </div>

    <!-- Panel 2: cron-job.org API & System Cron -->
    <div class="phwk-card">
      <div class="phwk-card-hd">
        <h4>2. cron-job.org REST API &amp; System Cron</h4>
        <span id="phwk-cj-badge" class="phwk-pill warn">Key Needed</span>
      </div>
      <div class="phwk-stack">
        <div class="phwk-inline">
          <input type="password" id="phwk-cj-key" placeholder="Paste cron-job.org API key (saved encrypted)">
          <button type="button" class="phwk-btn phwk-btn-primary" onclick="PHWKStudio.saveCjKey()">Save Key</button>
          <button type="button" class="phwk-btn" onclick="PHWKStudio.cjList()">Load Remote Jobs</button>
        </div>
        <div class="phwk-row-2">
          <label class="phwk-lbl">Remote Job Title<input type="text" id="phwk-cj-title" value="MyStack PHWK Web Cron"></label>
          <label class="phwk-lbl">Cron Expression<input type="text" id="phwk-cj-cron" value="* * * * *"></label>
        </div>
        <div class="phwk-row-actions">
          <span class="phwk-muted" id="phwk-cj-hint">One-click sync creates or updates your Web Cron on api.cron-job.org.</span>
          <button type="button" class="phwk-btn phwk-btn-primary" onclick="PHWKStudio.cjSync()">&#9729; Sync Web Cron to cron-job.org</button>
        </div>
        <div id="phwk-cj-jobs" class="phwk-subbox phwk-muted">Remote cron-job.org jobs will appear here.</div>
        <details class="phwk-details">
          <summary>System Cron &amp; Dedicated Worker Commands (Linux / Windows / systemd)</summary>
          <pre id="phwk-sys-cmds" class="phwk-pre"></pre>
        </details>
      </div>
    </div>
  </div>

  <div class="phwk-grid-2">
    <!-- Panel 3: Cron Schedules + Expression Tester -->
    <div class="phwk-card">
      <div class="phwk-card-hd">
        <h4>3. Cron Schedules (5-Field / @every:N / @hourly / @daily)</h4>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.testCronExpr()">Test Expression</button>
      </div>
      <div class="phwk-row-2" style="margin-bottom:8px">
        <input type="text" id="phwk-sc-name" placeholder="Schedule name (e.g. cleanup)">
        <input type="text" id="phwk-sc-expr" value="*/5 * * * *" placeholder="* * * * * or @every:60">
      </div>
      <div class="phwk-row-2" style="margin-bottom:8px">
        <select id="phwk-sc-kind">
          <option value="cli">CLI Command (mystack ...)</option>
          <option value="php">PHP Handler / Job Class</option>
          <option value="url">HTTP / HTTPS URL</option>
          <option value="ai">PHAI Local Prompt</option>
        </select>
        <input type="text" id="phwk-sc-target" placeholder="e.g. cache:prune or MyJob::run">
      </div>
      <div class="phwk-row-actions" style="margin-bottom:8px">
        <span class="phwk-muted">Overlap guard &amp; timezone enforced automatically.</span>
        <button type="button" class="phwk-btn phwk-btn-primary" onclick="PHWKStudio.saveSchedule()">+ Save Cron Schedule</button>
      </div>
      <div id="phwk-cron-preview" style="display:none;margin-bottom:8px" class="phwk-subbox"></div>
      <div id="phwk-schedules-tbl" class="phwk-tbl-wrap"></div>
    </div>

    <!-- Panel 4: Dispatch Test Job & Dedicated Workers -->
    <div class="phwk-card">
      <div class="phwk-card-hd">
        <h4>4. Push Queue Job &amp; Dedicated Workers</h4>
        <div class="phwk-inline">
          <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.retry('all')">Retry Failed</button>
          <button type="button" class="phwk-btn phwk-btn-sm phwk-btn-danger" onclick="PHWKStudio.flush('finished')">Clear Finished</button>
        </div>
      </div>
      <div class="phwk-row-3" style="margin-bottom:8px">
        <input type="text" id="phwk-j-target" value="phwk.ai" placeholder="phwk.ai, phwk.webhook, or Job">
        <input type="text" id="phwk-j-queue" value="default" placeholder="high | default | ai">
        <input type="number" id="phwk-j-delay" value="0" min="0" placeholder="Delay (s)">
      </div>
      <div class="phwk-inline" style="margin-bottom:8px">
        <input type="text" id="phwk-j-prompt" value="Summarize worker status concisely" placeholder="AI prompt or JSON payload {...}">
        <button type="button" class="phwk-btn phwk-btn-primary" onclick="PHWKStudio.pushTest()">+ Push Job</button>
      </div>
      <div class="phwk-inline" style="margin-bottom:10px">
        <span class="phwk-muted">Quick Presets:</span>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.fillJobPreset('ai')">AI Prompt</button>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.fillJobPreset('cmd')">CLI Doctor</button>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.fillJobPreset('hook')">Webhook</button>
      </div>
      <div id="phwk-workers-tbl" class="phwk-tbl-wrap" style="margin-bottom:10px"></div>
      <div id="phwk-jobs-tbl" class="phwk-tbl-wrap"></div>
    </div>
  </div>

  <div class="phwk-grid-2">
    <!-- Panel 5: Built-In Diagnostics & Test Run Workbench -->
    <div class="phwk-card">
      <div class="phwk-card-hd">
        <h4>5. Self-Test &amp; Verification Workbench</h4>
        <button type="button" class="phwk-btn phwk-btn-primary phwk-btn-sm" onclick="PHWKStudio.runSelfTest('all')">&#9654; Run All Tests</button>
      </div>
      <div class="phwk-inline" style="margin-bottom:8px">
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.runSelfTest('request')">Test Req Auto</button>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.runSelfTest('worker')">Test Priority Worker</button>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.runSelfTest('cron')">Test 5-Field Cron</button>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.runSelfTest('webcron')">Test Web Cron (403/200)</button>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.runSelfTest('ai')">Test Async AI</button>
        <button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.runSelfTest('cronjob_org')">Test cron-job.org</button>
      </div>
      <div id="phwk-selftest-out" class="phwk-subbox phwk-muted">Click <b>Run Test Suite</b> or any single test above to verify Worker, Cron, Execute-by-Request &amp; Web Cron live in isolated temp storage.</div>
    </div>

    <!-- Panel 6: Execution History & Job Inspector -->
    <div class="phwk-card">
      <div class="phwk-card-hd">
        <h4>6. Worker &amp; Cron Execution History (<code>phwk_runs</code>)</h4>
        <button type="button" class="phwk-btn phwk-btn-sm phwk-btn-danger" onclick="PHWKStudio.flush('runs')">Clear Logs</button>
      </div>
      <div id="phwk-job-inspector" style="display:none;margin-bottom:8px"></div>
      <div id="phwk-runs-tbl" class="phwk-tbl-wrap"></div>
    </div>
  </div>
</div>
HTML;
    }

    public static function css(): string
    {
        return <<<'CSS'
body.dt-worker-active #phmo-dt-main,#phmo-dt-main:has(#pane-worker.active){padding:calc(var(--dt-hdr-h,54px) + 4px) 0 0 0!important;margin:0!important;width:100%!important;max-width:none!important}
#phwk-studio{padding:12px 16px 28px;color:var(--text);font-size:12.5px}
#phwk-studio *{box-sizing:border-box}
#phwk-studio code{white-space:nowrap!important;padding:1px 5px;border-radius:4px;background:var(--panel2);border:1px solid var(--border);color:var(--accent);font-family:ui-monospace,monospace;font-size:11px}
#phwk-studio button{margin:0!important;display:inline-flex!important;flex-direction:row!important;align-items:center!important;justify-content:center!important;gap:6px!important;width:auto!important;min-width:0!important;height:32px!important;min-height:32px!important;padding:0 12px!important;font-family:inherit!important;font-size:12px!important;font-weight:600!important;line-height:1!important;vertical-align:middle!important;transform:none!important;white-space:nowrap!important;text-align:center!important;box-shadow:none!important}
#phwk-studio button.phwk-btn{background:var(--panel2)!important;color:var(--text)!important;border:1px solid var(--border)!important;border-radius:7px!important;cursor:pointer}
#phwk-studio button.phwk-btn:hover{border-color:var(--accent)!important;color:var(--accent)!important}
#phwk-studio button.phwk-btn-primary{background:#0284c7!important;border-color:#0284c7!important;color:#ffffff!important}
#phwk-studio button.phwk-btn-primary:hover{filter:brightness(1.08)!important;color:#ffffff!important}
#phwk-studio button.phwk-btn-accent{background:rgba(14,165,233,.14)!important;border-color:var(--accent)!important;color:var(--accent)!important}
#phwk-studio button.phwk-btn-danger{background:rgba(244,63,94,.12)!important;border-color:#f43f5e88!important;color:#e11d48!important}
[data-theme="dark"] #phwk-studio button.phwk-btn-danger{color:#fb7185!important}
[data-theme="light"] #phwk-studio button.phwk-btn{background:#ffffff!important;color:#0f172a!important;border-color:#cbd5e1!important}
[data-theme="light"] #phwk-studio button.phwk-btn-primary{background:#0284c7!important;border-color:#0284c7!important;color:#ffffff!important}
[data-theme="light"] #phwk-studio button.phwk-btn-accent{background:#e0f2fe!important;border-color:#0284c7!important;color:#0369a1!important}
[data-theme="light"] #phwk-studio button.phwk-btn-danger{background:#fff1f2!important;border-color:#fda4af!important;color:#be123c!important}
#phwk-studio button.phwk-btn-sm{height:26px!important;min-height:26px!important;padding:0 9px!important;font-size:11px!important}
.phwk-head{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px}
.phwk-head h3{margin:0 0 3px 0;color:var(--accent);font-size:15px}
.phwk-head-actions,.phwk-inline,.phwk-row-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.phwk-row-actions{justify-content:space-between}
.phwk-muted{font-size:11.5px;color:var(--muted)}
.phwk-banner{padding:7px 11px;border:1px solid var(--border);border-radius:8px;background:var(--panel2);font-family:ui-monospace,monospace;font-size:11.5px;margin-bottom:10px;color:var(--text)}
.phwk-banner.err{color:#fb7185;border-color:#f43f5e66}
.phwk-kpis{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:8px;margin-bottom:12px}
.phwk-kpi{background:var(--panel);border:1px solid var(--border);border-radius:9px;padding:9px 11px}
.phwk-kpi small{display:block;font-size:10.5px;color:var(--muted);text-transform:uppercase}
.phwk-kpi strong{font-size:17px;color:var(--accent);font-family:ui-monospace,monospace}
.phwk-grid-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;margin-bottom:12px;align-items:start}
.phwk-card{background:var(--panel);border:1px solid var(--border);border-radius:10px;padding:12px;min-width:0}
.phwk-card-hd{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px}
.phwk-card-hd h4{margin:0;color:var(--accent);font-size:13px}
.phwk-stack{display:flex;flex-direction:column;gap:8px}
.phwk-toggles{display:flex;flex-direction:column;gap:6px;padding:8px 10px;border-radius:8px;background:var(--panel2);border:1px solid var(--border)}
.phwk-row-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
.phwk-row-3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
.phwk-lbl{display:flex;flex-direction:column;gap:4px;font-size:11.5px;color:var(--muted)}
.phwk-chk{display:flex!important;flex-direction:row!important;align-items:center!important;gap:8px!important;font-size:12px;color:var(--text)!important;line-height:1.4;cursor:pointer;margin:0!important}
#phwk-studio input[type="checkbox"]{width:15px!important;height:15px!important;min-width:15px!important;flex:0 0 15px!important;margin:0!important;padding:0!important;accent-color:#0284c7;cursor:pointer}
#phwk-studio input:not([type="checkbox"]),#phwk-studio select{width:100%!important;height:32px!important;min-height:32px!important;margin:0!important;padding:0 9px!important;border:1px solid var(--border)!important;border-radius:7px!important;background:var(--bg)!important;color:var(--text)!important;font-size:12px!important}
#phwk-studio .phwk-inline input:not([type="checkbox"]){flex:1 1 180px!important;min-width:0!important;width:auto!important}
.phwk-pill{padding:2px 8px;border-radius:999px;font-size:10.5px;font-weight:700;border:1px solid var(--border);white-space:nowrap}
.phwk-pill.ok{color:#10b981;border-color:#10b98166;background:rgba(16,185,129,.12)}
.phwk-pill.warn{color:#f59e0b;border-color:#f59e0b66;background:rgba(245,158,11,.12)}
.phwk-subbox{background:var(--bg);border:1px solid var(--border);border-radius:8px;padding:8px 10px;max-height:220px;overflow:auto}
.phwk-pre{margin:6px 0 0;padding:8px;background:var(--bg);border:1px solid var(--border);border-radius:7px;font-size:11px;white-space:pre-wrap;overflow:auto;color:var(--text)}
.phwk-tbl-wrap{max-height:240px;overflow:auto;border:1px solid var(--border);border-radius:8px}
.phwk-tbl{width:100%;border-collapse:collapse;font-size:11.5px}
.phwk-tbl th,.phwk-tbl td{padding:6px 8px;border-bottom:1px solid var(--border);text-align:left;vertical-align:middle;overflow-wrap:anywhere}
.phwk-tbl th{background:var(--panel2);color:var(--accent);position:sticky;top:0;z-index:1}
.phwk-test-row{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:5px 0;border-bottom:1px solid var(--border);font-size:11.5px}
.phwk-test-row:last-child{border-bottom:none}
@media (max-width:1024px){.phwk-kpis{grid-template-columns:repeat(3,minmax(0,1fr))}.phwk-grid-2,.phwk-row-3,.phwk-row-2{grid-template-columns:1fr}}
CSS;
    }

    public static function script(string $dataUrl = ''): string
    {
        $epJson = json_encode($dataUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $defRouteJson = json_encode(PHWK::defaultWebCronRoute(), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $js = <<<'JS'
(function(){
  var EP = __PHWK_EP__;
  var DEF_ROUTE = __PHWK_DEF_ROUTE__;
  var booted = false;

  function esc(v){ return String(v == null ? '' : v).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
  function banner(msg, err){
    var el = document.getElementById('phwk-banner');
    if (!el) return;
    el.textContent = msg;
    el.classList.toggle('err', Boolean(err));
  }
  function post(action, params){
    var b = new URLSearchParams();
    b.set('action', action);
    Object.keys(params || {}).forEach(function(k){
      if (params[k] !== undefined && params[k] !== null) b.set(k, String(params[k]));
    });
    var hdrs = { 'Content-Type': 'application/x-www-form-urlencoded' };
    var m = document.querySelector('meta[name="csrf-token"]');
    if (m && m.content) hdrs['X-CSRF-Token'] = m.content;
    return fetch(EP || window.location.pathname, { method: 'POST', headers: hdrs, body: b.toString() })
      .then(function(r){ return r.text(); })
      .then(function(t){ try { return JSON.parse(t); } catch(e){ return { ok:false, error:'Invalid response: ' + t.slice(0,160) }; } })
      .catch(function(e){ return { ok:false, error:String(e) }; });
  }
  function val(id){ var el = document.getElementById(id); return el ? el.value : ''; }
  function renderOverview(d){
    if (!d || !d.ok) { banner((d && d.error) || 'Failed to load PHWK status.', true); return; }
    var c = d.counts || {}, cfg = d.config || {};
    var kpis = [
      ['Pending Jobs', c.pending || 0],
      ['Running', c.running || 0],
      ['Completed', c.completed || 0],
      ['Failed', c.failed || 0],
      ['Cron Schedules', (d.schedules || []).length],
      ['Workers Logged', (d.workers || []).length]
    ];
    var kEl = document.getElementById('phwk-kpis');
    if (kEl) kEl.innerHTML = kpis.map(function(p){ return '<div class="phwk-kpi"><small>' + esc(p[0]) + '</small><strong>' + esc(p[1]) + '</strong></div>'; }).join('');

    var setVal = function(id, v){ var e = document.getElementById(id); if (e) e.value = v; };
    var setChk = function(id, v){ var e = document.getElementById(id); if (e) e.checked = Boolean(v); };
    setChk('phwk-cfg-onreq', cfg.on_request);
    setChk('phwk-cfg-webcron', cfg.web_cron_enabled);
    setVal('phwk-cfg-rmode', cfg.request_mode || 'auto');
    setVal('phwk-cfg-maxjobs', cfg.request_max_jobs || 2);
    setVal('phwk-cfg-cooldown', cfg.request_cooldown_sec || 15);
    setVal('phwk-cfg-route', cfg.web_cron_route || DEF_ROUTE);
    setVal('phwk-cfg-budget', cfg.request_budget_ms || 1500);
    setVal('phwk-webcron-url', d.web_cron_url || '');

    var rb = document.getElementById('phwk-req-badge');
    if (rb) { rb.textContent = cfg.on_request ? 'Request Auto: ON' : 'Request Auto: OFF'; rb.className = 'phwk-pill ' + (cfg.on_request ? 'ok' : 'warn'); }
    var cb = document.getElementById('phwk-cj-badge');
    if (cb) { cb.textContent = d.cronjob_org_configured ? ('Key Saved (' + esc(d.cronjob_org_masked) + ')') : 'Key Needed'; cb.className = 'phwk-pill ' + (d.cronjob_org_configured ? 'ok' : 'warn'); }

    var sc = d.system_commands || {};
    var sysEl = document.getElementById('phwk-sys-cmds');
    if (sysEl) sysEl.textContent = '# Linux Crontab (every minute):\n' + (sc.crontab || '') + '\n\n# Dedicated CLI Daemon Worker:\n' + (sc.worker || '') + '\n\n# Windows Task Scheduler:\n' + (sc.windows || '') + '\n\n# systemd Unit:\n' + (sc.systemd || '');

    var sRows = d.schedules || [];
    var sEl = document.getElementById('phwk-schedules-tbl');
    if (sEl) sEl.innerHTML = sRows.length ? '<table class="phwk-tbl"><thead><tr><th>Name</th><th>Expr</th><th>Kind</th><th>Target</th><th>Runs</th><th>Actions</th></tr></thead><tbody>'
      + sRows.map(function(s){
          var en = Number(s.enabled || 0) === 1;
          var btns = s.source === 'sqlite'
            ? '<button type="button" class="phwk-btn phwk-btn-sm phwk-btn-accent" onclick="PHWKStudio.runScheduleOne(\'' + esc(s.name) + '\')">Run</button> '
              + '<button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.toggleSchedule(\'' + esc(s.name) + '\',' + (en ? 0 : 1) + ')">' + (en ? 'Pause' : 'Enable') + '</button> '
              + '<button type="button" class="phwk-btn phwk-btn-sm phwk-btn-danger" onclick="PHWKStudio.removeSchedule(\'' + esc(s.name) + '\')">Del</button>'
            : 'runtime';
          return '<tr><td><b>' + esc(s.name) + '</b></td><td><code>' + esc(s.expression) + '</code></td><td>' + esc(s.kind || 'cli') + '</td><td><code>' + esc(s.target || s.command) + '</code></td><td>' + esc(s.run_count || 0) + (s.last_status ? ' (' + esc(s.last_status) + ')' : '') + '</td><td style="white-space:nowrap">' + btns + '</td></tr>';
        }).join('') + '</tbody></table>' : '<div class="phwk-muted" style="padding:10px">No cron schedules yet.</div>';

    var wRows = d.workers || [];
    var wEl = document.getElementById('phwk-workers-tbl');
    if (wEl) wEl.innerHTML = wRows.length ? '<table class="phwk-tbl"><thead><tr><th>Worker</th><th>Status</th><th>Queues</th><th>Done/Fail</th><th>RAM</th></tr></thead><tbody>'
      + wRows.map(function(w){
          return '<tr><td><code>' + esc(w.id) + '</code> (PID ' + esc(w.pid) + ')</td><td>' + esc(w.status) + '</td><td>' + esc(w.queues) + '</td><td>' + esc(w.processed) + ' / ' + esc(w.failed) + '</td><td>' + esc(w.memory_mb) + ' MB</td></tr>';
        }).join('') + '</tbody></table>' : '<div class="phwk-muted" style="padding:10px">No dedicated CLI workers currently recorded. Run <code>php mystack worker:work --daemon</code> or click <b>Dedicated Worker (1 Pass)</b>.</div>';

    var jRows = d.jobs || [];
    var jEl = document.getElementById('phwk-jobs-tbl');
    if (jEl) jEl.innerHTML = jRows.length ? '<table class="phwk-tbl"><thead><tr><th>ID</th><th>Queue</th><th>Target</th><th>Status</th><th>Result / Error</th><th>Actions</th></tr></thead><tbody>'
      + jRows.map(function(j){
          var info = j.error ? ('ERR: ' + j.error) : (j.result ? String(j.result).slice(0,90) : '');
          return '<tr><td>#' + esc(j.id) + '</td><td>' + esc(j.queue || 'default') + '</td><td><code>' + esc(j.job) + '</code></td><td><b>' + esc(j.status) + '</b> (' + esc(j.attempts) + '/' + esc(j.max_attempts) + ')</td><td>' + esc(info) + '</td><td style="white-space:nowrap">'
            + '<button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.viewJob(' + esc(j.id) + ')">View</button> '
            + (j.status === 'failed' ? '<button type="button" class="phwk-btn phwk-btn-sm phwk-btn-accent" onclick="PHWKStudio.retry(' + esc(j.id) + ')">Retry</button> ' : '')
            + '<button type="button" class="phwk-btn phwk-btn-sm phwk-btn-danger" onclick="PHWKStudio.forget(' + esc(j.id) + ')">Del</button></td></tr>';
        }).join('') + '</tbody></table>' : '<div class="phwk-muted" style="padding:10px">Queue is empty.</div>';

    var rRows = d.runs || [];
    var rEl = document.getElementById('phwk-runs-tbl');
    if (rEl) rEl.innerHTML = rRows.length ? '<table class="phwk-tbl"><thead><tr><th>When</th><th>Kind</th><th>Target</th><th>Trigger</th><th>Status</th><th>Time</th><th>Output</th></tr></thead><tbody>'
      + rRows.map(function(r){
          return '<tr><td>' + esc(new Date((r.created_at || 0) * 1000).toLocaleTimeString()) + '</td><td>' + esc(r.kind) + '</td><td><code>' + esc(r.ref) + '</code></td><td>' + esc(r.trigger_source) + '</td><td>' + esc(r.status) + '</td><td>' + esc(r.duration_ms) + ' ms</td><td>' + esc((r.output || '').slice(0,140)) + '</td></tr>';
        }).join('') + '</tbody></table>' : '<div class="phwk-muted" style="padding:10px">No execution runs recorded yet.</div>';

    banner('PHWK Ready — Mode: ' + (cfg.request_mode || 'auto') + ' · Execute-by-Request: ' + (cfg.on_request ? 'ON' : 'OFF') + ' · Web Cron: ' + (cfg.web_cron_enabled ? cfg.web_cron_route : 'OFF'));
  }

  window.PHWKStudio = {
    boot: function(){ if (booted) return; booted = true; this.refresh(); },
    refresh: function(){ post('phwk_overview').then(renderOverview); },
    saveSettings: function(){
      post('phwk_save_settings', {
        on_request: document.getElementById('phwk-cfg-onreq').checked ? 1 : 0,
        web_cron_enabled: document.getElementById('phwk-cfg-webcron').checked ? 1 : 0,
        request_mode: val('phwk-cfg-rmode'),
        request_max_jobs: val('phwk-cfg-maxjobs'),
        request_cooldown_sec: val('phwk-cfg-cooldown'),
        web_cron_route: val('phwk-cfg-route'),
        request_budget_ms: val('phwk-cfg-budget')
      }).then(renderOverview);
    },
    regenSecret: function(){ post('phwk_regen_secret').then(function(d){ renderOverview(d); banner(d.ok ? 'Rotated Web Cron secret key.' : d.error, !d.ok); }); },
    testWebCron: function(){
      var u = val('phwk-webcron-url');
      if (!u) return;
      banner('Calling Web Cron URL...');
      fetch(u).then(function(r){ return r.json(); }).then(function(d){
        banner(d.ok ? ('Web Cron HTTP 200 OK: ' + (d.processed || 0) + ' jobs, ' + ((d.ran_schedules || []).length) + ' crons in ' + (d.duration_ms || 0) + ' ms') : (d.error || 'Web Cron error'), !d.ok);
        PHWKStudio.refresh();
      }).catch(function(e){ banner('Web Cron error: ' + e, true); });
    },
    copyEl: function(id){
      var el = document.getElementById(id);
      if (!el) return;
      el.select();
      try { navigator.clipboard.writeText(el.value); banner('Copied to clipboard.'); } catch(e){ banner('Selected text ready to copy.'); }
    },
    runTick: function(mode, force){
      banner('Running PHWK tick...');
      post('phwk_tick', { mode: mode || 'all', force: force ? 1 : 0, limit: 10 }).then(function(d){
        if (d.overview) renderOverview(d.overview);
        banner(d.ok ? ('Tick complete: ' + (d.processed || 0) + ' jobs, ' + ((d.ran_schedules || []).length) + ' schedules (' + (d.duration_ms || 0) + ' ms)') : d.error, !d.ok);
      });
    },
    runWorkOnce: function(){
      banner('Running Dedicated Worker pass...');
      post('phwk_work_once', { limit: 10 }).then(function(d){
        if (d.overview) renderOverview(d.overview);
        banner(d.ok ? ('Worker ' + esc(d.worker_id || '') + ': processed ' + (d.processed || 0) + ' job(s), RAM ' + (d.memory_mb || 0) + ' MB') : d.error, !d.ok);
      });
    },
    runSelfTest: function(scope){
      var box = document.getElementById('phwk-selftest-out');
      if (box) box.innerHTML = 'Running self-test (' + esc(scope || 'all') + ')...';
      post('phwk_self_test', { scope: scope || 'all' }).then(function(d){
        if (!d || !d.checks) {
          if (box) box.innerHTML = '<span style="color:#fb7185">' + esc((d && d.error) || 'Self-test failed.') + '</span>';
          return;
        }
        var rows = d.checks.map(function(c){
          var pill = c.ok ? '<span class="phwk-pill ok">PASS</span>' : '<span class="phwk-pill warn">FAIL</span>';
          return '<div class="phwk-test-row"><div>' + pill + ' <b>' + esc(c.name) + '</b><div class="phwk-muted" style="margin-top:2px">' + esc(c.detail) + '</div></div><b>' + esc(c.ms) + ' ms</b></div>';
        }).join('');
        if (box) box.innerHTML = '<div style="margin-bottom:6px;font-weight:700;color:' + (d.ok ? '#10b981' : '#fb7185') + '">Self-Test: ' + d.passed + '/' + d.total + ' PASSED (' + d.duration_ms + ' ms)</div>' + rows;
        banner('Self-Test: ' + d.passed + '/' + d.total + ' passed in ' + d.duration_ms + ' ms.', !d.ok);
      });
    },
    testCronExpr: function(){
      post('phwk_test_cron_expr', { expression: val('phwk-sc-expr') }).then(function(d){
        var el = document.getElementById('phwk-cron-preview');
        if (!el) return;
        el.style.display = 'block';
        if (!d.ok || !d.valid) {
          el.innerHTML = '<b style="color:#fb7185">Invalid cron expression:</b> <code>' + esc(val('phwk-sc-expr')) + '</code>';
          return;
        }
        el.innerHTML = '<div><b style="color:#10b981">Valid</b> (<code>' + esc(d.timezone) + '</code> · Due Now: <b>' + (d.due_now ? 'YES' : 'NO') + '</b>)</div>'
          + '<div class="phwk-muted" style="margin-top:4px">Next Runs: ' + (d.next_runs || []).map(function(t){ return '<code>' + esc(t) + '</code>'; }).join(' ') + '</div>'
          + '<div class="phwk-muted" style="margin-top:4px">cron-job.org Schedule: <code>' + esc(JSON.stringify(d.cron_job_org)) + '</code></div>';
      });
    },
    fillJobPreset: function(type){
      var t = document.getElementById('phwk-j-target'), q = document.getElementById('phwk-j-queue'), p = document.getElementById('phwk-j-prompt');
      if (type === 'ai') { if (t) t.value = 'phwk.ai'; if (q) q.value = 'ai'; if (p) p.value = 'Summarize worker health concisely'; }
      else if (type === 'cmd') { if (t) t.value = 'phwk.command'; if (q) q.value = 'default'; if (p) p.value = '{"command":"worker:status --json"}'; }
      else if (type === 'hook') { if (t) t.value = 'phwk.webhook'; if (q) q.value = 'default'; if (p) p.value = '{"url":"https://httpbin.org/post","payload":{"ping":"ok"}}'; }
    },
    viewJob: function(id){
      post('phwk_job_detail', { id: id }).then(function(d){
        var box = document.getElementById('phwk-job-inspector');
        if (!box) return;
        box.style.display = 'block';
        box.innerHTML = '<pre class="phwk-pre">' + esc(JSON.stringify(d, null, 2)) + '</pre>';
      });
    },
    pushTest: function(){
      var txt = val('phwk-j-prompt');
      var isJson = txt.trim().startsWith('{');
      post('phwk_push_test', {
        kind: val('phwk-j-target'),
        queue: val('phwk-j-queue'),
        delay: val('phwk-j-delay'),
        payload: isJson ? txt : '',
        prompt: isJson ? '' : txt
      }).then(function(d){ if (d.overview) renderOverview(d.overview); banner(d.ok ? ('Queued job #' + d.job_id) : d.error, !d.ok); });
    },
    retry: function(id){ post('phwk_retry', { id: id }).then(function(d){ if (d.overview) renderOverview(d.overview); }); },
    forget: function(id){ post('phwk_forget', { id: id }).then(function(d){ if (d.overview) renderOverview(d.overview); }); },
    flush: function(scope){ post('phwk_flush', { scope: scope }).then(function(d){ if (d.overview) renderOverview(d.overview); banner('Cleared ' + (d.deleted || 0) + ' record(s).'); }); },
    saveSchedule: function(){
      post('phwk_schedule_save', { name: val('phwk-sc-name'), expression: val('phwk-sc-expr'), kind: val('phwk-sc-kind'), target: val('phwk-sc-target') })
        .then(function(d){ if (d.overview) renderOverview(d.overview); banner(d.ok ? ('Saved cron schedule "' + d.name + '".') : d.error, !d.ok); });
    },
    toggleSchedule: function(name, en){ post('phwk_schedule_toggle', { name: name, enabled: en }).then(function(d){ if (d.overview) renderOverview(d.overview); }); },
    runScheduleOne: function(name){ post('phwk_schedule_run_one', { name: name }).then(function(d){ if (d.overview) renderOverview(d.overview); banner('Triggered schedule "' + name + '".'); }); },
    removeSchedule: function(name){ post('phwk_schedule_remove', { name: name }).then(function(d){ if (d.overview) renderOverview(d.overview); }); },
    saveCjKey: function(){ post('phwk_cronorg_save_key', { api_key: val('phwk-cj-key') }).then(function(d){ if (d.overview) renderOverview(d.overview); banner('Saved cron-job.org API key securely.'); }); },
    cjList: function(){
      post('phwk_cronorg_list', { api_key: val('phwk-cj-key') }).then(function(d){
        var el = document.getElementById('phwk-cj-jobs');
        if (!d.ok) { banner(d.error || 'cron-job.org fetch failed.', true); return; }
        var jobs = (d.data && d.data.jobs) || [];
        if (el) el.innerHTML = jobs.length ? jobs.map(function(j){
          return '<div style="display:flex;justify-content:space-between;align-items:center;gap:6px;padding:4px 0;border-bottom:1px solid var(--border)"><span><b>#' + esc(j.jobId) + '</b> ' + esc(j.title || j.url) + ' (' + (j.enabled ? 'ON' : 'OFF') + ')</span><span><button type="button" class="phwk-btn phwk-btn-sm" onclick="PHWKStudio.cjToggle(' + esc(j.jobId) + ',' + (j.enabled ? 0 : 1) + ')">' + (j.enabled ? 'Pause' : 'Enable') + '</button> <button type="button" class="phwk-btn phwk-btn-sm phwk-btn-danger" onclick="PHWKStudio.cjDelete(' + esc(j.jobId) + ')">Del</button></span></div>';
        }).join('') : 'No jobs found in cron-job.org account.';
        banner('Loaded ' + jobs.length + ' cron-job.org job(s).');
      });
    },
    cjSync: function(){
      post('phwk_cronorg_sync', { api_key: val('phwk-cj-key'), url: val('phwk-webcron-url'), cron: val('phwk-cj-cron'), title: val('phwk-cj-title') })
        .then(function(d){ banner(d.ok ? ('cron-job.org ' + (d.action || 'synced') + ' Job #' + (d.jobId || '')) : d.error, !d.ok); if (d.ok) PHWKStudio.cjList(); });
    },
    cjToggle: function(id, en){ post('phwk_cronorg_toggle', { api_key: val('phwk-cj-key'), job_id: id, enabled: en }).then(function(){ PHWKStudio.cjList(); }); },
    cjDelete: function(id){ post('phwk_cronorg_delete', { api_key: val('phwk-cj-key'), job_id: id }).then(function(){ PHWKStudio.cjList(); }); }
  };

  window.addEventListener('phwk:open', function(){ PHWKStudio.boot(); });
  if (document.readyState !== 'loading') {
    var p = document.getElementById('pane-worker');
    if (p && p.classList.contains('active')) PHWKStudio.boot();
  }
})();
JS;
        return "<script>\n" . str_replace(['__PHWK_EP__', '__PHWK_DEF_ROUTE__'], [$epJson ?: '""', $defRouteJson ?: '"/root_phwk/cron"'], $js) . "\n</script>";
    }
}
?>

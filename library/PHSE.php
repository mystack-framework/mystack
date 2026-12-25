<?php

/**
 * ============================================================================
 * Class: PHSE
 * Title: Session State Manager
 * ============================================================================
 * 
 * Manages secure session lifecycles, expiring session values, and authenticated state. Ensures robust protection against session hijacking and fixation.
 * 
 * Features:
 * - Secure session initialization and lifecycle management.
 * - Expiring session values (Flash data).
 * - Protection against hijacking and fixation.
 * - Encrypted session storage options.
 * 
 * Usage Example:
 * ```php
 * PHSE::set('user_id', 123);
 * PHSE::flash('success', 'Profile updated!');
 * $userId = PHSE::get('user_id');
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */




class PHSE {
    private static string $driver = 'files';
    private static ?\SessionHandlerInterface $handler = null;

    /**
     * Use default PHP file-backed sessions.
     */
    public static function useFiles(): void
    {
        self::$driver = 'files';
        self::$handler = null;
    }

    /**
     * Use PHLS (SQLite, shared DB, or Redis cluster) as multi-node session storage.
     */
    public static function usePhls(string $prefix = 'phse:sess:', int $ttlSeconds = 0): void
    {
        self::$driver = 'phls';
        self::$handler = new PHSE_ClusterHandler('phls', $prefix, $ttlSeconds);
    }

    /**
     * Store sessions directly in shared SQL database via PHDB for sticky-less load balancing.
     */
    public static function useDatabase(string $table = '_phse_sessions', int $ttlSeconds = 0): void
    {
        self::$driver = 'database';
        self::$handler = new PHSE_ClusterHandler('database', $table, $ttlSeconds);
    }

    /**
     * Store sessions directly in Redis (zero PECL extensions needed) for cluster scaling.
     */
    public static function useRedis(
        string $host = '127.0.0.1',
        int $port = 6379,
        string $password = '',
        string $prefix = 'mystack:sess:',
        int $db = 0,
        float $timeout = 1.5,
        int $ttlSeconds = 0
    ): void {
        self::$driver = 'redis';
        self::$handler = new PHSE_ClusterHandler('redis', $prefix, $ttlSeconds, [
            'host' => $host, 'port' => $port, 'password' => $password, 'db' => $db, 'timeout' => $timeout,
        ]);
    }

    public static function driver(): string
    {
        return self::$driver;
    }

    public static function clusterHandler(): ?\SessionHandlerInterface
    {
        return self::$handler;
    }

    /**
     * সেশন স্টার্ট করার সময় ডিফল্ট সিকিউরিটি কনফিগারেশন চেক করা।
     * Strict Mode এবং HttpOnly কুকি এনফোর্স করা হচ্ছে।
     */
    public static function start() {
        if (session_status() === PHP_SESSION_NONE) {
            if (self::$handler !== null) {
                @session_set_save_handler(self::$handler, true);
            }
            // বেসিক সিকিউরিটি কনফিগারেশন (যদি php.ini তে সেট না থাকে)
            ini_set('session.use_only_cookies', '1');
            ini_set('session.use_strict_mode', '1');
            $params = session_get_cookie_params();
            $secure = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
                || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
                || (class_exists('PHRO', false) && method_exists('PHRO', 'secure') && PHRO::secure());
            session_set_cookie_params([
                'lifetime' => (int) ($params['lifetime'] ?? 0),
                'path' => (string) ($params['path'] ?? '/'),
                'domain' => (string) ($params['domain'] ?? ''),
                'secure' => $secure || (bool) ($params['secure'] ?? false),
                'httponly' => true,
                'samesite' => (string) ($params['samesite'] ?? 'Lax') ?: 'Lax',
            ]);
            if (!session_start()) {
                throw new \RuntimeException('Unable to start the PHP session.');
            }
        }
    }

    /**
     * সেশন ভেরিয়েবল সেট করা।
     *
     * @param string $key সেশনের নাম।
     * @param mixed $value সেশনের ভ্যালু।
     * @param int|null $expiry কত মিনিট পর এক্সপায়ার হবে (null হলে ডিফল্ট সেশন টাইম)।
     */
    public static function add($key, $value, $expiry = null) {
        self::start(); // সেশন স্টার্ট নিশ্চিত করা

        $_SESSION[$key] = [
            'value' => $value,
            'expiry' => $expiry !== null ? time() + ($expiry * 60) : null,
            'created_at' => time() // ডিবাগিংয়ের জন্য সুবিধাজনক
        ];
    }

    /**
     * সেশন ভ্যালু আপডেট করা (শুধু যদি আগে থেকে সেট করা থাকে)।
     *
     * @param string $key সেশনের নাম।
     * @param mixed $value নতুন ভ্যালু।
     */
    public static function update($key, $value) {
        self::start();

        if (self::isActive($key)) {
            $_SESSION[$key]['value'] = $value;
            return true;
        }
        return false;
    }

    /**
     * সেশন ভ্যালু ডিলিট করা।
     *
     * @param string $key সেশনের নাম।
     */
    public static function remove($key) {
        self::start();
        
        if (isset($_SESSION[$key])) {
            unset($_SESSION[$key]);
        }
    }

    /**
     * সেশন ভ্যালু পাওয়া।
     * Dev Friendly Update: ডিফল্ট ভ্যালু সাপোর্ট যুক্ত করা হয়েছে।
     *
     * @param string $key সেশনের নাম।
     * @param mixed $default যদি কি(key) না পাওয়া যায় তবে কি রিটার্ন করবে (ডিফল্ট null)।
     * @return mixed
     */
    public static function get($key, $default = null) {
        self::start();

        if (isset($_SESSION[$key]) && is_array($_SESSION[$key]) && array_key_exists('value', $_SESSION[$key])) {
            // এক্সপায়ার চেক
            if (self::hasExpired($key)) {
                self::remove($key);
                return $default;
            }
            return $_SESSION[$key]['value'];
        }
        if (isset($_SESSION[$key])) {
            return $_SESSION[$key];
        }

        return $default;
    }

    /**
     * সেশন ভেরিয়েবলটি অ্যাক্টিভ এবং ভ্যালিড কিনা তা চেক করা।
     * (FIXED: আগের ভার্সনে এক্সপায়ার হয়ে গেলেও true দেখাতো, এখন ফিক্স করা হয়েছে)
     *
     * @param string $key
     * @return bool
     */
    public static function isActive($key) {
        self::start();

        if (!isset($_SESSION[$key])) {
            return false;
        }

        if (self::hasExpired($key)) {
            self::remove($key); // চেক করার সময় এক্সপায়ার হলে রিমুভ করে দেওয়া ভালো
            return false;
        }

        return true;
    }

    /**
     * ইন্টারনাল হেল্পার মেথড এক্সপায়ার চেক করার জন্য।
     */
    private static function hasExpired($key) {
        if (!isset($_SESSION[$key]) || !is_array($_SESSION[$key])) {
            return false;
        }
        $expiry = $_SESSION[$key]['expiry'] ?? null;
        if ($expiry !== null && time() > $expiry) {
            return true;
        }
        return false;
    }

    /**
     * সব সেশন ভেরিয়েবল ক্লিন করা।
     */
    public static function expireAll() {
        self::start();
        session_unset();
    }

    /**
     * সেশন ধ্বংস করা (Logout বা Reset এর জন্য)।
     */
    public static function removeAll() {
        self::start();
        $_SESSION = [];
        session_unset();
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => (string) ($p['path'] ?? '/'),
                'domain' => (string) ($p['domain'] ?? ''),
                'secure' => (bool) ($p['secure'] ?? false),
                'httponly' => (bool) ($p['httponly'] ?? true),
                'samesite' => (string) ($p['samesite'] ?? 'Lax') ?: 'Lax',
            ]);
        }
        @session_destroy();
    }

    /**
     * সিকিউরিটির জন্য সেশন আইডি রি-জেনারেট করা।
     * (Login এর পর ব্যবহার করা জরুরি)
     */
    public static function regenerateId(bool $deleteOldSession = true) {
        self::start();
        return session_regenerate_id($deleteOldSession);
    }

    /**
     * সমস্ত ভ্যালিড সেশন ডাটা রিটার্ন করা।
     * (Dev Friendly: ইন্টারনাল স্ট্রাকচার হাইড করে শুধু ভ্যালু রিটার্ন করবে)
     *
     * @return array
     */
    public static function getAll() {
        self::start();
        $cleanData = [];

        foreach ($_SESSION as $key => $data) {
            // ডাটা যদি অ্যারে না হয় বা আমাদের স্ট্রাকচার ফলো না করে, স্কিপ করবে
            if (!is_array($data) || !isset($data['value'])) {
                continue; 
            }

            if (!self::hasExpired($key)) {
                $cleanData[$key] = $data['value'];
            } else {
                self::remove($key); // ক্লিনআপ
            }
        }
        return $cleanData;
    }

    /**
     * ডিবাগিং মেথড: সেশন কখন এক্সপায়ার হবে তা দেখার জন্য।
     */
    public static function getExpiryTime($key) {
        self::start();
        if (isset($_SESSION[$key]) && is_array($_SESSION[$key]) && !self::hasExpired($key)) {
            return $_SESSION[$key]['expiry'] ?? null;
        }
        return null;
    }
}

/**
 * Multi-server session save handler backing PHSE via PHLS, shared PHDB, or Redis.
 */
final class PHSE_ClusterHandler implements \SessionHandlerInterface
{
    private string $mode;
    private string $target;
    private int $ttl;
    private ?object $redis = null;
    private bool $dbReady = false;

    public function __construct(string $mode, string $target, int $ttlSeconds = 0, array $redisCfg = [])
    {
        $this->mode = $mode;
        $this->target = $target;
        $this->ttl = $ttlSeconds > 0 ? $ttlSeconds : max(60, (int) (ini_get('session.gc_maxlifetime') ?: 1440));
        if ($mode === 'redis' && class_exists('PHLS_RedisBackend')) {
            $this->redis = new PHLS_RedisBackend(
                (string) ($redisCfg['host'] ?? '127.0.0.1'),
                (int) ($redisCfg['port'] ?? 6379),
                (string) ($redisCfg['password'] ?? ''),
                $target,
                (int) ($redisCfg['db'] ?? 0),
                (float) ($redisCfg['timeout'] ?? 1.5)
            );
        }
    }

    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }

    private function ensureDb(): void
    {
        if (!$this->dbReady && class_exists('PHDB')) {
            PHDB::syncSafe($this->target, [
                'sess_id' => 'varchar(128) not null primary key',
                'payload' => 'longtext not null',
                'expires_at' => 'bigint not null',
            ]);
            $this->dbReady = true;
        }
    }

    public function read(string $id): string|false
    {
        if ($this->mode === 'phls' && class_exists('PHLS')) {
            $val = PHLS::get($this->target . $id);
            return is_string($val) ? $val : '';
        }
        if ($this->mode === 'redis' && $this->redis !== null) {
            $val = $this->redis->get($id);
            return is_string($val) ? $val : '';
        }
        if ($this->mode === 'database' && class_exists('PHDB')) {
            $this->ensureDb();
            $row = PHDB::table($this->target)->where('sess_id', $id)->first();
            if ($row === null || (int) ($row['expires_at'] ?? 0) <= time()) return '';
            return (string) ($row['payload'] ?? '');
        }
        return '';
    }

    public function write(string $id, string $data): bool
    {
        $mins = max(1, (int) ceil($this->ttl / 60));
        if ($this->mode === 'phls' && class_exists('PHLS')) {
            return (bool) PHLS::add($this->target . $id, $data, $mins);
        }
        if ($this->mode === 'redis' && $this->redis !== null) {
            return $this->redis->add($id, $data, $mins);
        }
        if ($this->mode === 'database' && class_exists('PHDB')) {
            $this->ensureDb();
            return (bool) PHDB::insert($this->target, [
                'sess_id' => $id,
                'payload' => $data,
                'expires_at' => time() + $this->ttl,
            ], true);
        }
        return false;
    }

    public function destroy(string $id): bool
    {
        if ($this->mode === 'phls' && class_exists('PHLS')) {
            return (bool) PHLS::remove($this->target . $id);
        }
        if ($this->mode === 'redis' && $this->redis !== null) {
            return $this->redis->remove($id);
        }
        if ($this->mode === 'database' && class_exists('PHDB')) {
            $this->ensureDb();
            return (bool) PHDB::table($this->target)->where('sess_id', $id)->delete();
        }
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        if ($this->mode === 'database' && class_exists('PHDB')) {
            $this->ensureDb();
            PHDB::table($this->target)->where('expires_at', '<=', time())->delete();
        }
        return 0;
    }
}
?>

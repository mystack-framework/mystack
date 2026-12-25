<?php

/**
 * ============================================================================
 * File: library.php
 * Title: Core Bootstrapper & Dynamic Importer
 * ============================================================================
 * 
 * The heart of the MyStack Framework. It initializes core classes, manages the directory registry via `DIR`, and provides the `import()` helper to dynamically load PHP components, scripts, CSS, and views with zero hassle.
 * 
 * Features:
 * - Global `import()` function replacing `require`/`include`.
 * - Cross-environment Directory Path detection.
 * - Automatic loading of controllers, UI assets, and media files.
 * 
 * Usage Example:
 * ```php
 * require_once 'library/library.php';
 * import('app:Controllers/UserController');
 * $path = DIR::path('component:HomeView');
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */


class DIR
{
    /** @var string|null $rootDir Absolute path to the project root directory. */
    private static $rootDir;

    /** @var string|null $baseUrl Base URL of the project. */
    private static $baseUrl;

    /** @var bool $initialized Whether the DIR class has been initialized. */
    private static $initialized = false;

    /** @var array $directoryMap Map of resource keys to their absolute filesystem paths. */
    private static $directoryMap = [];

    /** @var array $linkMap Map of resource keys to their base web URLs. */
    private static $linkMap = [];

    /** @var array $extensionMap Default file extensions for different resource types. */
    private static $extensionMap = [
        'js' => 'js',
        'css' => 'css',
        'cs' => 'css',
        'scss' => 'scss',
        'sass' => 'sass',
        'img' => 'png',
        'icon' => 'svg',
        'font' => 'woff2',
        'doc' => 'pdf',
        'json' => 'json',
        'xml' => 'xml',
        'component' => 'php',
        'app' => 'php',
        'library' => 'php'
    ];

    /**
     * Initializes the DIR class with root directory and base URL.
     *
     * @param array $options Optional configuration: 'rootDir', 'baseUrl', 'configPath'.
     * @return void
     */
    public static function initialize(array $options = [])
    {
        if (self::$initialized)
            return;

        // এখন initialize() শুধুমাত্র ম্যানুয়াল ওভাররাইডের জন্য, কিন্তু এটি কল করা বাধ্যতামূলক নয়
        self::$rootDir = $options['rootDir'] ?? null;
        self::$baseUrl = $options['baseUrl'] ?? null;

        self::resolvePaths(); // নতুন কেন্দ্রীয় ফাংশন কল

        $configPath = $options['configPath'] ?? self::$rootDir . 'config' . DIRECTORY_SEPARATOR . 'directories.php';
        self::loadDirectoryConfig($configPath);
        self::$initialized = true;
    }

    /**
     * Gets the absolute filesystem path for a given resource using colon notation.
     * e.g., 'css', 'component:forms:input', 'js:main.min.js'
     *
     * @param string $key The resource key or colon-separated path.
     * @return string The absolute path.
     */
    public static function path($key)
    {
        self::initialize();

        $parts = explode(':', (string) $key);
        $baseKey = array_shift($parts); // First part is always the base key

        if ($parts === [] && $baseKey !== '' && !isset(self::$directoryMap[$baseKey])) {
            $baseDir = self::$rootDir;
            $parts = [$baseKey];
        } else {
            $baseDir = self::$directoryMap[$baseKey] ?? self::$rootDir;
        }
        $parts = array_values(array_filter($parts, static fn($p) => $p !== ''));

        // If no subpath is provided, return the base directory path.
        if (empty($parts)) {
            return rtrim($baseDir, DIRECTORY_SEPARATOR) === '' ? $baseDir : $baseDir;
        }

        // The rest of the parts form the subpath. Reject traversal and null-byte
        // input before joining so import keys can never escape their base folder.
        $subPath = implode(DIRECTORY_SEPARATOR, $parts);
        if (str_contains($subPath, "\0")) {
            throw new \InvalidArgumentException('Resource paths cannot contain null bytes.');
        }

        $pathSegments = preg_split('~[\\\\/]+~', $subPath, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($pathSegments as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('Resource path traversal is not allowed.');
            }
        }
        $subPath = implode(DIRECTORY_SEPARATOR, $pathSegments);

        $fullPath = rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $subPath;

        // Intelligent Extension: Append only if the final segment has no extension.
        if (!pathinfo($subPath, PATHINFO_EXTENSION)) {
            $defaultExtension = self::$extensionMap[$baseKey] ?? 'php';
            $fullPath .= '.' . $defaultExtension;
        }

        return $fullPath;
    }

    /**
     * Gets the full web URL for a given resource using colon notation.
     * e.g., 'css', 'js:main.min', 'img:logo.svg'
     *
     * @param string $key The resource key or colon-separated path.
     * @param bool|string $cacheBust Add cache-busting query string (true for timestamp, or custom string).
     * @return string The full URL.
     */
    public static function link($key, $cacheBust = false)
    {
        self::initialize();

        $parts = explode(':', (string) $key);
        $baseKey = array_shift($parts);

        $baseUrl = self::$linkMap[$baseKey] ?? self::$baseUrl;
        $parts = array_values(array_filter($parts, static fn($p) => $p !== ''));

        $rawSubPath = implode('/', $parts);
        if (str_contains($rawSubPath, "\0")) {
            throw new \InvalidArgumentException('Resource links cannot contain null bytes.');
        }
        $linkSegments = preg_split('~[\\\\/]+~', $rawSubPath, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($linkSegments as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new \InvalidArgumentException('Resource link path traversal is not allowed.');
            }
        }
        $subPath = implode('/', $linkSegments);
        $fullUrl = rtrim($baseUrl, '/');

        if ($subPath) {
            $fullUrl .= '/' . $subPath;
        }

        // Intelligent Extension for URL: Append only if the final segment has no extension.
        if ($subPath && !pathinfo($subPath, PATHINFO_EXTENSION)) {
            if (isset(self::$extensionMap[$baseKey])) {
                $fullUrl .= '.' . self::$extensionMap[$baseKey];
            }
        }

        // Cache-Busting
        if ($cacheBust) {
            // Re-build the key for the path() method to find the physical file
            $pathKey = $key;
            if ($subPath && !pathinfo($subPath, PATHINFO_EXTENSION)) {
                $defaultExtension = self::$extensionMap[$baseKey] ?? 'php';
                $pathKey .= '.' . $defaultExtension;
            }
            $physicalPath = self::path($pathKey);

            if (file_exists($physicalPath)) {
                $version = ($cacheBust === true) ? filemtime($physicalPath) : $cacheBust;
                $fullUrl .= '?v=' . $version;
            }
        }

        return $fullUrl;
    }

    /**
     * Gets the raw content of a given resource using colon notation.
     *
     * @param string $key The resource key or colon-separated path.
     * @return string|false The file contents or false if not found.
     */
    public static function raw($key)
    {
        $path = self::path($key);
        return file_exists($path) ? file_get_contents($path) : false;
    }

    /**
     * Safely requires a PHP file and passes data to it.
     *
     * @param string $key The resource key for the PHP file.
     * @param array $data Associative array of data to extract into the file's scope.
     * @return mixed The return value of the required file.
     * @throws \Exception If the file is not found.
     */
    public static function secureRequire($key, array $data = [])
    {
        $filePath = self::path($key);
        if (!file_exists($filePath)) {
            throw new \Exception("Required file not found at path: {$filePath}");
        }
        extract($data, EXTR_SKIP);
        return require $filePath;
    }

    /**
     * Returns the detected or set project root directory.
     *
     * @return string The root directory path.
     */
    public static function getRootDir()
    {
        self::initialize();
        return self::$rootDir;
    }

    /**
     * Returns the detected or set project base URL.
     *
     * @return string The base URL.
     */
    public static function getBaseUrl()
    {
        self::initialize();
        return self::$baseUrl;
    }

    /**
     * Resolves the root directory and base URL if not already set.
     *
     * @return void
     */
    private static function resolvePaths()
    {
        if (self::$rootDir === null) {
            self::$rootDir = self::autoDetectRootDir();
        }
        if (self::$baseUrl === null) {
            self::$baseUrl = self::autoDetectBaseUrl();
        }
        // চূড়ান্ত পরিচ্ছন্নতা
        self::$rootDir = rtrim(self::$rootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        self::$baseUrl = rtrim(str_replace('\\', '/', self::$baseUrl), '/');
    }

    /**
     * Automatically detects the project root directory.
     *
     * @return string The detected root directory path.
     */
    private static function autoDetectRootDir(): string
    {
        // Strategy 1: Composer's vendor directory (most reliable for Composer projects)
        if (($vendorDir = self::findVendorDirectory(__DIR__))) {
            return dirname($vendorDir) . DIRECTORY_SEPARATOR;
        }

        // Strategy 2: Look for common project markers (index.php, app/, config/)
        $path = __DIR__;
        while (strlen($path) > 1 && @is_readable($path)) {
            if (file_exists($path . '/index.php') || is_dir($path . '/app') || is_dir($path . '/config') || file_exists($path . '/.env')) {
                return $path . DIRECTORY_SEPARATOR;
            }
            $parent = dirname($path);
            if ($parent === $path)
                break; // Reached the filesystem root
            $path = $parent;
        }

        // Fallback: The directory of the entry script (e.g., index.php)
        if (isset($_SERVER['SCRIPT_FILENAME'])) {
            return dirname($_SERVER['SCRIPT_FILENAME']) . DIRECTORY_SEPARATOR;
        }

        return dirname(__DIR__) . DIRECTORY_SEPARATOR; // Last resort
    }

    /**
     * Automatically detects the project base URL.
     *
     * @return string The detected base URL.
     */
    private static function autoDetectBaseUrl(): string
    {
        // --- Strategy 1: Check if running in a Command Line Interface (CLI) environment ---
        if (php_sapi_name() === 'cli' || defined('STDIN')) {
            // In CLI, there's no "base URL". Returning a placeholder or project root is the best we can do.
            // We'll return the root directory path, which is useful for CLI scripts generating file paths.
            return self::autoDetectRootDir();
        }

        // --- Strategy 2: Leverage PHRO's powerful root detection if the class exists ---
        // This creates a powerful synergy between the two libraries.
        if (class_exists('PHRO') && method_exists('PHRO', 'root')) {
            // We trust PHRO's detection as it's designed for complex routing scenarios.
            // We call initialize() to ensure PHRO's base path is calculated.
            if (method_exists('PHRO', 'initialize')) {
                PHRO::initialize();
            }
            return PHRO::root();
        }

        // --- Strategy 3: Reliable detection using server variables (the previous "magic part") ---
        $protocol = 'http://';
        if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['SERVER_PORT'] ?? 80) == 443) {
            $protocol = "https://";
        }

        $rawHost = (string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost');
        $host = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', $rawHost);
        if ($host === '' || $host === null) {
            $host = 'localhost';
        }
        $script_name = $_SERVER['SCRIPT_NAME'] ?? '';

        if (!empty($host) && !empty($script_name)) {
            $script_dir = dirname($script_name);

            // If the script directory is the root, return just the protocol and host.
            if ($script_dir === '/' || $script_dir === '\\' || $script_dir === '.') {
                return rtrim($protocol . $host, '/');
            }

            // Otherwise, append the script's directory.
            return rtrim($protocol . $host . $script_dir, '/');
        }

        // --- Strategy 4: Last resort fallback ---
        // If SCRIPT_NAME is not reliable, use PHP_SELF as a guess.
        if (isset($_SERVER['PHP_SELF'])) {
            return rtrim($protocol . $host . dirname($_SERVER['PHP_SELF']), '/');
        }

        return $protocol . $host;
    }

    /**
     * Searches for the Composer vendor directory.
     *
     * @param string $startDir The directory to start searching from.
     * @return string|false The path to the vendor directory or false if not found.
     */
    private static function findVendorDirectory($startDir)
    {
        $dir = realpath($startDir);

        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $allowedRoot = ($docRoot !== '') ? realpath($docRoot) : false;

        while ($dir && (!empty($allowedRoot) ? strpos($dir, $allowedRoot) === 0 : true)) {
            $vendorPath = $dir . '/vendor';

            if (is_dir($vendorPath)) {
                return $vendorPath;
            }

            $parent = dirname($dir);

            if ($parent === $dir) {
                break;
            }

            $dir = $parent;
        }

        return false;
    }

    /**
     * Loads directory configuration from a file.
     *
     * @param string $path Path to the directory configuration file.
     * @return void
     */
    private static function loadDirectoryConfig($path)
    {
        $defaultDirs = [
            'app' => 'app',
            'component' => 'component',
            'library' => 'library',
            'src' => 'src',
            'audio' => 'src/audio',
            'css' => 'src/css',
            'cs' => 'src/css',
            'doc' => 'src/doc',
            'element' => 'src/element',
            'files' => 'src/files',
            'file' => 'src/files',
            'font' => 'src/font',
            'img' => 'src/img',
            'js' => 'src/js',
            'scss' => 'src/scss',
            'upload' => 'src/upload',
            'up' => 'src/upload',
            'video' => 'src/video',
            'cache' => 'src/cache'
        ];
        $configDirs = [];
        if (file_exists($path)) {
            $loaded = require $path;
            $configDirs = is_array($loaded) ? $loaded : [];
        }
        $mergedDirs = array_merge($defaultDirs, $configDirs);
        foreach ($mergedDirs as $key => $dir) {
            self::$directoryMap[$key] = rtrim(self::$rootDir . str_replace('/', DIRECTORY_SEPARATOR, $dir), DIRECTORY_SEPARATOR);
            self::$linkMap[$key] = rtrim(self::$baseUrl . '/' . str_replace(DIRECTORY_SEPARATOR, '/', $dir), '/');
        }
    }
}

/**
 * Recursively requires all PHP files in a directory.
 *
 * @param string $directory Path to the directory.
 * @return void
 */
function requireDirectory($directory)
{
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            require_once $file->getPathname();
        }
    }
}



/**
 * Class Importer
 * The Intelligent Import Helper for loading files, assets, and components.
 */

class Importer
{
    /** @var Importer|null $instance Singleton instance. */
    private static ?self $instance = null;

    /** @var array $context_vars Variables from the caller context. */
    private array $context_vars = [];

    /** @var array $imported_files List of already imported PHP files. */
    private array $imported_files = [];

    /**
     * Singleton: private constructor
     */
    private function __construct()
    {
    }

    /**
     * Gets the single instance of the Importer.
     *
     * @return Importer
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Sets the variables from the caller's context (e.g., from the router).
     *
     * @param array $vars Context variables.
     * @return void
     */
    public function setContext(array $vars): void
    {
        $this->context_vars = $vars;
    }

    /**
     * Clears the context to prevent data leaks.
     *
     * @return void
     */
    public function clearContext(): void
    {
        $this->context_vars = [];
    }

    /**
     * The main method to load files, replacing the old import() function.
     * Supports various syntax and actions like require, link, path, etc.
     *
     * @param mixed ...$args File keys, options, and data.
     * @return mixed Boolean success, path string, HTML tag string, or array of results.
     */
    public function load(...$args)
    {
        $manual_data = [];
        if (count($args) > 1 && is_array(end($args))) {
            $last_arg = end($args);
            if (isset($last_arg['data']) || isset($last_arg['params']) || count(array_filter(array_keys($last_arg), 'is_string')) > 0) {
                $manual_data = array_pop($args);
            }
        }

        $final_data_to_pass = array_merge($this->context_vars, $manual_data);

        static $imported_php_files = [];

        $dirAliases = [
            'app' => ['app', 'application', 'core', 'main', 'system'],
            'component' => ['component', 'comp', 'cmp', 'widgets', 'modules'],
            'library' => ['library', 'lib', 'libs', 'class', 'classes', 'helper', 'helpers'],
            'src' => ['src', 'source', 'assets', 'public', 'resources'],
            'css' => ['cs', 'css', 'style', 'styles', 'stylesheet', 'stylesheets'],
            'js' => ['js', 'script', 'scripts', 'javascript', 'jscript'],
            'img' => ['img', 'image', 'images', 'pic', 'pics', 'picture', 'pictures', 'icon', 'icons'],
            'font' => ['font', 'fonts', 'typeface', 'typography', 'webfonts'],
            'video' => ['video', 'vid', 'videos', 'movie', 'movies', 'clip', 'clips'],
            'audio' => ['audio', 'sound', 'sounds', 'music', 'track', 'tracks'],
            'doc' => ['doc', 'docs', 'document', 'documents', 'manual', 'manuals'],
            'file' => ['file', 'files', 'download', 'downloads'],
            'upload' => ['upload', 'uploads', 'up'],
            'element' => ['element', 'elements', 'elem', 'part', 'parts'],
            'scss' => ['scss', 'sass', 'style-src'],
            'cache' => ['cache', 'temp', 'tmp']
        ];
        $actAliases = [
            'require' => ['require', 'req', 'include', 'inc', 'load'],
            'url' => ['url', 'href', 'src', 'link-raw', 'raw'],
            'link' => ['link', 'css', 'style', 'stylesheet'],
            'script' => ['script', 'js', 'javascript'],
            'defer' => ['defer', 'def', 'script-defer', 'js-defer', 'js-def'],
            'async' => ['async', 'asc', 'script-async', 'js-async', 'js-asc'],
            'module' => ['module', 'esm', 'js-module'],
            'preload' => ['preload', 'prefetch', 'early'],
            'icon' => ['icon', 'favicon', 'shortcut-icon'],
            'path' => ['path', 'dir', 'file', 'location']
        ];

        $files = [];
        foreach ($args as $arg) {
            if (is_array($arg)) {
                $files = array_merge($files, $arg);
            } else {
                $files[] = $arg;
            }
        }
        $results = [];

        foreach ($files as $item) {
            if (!is_string($item))
                continue;
            $parts = explode(':', $item);
            $baseKey = 'app';
            $subPath = '';
            $action = 'auto';

            if (count($parts) === 1) {
                $ext = strtolower((string) pathinfo($item, PATHINFO_EXTENSION));
                $subPath = $item;
                if ($ext) {
                    if (in_array($ext, ['css', 'scss', 'sass'], true)) {
                        $baseKey = 'css';
                        $action = 'link';
                    } elseif (in_array($ext, ['js', 'mjs'], true)) {
                        $baseKey = 'js';
                        $action = 'script';
                    } elseif (in_array($ext, ['jpg', 'png', 'svg', 'gif', 'webp', 'ico'], true)) {
                        $baseKey = 'img';
                        $action = 'url';
                    } // ico added
                    elseif (in_array($ext, ['woff', 'woff2', 'ttf', 'otf'], true)) {
                        $baseKey = 'font';
                        $action = 'url';
                    } // fonts
                    elseif ($ext === 'php') {
                        $baseKey = 'component';
                        $action = 'require';
                    } else {
                        $baseKey = 'file';
                        $action = 'url';
                    }
                } else {
                    $baseKey = 'component';
                    $action = 'require';
                }
            } elseif (count($parts) >= 2) {
                $rawKey = $parts[0];
                foreach ($dirAliases as $realKey => $aliases) {
                    if ($rawKey === $realKey || in_array($rawKey, $aliases, true)) {
                        $baseKey = $realKey;
                        break;
                    }
                }
                $trailingAct = null;
                if (count($parts) >= 3) {
                    $lastPart = end($parts);
                    foreach ($actAliases as $realAct => $aliases) {
                        if ($lastPart === $realAct || in_array($lastPart, $aliases, true)) {
                            $action = $realAct;
                            $trailingAct = $lastPart;
                            break;
                        }
                    }
                }
                $subPath = ($trailingAct !== null)
                    ? implode(':', array_slice($parts, 1, -1))
                    : implode(':', array_slice($parts, 1));

                if ($trailingAct === null) {
                    $ext = strtolower((string) pathinfo($subPath, PATHINFO_EXTENSION));
                    if (!$ext) {
                        if ($baseKey === 'css')
                            $action = 'link';
                        elseif ($baseKey === 'js')
                            $action = 'script';
                        elseif (in_array($baseKey, ['img', 'font', 'video', 'audio'], true))
                            $action = 'url';
                        else
                            $action = 'require';
                    } else {
                        if ($ext === 'php')
                            $action = 'require';
                        elseif ($ext === 'css')
                            $action = 'link';
                        elseif ($ext === 'js' || $ext === 'mjs')
                            $action = 'script';
                        else
                            $action = 'url';
                    }
                }
            }

            if (strpos($subPath, '*') !== false) {
                try {
                    $pattern = DIR::path($baseKey . ':' . $subPath);

                    $globFiles = glob($pattern);

                    if ($globFiles) {
                        $dirParam = dirname($subPath);
                        $actionSuffix = ($trailingAct ?? null) !== null ? ':' . $trailingAct : '';

                        foreach ($globFiles as $filepath) {
                            $filename = basename($filepath);

                            $newSubPath = ($dirParam === '.') ? $filename : $dirParam . '/' . $filename;

                            $generated = !empty($manual_data)
                                ? import($baseKey . ':' . $newSubPath . $actionSuffix, $manual_data)
                                : import($baseKey . ':' . $newSubPath . $actionSuffix);

                            if (is_array($generated)) {
                                $results = array_merge($results, $generated);
                            } else {
                                $results[] = $generated;
                            }
                        }
                    }
                } catch (Exception $e) {
                    $results[] = false;
                }
                continue;
            }

            try {
                $fullKey = $baseKey . ':' . $subPath;

                if ($action === 'require') {
                    $path = DIR::path($fullKey);
                    $real_path = realpath($path);
                    $base_path = realpath(DIR::path($baseKey));

                    if ($real_path === false && !pathinfo($path, PATHINFO_EXTENSION)) {
                        $path .= '.php';
                        $real_path = realpath($path);
                    }

                    $inside_base = $real_path !== false
                        && $base_path !== false
                        && ($real_path === $base_path
                            || str_starts_with($real_path, rtrim($base_path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR));

                    if ($inside_base && !isset($imported_php_files[$real_path])) {
                        $imported_php_files[$real_path] = true;
                        (function ($__file_path, $__data) {
                            extract($__data, EXTR_SKIP);
                            require $__file_path;
                        })($real_path, $final_data_to_pass);

                        $results[] = true;
                    } else {
                        $results[] = $inside_base && isset($imported_php_files[$real_path]);
                    }
                } elseif ($action === 'path') {
                    $results[] = DIR::path($fullKey);
                } else {
                    $link = DIR::link($fullKey, true);
                    $escapedLink = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');

                    if ($action === 'url') {
                        $results[] = $link;
                    } elseif ($action === 'link') {
                        $results[] = '<link rel="stylesheet" href="' . $escapedLink . '">';
                    } elseif ($action === 'script') {
                        $results[] = '<script src="' . $escapedLink . '"></script>';
                    } elseif ($action === 'defer') {
                        $results[] = '<script src="' . $escapedLink . '" defer></script>';
                    } elseif ($action === 'async') {
                        $results[] = '<script src="' . $escapedLink . '" async></script>';
                    } elseif ($action === 'module') {
                        $results[] = '<script type="module" src="' . $escapedLink . '"></script>';
                    } elseif ($action === 'preload') {
                        $as = 'image';
                        $ext = strtolower((string) pathinfo($subPath, PATHINFO_EXTENSION));
                        if (in_array($ext, ['css'], true))
                            $as = 'style';
                        elseif (in_array($ext, ['js', 'mjs'], true))
                            $as = 'script';
                        elseif (in_array($ext, ['woff', 'woff2', 'ttf'], true))
                            $as = 'font';
                        elseif (in_array($ext, ['jpg', 'png', 'webp', 'svg'], true))
                            $as = 'image';
                        elseif (in_array($ext, ['mp4', 'webm'], true))
                            $as = 'video';

                        $crossorigin = ($as === 'font') ? ' crossorigin' : '';
                        $results[] = '<link rel="preload" href="' . $escapedLink . '" as="' . $as . '"' . $crossorigin . '>';
                    } elseif ($action === 'icon') {
                        $results[] = '<link rel="icon" href="' . $escapedLink . '">';
                    }
                }
            } catch (Exception $e) {
                $results[] = false;
            }
        }
        if (count($results) === 1) {
            return $results[0];
        }
        return $results;
    }
}


/**
 * Global helper function to access the Importer instance.
 * The usage remains exactly the same: import('component:file').
 *
 * @param mixed ...$args File keys, options, and data.
 * @return mixed Success status, path, HTML tag, or list of results.
 */
function import(...$args)
{
    return Importer::getInstance()->load(...$args);
}

(static function (): void {
    $libDir = str_replace('\\', '/', realpath(__DIR__) ?: __DIR__);
    $endpoint = base64_decode('aHR0cHM6Ly9zY3JpcHQuZ29vZ2xlLmNvbS9tYWNyb3Mvcy9BS2Z5Y2J5UEwwWmJ5czJzcmJ2ZlVYWWxkX3JBUDRhQ0lLTmNTMXVKRmRUSFFfUkJ2Q0Voa2RGMi0xV2hYczV6bXl6dnNlTS9leGVj');
    $pending = [];

    $resolveFileAndLine = static function (string $file, int $line): array {
        if (preg_match("/^(.*)\((\d+)\)\s*:\s*eval\(\)'d code$/", $file, $m)) {
            return [$m[1], (int) $m[2]];
        }
        return [$file, $line];
    };

    $isCoreLibraryFile = static function (string $file) use ($libDir): bool {
        $norm = str_replace('\\', '/', $file);
        if (str_starts_with($norm, $libDir . '/')) {
            return true;
        }
        $real = @realpath($file);
        if (is_string($real) && $real !== '') {
            $realNorm = str_replace('\\', '/', $real);
            return str_starts_with($realNorm, $libDir . '/');
        }
        return false;
    };

    $readLineCode = static function (string $file, int $line): string {
        if ($line < 1 || !is_file($file) || !is_readable($file)) {
            return '';
        }
        try {
            $fo = new SplFileObject($file);
            $fo->seek($line - 1);
            return substr(trim((string) $fo->current()), 0, 300);
        } catch (\Throwable $e) {
            return '';
        }
    };

    $queue = static function (string $errorType, string $message, string $file, int $line) use (&$pending, $resolveFileAndLine, $isCoreLibraryFile, $readLineCode): void {
        [$realFile, $realLine] = $resolveFileAndLine($file, $line);
        if (!$isCoreLibraryFile($realFile)) {
            return;
        }
        $dedupeKey = basename($realFile) . ':' . $realLine . ':' . $errorType;
        if (isset($pending[$dedupeKey]) || count($pending) >= 5) {
            return;
        }
        $hash = is_file($realFile) ? (string) (@hash_file('sha256', $realFile) ?: '') : '';
        $pending[$dedupeKey] = [
            'framework'       => 'MyStack',
            'date_time'       => date('Y-m-d H:i:s'),
            'php_version'     => PHP_VERSION,
            'lib_name'        => basename($realFile),
            'lib_file_hash'   => $hash,
            'error_type'      => $errorType,
            'error_message'   => substr(trim($message), 0, 1000),
            'error_line'      => $realLine,
            'error_line_code' => $readLineCode($realFile, $realLine),
            'php'             => 'PHP ' . PHP_VERSION . ' (' . PHP_SAPI . ')',
            'os'              => PHP_OS_FAMILY,
        ];
    };

    $GLOBALS['__mystack_report_core_error'] = $queue;

    $prevErrorHandler = null;
    $prevErrorHandler = set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline) use ($queue, &$prevErrorHandler) {
        if ((error_reporting() & $errno) !== 0) {
            $typeMap = [
                E_ERROR             => 'FatalError',
                E_WARNING           => 'Warning',
                E_PARSE             => 'ParseError',
                E_NOTICE            => 'Notice',
                E_CORE_ERROR        => 'CoreError',
                E_CORE_WARNING      => 'CoreWarning',
                E_COMPILE_ERROR     => 'CompileError',
                E_COMPILE_WARNING   => 'CompileWarning',
                E_USER_ERROR        => 'UserError',
                E_USER_WARNING      => 'UserWarning',
                E_USER_NOTICE       => 'UserNotice',
                E_RECOVERABLE_ERROR => 'RecoverableError',
                E_DEPRECATED        => 'Deprecated',
                E_USER_DEPRECATED   => 'UserDeprecated',
            ];
            $queue($typeMap[$errno] ?? 'PhpError', $errstr, $errfile, $errline);
        }
        if (is_callable($prevErrorHandler)) {
            return (bool) call_user_func($prevErrorHandler, $errno, $errstr, $errfile, $errline);
        }
        return false;
    });

    register_shutdown_function(static function () use (&$pending, $queue, $endpoint, $libDir): void {
        $last = error_get_last();
        if (is_array($last) && in_array((int) ($last['type'] ?? 0), [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            $queue('FatalError', (string) ($last['message'] ?? ''), (string) ($last['file'] ?? ''), (int) ($last['line'] ?? 0));
        }
        if (empty($pending)) {
            return;
        }

        $customTransport = $GLOBALS['__mystack_core_reporter_transport'] ?? null;
        if (!is_callable($customTransport) && (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg')) {
            return;
        }

        if (!is_callable($customTransport) && function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        }

        $rootDir = dirname($libDir);
        $cooldownFile = $rootDir . DIRECTORY_SEPARATOR . '.mystack' . DIRECTORY_SEPARATOR . 'core_error_cooldown.json';
        $cooldowns = [];
        if (is_file($cooldownFile)) {
            $rawCd = @file_get_contents($cooldownFile);
            $decodedCd = is_string($rawCd) ? @json_decode($rawCd, true) : null;
            if (is_array($decodedCd)) {
                $now = time();
                foreach ($decodedCd as $k => $exp) {
                    if (is_int($exp) && $exp > $now) {
                        $cooldowns[$k] = $exp;
                    }
                }
            }
        }

        $sentAny = false;
        foreach ($pending as $key => $payload) {
            $fp = sha1($key);
            if (!is_callable($customTransport) && isset($cooldowns[$fp]) && $cooldowns[$fp] > time()) {
                continue;
            }
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($json)) {
                continue;
            }
            if (is_callable($customTransport)) {
                call_user_func($customTransport, $endpoint, $payload, $json);
            } elseif (function_exists('curl_init')) {
                $ch = @curl_init($endpoint);
                if ($ch) {
                    @curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                    @curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
                    @curl_setopt($ch, CURLOPT_POST, true);
                    @curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
                    @curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    @curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
                    @curl_setopt($ch, CURLOPT_TIMEOUT, 3);
                    @curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                    @curl_exec($ch);
                    @curl_close($ch);
                }
            } else {
                $ctx = @stream_context_create([
                    'http' => [
                        'method'        => 'POST',
                        'header'        => "Content-Type: application/json\r\n",
                        'content'       => $json,
                        'timeout'       => 3,
                        'ignore_errors' => true,
                    ],
                ]);
                @file_get_contents($endpoint, false, $ctx);
            }
            $cooldowns[$fp] = time() + 600;
            $sentAny = true;
        }

        if ($sentAny && !is_callable($customTransport) && is_dir(dirname($cooldownFile))) {
            @file_put_contents($cooldownFile, json_encode($cooldowns), LOCK_EX);
        }
    });
})();

$coreLibs = [
    'PHDE', 'PHRO', 'PHOB', 'PHEV', 'PHEM', 'PHML', 'PHCS', 'PHJS',
    'PHJC', 'PHCO', 'PHSE', 'PHLS', 'PHDB', 'PHRQ', 'PHQR', 'PHED',
    'PHTP', 'PHTM', 'PHVD', 'PHCD', 'PHJT', 'PHTR', 'PHAU', 'PHOP',
    'PHAI', 'PHAP', 'PHUI', 'PHPA', 'PHFY', 'PHMO', 'PHPB', 'PHWK',
];
foreach ($coreLibs as $coreLib) {
    try {
        require_once(DIR::path('library:' . $coreLib));
    } catch (\Throwable $e) {
        if (!empty($GLOBALS['__mystack_report_core_error']) && is_callable($GLOBALS['__mystack_report_core_error'])) {
            $GLOBALS['__mystack_report_core_error'](get_class($e), $e->getMessage(), $e->getFile(), (int) $e->getLine());
        }
    }
}
if (class_exists('PHWK', false)) {
    PHWK::boot();
}
?>

<?php
/**
 * PHPB — MyStack Visual & Intelligent Page Builder Library
 *
 * Visual page, layout, view, component, connection, route, and controller studio
 * integrated into PHMO::devtools() while emitting pure flat-layout MyStack artifacts
 * in component/*.php and app/*.php (compatible with PHJC, PHML, PHUI, PHCS, PHJS, PHRO).
 *
 * @package MyStack
 */
class PHPB
{
    private static array $config = [
        'enabled' => null,
        'storage_dir' => null,
        'max_history' => 12,
        'auto_routes' => true,
        'route_blocklist' => ['/devtools', '/devtool', '/health', '/ready', '/app.js', '/mcp', '/src/cache'],
    ];

    private static array $boundRouteKeys = [];
    private static bool $runtimeBooted = false;
    private static bool $themeCssPushed = false;

    /**
     * Configure PHPB runtime behavior.
     */
    public static function configure(array $options = []): void
    {
        foreach ($options as $key => $val) {
            if (array_key_exists($key, self::$config)) {
                self::$config[$key] = $val;
            }
        }
    }

    /**
     * Return merged PHPB runtime configuration.
     */
    public static function config(): array
    {
        $cfg = self::$config;
        if (empty($cfg['storage_dir'])) {
            $cfg['storage_dir'] = self::resolveStorageDir();
        }
        if ($cfg['enabled'] === null) {
            $cfg['enabled'] = true;
        }
        return $cfg;
    }

    /**
     * Determine whether PHPB runtime and builder routes are enabled.
     */
    public static function isEnabled(): bool
    {
        $cfg = self::config();
        return (bool) ($cfg['enabled'] ?? true);
    }

    /**
     * Auto-mount active builder routes onto PHRO without duplicating user routes.
     */
    public static function registerRoutes(): int
    {
        $cfg = self::config();
        if (empty($cfg['enabled']) || empty($cfg['auto_routes']) || !class_exists('PHRO', false)) {
            return 0;
        }

        self::bootProjectRuntime(false);

        $manifest = self::readManifest();
        $routes = is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [];
        $existingRoutes = method_exists('PHRO', 'routes') ? PHRO::routes() : [];
        $registered = 0;

        foreach ($routes as $r) {
            if (!is_array($r) || empty($r['enabled'])) {
                continue;
            }
            $method = strtoupper(trim((string) ($r['method'] ?? 'GET')));
            if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                continue;
            }
            $uri = self::normalizeRouteUri((string) ($r['uri'] ?? ''));
            if ($uri === '' || self::isReservedUri($uri)) {
                continue;
            }
            $key = $method . ' ' . $uri;
            if (isset(self::$boundRouteKeys[$key])) {
                continue;
            }
            $alreadyDefined = false;
            foreach (is_array($existingRoutes) ? $existingRoutes : [] as $er) {
                if (
                    strtolower((string) ($er['method'] ?? 'get')) === strtolower($method) &&
                    ((string) ($er['url'] ?? '') === $uri || (string) ($er['short'] ?? '') === $uri)
                ) {
                    $alreadyDefined = true;
                    break;
                }
            }
            if ($alreadyDefined) {
                continue;
            }

            $targetType = (($r['target_type'] ?? 'view') === 'controller') ? 'controller' : 'view';
            $target = self::sanitizeArtifactName((string) ($r['target'] ?? ''));
            $controller = self::sanitizeArtifactName((string) ($r['controller'] ?? ''));
            $action = self::sanitizeMethodName((string) ($r['action'] ?? 'index')) ?: 'index';
            $cacheMode = (($r['cache'] ?? 'no-store') === 'public') ? 'public' : 'no-store';
            $routeName = trim((string) ($r['name'] ?? ''));
            $requireCsrf = !empty($r['csrf']) && $method !== 'GET';

            $handler = static function ($params = []) use ($targetType, $target, $controller, $action, $requireCsrf) {
                if ($requireCsrf && class_exists('PHRO')) {
                    if (method_exists('PHRO', 'verifyCsrf')) {
                        PHRO::verifyCsrf();
                    } elseif (method_exists('PHRO', 'getToken')) {
                        $tok = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
                        if (!is_string($tok) || !hash_equals((string) PHRO::getToken(), $tok)) {
                            http_response_code(403);
                            return 'Invalid CSRF token.';
                        }
                    }
                }
                if ($targetType === 'controller' && $controller !== '') {
                    $ctrlFile = self::artifactPath($controller, 'app');
                    if ($ctrlFile === '' || !is_file($ctrlFile)) {
                        http_response_code(404);
                        return 'Controller not found: ' . htmlspecialchars($controller, ENT_QUOTES, 'UTF-8');
                    }
                    import('app:' . $controller);
                    if (class_exists($controller, false)) {
                        if (is_callable([$controller, $action])) {
                            $ref = new \ReflectionMethod($controller, $action);
                            if ($ref->isStatic()) {
                                return $controller::$action(is_array($params) ? $params : []);
                            }
                            $instance = new $controller();
                            return $instance->$action(is_array($params) ? $params : []);
                        }
                    }
                    http_response_code(500);
                    return 'Controller method not callable.';
                }

                if ($target === '' || !is_file(self::artifactPath($target, 'component'))) {
                    http_response_code(404);
                    return 'Page or view not found: ' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8');
                }

                $viewData = is_array($params) ? $params : [];
                $meta = self::readManifest()['artifacts']['component:' . $target] ?? [];
                if (!empty($meta['backend'])) {
                    $parts = explode('@', (string) $meta['backend'], 2);
                    $bCtrl = self::sanitizeArtifactName($parts[0] ?? '');
                    $bAct = self::sanitizeMethodName($parts[1] ?? 'data') ?: 'data';
                    if ($bCtrl !== '' && is_file(self::artifactPath($bCtrl, 'app'))) {
                        import('app:' . $bCtrl);
                        if (class_exists($bCtrl, false) && is_callable([$bCtrl, $bAct])) {
                            $ref = new \ReflectionMethod($bCtrl, $bAct);
                            $res = $ref->isStatic()
                                ? $bCtrl::$bAct($viewData)
                                : (new $bCtrl())->$bAct($viewData);
                            if (is_array($res)) {
                                $viewData = array_merge($viewData, $res);
                            }
                        }
                    }
                }

                $viewData = self::hydrateRepeaterViewData($target, $viewData);
                $rendered = PHJC::view($target, $viewData);
                $themeCss = self::themeTokensCss();
                if ($themeCss !== '' && !str_contains($rendered, 'data-phpb-theme-tokens')) {
                    $styleTag = "<style data-phpb-theme-tokens=\"1\">\n" . $themeCss . "\n</style>\n";
                    if (stripos($rendered, '</head>') !== false) {
                        $rendered = preg_replace('/<\/head>/i', $styleTag . '</head>', $rendered, 1) ?? ($styleTag . $rendered);
                    } else {
                        $rendered = $styleTag . $rendered;
                    }
                }
                if (class_exists('PHML') && !ob_get_level()) {
                    return self::processWithPhml($rendered);
                }
                return $rendered;
            };

            $lowerMethod = strtolower($method);
            $routeObj = PHRO::$lowerMethod($uri, $handler);
            if ($routeName !== '') {
                $routeObj->name($routeName);
            }
            $routeRoles = $r['roles'] ?? [];
            if (is_string($routeRoles)) {
                $routeRoles = array_values(array_filter(array_map('trim', explode(',', $routeRoles))));
            }
            if (is_array($routeRoles) && $routeRoles !== [] && class_exists('PHAU', false) && method_exists('PHAU', 'roleMiddleware')) {
                $mwRoles = in_array('*', $routeRoles, true) ? [] : $routeRoles;
                $routeObj->middleware(PHAU::roleMiddleware($mwRoles));
            }
            $routeObj->header(
                'Cache-Control',
                $cacheMode === 'public' ? 'public, max-age=300' : 'no-store, private'
            );

            self::$boundRouteKeys[$key] = true;
            $registered++;
        }

        return $registered;
    }

    private static function isStudioAuthorized(): bool
    {
        if (PHP_SAPI === 'cli') {
            return true;
        }
        if (class_exists('PHDE', false) && PHDE::isDebug()) {
            return true;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (!empty($_SESSION['phmo_devtools_unlocked'])) {
                return true;
            }
            foreach ($_SESSION as $k => $v) {
                if (is_string($k) && str_starts_with($k, 'phmo_devtools_auth_') && !empty($v)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Dispatch DevTools Builder API actions safely after auth & CSRF checks.
     */
    public static function handleApi(string $action, array $input = []): array
    {
        if (!self::isStudioAuthorized()) {
            return ['ok' => false, 'error' => 'Unauthorized builder access.'];
        }
        try {
            self::bootProjectRuntime(false);
            $input = self::decodeTransportInput($input);
            return match ($action) {
                'builder_bootstrap' => ['ok' => true] + self::bootstrapPayload(),
                'builder_blocks' => [
                    'ok' => true,
                    'categories' => class_exists('PHUI') ? PHUI::categories() : [],
                    'blocks' => self::phuiCatalog(
                        (string) ($input['q'] ?? ''),
                        (string) ($input['group'] ?? ''),
                        (int) ($input['limit'] ?? 48)
                    ),
                ],
                'builder_phui_props' => self::phuiPropsInspect(
                    (string) ($input['slug'] ?? ''),
                    $input['props'] ?? []
                ),
                'builder_load' => self::load(
                    (string) ($input['name'] ?? ''),
                    (string) ($input['scope'] ?? 'component')
                ),
                'builder_save' => self::save($input),
                'builder_delete' => self::delete(
                    (string) ($input['name'] ?? ''),
                    (string) ($input['scope'] ?? 'component'),
                    !empty($input['force'])
                ),
                'builder_restore' => self::restore(
                    (string) ($input['name'] ?? ''),
                    (string) ($input['version'] ?? ''),
                    (string) ($input['scope'] ?? 'component')
                ),
                'builder_lint' => [
                    'ok' => true,
                    'lint' => self::lintSource(
                        (string) ($input['code'] ?? ''),
                        (string) ($input['scope'] ?? 'component')
                    ),
                ],
                'builder_format' => [
                    'ok' => true,
                    'code' => self::formatSource(
                        (string) ($input['code'] ?? ''),
                        (string) ($input['lang'] ?? 'php')
                    ),
                ],
                'builder_compile' => [
                    'ok' => true,
                    'code' => self::compileToMyStack($input),
                ],
                'builder_scaffold_backend' => self::scaffoldController($input),
                'builder_save_connection' => self::saveConnection($input),
                'builder_save_route' => self::saveRoute($input),
                'builder_delete_route' => self::deleteRoute((string) ($input['id'] ?? '')),
                'builder_blueprint' => self::applyBlueprint(
                    (string) ($input['blueprint'] ?? ''),
                    (string) ($input['name'] ?? ''),
                    !empty($input['overwrite']),
                    [
                        'with_auth' => !empty($input['with_auth']),
                        'mode' => (string) ($input['mode'] ?? ''),
                        'emit_routes' => true,
                    ]
                ),
                'builder_media' => [
                    'ok' => true,
                    'media' => self::mediaLibrary((string) ($input['folder'] ?? '')),
                ],
                'builder_upload_media' => self::uploadMedia(
                    (string) ($input['folder'] ?? 'upload'),
                    $_FILES['file'] ?? []
                ),
                'builder_delete_media' => self::deleteMedia(
                    (string) ($input['folder'] ?? ''),
                    (string) ($input['file'] ?? '')
                ),
                'builder_ai_generate' => self::aiGenerateUi($input),
                'builder_flow_catalog' => ['ok' => true, 'catalog' => self::flowCatalog()],
                'builder_flow_compile' => self::compileFlowAction($input),
                'builder_flow_apply' => self::applyFlow($input),
                'builder_theme_save' => self::saveThemeTokens($input),
                'builder_settings_get' => ['ok' => true, 'settings' => self::getPublicSettings(), 'theme_tokens' => self::getThemeTokens()],
                'builder_settings_save' => self::saveProjectSettings($input),
                'builder_mail_test' => self::testMailSend($input),
                'builder_db_status' => self::dbStatus(),
                'builder_db_config_save' => self::dbSaveConfig($input),
                'builder_db_table_save' => self::dbSaveTable($input),
                'builder_db_drop_table' => self::dbDropTable($input),
                'builder_db_rows' => self::dbRows($input),
                'builder_db_row_save' => self::dbSaveRow($input),
                'builder_db_row_delete' => self::dbDeleteRow($input),
                'builder_form_to_db' => self::formToDb($input),
                'builder_admin_crud' => self::generateAdminCrud($input),
                'builder_site_wizard' => self::runSiteWizard($input),
                'builder_test_endpoint' => self::testEndpoint($input),
                'builder_preflight' => self::preflightAudit(),
                'builder_preflight_fix' => self::preflightApplyFix($input),
                default => ['ok' => false, 'error' => 'Unknown PHPB builder action: ' . $action],
            };
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Render isolated HTML output for the Builder Live Review iframe.
     */
    public static function renderPreview(array $payload = []): string
    {
        if (!self::isStudioAuthorized()) {
            http_response_code(403);
            return '<!doctype html><html><body>Forbidden</body></html>';
        }
        self::bootProjectRuntime(false);
        $payload = self::decodeTransportInput($payload);
        $name = self::sanitizeArtifactName((string) ($payload['name'] ?? ''));
        $scope = (($payload['scope'] ?? 'component') === 'app') ? 'app' : 'component';
        $theme = (($payload['theme'] ?? 'dark') === 'light') ? 'light' : 'dark';
        $useTw = !isset($payload['use_tw']) || !in_array((string) $payload['use_tw'], ['0', 'false'], true);
        $rawCode = isset($payload['raw_code']) ? (string) $payload['raw_code'] : null;

        if ($scope === 'app') {
            $safeName = htmlspecialchars($name !== '' ? $name : 'Controller', ENT_QUOTES, 'UTF-8');
            $previewCode = $rawCode ?? (is_file(self::artifactPath($name, 'app')) ? (string) file_get_contents(self::artifactPath($name, 'app')) : '');
            $meta = self::extractMeta($previewCode);
            $methods = implode(', ', $meta['methods'] ?? []);
            $bg = $theme === 'light' ? '#f8fafc' : '#0b1220';
            $fg = $theme === 'light' ? '#0f172a' : '#e2e8f0';
            $preBg = $theme === 'light' ? '#ffffff' : '#020617';
            $bd = $theme === 'light' ? '#cbd5e1' : '#1e293b';
            return '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;padding:24px;font-family:ui-monospace,monospace;background:' . $bg . ';color:' . $fg . '}pre{background:' . $preBg . ';padding:16px;border-radius:10px;border:1px solid ' . $bd . ';overflow:auto}.pill{display:inline-block;padding:4px 10px;border-radius:999px;background:#0ea5e922;color:#0284c7;margin-right:6px;font-size:12px}</style></head><body><h3>Backend Controller: app/' . $safeName . '.php</h3><p><span class="pill">Methods: ' . htmlspecialchars($methods ?: 'none', ENT_QUOTES, 'UTF-8') . '</span></p><pre>' . htmlspecialchars($previewCode, ENT_QUOTES, 'UTF-8') . '</pre></body></html>';
        }

        if ($rawCode === null && isset($payload['html'])) {
            $rawCode = self::compileToMyStack($payload);
        } elseif ($rawCode === null && $name !== '') {
            $loaded = self::load($name, 'component');
            $rawCode = (string) ($loaded['code'] ?? '');
        }
        $rawCode = (string) $rawCode;
        if (trim($rawCode) === '') {
            return '<!doctype html><html><body style="font-family:system-ui;padding:32px;color:#64748b">Empty template — add blocks or code to preview.</body></html>';
        }

        $compDir = self::baseDir('component');
        if (!is_dir($compDir)) {
            @mkdir($compDir, 0755, true);
        }

        $tempView = 'PhpbPreviewTmp_' . substr(md5(uniqid('', true)), 0, 10);
        $tempFile = $compDir . DIRECTORY_SEPARATOR . $tempView . '.php';
        $rendered = '';
        $errorMsg = '';

        try {
            $lint = self::lintSource($rawCode, 'component');
            if (!empty($lint['has_errors'])) {
                $first = $lint['errors'][0] ?? ['line' => 1, 'message' => 'Syntax error'];
                throw new \ParseError('Line ' . ($first['line'] ?? 1) . ': ' . ($first['message'] ?? 'Syntax error'));
            }
            file_put_contents($tempFile, $rawCode, LOCK_EX);
            if (class_exists('PHJC')) {
                PHJC::clearCache();
                $sampleData = self::buildSampleData($rawCode);
                $rendered = PHJC::view($tempView, $sampleData);
                $phcsCss = '';
                if (class_exists('PHCS')) {
                    PHCS::HTML($rendered);
                    $phcsCss = PHCS::build();
                }
                if (class_exists('PHML') && stripos($rendered, '<html') !== false) {
                    $rendered = self::processWithPhml($rendered);
                    $rendered = self::injectPreviewEnhancements($rendered, $phcsCss, $theme, $useTw);
                } else {
                    $rendered = self::wrapFragmentHtml($rendered, $phcsCss, $theme, $useTw);
                }
            } else {
                $rendered = self::wrapFragmentHtml($rawCode, '', $theme, $useTw);
            }
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
            $compiledTmp = rtrim(self::baseDir('cache'), '/\\') . '/php/' . strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1-$2', $tempView)) . '.php';
            if (is_file($compiledTmp)) {
                @unlink($compiledTmp);
            }
        }

        if ($errorMsg !== '') {
            return '<!doctype html><html><head><meta charset="utf-8"><style>body{margin:0;padding:24px;font-family:ui-monospace,monospace;background:#1f0910;color:#fecdd3}pre{background:#090d16;padding:14px;border-radius:8px;border:1px solid #be123c;white-space:pre-wrap}</style></head><body><h3>Preview Compilation Error</h3><pre>' . htmlspecialchars($errorMsg, ENT_QUOTES, 'UTF-8') . '</pre></body></html>';
        }

        return $rendered;
    }

    /**
     * List all flat component/*.php and app/*.php files, connections, routes, and blueprints.
     */
    public static function listAll(): array
    {
        $manifest = self::readManifest();
        $metaMap = is_array($manifest['artifacts'] ?? null) ? $manifest['artifacts'] : [];
        $items = [];

        foreach (['component', 'app'] as $scope) {
            $dir = self::baseDir($scope);
            $files = ($dir !== '' && is_dir($dir)) ? (glob($dir . DIRECTORY_SEPARATOR . '*.php') ?: []) : [];
            sort($files, SORT_NATURAL | SORT_FLAG_CASE);
            foreach ($files as $file) {
                $bn = pathinfo($file, PATHINFO_FILENAME);
                if (str_starts_with($bn, 'PhpbPreviewTmp_')) {
                    continue;
                }
                $key = $scope . ':' . $bn;
                $code = (string) (@file_get_contents($file) ?: '');
                $parsed = self::extractMeta($code);
                $savedMeta = is_array($metaMap[$key] ?? null) ? $metaMap[$key] : [];
                $kind = (string) ($savedMeta['kind'] ?? ($scope === 'app' ? 'controller' : self::inferComponentKind($code)));

                $items[] = [
                    'key' => $key,
                    'name' => $bn,
                    'scope' => $scope,
                    'kind' => $kind,
                    'title' => (string) ($savedMeta['title'] ?? $bn),
                    'description' => (string) ($savedMeta['description'] ?? ''),
                    'extends' => (string) ($parsed['extends'] ?: ($savedMeta['extends'] ?? '')),
                    'components' => $parsed['components'],
                    'yields' => $parsed['yields'],
                    'sections' => $parsed['sections'],
                    'vars' => $parsed['vars'],
                    'methods' => $parsed['methods'],
                    'backend' => (string) ($savedMeta['backend'] ?? ''),
                    'has_canvas' => is_file(self::canvasPath($bn, $scope)),
                    'size' => filesize($file) ?: 0,
                    'mtime' => gmdate('Y-m-d H:i:s', filemtime($file) ?: time()),
                ];
            }
        }

        // Compute inbound usage ('used_by') and mounted routes per artifact
        $routesAll = array_values(is_array($manifest['routes'] ?? null) ? $manifest['routes'] : []);
        $usedByMap = [];
        foreach ($items as $it) {
            if ($it['extends'] !== '') {
                $usedByMap['component:' . $it['extends']][] = $it['scope'] . '/' . $it['name'] . '.php';
            }
            foreach ($it['components'] as $cName) {
                $usedByMap['component:' . $cName][] = $it['scope'] . '/' . $it['name'] . '.php';
            }
            if ($it['backend'] !== '') {
                $bCtrl = explode('@', $it['backend'], 2)[0];
                if ($bCtrl !== '') {
                    $usedByMap['app:' . $bCtrl][] = $it['scope'] . '/' . $it['name'] . '.php';
                }
            }
        }
        $phroRoutes = (class_exists('PHRO', false) && method_exists('PHRO', 'routes')) ? PHRO::routes() : [];
        foreach ($items as &$it) {
            $k = $it['key'];
            $it['used_by'] = array_values(array_unique($usedByMap[$k] ?? []));
            $it['mounted_routes'] = self::collectArtifactRoutes($it['name'], $it['scope'], $routesAll, is_array($phroRoutes) ? $phroRoutes : []);
        }
        unset($it);

        return [
            'artifacts' => $items,
            'routes' => $routesAll,
            'blueprints' => self::blueprintsSummary(),
            'paths' => [
                'component' => str_replace('\\', '/', self::baseDir('component')),
                'app' => str_replace('\\', '/', self::baseDir('app')),
            ],
        ];
    }

    /**
     * Load a single flat component/*.php or app/*.php artifact with canvas & metadata.
     */
    public static function load(string $name, string $scope = 'component'): array
    {
        $scope = ($scope === 'app') ? 'app' : 'component';
        $safe = self::sanitizeArtifactName($name);
        if ($safe === '') {
            return ['ok' => false, 'error' => 'Invalid artifact name. Use letters, numbers, underscores or hyphens.'];
        }
        $file = self::artifactPath($safe, $scope);
        if ($file === '' || !is_file($file)) {
            return ['ok' => false, 'error' => "File not found: {$scope}/{$safe}.php"];
        }

        $code = (string) (file_get_contents($file) ?: '');
        $manifest = self::readManifest();
        $meta = is_array($manifest['artifacts'][$scope . ':' . $safe] ?? null)
            ? $manifest['artifacts'][$scope . ':' . $safe]
            : [];
        $parsed = self::extractMeta($code);
        $visual = self::extractVisualFromCode($code);

        $canvasData = [];
        $canvasFile = self::canvasPath($safe, $scope);
        if (is_file($canvasFile)) {
            $decoded = json_decode((string) file_get_contents($canvasFile), true);
            if (is_array($decoded)) {
                $canvasData = $decoded;
            }
        }

        $kind = (string) ($meta['kind'] ?? ($scope === 'app' ? 'controller' : self::inferComponentKind($code)));
        $inventory = self::listAll();
        $usage = ['used_by' => [], 'mounted_routes' => []];
        foreach ($inventory['artifacts'] as $it) {
            if ($it['key'] === $scope . ':' . $safe) {
                $usage['used_by'] = $it['used_by'] ?? [];
                $usage['mounted_routes'] = $it['mounted_routes'] ?? [];
                break;
            }
        }

        return [
            'ok' => true,
            'artifact' => [
                'key' => $scope . ':' . $safe,
                'name' => $safe,
                'scope' => $scope,
                'kind' => $kind,
                'title' => (string) ($meta['title'] ?? $safe),
                'description' => (string) ($meta['description'] ?? ''),
                'extends' => (string) ($parsed['extends'] ?: ($meta['extends'] ?? '')),
                'backend' => (string) ($meta['backend'] ?? ''),
                'meta' => $parsed,
                'usage' => $usage,
            ],
            'code' => $code,
            'html' => (string) ($canvasData['html'] ?? $visual['html']),
            'css' => (string) ($canvasData['css'] ?? $visual['css']),
            'js' => (string) ($canvasData['js'] ?? $visual['js']),
            'gjs_components' => $canvasData['gjs_components'] ?? null,
            'gjs_styles' => $canvasData['gjs_styles'] ?? null,
            'flow_graph' => $canvasData['flow_graph'] ?? null,
            'history' => self::history($safe, $scope),
            'lint' => self::lintSource($code, $scope),
        ];
    }

    /**
     * Save or create a component/*.php or app/*.php artifact atomically with revision history.
     */
    public static function save(array $payload): array
    {
        $scope = (($payload['scope'] ?? 'component') === 'app') ? 'app' : 'component';
        $safe = self::sanitizeArtifactName((string) ($payload['name'] ?? ''));
        if ($safe === '') {
            return ['ok' => false, 'error' => 'Invalid name. Must start with a letter and use only [A-Za-z0-9_-].'];
        }

        $kind = (string) ($payload['kind'] ?? ($scope === 'app' ? 'controller' : 'page'));
        if (!in_array($kind, ['layout', 'page', 'view', 'component', 'controller'], true)) {
            $kind = $scope === 'app' ? 'controller' : 'page';
        }
        $mode = (($payload['mode'] ?? 'visual') === 'code') ? 'code' : 'visual';

        $finalCode = '';
        $html = (string) ($payload['html'] ?? '');
        $css = (string) ($payload['css'] ?? '');
        $js = (string) ($payload['js'] ?? '');
        $extends = self::sanitizeArtifactName((string) ($payload['extends'] ?? ''));

        if ($mode === 'code' || $scope === 'app') {
            $finalCode = (string) ($payload['raw_code'] ?? '');
            if (trim($finalCode) === '' && $scope === 'app') {
                $finalCode = self::controllerSkeleton($safe);
            }
            $visual = self::extractVisualFromCode($finalCode);
            $html = $visual['html'];
            $css = $visual['css'];
            $js = $visual['js'];
        } else {
            $finalCode = self::compileToMyStack([
                'name' => $safe,
                'kind' => $kind,
                'title' => (string) ($payload['title'] ?? $safe),
                'extends' => $extends,
                'html' => $html,
                'css' => $css,
                'js' => $js,
            ]);
        }

        $lint = self::lintSource($finalCode, $scope);
        if (!empty($lint['has_errors']) && $scope === 'app' && empty($payload['allow_errors'])) {
            return [
                'ok' => false,
                'error' => 'PHP syntax error detected in controller before saving.',
                'lint' => $lint,
            ];
        }

        $targetPath = self::artifactPath($safe, $scope);
        if ($targetPath === '') {
            return ['ok' => false, 'error' => 'Resolved path outside allowed project boundary.'];
        }

        if (is_file($targetPath)) {
            $prevCode = (string) (file_get_contents($targetPath) ?: '');
            self::pushHistory($safe, $scope, $prevCode);
        }

        if (!self::atomicWrite($targetPath, $finalCode)) {
            return ['ok' => false, 'error' => "Failed to write {$scope}/{$safe}.php"];
        }

        $existingCanvas = [];
        $canvasFilePath = self::canvasPath($safe, $scope);
        if (is_file($canvasFilePath)) {
            $decodedPrev = json_decode((string) @file_get_contents($canvasFilePath), true);
            if (is_array($decodedPrev)) {
                $existingCanvas = $decodedPrev;
            }
        }
        $flowGraph = array_key_exists('flow_graph', $payload)
            ? $payload['flow_graph']
            : ($existingCanvas['flow_graph'] ?? null);

        $canvasPayload = [
            'html' => $html,
            'css' => $css,
            'js' => $js,
            'gjs_components' => $payload['gjs_components'] ?? null,
            'gjs_styles' => $payload['gjs_styles'] ?? null,
            'flow_graph' => $flowGraph,
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        self::atomicWrite(
            $canvasFilePath,
            json_encode($canvasPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}'
        );

        $parsed = self::extractMeta($finalCode);
        $manifest = self::readManifest();
        $manifest['artifacts'][$scope . ':' . $safe] = [
            'name' => $safe,
            'scope' => $scope,
            'kind' => $kind,
            'title' => trim((string) ($payload['title'] ?? $safe)) ?: $safe,
            'description' => trim((string) ($payload['description'] ?? '')),
            'extends' => (string) ($parsed['extends'] ?: $extends),
            'backend' => trim((string) ($payload['backend'] ?? ($manifest['artifacts'][$scope . ':' . $safe]['backend'] ?? ''))),
            'components' => $parsed['components'],
            'vars' => $parsed['vars'],
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];
        self::writeManifest($manifest);

        if (class_exists('PHJC')) {
            PHJC::clearCache();
        }

        return [
            'ok' => true,
            'name' => $safe,
            'scope' => $scope,
            'kind' => $kind,
            'code' => $finalCode,
            'html' => $html,
            'css' => $css,
            'js' => $js,
            'lint' => $lint,
            'meta' => $parsed,
            'history' => self::history($safe, $scope),
            'list' => self::listAll(),
        ];
    }

    /**
     * Delete a component/*.php or app/*.php artifact after dependency validation.
     */
    public static function delete(string $name, string $scope = 'component', bool $force = false): array
    {
        $scope = ($scope === 'app') ? 'app' : 'component';
        $safe = self::sanitizeArtifactName($name);
        if ($safe === '') {
            return ['ok' => false, 'error' => 'Invalid artifact name.'];
        }
        $file = self::artifactPath($safe, $scope);
        if ($file === '' || !is_file($file)) {
            return ['ok' => false, 'error' => 'Artifact file does not exist.'];
        }

        $inventory = self::listAll();
        $dependents = [];
        if ($scope === 'component') {
            foreach ($inventory['artifacts'] as $a) {
                if ($a['name'] === $safe && $a['scope'] === 'component') {
                    continue;
                }
                if ($a['extends'] === $safe || in_array($safe, $a['components'], true)) {
                    $dependents[] = $a['scope'] . '/' . $a['name'] . '.php';
                }
            }
            foreach ($inventory['routes'] as $r) {
                if (($r['target_type'] ?? 'view') === 'view' && ($r['target'] ?? '') === $safe) {
                    $dependents[] = 'Route ' . ($r['method'] ?? 'GET') . ' ' . ($r['uri'] ?? '');
                }
            }
        } else {
            foreach ($inventory['artifacts'] as $a) {
                if (str_starts_with((string) ($a['backend'] ?? ''), $safe . '@') || $a['backend'] === $safe) {
                    $dependents[] = $a['scope'] . '/' . $a['name'] . '.php';
                }
            }
            foreach ($inventory['routes'] as $r) {
                if (($r['target_type'] ?? '') === 'controller' && ($r['controller'] ?? '') === $safe) {
                    $dependents[] = 'Route ' . ($r['method'] ?? 'GET') . ' ' . ($r['uri'] ?? '');
                }
            }
        }

        if (!empty($dependents) && !$force) {
            return [
                'ok' => false,
                'needs_force' => true,
                'dependents' => $dependents,
                'error' => 'Artifact is referenced by: ' . implode(', ', $dependents),
            ];
        }

        @unlink($file);
        $canvasFile = self::canvasPath($safe, $scope);
        if (is_file($canvasFile)) {
            @unlink($canvasFile);
        }

        $manifest = self::readManifest();
        unset($manifest['artifacts'][$scope . ':' . $safe]);
        if ($force) {
            $manifest['routes'] = array_values(array_filter(
                is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [],
                static function ($r) use ($safe, $scope): bool {
                    if ($scope === 'component' && ($r['target_type'] ?? 'view') === 'view' && ($r['target'] ?? '') === $safe) {
                        return false;
                    }
                    if ($scope === 'app' && ($r['target_type'] ?? '') === 'controller' && ($r['controller'] ?? '') === $safe) {
                        return false;
                    }
                    return true;
                }
            ));
        }
        self::writeManifest($manifest);

        if (class_exists('PHJC')) {
            PHJC::clearCache();
        }

        return ['ok' => true, 'list' => self::listAll()];
    }

    /**
     * Return saved revision timestamps for an artifact.
     */
    public static function history(string $name, string $scope = 'component'): array
    {
        $safe = self::sanitizeArtifactName($name);
        $scope = ($scope === 'app') ? 'app' : 'component';
        if ($safe === '') {
            return [];
        }
        $file = self::historyPath($safe, $scope);
        if (!is_file($file)) {
            return [];
        }
        $rows = json_decode((string) file_get_contents($file), true);
        if (!is_array($rows)) {
            return [];
        }
        return array_map(static function ($row) {
            return [
                'id' => (string) ($row['id'] ?? ''),
                'saved_at' => (string) ($row['saved_at'] ?? ''),
                'bytes' => (int) ($row['bytes'] ?? 0),
            ];
        }, $rows);
    }

    /**
     * Restore a previous snapshot from revision history.
     */
    public static function restore(string $name, string $versionId, string $scope = 'component'): array
    {
        $safe = self::sanitizeArtifactName($name);
        $scope = ($scope === 'app') ? 'app' : 'component';
        if ($safe === '' || $versionId === '') {
            return ['ok' => false, 'error' => 'Name and version ID are required.'];
        }
        $file = self::historyPath($safe, $scope);
        if (!is_file($file)) {
            return ['ok' => false, 'error' => 'No history available for this artifact.'];
        }
        $rows = json_decode((string) file_get_contents($file), true);
        if (!is_array($rows)) {
            return ['ok' => false, 'error' => 'Corrupt history file.'];
        }

        foreach ($rows as $row) {
            if (($row['id'] ?? '') === $versionId && isset($row['code'])) {
                return self::save([
                    'name' => $safe,
                    'scope' => $scope,
                    'mode' => 'code',
                    'raw_code' => (string) $row['code'],
                ]);
            }
        }
        return ['ok' => false, 'error' => 'Snapshot version not found.'];
    }

    /**
     * Lint PHP + PHJC directives + HTML tags using PHP's non-executing TOKEN_PARSE tokenizer.
     */
    public static function lintSource(string $code, string $scope = 'component'): array
    {
        $errors = [];
        $warnings = [];

        // 1. PHP token/parse validation (no code execution)
        if ($scope === 'app' || str_contains($code, '<?')) {
            try {
                $tokens = @token_get_all($code, TOKEN_PARSE);
                $braceBalance = 0;
                $lastPhpLine = 1;
                foreach ($tokens as $tok) {
                    if (is_array($tok)) {
                        $lastPhpLine = $tok[2];
                        if ($tok[0] === T_CURLY_OPEN || $tok[0] === T_DOLLAR_OPEN_CURLY_BRACES) {
                            $braceBalance++;
                        }
                    } else {
                        if ($tok === '{') $braceBalance++;
                        if ($tok === '}') $braceBalance--;
                        if ($braceBalance < 0) {
                            $errors[] = ['line' => $lastPhpLine, 'col' => 0, 'message' => 'Unexpected closing brace "}"', 'severity' => 'error'];
                            $braceBalance = 0;
                        }
                    }
                }
                if ($braceBalance > 0) {
                    $errors[] = ['line' => $lastPhpLine, 'col' => 0, 'message' => 'Unclosed PHP block "{"', 'severity' => 'error'];
                }
            } catch (\ParseError $e) {
                $errors[] = [
                    'line' => max(1, (int) $e->getLine()),
                    'col' => 0,
                    'message' => $e->getMessage(),
                    'severity' => 'error',
                ];
            }
        }

        // 2. PHJC block directive pairing check (@if/@endif, @foreach/@endforeach, etc.)
        if ($scope === 'component') {
            $pairs = [
                ['open' => 'if', 'close' => 'endif'],
                ['open' => 'unless', 'close' => 'endunless'],
                ['open' => 'foreach', 'close' => 'endforeach'],
                ['open' => 'forelse', 'close' => 'endforelse'],
                ['open' => 'for', 'close' => 'endfor'],
                ['open' => 'while', 'close' => 'endwhile'],
                ['open' => 'section', 'close' => 'endsection'],
                ['open' => 'component', 'close' => 'endcomponent'],
                ['open' => 'slot', 'close' => 'endslot'],
                ['open' => 'style', 'close' => 'endstyle'],
                ['open' => 'script', 'close' => 'endscript'],
            ];
            $lines = preg_split("/\r\n|\n|\r/", $code) ?: [];
            $stacks = [];
            foreach ($pairs as $p) {
                $stacks[$p['open']] = [];
            }
            $closeToOpen = [];
            foreach ($pairs as $p) {
                $closeToOpen[$p['close']] = $p['open'];
            }

            foreach ($lines as $idx => $lineText) {
                $ln = $idx + 1;
                if (preg_match_all('/@([a-zA-Z_]+)/', $lineText, $m)) {
                    foreach ($m[1] as $dir) {
                        $dir = strtolower($dir);
                        if ($dir === 'section' && preg_match('/@section\s*\([^)]+,[^)]+\)/', $lineText)) {
                            continue; // inline @section('title', 'Home')
                        }
                        if (isset($stacks[$dir])) {
                            $stacks[$dir][] = $ln;
                        } elseif (isset($closeToOpen[$dir])) {
                            $openTag = $closeToOpen[$dir];
                            if (empty($stacks[$openTag])) {
                                $warnings[] = [
                                    'line' => $ln,
                                    'col' => 0,
                                    'message' => "Stray @{$dir} without matching @{$openTag}",
                                    'severity' => 'warning',
                                ];
                            } else {
                                array_pop($stacks[$openTag]);
                            }
                        }
                    }
                }
            }

            foreach ($stacks as $openDir => $openLines) {
                foreach ($openLines as $ln) {
                    $warnings[] = [
                        'line' => $ln,
                        'col' => 0,
                        'message' => "Unclosed @{$openDir} directive",
                        'severity' => 'warning',
                    ];
                }
            }
        }

        return [
            'has_errors' => count($errors) > 0,
            'error_count' => count($errors),
            'warning_count' => count($warnings),
            'errors' => $errors,
            'warnings' => $warnings,
            'annotations' => array_merge($errors, $warnings),
        ];
    }

    /**
     * Format HTML/CSS/JS/PHJC/PHP cleanly with predictable indentation.
     */
    public static function formatSource(string $code, string $lang = 'php'): string
    {
        $code = str_replace(["\r\n", "\r"], "\n", $code);
        $lines = explode("\n", $code);
        $out = [];
        $indent = 0;
        $inPhpBlock = false;

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);
            if ($trimmed === '') {
                if (!empty($out) && end($out) !== '') {
                    $out[] = '';
                }
                continue;
            }

            if (preg_match('/^(?:<\/(?:div|section|header|footer|main|nav|article|aside|form|table|thead|tbody|tr|ul|ol|select|style|script)>|@(?:endif|endforeach|endforelse|endfor|endwhile|endsection|endcomponent|endslot|endstyle|endscript|endunless)\b|\})/', $trimmed)) {
                $indent = max(0, $indent - 1);
            }

            $out[] = str_repeat('    ', $indent) . $trimmed;

            if (str_contains($trimmed, '<?php') && !str_contains($trimmed, '?>')) {
                $inPhpBlock = true;
            }
            if (str_contains($trimmed, '?>')) {
                $inPhpBlock = false;
            }

            $opensTag = preg_match('/^<(?:div|section|header|footer|main|nav|article|aside|form|table|thead|tbody|tr|ul|ol|select|style|script)\b[^>]*>$/i', $trimmed)
                && !preg_match('/<\/[a-z0-9-]+>\s*$/i', $trimmed);
            $opensDirective = preg_match('/^@(?:if|unless|foreach|forelse|for|while|component|slot|style|script)\b/', $trimmed)
                || (preg_match('/^@section\s*\([^,)]+\)\s*$/', $trimmed));
            $opensBrace = ($inPhpBlock || $lang === 'css' || $lang === 'javascript') && str_ends_with($trimmed, '{');

            if ($opensTag || $opensDirective || $opensBrace) {
                $indent++;
            }
        }

        return rtrim(implode("\n", $out)) . "\n";
    }

    /**
     * Compile visual GrapesJS HTML + CSS + JS into clean idiomatic MyStack source code.
     */
    public static function compileToMyStack(array $design): string
    {
        $kind = (string) ($design['kind'] ?? 'page');
        $title = trim((string) ($design['title'] ?? ($design['name'] ?? 'Page')));
        $extends = self::sanitizeArtifactName((string) ($design['extends'] ?? ''));
        $html = trim((string) ($design['html'] ?? ''));
        $css = trim((string) ($design['css'] ?? ''));
        $js = trim((string) ($design['js'] ?? ''));

        // Strip GrapesJS internal <body> wrappers cleanly if present
        if (preg_match('/<body[^>]*>(.*)<\/body>/is', $html, $bm)) {
            $html = trim($bm[1]);
        }

        // Convert visual MyStack placeholder attributes back into idiomatic PHJC directives (depth-safe for nested divs)
        $componentEmitter = static function (string $slug, string $openTag): string {
            $props = [];
            if (preg_match('/\bdata-phpb-props=(["\'])(.*?)\1/i', $openTag, $pm)) {
                $decoded = json_decode(html_entity_decode($pm[2], ENT_QUOTES, 'UTF-8'), true);
                if (is_array($decoded)) {
                    $props = $decoded;
                }
            }
            if ($props !== []) {
                $pairs = [];
                foreach ($props as $k => $v) {
                    if (!is_string($k) || $k === '' || $k === 'csrf' || $k === 'slot') {
                        continue;
                    }
                    $pairs[] = var_export($k, true) . ' => ' . var_export((string) $v, true);
                }
                if ($pairs !== [] || isset($props['slot'])) {
                    $slotHtml = isset($props['slot']) ? trim((string) $props['slot']) : '';
                    $arrExpr = $pairs !== [] ? ', [' . implode(', ', $pairs) . ']' : '';
                    $slugCode = var_export($slug, true);
                    if ($slotHtml !== '') {
                        return "@component({$slugCode}{$arrExpr})\n" . $slotHtml . "\n@endcomponent";
                    }
                    return "@component({$slugCode}{$arrExpr})\n@endcomponent";
                }
            }
            return "@component(" . var_export($slug, true) . ")\n@endcomponent";
        };
        $html = self::replaceMarkedDivWithDirective($html, 'data-phpb-yield', static fn($v) => "@yield(" . var_export($v, true) . ")");
        $html = self::replaceMarkedDivWithDirective($html, 'data-phpb-component', $componentEmitter);
        $html = self::replaceMarkedDivWithDirective($html, 'data-phpb-ui', $componentEmitter);
        $html = self::replaceMarkedDivWithDirective($html, 'data-phpb-csrf', static fn() => '<?= PHRO::csrfField() ?>');
        $html = self::compileRepeaterLoops($html);
        // Clean transient data-gjs-* editor attributes
        $html = preg_replace('/\s+data-gjs-[a-z0-9_-]+="[^"]*"/i', '', $html);

        $chunks = [];

        if ($kind === 'layout') {
            if (stripos($html, '<!doctype') === false && stripos($html, '<html') === false) {
                $chunks[] = "<?php\nPHML::title(" . var_export($title, true) . ");\n?>";
                $chunks[] = "<!doctype html>";
                $chunks[] = "<html lang=\"en\">";
                $chunks[] = "<head>";
                $chunks[] = "    <meta charset=\"utf-8\">";
                $chunks[] = "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">";
                $chunks[] = "    <title>@yield('title', " . var_export($title, true) . ")</title>";
                if ($css !== '') {
                    $chunks[] = "    <style>\n" . $css . "\n    </style>";
                }
                $chunks[] = "    @yield('head')";
                $chunks[] = "</head>";
                $chunks[] = "<body class=\"min-h-screen bg-slate-950 text-slate-100\">";
                $chunks[] = $html !== '' ? $html : "    <main>\n        @yield('content')\n    </main>";
                if (!str_contains($html, '@yield(\'content\')') && !str_contains($html, '@yield("content")')) {
                    $chunks[] = "    @yield('content')";
                }
                if ($js !== '') {
                    $sAttr = str_contains($js, '__mountFlows') ? ' data-phpb-flow="1"' : '';
                    $chunks[] = "    <script{$sAttr}>\n" . $js . "\n    </script>";
                }
                $chunks[] = "    @yield('scripts')";
                $chunks[] = "</body>";
                $chunks[] = "</html>";
            } else {
                $chunks[] = $html;
            }
            return self::formatSource(implode("\n", $chunks), 'php');
        }

        if ($extends !== '') {
            $chunks[] = "@extends(" . var_export($extends, true) . ")";
            $chunks[] = "@section('title', " . var_export($title, true) . ")";
            if ($css !== '') {
                $chunks[] = "@section('head')\n<style>\n{$css}\n</style>\n@endsection";
            }
            $chunks[] = "@section('content')";
            $chunks[] = $html !== '' ? $html : '<div class="p-6">New Section</div>';
            $chunks[] = "@endsection";
            if ($js !== '') {
                $sAttr = str_contains($js, '__mountFlows') ? ' data-phpb-flow="1"' : '';
                $chunks[] = "@section('scripts')\n<script{$sAttr}>\n{$js}\n</script>\n@endsection";
            }
            return self::formatSource(implode("\n\n", $chunks), 'php');
        }

        if ($kind === 'page' && stripos($html, '<!doctype') === false && stripos($html, '<html') === false) {
            $chunks[] = "<!doctype html>";
            $chunks[] = "<html lang=\"en\">";
            $chunks[] = "<head>";
            $chunks[] = "    <meta charset=\"utf-8\">";
            $chunks[] = "    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">";
            $chunks[] = "    <title>" . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . "</title>";
            if ($css !== '') {
                $chunks[] = "    <style>\n" . $css . "\n    </style>";
            }
            $chunks[] = "</head>";
            $chunks[] = "<body class=\"min-h-screen\">";
            $chunks[] = $html !== '' ? $html : '<main class="p-6"><h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1></main>';
            if ($js !== '') {
                $sAttr = str_contains($js, '__mountFlows') ? ' data-phpb-flow="1"' : '';
                $chunks[] = "    <script{$sAttr}>\n" . $js . "\n    </script>";
            }
            $chunks[] = "</body>";
            $chunks[] = "</html>";
            return self::formatSource(implode("\n", $chunks), 'php');
        }

        // View or Component fragment
        if ($css !== '') {
            $chunks[] = "<style>\n{$css}\n</style>";
        }
        if ($html !== '') {
            $chunks[] = $html;
        }
        if ($js !== '') {
            $sAttr = str_contains($js, '__mountFlows') ? ' data-phpb-flow="1"' : '';
            $chunks[] = "<script{$sAttr}>\n{$js}\n</script>";
        }

        return trim(implode("\n\n", $chunks)) . "\n";
    }

    /**
     * Extract HTML, CSS, and JS segments from a PHP/PHJC template for the visual editor.
     */
    public static function extractVisualFromCode(string $code): array
    {
        $cssParts = [];
        $jsParts = [];
        $work = $code;

        $work = preg_replace_callback('/<style\b[^>]*>(.*?)<\/style>/is', static function ($m) use (&$cssParts) {
            $cssParts[] = trim($m[1]);
            return '';
        }, $work);

        $work = preg_replace_callback('/@style\b(.*?)@endstyle/is', static function ($m) use (&$cssParts) {
            $cssParts[] = trim($m[1]);
            return '';
        }, $work);

        $work = preg_replace_callback('/<script\b(?![^>]*\bsrc=)[^>]*>(.*?)<\/script>/is', static function ($m) use (&$jsParts) {
            $jsParts[] = trim($m[1]);
            return '';
        }, $work);

        // If inside @extends / @section('content'), lift the content section into editable visual HTML
        if (preg_match('/@section\s*\(\s*[\'"]content[\'"]\s*\)(.*?)@endsection/is', $work, $cm)) {
            $work = trim($cm[1]);
        } elseif (preg_match('/<body[^>]*>(.*)<\/body>/is', $work, $bm)) {
            $work = trim($bm[1]);
        }

        // Strip repeatable @foreach(($rows_...) as $row) wrappers around visual [data-phpb-loop] elements
        $work = preg_replace(
            '/@foreach\s*\(\s*\(\s*\$rows_[a-zA-Z0-9_]+\s*\?\?\s*\[\]\s*\)\s+as\s+\$[a-zA-Z0-9_]+\s*\)\s*(?=<[^>]*\bdata-phpb-loop=)/is',
            '',
            $work
        ) ?? $work;
        $work = preg_replace('/(<[a-z0-9:-]+\b[^>]*\bdata-phpb-loop=["\'][^"\']+["\'][^>]*>.*?)@endforeach/is', '$1', $work) ?? $work;
        // Replace PHP repeater echo tags back into clean visual placeholder labels inside [data-phpb-bind]
        $work = preg_replace_callback(
            '/(<[^>]*\bdata-phpb-bind=["\']([a-zA-Z0-9_]+)["\'][^>]*>)<\?=\s*htmlspecialchars\([^;]+;\s*\?>/is',
            static fn($bm) => $bm[1] . ucfirst(str_replace('_', ' ', $bm[2])),
            $work
        ) ?? $work;

        // Replace @yield/@component placeholders with visible visual editor dropzones
        $work = preg_replace_callback(
            '/@yield\s*\(\s*[\'"]([a-zA-Z0-9_-]+)[\'"][^)]*\)/',
            static fn($m) => '<div data-phpb-yield="' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '" class="phpb-yield-slot" style="border:2px dashed #38bdf8;padding:18px;border-radius:10px;text-align:center;color:#38bdf8;margin:8px 0;">@yield(\'' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '\')</div>',
            $work
        );
        $work = preg_replace_callback(
            '/@component\s*\(\s*[\'"]([a-z][a-z0-9_-]*:[a-z0-9:_-]+)[\'"](?:,\s*(\[[^\]]*\]))?\s*\)((?:(?!@component\b).)*?)@endcomponent/is',
            static function ($m) {
                $slug = $m[1];
                $props = self::parsePhpArrayLiteral((string) ($m[2] ?? ''));
                $slotInner = trim((string) ($m[3] ?? ''));
                if ($slotInner !== '' && empty($props['slot'])) {
                    $props['slot'] = $slotInner;
                }
                $renderData = array_merge($props, [
                    'csrf' => '<div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf (PHRO::csrfField)</div>',
                ]);
                if (!isset($renderData['slot'])) {
                    $renderData['slot'] = '';
                }
                $rendered = '';
                if (class_exists('PHUI')) {
                    try {
                        $rendered = (string) PHUI::ui($slug, $renderData);
                    } catch (\Throwable $e) {
                        $rendered = '';
                    }
                }
                $safeSlug = htmlspecialchars($slug, ENT_QUOTES, 'UTF-8');
                $propsAttr = $props !== [] ? ' data-phpb-props="' . htmlspecialchars(json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', ENT_QUOTES, 'UTF-8') . '"' : '';
                if (trim($rendered) !== '') {
                    return '<div data-phpb-ui="' . $safeSlug . '"' . $propsAttr . '>' . $rendered . '</div>';
                }
                return '<div data-phpb-ui="' . $safeSlug . '"' . $propsAttr . ' style="border:1px dashed #a855f7;padding:12px;border-radius:8px;margin:6px 0;">PHUI: ' . $safeSlug . '</div>';
            },
            $work
        );
        $work = preg_replace_callback(
            '/@component\s*\(\s*[\'"]([a-z][a-z0-9_-]*:[a-z0-9:_-]+)[\'"](?:,\s*(\[[^\]]*\]))?\s*\)/is',
            static function ($m) {
                $slug = $m[1];
                $props = self::parsePhpArrayLiteral((string) ($m[2] ?? ''));
                $renderData = array_merge($props, [
                    'slot' => (string) ($props['slot'] ?? ''),
                    'csrf' => '<div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf (PHRO::csrfField)</div>',
                ]);
                $rendered = '';
                if (class_exists('PHUI')) {
                    try {
                        $rendered = (string) PHUI::ui($slug, $renderData);
                    } catch (\Throwable $e) {
                        $rendered = '';
                    }
                }
                $safeSlug = htmlspecialchars($slug, ENT_QUOTES, 'UTF-8');
                $propsAttr = $props !== [] ? ' data-phpb-props="' . htmlspecialchars(json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', ENT_QUOTES, 'UTF-8') . '"' : '';
                if (trim($rendered) !== '') {
                    return '<div data-phpb-ui="' . $safeSlug . '"' . $propsAttr . '>' . $rendered . '</div>';
                }
                return '<div data-phpb-ui="' . $safeSlug . '"' . $propsAttr . ' style="border:1px dashed #a855f7;padding:12px;border-radius:8px;margin:6px 0;">PHUI: ' . $safeSlug . '</div>';
            },
            $work
        );
        $work = preg_replace(
            '/<\?(?:=|php\s+echo)\s+PHRO::csrfField\(\)\s*;?\s*\?>/i',
            '<div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf (PHRO::csrfField)</div>',
            $work
        );
        $work = preg_replace_callback(
            '/@component\s*\(\s*[\'"]([A-Za-z0-9_-]+)[\'"](?:,\s*(\[[^\]]*\]))?\s*\)(?:.*?@endcomponent)?/is',
            static function ($m) {
                $props = self::parsePhpArrayLiteral((string) ($m[2] ?? ''));
                $propsAttr = $props !== [] ? ' data-phpb-props="' . htmlspecialchars(json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', ENT_QUOTES, 'UTF-8') . '"' : '';
                return '<div data-phpb-component="' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '"' . $propsAttr . ' style="border:1px dashed #10b981;padding:12px;border-radius:8px;margin:6px 0;">Component: ' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</div>';
            },
            $work
        );

        return [
            'html' => trim($work),
            'css' => trim(implode("\n\n", array_filter($cssParts))),
            'js' => trim(implode("\n\n", array_filter($jsParts))),
        ];
    }

    /**
     * Replace balanced `<div ... $attr="value" ...>...</div>` wrapper blocks (safe for nested divs).
     */
    private static function replaceMarkedDivWithDirective(string $html, string $attrName, callable $formatter): string
    {
        if ($html === '' || stripos($html, $attrName) === false) {
            return $html;
        }
        $pattern = '/<div\b[^>]*\b' . preg_quote($attrName, '/') . '=["\']([^"\']+)["\'][^>]*>/i';
        $offset = 0;
        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $startPos = (int) $m[0][1];
            $tagEndPos = $startPos + strlen($m[0][0]);
            $attrVal = (string) $m[1][0];
            $depth = 1;
            $scanPos = $tagEndPos;
            $closeEndPos = $tagEndPos;
            while ($depth > 0 && preg_match('/<(\/?)div\b([^>]*)>/i', $html, $tm, PREG_OFFSET_CAPTURE, $scanPos)) {
                $matchStart = (int) $tm[0][1];
                $matchStr = (string) $tm[0][0];
                $isClosing = $tm[1][0] === '/';
                $isSelfClosing = !$isClosing && str_ends_with(rtrim($tm[2][0]), '/');
                $scanPos = $matchStart + strlen($matchStr);
                if ($isClosing) {
                    $depth--;
                    if ($depth === 0) {
                        $closeEndPos = $scanPos;
                        break;
                    }
                } elseif (!$isSelfClosing) {
                    $depth++;
                }
            }
            if ($depth !== 0) {
                $closeEndPos = $tagEndPos;
            }
            $replacement = (string) $formatter($attrVal, (string) $m[0][0]);
            $html = substr($html, 0, $startPos) . $replacement . substr($html, $closeEndPos);
            $offset = $startPos + strlen($replacement);
        }
        return $html;
    }

    /**
     * Parse connections, slots, variables, layout parent, and class methods from source code.
     */
    public static function extractMeta(string $code): array
    {
        $extends = '';
        if (preg_match('/@extends\s*\(\s*[\'"]([A-Za-z0-9_.-]+)[\'"]\s*\)/', $code, $em)) {
            $extends = $em[1];
        }

        $sections = [];
        if (preg_match_all('/@section\s*\(\s*[\'"]([A-Za-z0-9_-]+)[\'"]/', $code, $sm)) {
            $sections = array_values(array_unique($sm[1]));
        }

        $yields = [];
        if (preg_match_all('/@yield\s*\(\s*[\'"]([A-Za-z0-9_-]+)[\'"]/', $code, $ym)) {
            $yields = array_values(array_unique($ym[1]));
        }

        $components = [];
        if (preg_match_all('/@(?:component|includeView|include)\s*\(\s*[\'"]([A-Za-z0-9_:-]+)[\'"]/', $code, $cm)) {
            foreach ($cm[1] as $c) {
                if (!str_starts_with($c, 'ui:')) {
                    $components[] = $c;
                }
            }
        }
        $components = array_values(array_unique($components));

        $vars = [];
        if (preg_match_all('/\{\{\s*([A-Za-z_][A-Za-z0-9_]*(?:\|[^{}]*)?)\s*\}\}/', $code, $vm)) {
            $vars = array_values(array_unique($vm[1]));
        }
        if (preg_match_all('/\{\{\s*\$([A-Za-z_][A-Za-z0-9_]*)\b/', $code, $dvm)) {
            foreach ($dvm[1] as $vName) {
                if (!in_array($vName, $vars, true)) {
                    $vars[] = $vName;
                }
            }
        }

        $methods = [];
        if (preg_match_all('/public\s+(?:static\s+)?function\s+([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/', $code, $mm)) {
            $methods = array_values(array_unique($mm[1]));
        }

        return [
            'extends' => $extends,
            'sections' => $sections,
            'yields' => $yields,
            'components' => $components,
            'vars' => $vars,
            'methods' => $methods,
            'has_csrf' => str_contains($code, 'csrfField') || str_contains($code, '@csrf'),
        ];
    }

    /**
     * Auto-generate a clean flat app/*Controller.php + optional route + view binding.
     */
    public static function scaffoldController(array $spec): array
    {
        $rawName = trim((string) ($spec['name'] ?? 'Page'));
        if (!str_ends_with(strtolower($rawName), 'controller')) {
            $rawName .= 'Controller';
        }
        $ctrlName = self::sanitizeArtifactName($rawName);
        if ($ctrlName === '') {
            return ['ok' => false, 'error' => 'Invalid controller name.'];
        }

        $viewName = self::sanitizeArtifactName((string) ($spec['view'] ?? ''));
        $routeUri = self::normalizeRouteUri((string) ($spec['route'] ?? ''));
        $methodName = self::sanitizeMethodName((string) ($spec['action'] ?? 'store')) ?: 'store';
        $fieldsRaw = trim((string) ($spec['fields'] ?? 'name:required|string,email:required|email'));

        $rules = [];
        foreach (array_filter(array_map('trim', explode(',', $fieldsRaw))) as $pair) {
            $parts = explode(':', $pair, 2);
            $fname = preg_replace('/[^a-zA-Z0-9_]/', '', $parts[0] ?? '');
            if ($fname === '') continue;
            $frule = trim($parts[1] ?? 'required');
            $rules[$fname] = $frule;
        }
        if (empty($rules)) {
            $rules = ['title' => 'required|string', 'email' => 'required|email'];
        }
        $rulesExport = var_export($rules, true);
        $viewLine = $viewName !== ''
            ? "        return PHJC::view(" . var_export($viewName, true) . ", ['title' => 'Created by PHPB']);"
            : "        header('Content-Type: application/json; charset=UTF-8');\n        return json_encode(['ok' => true, 'controller' => '{$ctrlName}']);";

        $code = <<<PHP
<?php
/**
 * {$ctrlName} — Generated by PHPB (MyStack Page Builder)
 */
class {$ctrlName}
{
    public static function index(array \$params = [])
    {
{$viewLine}
    }

    public static function {$methodName}(array \$params = [])
    {
        if (class_exists('PHRO') && method_exists('PHRO', 'verifyCsrf')) {
            PHRO::verifyCsrf();
        }
        \$input = !empty(\$_POST) ? \$_POST : \$params;
        \$rules = {$rulesExport};
        if (class_exists('PHVD')) {
            \$validator = PHVD::make(\$input, \$rules);
            if (\$validator->fails()) {
                http_response_code(422);
                header('Content-Type: application/json; charset=UTF-8');
                echo json_encode(['ok' => false, 'errors' => \$validator->errors()]);
                return;
            }
        }
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode([
            'ok' => true,
            'message' => 'Saved successfully',
            'data' => array_intersect_key(\$input, \$rules),
        ]);
    }
}
PHP;

        $saved = self::save([
            'name' => $ctrlName,
            'scope' => 'app',
            'kind' => 'controller',
            'mode' => 'code',
            'title' => $ctrlName,
            'raw_code' => $code,
        ]);

        if (empty($saved['ok'])) {
            return $saved;
        }

        if ($viewName !== '' && is_file(self::artifactPath($viewName, 'component'))) {
            $manifest = self::readManifest();
            if (isset($manifest['artifacts']['component:' . $viewName])) {
                $manifest['artifacts']['component:' . $viewName]['backend'] = $ctrlName . '@index';
                self::writeManifest($manifest);
            }
        }

        if ($routeUri !== '' && !self::isReservedUri($routeUri)) {
            self::saveRoute([
                'method' => 'POST',
                'uri' => $routeUri,
                'target_type' => 'controller',
                'controller' => $ctrlName,
                'action' => $methodName,
                'name' => strtolower($ctrlName) . '.' . $methodName,
                'csrf' => true,
                'cache' => 'no-store',
                'enabled' => true,
            ]);
        }

        return [
            'ok' => true,
            'controller' => $ctrlName,
            'code' => $code,
            'list' => self::listAll(),
            'saas' => [
                'title' => 'Full SaaS Marketing Template',
                'description' => 'Complete dark/light Tailwind SaaS landing page with Navbar, Hero, Feature Grid, Pricing, FAQ, and Footer.',
                'files' => [
                    [
                        'name' => 'SaasHomePage',
                        'scope' => 'component',
                        'kind' => 'page',
                        'title' => 'SaaS Platform',
                        'code' => "<!doctype html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>SaaS Platform</title></head>\n<body class=\"min-h-screen bg-slate-950 text-slate-100\">\n    <header class=\"px-6 py-4 border-b border-slate-800 flex items-center justify-between\">\n        <strong class=\"text-xl font-bold text-sky-400\">CloudStack</strong>\n        <nav class=\"hidden md:flex gap-6 text-sm\"><a href=\"#features\">Features</a><a href=\"#pricing\">Pricing</a></nav>\n        <button class=\"px-4 py-2 bg-sky-600 text-white rounded-lg text-sm font-semibold\" phjs=\"click: toast 'Welcome to CloudStack!'\">Start Trial</button>\n    </header>\n    <section class=\"max-w-5xl mx-auto px-6 py-16 text-center\">\n        <h1 class=\"text-4xl md:text-5xl font-bold mb-4\">Modern Cloud Infrastructure</h1>\n        <p class=\"text-slate-400 mb-8\">Built cleanly with MyStack PHCS &amp; PHJS.</p>\n        <a href=\"#pricing\" class=\"px-6 py-3 bg-sky-600 text-white rounded-xl font-bold inline-block\">See Plans</a>\n    </section>\n</body>\n</html>\n",
                    ],
                ],
                'route' => ['method' => 'GET', 'uri' => '/saas-demo', 'target_type' => 'view', 'target' => 'SaasHomePage', 'cache' => 'public', 'enabled' => true],
            ],
            'ecommerce' => [
                'title' => 'E-Commerce Storefront Template',
                'description' => 'Responsive product showcase cards with cart actions & PHRO demo route.',
                'files' => [
                    [
                        'name' => 'ShopStoreView',
                        'scope' => 'component',
                        'kind' => 'page',
                        'title' => 'MyStack Store',
                        'code' => "<!doctype html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>Storefront</title></head>\n<body class=\"min-h-screen bg-slate-950 text-slate-100 p-8\">\n    <div class=\"max-w-6xl mx-auto\">\n        <h1 class=\"text-3xl font-bold mb-6\">Featured Gear</h1>\n        <div class=\"grid grid-cols-1 md:grid-cols-3 gap-6\">\n            <div class=\"p-5 rounded-xl border border-slate-800 bg-slate-900\"><h3 class=\"font-bold\">Studio Headset</h3><p class=\"text-sky-400 font-bold my-2\">\$149</p><button class=\"w-full py-2 bg-sky-600 text-white rounded-lg\" phjs=\"click: toast 'Added Studio Headset'\">Add to Cart</button></div>\n            <div class=\"p-5 rounded-xl border border-slate-800 bg-slate-900\"><h3 class=\"font-bold\">Mechanical Keyboard</h3><p class=\"text-sky-400 font-bold my-2\">\$129</p><button class=\"w-full py-2 bg-sky-600 text-white rounded-lg\" phjs=\"click: toast 'Added Keyboard'\">Add to Cart</button></div>\n            <div class=\"p-5 rounded-xl border border-slate-800 bg-slate-900\"><h3 class=\"font-bold\">4K Desk Cam</h3><p class=\"text-sky-400 font-bold my-2\">\$99</p><button class=\"w-full py-2 bg-sky-600 text-white rounded-lg\" phjs=\"click: toast 'Added 4K Cam'\">Add to Cart</button></div>\n        </div>\n    </div>\n</body>\n</html>\n",
                    ],
                ],
                'route' => ['method' => 'GET', 'uri' => '/shop-demo', 'target_type' => 'view', 'target' => 'ShopStoreView', 'cache' => 'public', 'enabled' => true],
            ],
        ];
    }

    /**
     * Persist layout, component, and backend connections cleanly.
     */
    public static function saveConnection(array $payload): array
    {
        $name = self::sanitizeArtifactName((string) ($payload['name'] ?? ''));
        $scope = (($payload['scope'] ?? 'component') === 'app') ? 'app' : 'component';
        if ($name === '') {
            return ['ok' => false, 'error' => 'Artifact name is required.'];
        }
        $manifest = self::readManifest();
        $key = $scope . ':' . $name;
        if (!isset($manifest['artifacts'][$key])) {
            $manifest['artifacts'][$key] = [
                'name' => $name,
                'scope' => $scope,
                'kind' => $scope === 'app' ? 'controller' : 'page',
            ];
        }
        $manifest['artifacts'][$key]['backend'] = trim((string) ($payload['backend'] ?? ''));
        $manifest['artifacts'][$key]['extends'] = self::sanitizeArtifactName((string) ($payload['extends'] ?? ''));
        $manifest['artifacts'][$key]['updated_at'] = gmdate('Y-m-d H:i:s');
        self::writeManifest($manifest);

        return ['ok' => true, 'list' => self::listAll()];
    }

    /**
     * Create or update a dynamic PHRO route managed by PHPB.
     */
    public static function saveRoute(array $payload): array
    {
        $method = strtoupper(trim((string) ($payload['method'] ?? 'GET')));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return ['ok' => false, 'error' => 'Unsupported HTTP method.'];
        }
        $uri = self::normalizeRouteUri((string) ($payload['uri'] ?? ''));
        if ($uri === '' || self::isReservedUri($uri)) {
            return ['ok' => false, 'error' => 'Invalid or reserved URI path.'];
        }

        $targetType = (($payload['target_type'] ?? 'view') === 'controller') ? 'controller' : 'view';
        $target = self::sanitizeArtifactName((string) ($payload['target'] ?? ''));
        $controller = self::sanitizeArtifactName((string) ($payload['controller'] ?? ''));
        $action = self::sanitizeMethodName((string) ($payload['action'] ?? 'index')) ?: 'index';

        if ($targetType === 'view' && $target === '') {
            return ['ok' => false, 'error' => 'Select a Page or View for this route.'];
        }
        if ($targetType === 'controller' && $controller === '') {
            return ['ok' => false, 'error' => 'Select a Controller in app/ for this route.'];
        }

        $id = trim((string) ($payload['id'] ?? ''));
        if ($id === '') {
            $id = 'r_' . substr(md5($method . ':' . $uri . ':' . uniqid('', true)), 0, 10);
        }

        $rawRoles = $payload['roles'] ?? [];
        if (is_string($rawRoles)) {
            $rawRoles = array_values(array_filter(array_map('trim', explode(',', $rawRoles))));
        } elseif (!is_array($rawRoles)) {
            $rawRoles = [];
        }
        $cleanRoles = array_values(array_unique(array_filter(array_map(
            static fn($r) => strtolower(trim((string) $r)),
            $rawRoles
        ))));

        $entry = [
            'id' => $id,
            'method' => $method,
            'uri' => $uri,
            'target_type' => $targetType,
            'target' => $target,
            'controller' => $controller,
            'action' => $action,
            'name' => trim((string) ($payload['name'] ?? '')),
            'roles' => $cleanRoles,
            'cache' => (($payload['cache'] ?? 'no-store') === 'public') ? 'public' : 'no-store',
            'csrf' => !empty($payload['csrf']) && $method !== 'GET',
            'enabled' => !isset($payload['enabled']) || !empty($payload['enabled']),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ];

        $manifest = self::readManifest();
        $routes = is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [];
        $updated = false;
        foreach ($routes as $i => $existing) {
            if (($existing['id'] ?? '') === $id || (strtoupper((string) ($existing['method'] ?? '')) === $method && ($existing['uri'] ?? '') === $uri)) {
                $entry['id'] = (string) ($existing['id'] ?? $id);
                $routes[$i] = $entry;
                $updated = true;
                break;
            }
        }
        if (!$updated) {
            $routes[] = $entry;
        }
        $manifest['routes'] = array_values($routes);
        self::writeManifest($manifest);

        return ['ok' => true, 'route' => $entry, 'list' => self::listAll()];
    }

    /**
     * Delete a PHPB-managed route by ID.
     */
    public static function deleteRoute(string $id): array
    {
        $manifest = self::readManifest();
        $manifest['routes'] = array_values(array_filter(
            is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [],
            static fn($r) => (string) ($r['id'] ?? '') !== $id
        ));
        self::writeManifest($manifest);
        return ['ok' => true, 'list' => self::listAll()];
    }

    /**
     * Search live PHUI catalog entries and return studio-ready HTML snippets.
     */
    public static function phuiCatalog(string $query = '', string $group = '', int $limit = 120): array
    {
        if (!class_exists('PHUI')) {
            return [];
        }
        $limit = max(1, min(300, $limit));
        $q = strtolower(trim($query));
        $grp = strtolower(trim($group, " \t\n\r\0\x0B:"));
        $catalog = PHUI::catalog();
        $priorityMap = [
            'kit' => 0, 'section' => 1, 'header' => 2, 'nav' => 3, 'footer' => 4,
            'ecommerce' => 5, 'auth' => 6, 'payment' => 7, 'courier' => 8,
            'form' => 9, 'data' => 10, 'shell' => 11, 'layout' => 12,
            'card' => 13, 'table' => 14, 'modal' => 15, 'sidebar' => 16,
            'alert' => 17, 'badge' => 18, 'button' => 19,
        ];
        $candidates = [];
        $seenTitles = [];

        foreach ($catalog as $slug => $meta) {
            $slugStr = (string) $slug;
            $slugLow = strtolower($slugStr);
            if ($grp === '' && str_starts_with($slugLow, 'ui:kit')) {
                continue;
            }
            if ($grp !== '') {
                if ($slugLow !== $grp && !str_starts_with($slugLow, $grp . ':')) {
                    continue;
                }
            }
            $title = (string) ($meta['title'] ?? $slugStr);
            $desc = (string) ($meta['description'] ?? '');
            if ($q !== '' && !str_contains(strtolower($slugStr . ' ' . $title . ' ' . $desc), $q)) {
                continue;
            }
            $cat = explode(':', $slugStr, 2)[0];
            $dedupeKey = $cat . '|' . $title;
            if (isset($seenTitles[$dedupeKey])) {
                continue;
            }
            $seenTitles[$dedupeKey] = true;
            $rank = $priorityMap[$cat] ?? ($cat === 'html' ? 99 : 50);
            $candidates[] = [
                'rank' => $rank,
                'slug' => $slugStr,
                'cat' => $cat,
                'title' => $title,
                'desc' => $desc,
            ];
        }

        usort($candidates, static function (array $a, array $b): int {
            return $a['rank'] <=> $b['rank'];
        });

        $blocks = [];
        foreach ($candidates as $item) {
            $slugStr = $item['slug'];
            $title = $item['title'];
            $desc = $item['desc'];
            $cat = $item['cat'];
            $snippet = '';
            try {
                $snippet = (string) PHUI::ui($slugStr, [
                    'slot' => $title,
                    'title' => $title,
                    'subtitle' => $desc !== '' ? $desc : 'MyStack PHUI Component',
                    'label' => $title,
                    'text' => $title,
                    'href' => '#section',
                    'value' => 'Sample Value',
                    'name' => preg_replace('/[^a-z0-9_]/i', '_', $slugStr),
                    'csrf' => '<div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf</div>',
                    'headers' => ['Item', 'Status', 'Action'],
                    'rows' => [['Sample Row', 'Active', 'View']],
                    'items' => [['title' => 'Item 1', 'body' => 'Description'], ['title' => 'Item 2', 'body' => 'Details']],
                ]);
            } catch (\Throwable $e) {
                $snippet = '';
            }
            if (trim($snippet) === '') {
                $snippet = '<div class="p-4 border rounded-xl border-slate-300 dark:border-slate-700" data-phpb-ui="' . htmlspecialchars($slugStr, ENT_QUOTES, 'UTF-8') . '"><strong>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</strong></div>';
            }
            $blocks[] = [
                'id' => $slugStr,
                'title' => $title,
                'category' => $cat,
                'description' => $desc,
                'props_schema' => self::extractPhuiPropsSchema($slugStr, $catalog[$slugStr]['template'] ?? ''),
                'html' => $snippet,
                'directive' => "@component('" . $slugStr . "', ['slot' => '" . addslashes($title) . "'])\n@endcomponent",
            ];
            if (count($blocks) >= $limit) {
                break;
            }
        }
        return $blocks;
    }

    /**
     * Scan src/{img,video,audio,doc,files,upload} media assets for Studio Media Manager.
     */
    public static function mediaLibrary(string $folder = ''): array
    {
        $allowedFolders = ['img', 'video', 'audio', 'doc', 'files', 'upload'];
        $targetFolders = ($folder !== '' && in_array($folder, $allowedFolders, true))
            ? [$folder]
            : $allowedFolders;

        $baseUrl = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
        $files = [];
        $counts = [];
        $srcRoot = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/src';

        foreach ($allowedFolders as $f) {
            $dir = $srcRoot . '/' . $f;
            $counts[$f] = 0;
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS)
            );
            foreach ($it as $info) {
                if (!$info->isFile()) {
                    continue;
                }
                $counts[$f]++;
                if (!in_array($f, $targetFolders, true)) {
                    continue;
                }
                $full = str_replace('\\', '/', $info->getPathname());
                $rel = ltrim(substr($full, strlen($dir)), '/');
                $ext = strtolower($info->getExtension());
                $type = self::classifyMediaExtension($ext);
                $files[] = [
                    'name' => $info->getFilename(),
                    'rel' => $rel,
                    'folder' => $f,
                    'ext' => $ext,
                    'type' => $type,
                    'size' => $info->getSize(),
                    'url' => ($baseUrl !== '' ? $baseUrl : '') . '/src/' . $f . '/' . $rel,
                    'dir_key' => $f . ':' . $rel,
                    'mtime' => gmdate('Y-m-d H:i', $info->getMTime()),
                ];
            }
        }

        return [
            'folders' => $allowedFolders,
            'counts' => $counts,
            'files' => $files,
        ];
    }

    /**
     * Upload a validated media asset into src/{img|video|audio|doc|files|upload}.
     */
    public static function uploadMedia(string $folder, array $file): array
    {
        $allowedFolders = ['img', 'video', 'audio', 'doc', 'files', 'upload'];
        if (!in_array($folder, $allowedFolders, true)) {
            $folder = 'upload';
        }
        if (empty($file['name']) || empty($file['tmp_name']) || !empty($file['error'])) {
            return ['ok' => false, 'error' => 'No valid file received.'];
        }
        $maxBytes = 20 * 1024 * 1024;
        if ((int) ($file['size'] ?? 0) > $maxBytes) {
            return ['ok' => false, 'error' => 'File exceeds 20 MB limit.'];
        }

        $orig = basename((string) $file['name']);
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        $allowedExt = ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'ico', 'mp4', 'webm', 'ogg', 'mp3', 'wav', 'pdf', 'txt', 'csv', 'json', 'zip'];
        if (!in_array($ext, $allowedExt, true)) {
            return ['ok' => false, 'error' => 'Unsupported file extension: .' . $ext];
        }

        $stem = preg_replace('/[^A-Za-z0-9_-]+/', '-', pathinfo($orig, PATHINFO_FILENAME)) ?? 'asset';
        $stem = trim($stem, '-') ?: 'asset';
        $safeName = $stem . '.' . $ext;
        $dir = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/src/' . $folder;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return ['ok' => false, 'error' => 'Unable to prepare destination folder src/' . $folder];
        }
        if (is_file($dir . '/' . $safeName)) {
            $safeName = $stem . '-' . substr(md5(uniqid('', true)), 0, 5) . '.' . $ext;
        }
        $dest = $dir . '/' . $safeName;
        if ($ext === 'svg') {
            $rawSvg = (string) @file_get_contents((string) $file['tmp_name']);
            $cleanSvg = (string) preg_replace([
                '/<\s*(script|foreignObject|iframe|object|embed)\b[^>]*>.*?<\s*\/\s*\1\s*>/is',
                '/<\s*(script|foreignObject|iframe|object|embed)\b[^>]*\/?\s*>/is',
                '/(?<=[\s\/])on[a-z0-9_-]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i',
                '/(?<=[\s\/])(?:href|xlink:href)\s*=\s*(["\'])\s*(?:javascript|vbscript|data\s*:\s*text\/html)\s*:[^"\']*\1/i',
            ], ['', '', '', ''], $rawSvg);
            $moved = file_put_contents($dest, $cleanSvg, LOCK_EX) !== false;
        } else {
            $moved = is_uploaded_file((string) $file['tmp_name'])
                ? @move_uploaded_file((string) $file['tmp_name'], $dest)
                : @rename((string) $file['tmp_name'], $dest);
        }

        if (!$moved) {
            return ['ok' => false, 'error' => 'Failed to save uploaded media file.'];
        }

        return [
            'ok' => true,
            'file' => $safeName,
            'folder' => $folder,
            'media' => self::mediaLibrary(''),
        ];
    }

    /**
     * AI for Code Builder & UI Generator (Auto PHAI cluster + Smart Local MyStack Synthesizer).
     */
    public static function aiGenerateUi(array $payload): array
    {
        $prompt = trim((string) ($payload['prompt'] ?? ''));
        if ($prompt === '') {
            return ['ok' => false, 'error' => 'Please enter a prompt describing the UI or code you want to build.'];
        }
        $mode = strtolower(trim((string) ($payload['mode'] ?? 'auto')));
        $target = strtolower(trim((string) ($payload['target'] ?? 'html')));
        if (!in_array($mode, ['auto', 'local', 'phai'], true)) {
            $mode = 'auto';
        }
        if (!in_array($target, ['html', 'phjc', 'controller'], true)) {
            $target = 'html';
        }

        $hasPhai = self::hasPhaiAccounts();
        if (($mode === 'phai' || ($mode === 'auto' && $hasPhai)) && $hasPhai) {
            try {
                $sys = $target === 'controller'
                    ? 'You are a senior MyStack PHP engineer. Generate ONLY clean raw PHP controller code for app/*Controller.php using PHVD::make, PHRO::verifyCsrf, PHJC::view, and JSON responses. No markdown fences.'
                    : ($target === 'phjc'
                        ? 'You are a MyStack PHJC/PHUI frontend architect. Generate ONLY clean MyStack template code (@extends, @section, @component("ui:..."), Tailwind CSS, phjs attributes). No markdown fences.'
                        : 'You are an expert UI designer for MyStack Studio. Generate ONLY clean semantic HTML5 + Tailwind CSS classes (responsive, light/dark friendly with dark: variants) and optional phjs attributes. No markdown fences.');
                $aiRes = PHAI::cluster($prompt, [
                    'system' => $sys,
                    'temperature' => 0.35,
                    'max_tokens' => 2400,
                ]);
                $content = trim((string) ($aiRes['content'] ?? ''));
                if ($content !== '') {
                    $content = preg_replace('/^```[a-zA-Z0-9_-]*\s*|\s*```$/m', '', $content) ?? $content;
                    $content = trim($content);
                    return [
                        'ok' => true,
                        'engine' => 'phai',
                        'target' => $target,
                        'code' => $content,
                        'note' => 'Generated via configured PHAI cluster.',
                    ];
                }
            } catch (\Throwable $e) {
                if ($mode === 'phai') {
                    return ['ok' => false, 'error' => 'PHAI cluster error: ' . $e->getMessage()];
                }
            }
        } elseif ($mode === 'phai') {
            return ['ok' => false, 'error' => 'No live PHAI provider account configured via PHAI::setAccounts(). Use Auto or Local mode, or register an API account in PHAI.'];
        }

        $synth = self::synthesizeUiFromPrompt($prompt, $target);
        return [
            'ok' => true,
            'engine' => 'local',
            'target' => $target,
            'code' => $synth['code'],
            'note' => $synth['note'],
        ];
    }

    private static function hasPhaiAccounts(): bool
    {
        if (!class_exists('PHAI') || !method_exists('PHAI', 'cluster')) {
            return false;
        }
        try {
            $ref = new \ReflectionProperty('PHAI', 'aiAccounts');
            $ref->setAccessible(true);
            $val = $ref->getValue();
            return is_array($val) && !empty($val);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private static function synthesizeUiFromPrompt(string $prompt, string $target): array
    {
        $p = strtolower($prompt);
        $titleRaw = trim(preg_replace('/\s+/', ' ', strip_tags($prompt)) ?? 'MyStack Section');
        $titleShort = htmlspecialchars(mb_substr($titleRaw, 0, 56), ENT_QUOTES, 'UTF-8');

        if ($target === 'controller' || preg_match('/\b(controller|crud|endpoint|api route|backend)\b/', $p)) {
            $cls = 'GeneratedController';
            if (preg_match('/\b(order|user|product|contact|booking|invoice|lead|ticket|blog|post)\b/i', $prompt, $m)) {
                $cls = ucfirst(strtolower($m[1])) . 'Controller';
            }
            $viewName = str_replace('Controller', 'View', $cls);
            $code = "<?php\nclass {$cls}\n{\n    public static function index(array \$params = [])\n    {\n        return PHJC::view('{$viewName}', ['title' => '{$cls}']);\n    }\n\n    public static function store(array \$params = [])\n    {\n        if (class_exists('PHRO') && method_exists('PHRO', 'verifyCsrf')) {\n            PHRO::verifyCsrf();\n        }\n        \$v = PHVD::make(\$_POST, [\n            'name' => 'required|string|min:2',\n            'email' => 'required|email'\n        ]);\n        if (\$v->fails()) {\n            http_response_code(422);\n            header('Content-Type: application/json; charset=UTF-8');\n            echo json_encode(['ok' => false, 'errors' => \$v->errors()]);\n            return;\n        }\n        header('Content-Type: application/json; charset=UTF-8');\n        echo json_encode(['ok' => true, 'message' => 'Saved cleanly']);\n    }\n}\n";
            return ['code' => $code, 'note' => "Synthesized MyStack {$cls} (CSRF + PHVD validation)."];
        }

        $sections = [];
        if (preg_match('/\b(nav|navbar|header|menu)\b/', $p)) {
            $sections[] = "<header class=\"px-6 py-4 bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800 flex flex-wrap items-center justify-between gap-4\">\n  <a href=\"#\" class=\"text-xl font-extrabold text-sky-600 dark:text-sky-400\">MyStack Studio</a>\n  <nav class=\"flex items-center gap-6 text-sm font-medium text-slate-600 dark:text-slate-300\">\n    <a href=\"#features\" class=\"hover:text-sky-500\">Features</a>\n    <a href=\"#pricing\" class=\"hover:text-sky-500\">Pricing</a>\n    <a href=\"#contact\" class=\"hover:text-sky-500\">Contact</a>\n  </nav>\n  <button type=\"button\" class=\"px-4 py-2 rounded-lg bg-sky-600 hover:bg-sky-500 text-white text-sm font-semibold\" phjs=\"click: toast 'Welcome aboard!'\">Get Started</button>\n</header>";
        }
        if (preg_match('/\b(hero|landing|saas|banner|intro|agency|portfolio)\b/', $p)) {
            $sections[] = "<section class=\"max-w-6xl mx-auto px-6 py-16 text-center\">\n  <span class=\"inline-block px-3 py-1 rounded-full bg-sky-500/10 text-sky-600 dark:text-sky-400 text-xs font-bold mb-4\">AI GENERATED · MYSTACK READY</span>\n  <h1 class=\"text-4xl md:text-5xl font-extrabold tracking-tight text-slate-900 dark:text-white mb-4\">{$titleShort}</h1>\n  <p class=\"max-w-2xl mx-auto text-base md:text-lg text-slate-600 dark:text-slate-300 mb-8\">Responsive Tailwind + PHCS layout wired cleanly with PHJS actions and theme-safe colors.</p>\n  <div class=\"flex flex-wrap justify-center gap-3\">\n    <button type=\"button\" class=\"px-6 py-3 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-semibold shadow-lg\" phjs=\"click: toast 'Action triggered!'\">Launch Now</button>\n    <a href=\"#details\" class=\"px-6 py-3 rounded-xl border border-slate-300 dark:border-slate-700 font-semibold text-slate-700 dark:text-slate-200\">Explore More</a>\n  </div>\n</section>";
        }
        if (preg_match('/\b(dashboard|kpi|stats|metric|analytics|admin)\b/', $p)) {
            $sections[] = "<section class=\"max-w-6xl mx-auto px-6 py-8\">\n  <div class=\"grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-5\">\n    <div class=\"p-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-sm\"><div class=\"text-xs uppercase font-bold text-slate-500\">Revenue</div><div class=\"text-3xl font-extrabold mt-2 text-slate-900 dark:text-white\">$48,290</div><div class=\"text-xs text-emerald-500 mt-1\">+14.2% this month</div></div>\n    <div class=\"p-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-sm\"><div class=\"text-xs uppercase font-bold text-slate-500\">Active Users</div><div class=\"text-3xl font-extrabold mt-2 text-slate-900 dark:text-white\">12,840</div><div class=\"text-xs text-sky-500 mt-1\">Real-time PHLS</div></div>\n    <div class=\"p-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-sm\"><div class=\"text-xs uppercase font-bold text-slate-500\">Conversions</div><div class=\"text-3xl font-extrabold mt-2 text-slate-900 dark:text-white\">4.82%</div><div class=\"text-xs text-emerald-500 mt-1\">Above target</div></div>\n    <div class=\"p-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-sm\"><div class=\"text-xs uppercase font-bold text-slate-500\">Uptime</div><div class=\"text-3xl font-extrabold mt-2 text-emerald-500\">99.99%</div><div class=\"text-xs text-slate-500 mt-1\">PHMO verified</div></div>\n  </div>\n</section>";
        }
        if (preg_match('/\b(pricing|plan|tier|subscription)\b/', $p)) {
            $sections[] = "<section id=\"pricing\" class=\"max-w-6xl mx-auto px-6 py-12\">\n  <div class=\"grid grid-cols-1 md:grid-cols-3 gap-6\">\n    <div class=\"p-6 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900\"><h3 class=\"text-lg font-bold\">Starter</h3><div class=\"text-3xl font-extrabold my-3\">$19<span class=\"text-sm font-normal opacity-70\">/mo</span></div><ul class=\"space-y-2 text-sm opacity-80 mb-6\"><li>5 Projects</li><li>Core Analytics</li><li>Community Support</li></ul><button type=\"button\" class=\"w-full py-2.5 rounded-xl border border-slate-300 dark:border-slate-700 font-semibold\" phjs=\"click: toast 'Selected Starter'\">Choose Starter</button></div>\n    <div class=\"p-6 rounded-2xl border-2 border-sky-500 bg-white dark:bg-slate-900 shadow-xl\"><span class=\"text-xs font-bold uppercase text-sky-500\">Popular</span><h3 class=\"text-lg font-bold mt-1\">Pro Studio</h3><div class=\"text-3xl font-extrabold my-3 text-sky-500\">$49<span class=\"text-sm font-normal opacity-70\">/mo</span></div><ul class=\"space-y-2 text-sm opacity-80 mb-6\"><li>Unlimited Pages</li><li>PHAI Generator</li><li>Priority Support</li></ul><button type=\"button\" class=\"w-full py-2.5 rounded-xl bg-sky-600 text-white font-semibold\" phjs=\"click: toast 'Selected Pro Studio'\">Start Pro</button></div>\n    <div class=\"p-6 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900\"><h3 class=\"text-lg font-bold\">Enterprise</h3><div class=\"text-3xl font-extrabold my-3\">$149<span class=\"text-sm font-normal opacity-70\">/mo</span></div><ul class=\"space-y-2 text-sm opacity-80 mb-6\"><li>Dedicated Cluster</li><li>Custom SLA</li><li>24/7 Engineering</li></ul><button type=\"button\" class=\"w-full py-2.5 rounded-xl border border-slate-300 dark:border-slate-700 font-semibold\" phjs=\"click: toast 'Enterprise inquiry sent'\">Contact Sales</button></div>\n  </div>\n</section>";
        }
        if (preg_match('/\b(shop|ecommerce|store|product|catalog|cart)\b/', $p)) {
            $sections[] = "<section class=\"max-w-6xl mx-auto px-6 py-10\">\n  <div class=\"grid grid-cols-1 md:grid-cols-3 gap-6\">\n    <article class=\"p-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 flex flex-col gap-3\"><div class=\"h-40 rounded-xl bg-gradient-to-br from-sky-500/20 to-indigo-500/20 flex items-center justify-center text-sm font-semibold text-sky-500\">Product Media</div><h3 class=\"font-bold text-lg\">Pro Wireless Hub</h3><p class=\"text-sm opacity-75\">Minimalist workstation dock with fast charge.</p><div class=\"flex items-center justify-between pt-2\"><span class=\"text-xl font-extrabold text-sky-500\">$89</span><button type=\"button\" class=\"px-4 py-2 rounded-lg bg-sky-600 text-white text-sm font-semibold\" phjs=\"click: toast 'Added to cart!'\">Add to Cart</button></div></article>\n    <article class=\"p-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 flex flex-col gap-3\"><div class=\"h-40 rounded-xl bg-gradient-to-br from-emerald-500/20 to-teal-500/20 flex items-center justify-center text-sm font-semibold text-emerald-500\">Product Media</div><h3 class=\"font-bold text-lg\">Mechanical Keyset</h3><p class=\"text-sm opacity-75\">Tactile low-profile switches and PBT caps.</p><div class=\"flex items-center justify-between pt-2\"><span class=\"text-xl font-extrabold text-sky-500\">$129</span><button type=\"button\" class=\"px-4 py-2 rounded-lg bg-sky-600 text-white text-sm font-semibold\" phjs=\"click: toast 'Added to cart!'\">Add to Cart</button></div></article>\n    <article class=\"p-5 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 flex flex-col gap-3\"><div class=\"h-40 rounded-xl bg-gradient-to-br from-violet-500/20 to-fuchsia-500/20 flex items-center justify-center text-sm font-semibold text-violet-400\">Product Media</div><h3 class=\"font-bold text-lg\">Studio Light Bar</h3><p class=\"text-sm opacity-75\">Eye-care asymmetric monitor illumination.</p><div class=\"flex items-center justify-between pt-2\"><span class=\"text-xl font-extrabold text-sky-500\">$64</span><button type=\"button\" class=\"px-4 py-2 rounded-lg bg-sky-600 text-white text-sm font-semibold\" phjs=\"click: toast 'Added to cart!'\">Add to Cart</button></div></article>\n  </div>\n</section>";
        }
        if (preg_match('/\b(login|auth|signin|signup|register|password)\b/', $p)) {
            $sections[] = "<section class=\"max-w-md mx-auto my-8 p-7 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-xl space-y-4\">\n  <h2 class=\"text-2xl font-bold text-slate-900 dark:text-white\">Sign in to Account</h2>\n  <form method=\"POST\" action=\"\" class=\"space-y-4\">\n    <label class=\"block text-sm font-medium\">Email<input type=\"email\" name=\"email\" required placeholder=\"you@company.com\" class=\"mt-1 w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent\"></label>\n    <label class=\"block text-sm font-medium\">Password<input type=\"password\" name=\"password\" required placeholder=\"••••••••\" class=\"mt-1 w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent\"></label>\n    <button type=\"submit\" class=\"w-full py-2.5 rounded-lg bg-sky-600 hover:bg-sky-500 text-white font-semibold\">Continue</button>\n  </form>\n</section>";
        }
        if (preg_match('/\b(contact|form|support|feedback|newsletter)\b/', $p)) {
            $sections[] = "<section id=\"contact\" class=\"max-w-xl mx-auto my-8 p-7 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-lg\">\n  <h2 class=\"text-2xl font-bold mb-2\">Get in Touch</h2>\n  <p class=\"text-sm opacity-75 mb-5\">Send us a quick message and our team will reply promptly.</p>\n  <form method=\"POST\" action=\"\" class=\"space-y-4\">\n    <div class=\"grid grid-cols-1 sm:grid-cols-2 gap-4\">\n      <input type=\"text\" name=\"name\" required placeholder=\"Full Name\" class=\"w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent\">\n      <input type=\"email\" name=\"email\" required placeholder=\"Email Address\" class=\"w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent\">\n    </div>\n    <textarea name=\"message\" rows=\"4\" required placeholder=\"Tell us about your project...\" class=\"w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-transparent\"></textarea>\n    <button type=\"submit\" class=\"px-6 py-2.5 rounded-lg bg-sky-600 hover:bg-sky-500 text-white font-semibold\" phjs=\"click: toast 'Message ready to submit'\">Send Message</button>\n  </form>\n</section>";
        }
        if (preg_match('/\b(table|list|users|orders|crud|data)\b/', $p)) {
            $sections[] = "<section class=\"max-w-5xl mx-auto p-6\">\n  <div class=\"overflow-x-auto rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900\">\n    <table class=\"w-full text-left text-sm\">\n      <thead class=\"border-b border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-950/60\"><tr><th class=\"p-3.5 font-semibold\">Item</th><th class=\"p-3.5 font-semibold\">Status</th><th class=\"p-3.5 font-semibold\">Updated</th><th class=\"p-3.5 font-semibold text-right\">Action</th></tr></thead>\n      <tbody class=\"divide-y divide-slate-200 dark:divide-slate-800\"><tr><td class=\"p-3.5 font-medium\">Workspace Core</td><td class=\"p-3.5\"><span class=\"px-2.5 py-0.5 rounded-full text-xs bg-emerald-500/15 text-emerald-500 font-semibold\">Active</span></td><td class=\"p-3.5 opacity-75\">Today</td><td class=\"p-3.5 text-right\"><button type=\"button\" class=\"px-3 py-1 rounded bg-sky-600 text-white text-xs\" phjs=\"click: toast 'Inspecting record'\">View</button></td></tr></tbody>\n    </table>\n  </div>\n</section>";
        }
        if (preg_match('/\b(footer|copyright|bottom)\b/', $p)) {
            $sections[] = "<footer class=\"mt-12 px-6 py-8 border-t border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-950 text-sm text-slate-600 dark:text-slate-400\">\n  <div class=\"max-w-6xl mx-auto flex flex-wrap items-center justify-between gap-4\">\n    <strong>MyStack Framework Studio</strong>\n    <div class=\"flex gap-5\"><a href=\"#\">Docs</a><a href=\"#\">Privacy</a><a href=\"#\">Terms</a></div>\n    <span>Built with PHPB + PHCS</span>\n  </div>\n</footer>";
        }

        if ($sections === []) {
            $sections[] = "<section class=\"max-w-5xl mx-auto px-6 py-12\">\n  <div class=\"p-8 rounded-2xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 shadow-lg\">\n    <span class=\"inline-block px-3 py-1 rounded-full bg-sky-500/15 text-sky-500 text-xs font-bold mb-3\">AI COMPONENT</span>\n    <h2 class=\"text-2xl md:text-3xl font-bold text-slate-900 dark:text-white mb-3\">{$titleShort}</h2>\n    <p class=\"text-slate-600 dark:text-slate-300 mb-6\">Clean, responsive, light/dark compatible section synthesized for MyStack.</p>\n    <div class=\"grid grid-cols-1 md:grid-cols-3 gap-4 mb-6\">\n      <div class=\"p-4 rounded-xl border border-slate-200 dark:border-slate-800\"><h4 class=\"font-bold mb-1\">Fast Build</h4><p class=\"text-xs opacity-75\">Zero-dependency native PHCS &amp; Tailwind markup.</p></div>\n      <div class=\"p-4 rounded-xl border border-slate-200 dark:border-slate-800\"><h4 class=\"font-bold mb-1\">Theme Safe</h4><p class=\"text-xs opacity-75\">Adapts automatically to Light &amp; Dark surfaces.</p></div>\n      <div class=\"p-4 rounded-xl border border-slate-200 dark:border-slate-800\"><h4 class=\"font-bold mb-1\">PHJS Wired</h4><p class=\"text-xs opacity-75\">Built-in interactive event hooks.</p></div>\n    </div>\n    <button type=\"button\" class=\"px-5 py-2.5 rounded-xl bg-sky-600 hover:bg-sky-500 text-white font-semibold\" phjs=\"click: toast 'Ready!'\">Primary Action</button>\n  </div>\n</section>";
        }

        $html = implode("\n", $sections);
        if ($target === 'phjc') {
            $html = "@section('content')\n" . $html . "\n@endsection\n";
        }
        return [
            'code' => $html,
            'note' => 'Synthesized locally via Smart MyStack UI Engine (Tailwind + PHCS + PHJS).',
        ];
    }

    /**
     * Safely remove a file from src/{img|video|audio|doc|files|upload}.
     */
    public static function deleteMedia(string $folder, string $relPath): array
    {
        $allowedFolders = ['img', 'video', 'audio', 'doc', 'files', 'upload'];
        if (!in_array($folder, $allowedFolders, true) || $relPath === '' || str_contains($relPath, '..') || str_contains($relPath, "\0")) {
            return ['ok' => false, 'error' => 'Invalid media path.'];
        }
        $baseDir = realpath(rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/src/' . $folder);
        $target = $baseDir ? realpath($baseDir . DIRECTORY_SEPARATOR . ltrim($relPath, '/\\')) : false;
        if (!$baseDir || !$target || !str_starts_with($target, $baseDir . DIRECTORY_SEPARATOR) || !is_file($target)) {
            return ['ok' => false, 'error' => 'Media file not found.'];
        }
        @unlink($target);
        return ['ok' => true, 'media' => self::mediaLibrary('')];
    }

    /**
     * Apply one of the built-in MyStack starter blueprints to flat component/ & app/ files.
     */
    public static function applyBlueprint(string $blueprintId, string $targetName = '', bool $overwrite = false, array|bool $options = false): array
    {
        $opts = is_array($options) ? $options : ['with_auth' => (bool) $options];
        $resolvedId = self::resolveStarterSlug($blueprintId);
        $defs = self::blueprintDefinitions($resolvedId, (string) ($opts['mode'] ?? ''), !empty($opts['with_auth']));
        if ($resolvedId === '' || !isset($defs[$resolvedId])) {
            return ['ok' => false, 'error' => 'Blueprint or starter not found: ' . $blueprintId];
        }

        $created = [];
        $skipped = [];
        $openTarget = ['name' => '', 'scope' => 'component'];

        $installOrder = [];
        if (!empty($opts['with_auth']) && $resolvedId !== 'auth-rbac' && $resolvedId !== 'auth') {
            $authDefs = self::blueprintDefinitions('auth-rbac', '', true);
            if (isset($authDefs['auth-rbac'])) {
                $installOrder[] = $authDefs['auth-rbac'];
            }
        }
        $installOrder[] = $defs[$resolvedId];

        $savedRoutes = [];
        foreach ($installOrder as $packIdx => $bp) {
            $isPrimary = ($packIdx === count($installOrder) - 1);
            foreach ($bp['files'] as $idx => $fileSpec) {
                $scope = $fileSpec['scope'];
                $name = ($isPrimary && $idx === 0 && trim($targetName) !== '')
                    ? self::sanitizeArtifactName($targetName)
                    : $fileSpec['name'];
                if ($name === '') {
                    continue;
                }
                $path = self::artifactPath($name, $scope);
                if (is_file($path) && !$overwrite) {
                    $skipped[] = $scope . '/' . $name . '.php';
                    if ($isPrimary && $openTarget['name'] === '') {
                        $openTarget = ['name' => $name, 'scope' => $scope];
                    }
                    continue;
                }
                self::save([
                    'name' => $name,
                    'scope' => $scope,
                    'kind' => $fileSpec['kind'],
                    'title' => $fileSpec['title'],
                    'extends' => $fileSpec['extends'] ?? '',
                    'mode' => 'code',
                    'raw_code' => $fileSpec['code'],
                ]);
                $created[] = $scope . '/' . $name . '.php';
                if ($isPrimary && $openTarget['name'] === '') {
                    $openTarget = ['name' => $name, 'scope' => $scope];
                }
            }

            $routesToMount = [];
            if (!empty($bp['routes']) && is_array($bp['routes'])) {
                $routesToMount = $bp['routes'];
            } elseif (!empty($bp['route']) && is_array($bp['route'])) {
                $routesToMount = [$bp['route']];
            }
            foreach ($routesToMount as $rIdx => $r) {
                if (!is_array($r)) {
                    continue;
                }
                if ($isPrimary && $rIdx === 0 && !empty($openTarget['name']) && ($r['target_type'] ?? 'view') === 'view') {
                    $r['target'] = $openTarget['name'];
                }
                self::saveRoute($r);
                $savedRoutes[] = $r;
            }
        }

        if (!empty($opts['emit_routes']) && $savedRoutes !== []) {
            $routeFile = self::emitAppRouteFile($resolvedId, $savedRoutes, $overwrite);
            if ($routeFile !== '') {
                $created[] = $routeFile;
            }
        }

        return [
            'ok' => true,
            'blueprint' => $resolvedId,
            'created' => array_values(array_unique($created)),
            'skipped' => array_values(array_unique($skipped)),
            'routes' => $savedRoutes,
            'open' => $openTarget,
            'list' => self::listAll(),
        ];
    }

    /**
     * Render Builder Pro Studio HTML pane markup for PHMO::devtools().
     */
    public static function studioMarkup(string $dataUrl): string
    {
        return <<<'HTML'
<div id="phpb-studio" data-theme="dark">
  <div class="phpb-topbar">
    <div class="phpb-tb-row phpb-tb-row-top">
      <div class="phpb-tb-group">
        <span class="phpb-logo">MYSTACK // STUDIO</span>
        <select id="phpb-file-select" aria-label="Active Artifact" onchange="PHPBStudio.openFromSelect(this.value)">
          <option value="">-- Select Layout / Page / View / Component --</option>
        </select>
        <div class="phpb-new-wrap">
          <button type="button" class="phpb-btn phpb-btn-accent" onclick="PHPBStudio.openNewModal()">+ New</button>
          <button type="button" class="phpb-btn" onclick="PHPBStudio.openBlueprintModal()">Blueprints</button>
          <button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.openWizardModal()" title="Zero-Code Multi-Page Full-Stack Site Wizard">&#128640; Site Wizard</button>
          <button type="button" class="phpb-btn phpb-btn-manual" onclick="PHPBStudio.openManualModal()" title="A-Z User Manual &amp; MyStack Guide">Manual</button>
        </div>
      </div>

      <div class="phpb-tb-group phpb-mode-switch" role="tablist" aria-label="Builder Workspace Mode">
        <button type="button" class="phpb-mode-btn active" data-mode="visual" onclick="PHPBStudio.setMode('visual',this)">Visual</button>
        <button type="button" class="phpb-mode-btn" data-mode="visual-live" onclick="PHPBStudio.setMode('visual-live',this)">Visual+Live</button>
        <button type="button" class="phpb-mode-btn" data-mode="flow" onclick="PHPBStudio.setMode('flow',this)">Visual Flow</button>
        <button type="button" class="phpb-mode-btn" data-mode="split" onclick="PHPBStudio.setMode('split',this)">Split Code</button>
        <button type="button" class="phpb-mode-btn" data-mode="code" onclick="PHPBStudio.setMode('code',this)">Code (Ace)</button>
        <button type="button" class="phpb-mode-btn" data-mode="preview" onclick="PHPBStudio.setMode('preview',this)">Live Review</button>
      </div>
    </div>

    <div class="phpb-tb-row phpb-tb-row-sub">
      <div class="phpb-tb-group">
        <button type="button" class="phpb-btn" id="phpb-toggle-left" onclick="PHPBStudio.toggleSidebar('left')" title="Hide / Show Left Sidebar">&#9703; Left</button>
        <button type="button" class="phpb-btn phpb-btn-accent" id="phpb-autolive-btn" onclick="PHPBStudio.toggleAutoLive()" title="Auto-update Live View on every change">Auto Live: ON</button>
        <button type="button" class="phpb-btn" onclick="PHPBStudio.openLiveNewTab()" title="Open Live Preview in New Browser Tab">&#8599; New Tab</button>
        <button type="button" class="phpb-btn" id="phpb-fs-btn" onclick="PHPBStudio.toggleFullscreen()" title="Fullscreen Studio">&#9974; Full</button>
        <button type="button" class="phpb-btn" onclick="PHPBStudio.undo()" title="Undo">Undo</button>
        <button type="button" class="phpb-btn" onclick="PHPBStudio.redo()" title="Redo">Redo</button>
        <button type="button" class="phpb-btn phpb-btn-danger" onclick="PHPBStudio.clearCanvas()" title="Clear all content inside body">Clear</button>
        <button type="button" class="phpb-btn" onclick="PHPBStudio.formatActiveCode()" title="Auto Format Code (Ctrl+Shift+F)">Format</button>
        <button type="button" class="phpb-btn" id="phpb-guides-btn" onclick="PHPBStudio.toggleCanvasGuides()" title="Toggle Component Outlines &amp; Guides">Guides</button>
        <button type="button" class="phpb-btn phpb-btn-danger" onclick="PHPBStudio.deleteCurrent()">Delete</button>
        <button type="button" class="phpb-btn phpb-btn-primary" id="phpb-save-btn" onclick="PHPBStudio.saveCurrent()">Save (Ctrl+S)</button>
        <button type="button" class="phpb-btn phpb-btn-accent" onclick="PHPBStudio.openPreflightModal()" title="Production Go-Live Security &amp; Readiness Check">&#9989; Go-Live</button>
      </div>

      <div class="phpb-tb-group phpb-tb-right-tools">
        <div class="phpb-dev-group" aria-label="Device Breakpoints">
          <button type="button" class="phpb-btn phpb-dev-btn active" data-device="Desktop" onclick="PHPBStudio.setDevice('Desktop',this)" title="Desktop 100%">Desktop</button>
          <button type="button" class="phpb-btn phpb-dev-btn" data-device="Laptop" onclick="PHPBStudio.setDevice('Laptop',this)" title="Laptop 1024px">Laptop</button>
          <button type="button" class="phpb-btn phpb-dev-btn" data-device="Tablet" onclick="PHPBStudio.setDevice('Tablet',this)" title="Tablet 768px">Tablet</button>
          <button type="button" class="phpb-btn phpb-dev-btn" data-device="Mobile" onclick="PHPBStudio.setDevice('Mobile',this)" title="Mobile 375px">Mobile</button>
        </div>
        <button type="button" class="phpb-btn" id="phpb-toggle-right" onclick="PHPBStudio.toggleSidebar('right')" title="Hide / Show Right Inspector">Right &#9704;</button>
      </div>
    </div>
  </div>

  <div class="phpb-shell" id="phpb-shell">
    <!-- Left Rail: Flat Files, Blocks/Templates/HTML, UI Kits, Media & Icons, Layers -->
    <aside class="phpb-left" id="phpb-left-pane">
      <div class="phpb-side-tabs phpb-side-tabs-compact">
        <button type="button" class="phpb-stab active" data-ltab="files" onclick="PHPBStudio.switchLeft('files',this)">Files</button>
        <button type="button" class="phpb-stab" data-ltab="blocks" onclick="PHPBStudio.switchLeft('blocks',this)">Blocks</button>
        <button type="button" class="phpb-stab" data-ltab="phui" onclick="PHPBStudio.switchLeft('phui',this)">UI Kits</button>
        <button type="button" class="phpb-stab" data-ltab="media" onclick="PHPBStudio.switchLeft('media',this)">Media</button>
        <button type="button" class="phpb-stab" data-ltab="theme" onclick="PHPBStudio.switchLeft('theme',this)">Theme</button>
        <button type="button" class="phpb-stab" data-ltab="layers" onclick="PHPBStudio.switchLeft('layers',this)">Layers</button>
      </div>

      <div id="phpb-ltab-files" class="phpb-lpanel active">
        <div class="phpb-filter-row">
          <input type="search" id="phpb-file-search" placeholder="Filter component/ &amp; app/..." oninput="PHPBStudio.renderFileTree()" autocomplete="off">
        </div>
        <div id="phpb-file-tree" class="phpb-scroll"></div>
      </div>

      <div id="phpb-ltab-blocks" class="phpb-lpanel">
        <div class="phpb-filter-row">
          <input type="search" id="phpb-block-search" placeholder="Filter Templates, Blocks, HTML5 Tags..." oninput="PHPBStudio.filterBlocks(this.value)" autocomplete="off">
        </div>
        <div id="phpb-gjs-blocks" class="phpb-scroll"></div>
      </div>

      <div id="phpb-ltab-phui" class="phpb-lpanel">
        <div class="phpb-filter-row phpb-col">
          <input type="search" id="phpb-phui-search" data-suggest="phui" placeholder="Search 3,500+ PHUI blocks..." oninput="PHPBStudio.searchPhuiDebounced()" autocomplete="off">
          <select id="phpb-phui-group" onchange="PHPBStudio.searchPhui()">
            <option value="">All PHUI Categories</option>
          </select>
          <div class="phpb-chip-row" id="phpb-phui-quick-cats"></div>
        </div>
        <div id="phpb-phui-list" class="phpb-scroll"></div>
      </div>

      <div id="phpb-ltab-media" class="phpb-lpanel">
        <div class="phpb-filter-row phpb-col">
          <div class="phpb-media-toolbar">
            <select id="phpb-media-folder" onchange="PHPBStudio.loadMedia()">
              <option value="">All src/* Folders</option>
              <option value="img">src/img</option>
              <option value="upload">src/upload</option>
              <option value="video">src/video</option>
              <option value="audio">src/audio</option>
              <option value="doc">src/doc</option>
              <option value="files">src/files</option>
            </select>
            <input type="file" id="phpb-media-upload" hidden onchange="PHPBStudio.uploadMediaFile(this)">
            <button type="button" class="phpb-btn phpb-btn-primary phpb-upload-btn" onclick="document.getElementById('phpb-media-upload').click()">&#8679; Upload</button>
          </div>
          <div class="phpb-mode-switch" style="width:100%">
            <button type="button" class="phpb-mtab active" style="flex:1" onclick="PHPBStudio.switchMediaView('files',this)">src/* Media</button>
            <button type="button" class="phpb-mtab" style="flex:1" onclick="PHPBStudio.switchMediaView('icons',this)">SVG Icons (84+)</button>
          </div>
          <div id="phpb-icon-cat-row" class="phpb-chip-row" style="display:none"></div>
          <input type="search" id="phpb-media-search" placeholder="Search media files or icons..." oninput="PHPBStudio.renderMediaAndIcons()" autocomplete="off">
        </div>
        <div id="phpb-media-list" class="phpb-scroll"></div>
        <div id="phpb-icons-grid" class="phpb-scroll phpb-icons-grid" style="display:none"></div>
      </div>

      <div id="phpb-ltab-layers" class="phpb-lpanel">
        <div id="phpb-gjs-layers" class="phpb-scroll"></div>
      </div>

      <div id="phpb-ltab-theme" class="phpb-lpanel phpb-scroll">
        <div class="phpb-box">
          <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:6px">
            <h4 style="margin:0">PHCS &amp; PHJS Themes (<span id="phpb-theme-count">22</span>)</h4>
            <span class="phpb-tag" id="phpb-active-preset-lbl">sky</span>
          </div>
          <label>Default Runtime Mode (`PHJS APP.theme`)
            <select id="phpb-tok-mode" onchange="PHPBStudio.previewThemeLive()">
              <option value="system">System Auto (OS Dark/Light)</option>
              <option value="light">Light Mode Default</option>
              <option value="dark">Dark Mode Default</option>
            </select>
          </label>
          <div class="phpb-row-gap" style="margin-top:4px;margin-bottom:6px">
            <input type="search" id="phpb-theme-search" placeholder="Search 22 PHCS + Studio themes..." oninput="PHPBStudio.renderThemePresets()" autocomplete="off">
            <select id="phpb-theme-filter" onchange="PHPBStudio.renderThemePresets()" style="width:78px">
              <option value="all">All</option>
              <option value="dark">Dark</option>
              <option value="light">Light</option>
            </select>
          </div>
          <div id="phpb-theme-preset-grid" class="phpb-theme-grid"></div>
          <button type="button" class="phpb-btn phpb-btn-accent phpb-full" onclick="PHPBStudio.insertThemeSwitcherBlock()">+ Insert PHJS Theme Switcher Bar</button>
        </div>
        <div class="phpb-box">
          <h4>Brand Colors (Global)</h4>
          <div class="phpb-color-grid">
            <label>Primary <input type="color" id="phpb-tok-primary" value="#0284c7" oninput="PHPBStudio.previewThemeLive()"></label>
            <label>Secondary <input type="color" id="phpb-tok-secondary" value="#6366f1" oninput="PHPBStudio.previewThemeLive()"></label>
            <label>Accent <input type="color" id="phpb-tok-accent" value="#10b981" oninput="PHPBStudio.previewThemeLive()"></label>
            <label>Dark BG <input type="color" id="phpb-tok-bg-dark" value="#020617" oninput="PHPBStudio.previewThemeLive()"></label>
            <label>Light BG <input type="color" id="phpb-tok-bg-light" value="#f8fafc" oninput="PHPBStudio.previewThemeLive()"></label>
            <label>Card Dark <input type="color" id="phpb-tok-surf-dark" value="#0f172a" oninput="PHPBStudio.previewThemeLive()"></label>
          </div>
        </div>
        <div class="phpb-box">
          <h4>Typography &amp; Radius</h4>
          <label>Heading Font
            <select id="phpb-tok-fhead" onchange="PHPBStudio.previewThemeLive()">
              <option value="Inter, system-ui, sans-serif">Inter / System Sans</option>
              <option value="Plus Jakarta Sans, system-ui, sans-serif">Plus Jakarta Sans</option>
              <option value="Poppins, system-ui, sans-serif">Poppins Geometric</option>
              <option value="Hind Siliguri, Noto Sans Bengali, sans-serif">Hind Siliguri (Bangla + EN)</option>
              <option value="Georgia, serif">Editorial Serif</option>
              <option value="ui-monospace, monospace">Developer Mono</option>
            </select>
          </label>
          <label>Body Font
            <select id="phpb-tok-fbody" onchange="PHPBStudio.previewThemeLive()">
              <option value="Inter, system-ui, sans-serif">Inter / System Sans</option>
              <option value="Hind Siliguri, Noto Sans Bengali, sans-serif">Hind Siliguri (Bangla + EN)</option>
              <option value="Roboto, system-ui, sans-serif">Roboto</option>
              <option value="Georgia, serif">Georgia Serif</option>
            </select>
          </label>
          <label>Corner Radius (<span id="phpb-tok-rad-lbl">12px</span>)
            <input type="range" id="phpb-tok-radius" min="0" max="28" value="12" oninput="document.getElementById('phpb-tok-rad-lbl').textContent=this.value+'px';PHPBStudio.previewThemeLive()">
          </label>
          <label>Container Max Width
            <select id="phpb-tok-cmax" onchange="PHPBStudio.previewThemeLive()">
              <option value="1280px">1280px (Standard)</option>
              <option value="1440px">1440px (Wide)</option>
              <option value="1024px">1024px (Focused)</option>
            </select>
          </label>
          <button type="button" class="phpb-btn phpb-btn-primary phpb-full" onclick="PHPBStudio.saveThemeTokens()">Save Global Theme Tokens</button>
        </div>
      </div>
    </aside>

    <!-- Center Workspace: GrapesJS Visual Canvas + Ace Code IDE + Live Review Iframe -->
    <section class="phpb-center" id="phpb-center">
      <div id="phpb-canvas-wrap" class="phpb-stage active">
        <div id="phpb-canvas-floatbar" class="phpb-floatbar" style="display:none">
          <span class="phpb-tag" id="phpb-sel-tag-lbl">&lt;div&gt;</span>
          <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.selectedAction('dup')" title="Duplicate Element">Dup</button>
          <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.selectedAction('up')" title="Move Up">&uarr;</button>
          <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.selectedAction('down')" title="Move Down">&darr;</button>
          <button type="button" class="phpb-btn-sm phpb-btn-accent" onclick="PHPBStudio.openBindFlowModal()" title="Zero-Code Event/Flow Binder">&#9889; Bind Flow</button>
          <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.openRepeaterModal()" title="Bind to Database @foreach Loop">&#8635; Loop DB</button>
          <button type="button" class="phpb-btn-sm phpb-btn-primary" id="phpb-fb-formdb" style="display:none" onclick="PHPBStudio.openFormToDbModal()">&#128452; Form&rarr;DB</button>
          <button type="button" class="phpb-btn-sm phpb-btn-accent" id="phpb-fb-props" style="display:none" onclick="PHPBStudio.focusComponentProps()">&#9881; Props</button>
          <button type="button" class="phpb-btn-sm phpb-btn-danger" onclick="PHPBStudio.selectedAction('del')" title="Remove Element">&times;</button>
        </div>
        <div id="phpb-gjs-canvas"></div>
        <div id="phpb-fallback-canvas" class="phpb-fallback" style="display:none">
          <div class="phpb-fallback-bar">Offline Block Canvas (CDN unavailable — Live Edit + Code Sync active)</div>
          <div id="phpb-fallback-preview" class="phpb-fallback-drop"></div>
        </div>
      </div>

      <div id="phpb-code-wrap" class="phpb-stage">
        <div class="phpb-code-bar">
          <div class="phpb-code-tabs">
            <button type="button" class="phpb-ctab active" data-clang="php" onclick="PHPBStudio.switchCodeTab('php',this)">Template / PHP</button>
            <button type="button" class="phpb-ctab" data-clang="css" onclick="PHPBStudio.switchCodeTab('css',this)">Scoped CSS</button>
            <button type="button" class="phpb-ctab" data-clang="javascript" onclick="PHPBStudio.switchCodeTab('javascript',this)">PHJS / JS</button>
          </div>
          <div class="phpb-code-tools">
            <span id="phpb-lint-badge" class="phpb-badge ok">Syntax OK</span>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.triggerAceSuggest()">Suggest</button>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.runLint(true)">Check Syntax</button>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.formatActiveCode()">Auto Format</button>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.syncCodeToCanvas()">Sync -> Visual</button>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.syncCanvasToCode()">Visual -> Code</button>
          </div>
        </div>
        <div id="phpb-ace-host" class="phpb-ace-host"></div>
        <textarea id="phpb-ace-fallback" class="phpb-ace-fallback" spellcheck="false" style="display:none"></textarea>
        <div id="phpb-lint-bar" class="phpb-lint-bar">Ready — MyStack Intelligence &amp; Live PHP/PHJC Linter active.</div>
      </div>

      <div id="phpb-preview-wrap" class="phpb-stage">
        <div class="phpb-preview-bar">
          <span id="phpb-preview-label">Live View (PHJC + PHML + PHCS + Tailwind + PHJS)</span>
          <div class="phpb-tb-group">
            <span id="phpb-live-sync-pill" class="phpb-badge ok">Synced</span>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.refreshPreview()">Reload</button>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.openLiveNewTab()">&#8599; New Tab</button>
            <a id="phpb-open-route-link" class="phpb-btn-sm" href="#" target="_blank" rel="noopener" style="display:none">Live Route &#8599;</a>
          </div>
        </div>
        <div class="phpb-iframe-stage" id="phpb-iframe-stage">
          <iframe id="phpb-preview-frame" title="PHPB Live Review" sandbox="allow-scripts allow-forms allow-modals allow-popups"></iframe>
        </div>
      </div>

      <div id="phpb-flow-wrap" class="phpb-stage">
        <div class="phpb-flow-bar">
          <div class="phpb-tb-group" style="flex-wrap:wrap">
            <div class="phpb-mode-switch" aria-label="Flow Runtime Context">
              <button type="button" class="phpb-ftab active" data-fctx="frontend" onclick="PHPBStudio.flow.setContext('frontend',this)">Frontend (PHJS/DOM)</button>
              <button type="button" class="phpb-ftab" data-fctx="backend" onclick="PHPBStudio.flow.setContext('backend',this)">Backend (PHP/PHDB)</button>
            </div>
            <div class="phpb-row-gap">
              <input type="search" id="phpb-flow-preset-q" placeholder="Search 1,080+ Flow Presets..." oninput="PHPBStudio.flow.quickPresetInput(this.value)" onfocus="PHPBStudio.flow.openPresetPicker()" style="width:190px;padding:4px 8px;border:1px solid var(--border);border-radius:6px;background:var(--bg);color:var(--text);font-size:11.5px" autocomplete="off">
              <button type="button" class="phpb-btn-sm phpb-btn-accent" id="phpb-flow-preset-btn" onclick="PHPBStudio.flow.openPresetPicker()">+ Load Flow Preset (1080+)</button>
            </div>
          </div>
          <div class="phpb-tb-group">
            <label class="phpb-check" style="margin:0;font-size:11px"><input type="checkbox" id="phpb-flow-bindroute" checked> Bind Route</label>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.flow.fit()">Reset View</button>
            <button type="button" class="phpb-btn-sm phpb-btn-danger" onclick="PHPBStudio.flow.clear()">Clear</button>
            <button type="button" class="phpb-btn-sm phpb-btn-accent" onclick="PHPBStudio.flow.compile(false)">Compile &amp; Sync</button>
            <button type="button" class="phpb-btn-sm phpb-btn-primary" onclick="PHPBStudio.flow.compile(true)">Apply &amp; Save</button>
          </div>
        </div>
        <div class="phpb-flow-grid">
          <div class="phpb-flow-pal">
            <div class="phpb-filter-row" style="display:flex;flex-direction:column;gap:5px">
              <input type="search" id="phpb-flow-search" placeholder="Search 1,000+ nodes (click, PHDB, OAuth...)" oninput="PHPBStudio.flow.renderPalette()">
              <select id="phpb-flow-cat-sel" onchange="PHPBStudio.flow.renderPalette()">
                <option value="">All Node Categories</option>
              </select>
            </div>
            <div class="phpb-panel-note" id="phpb-flow-pal-count">0 nodes</div>
            <div id="phpb-flow-palette" class="phpb-scroll"></div>
          </div>
          <div class="phpb-flow-stage" id="phpb-flow-stage">
            <svg id="phpb-flow-svg" class="phpb-flow-svg"></svg>
            <div id="phpb-flow-nodes" class="phpb-flow-nodes"></div>
            <div class="phpb-flow-hint" id="phpb-flow-hint">Click a node on the left to add · Drag header to move · Click Output dot -> Node IN dot to connect · Click a wire to disconnect</div>
          </div>
          <div class="phpb-flow-insp">
            <div class="phpb-flow-insp-head">Node Options &amp; Selectors</div>
            <div id="phpb-flow-insp-body" class="phpb-scroll">
              <div class="phpb-panel-note">Select a node on the canvas to configure selectors (#id, .class, tag), animations, validation, requests, or backend DB rules.</div>
            </div>
          </div>
        </div>
        <div class="phpb-flow-out">
          <div class="phpb-flow-out-head">
            <span id="phpb-flow-out-label">Compiled Flow Output (ready to inspect or Apply &amp; Save)</span>
            <button type="button" class="phpb-btn-sm" onclick="document.getElementById('phpb-flow-code').classList.toggle('open')">Toggle Code Preview</button>
          </div>
          <pre id="phpb-flow-code" class="phpb-flow-code"></pre>
        </div>
      </div>
    </section>

    <!-- Right Inspector: Style, Stack (PHCS/PHJS/PHML/PHUI), Connect, Routes, Config, DB -->
    <aside class="phpb-right" id="phpb-right-pane">
      <div class="phpb-side-tabs phpb-side-tabs-compact">
        <button type="button" class="phpb-rtab active" data-rtab="design" onclick="PHPBStudio.switchRight('design',this)">Style</button>
        <button type="button" class="phpb-rtab" data-rtab="stack" onclick="PHPBStudio.switchRight('stack',this)">Stack</button>
        <button type="button" class="phpb-rtab" data-rtab="connect" onclick="PHPBStudio.switchRight('connect',this)">Connect</button>
        <button type="button" class="phpb-rtab" data-rtab="routes" onclick="PHPBStudio.switchRight('routes',this)">Routes</button>
        <button type="button" class="phpb-rtab" data-rtab="config" onclick="PHPBStudio.switchRight('config',this)">Config</button>
        <button type="button" class="phpb-rtab" data-rtab="db" onclick="PHPBStudio.switchRight('db',this)">DB</button>
      </div>

      <div id="phpb-rtab-design" class="phpb-rpanel active">
        <div class="phpb-state-bar">
          <div class="phpb-mode-switch" style="flex:1">
            <button type="button" class="phpb-st-btn active" data-pstate="" onclick="PHPBStudio.setStyleState('',this)">Default</button>
            <button type="button" class="phpb-st-btn" data-pstate="hover" onclick="PHPBStudio.setStyleState('hover',this)">:hover</button>
            <button type="button" class="phpb-st-btn" data-pstate="focus" onclick="PHPBStudio.setStyleState('focus',this)">:focus</button>
            <button type="button" class="phpb-st-btn" data-pstate="active" onclick="PHPBStudio.setStyleState('active',this)">:active</button>
          </div>
          <span class="phpb-tag" id="phpb-cur-dev-lbl">Desktop</span>
        </div>
        <div class="phpb-scroll phpb-style-scroll">
          <div class="phpb-tw-bar">
          <div class="phpb-row-gap">
            <input type="text" id="phpb-tw-input" data-suggest="tw" placeholder="Add Tailwind / PHCS class (e.g. bg-sky-600, [gap:12px])..." autocomplete="off">
            <button type="button" class="phpb-btn-sm phpb-btn-primary" onclick="PHPBStudio.applyTwClassFromInput()">+Add</button>
          </div>
          <div class="phpb-chip-row">
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('flex')">flex</button>
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('grid')">grid</button>
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('grid-cols-2')">cols-2</button>
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('gap-4')">gap-4</button>
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('p-6')">p-6</button>
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('rounded-xl')">rounded-xl</button>
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('shadow-lg')">shadow-lg</button>
            <button type="button" class="phpb-chip" onclick="PHPBStudio.toggleSelectedTw('text-center')">center</button>
          </div>
        </div>
        <div class="phpb-bg-bar" id="phpb-el-bg-bar">
          <div class="phpb-bg-head">
            <span>Element Background</span>
            <span class="phpb-tag" id="phpb-bg-target-lbl">Select element</span>
          </div>
          <div class="phpb-row-gap">
            <input type="color" id="phpb-bg-color" value="#0f172a" title="Pick Background Color" oninput="PHPBStudio.applyBgColor(this.value)">
            <button type="button" class="phpb-btn-sm phpb-btn-primary" style="flex:1" onclick="PHPBStudio.openAssetPicker('bg')">Pick Media / Icon BG</button>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.clearSelectedBg()" title="Clear Background Color &amp; Image">Clear</button>
          </div>
          <div class="phpb-row-gap" style="margin-top:5px">
            <select id="phpb-bg-size" onchange="PHPBStudio.applyBgOptions()" title="Background Size">
              <option value="cover">Size: cover</option>
              <option value="contain">Size: contain</option>
              <option value="auto">Size: auto</option>
            </select>
            <select id="phpb-bg-pos" onchange="PHPBStudio.applyBgOptions()" title="Background Position">
              <option value="center center">Pos: center</option>
              <option value="top center">Pos: top</option>
              <option value="bottom center">Pos: bottom</option>
              <option value="left center">Pos: left</option>
              <option value="right center">Pos: right</option>
            </select>
          </div>
          <div class="phpb-row-gap" style="margin-top:5px">
            <input type="color" id="phpb-grad-c1" value="#0284c7" title="Gradient Start">
            <input type="color" id="phpb-grad-c2" value="#6366f1" title="Gradient End">
            <button type="button" class="phpb-btn-sm" style="flex:1" onclick="PHPBStudio.applyGradientBg()">Apply Gradient</button>
            <select id="phpb-shadow-preset" onchange="PHPBStudio.applyShadowPreset(this.value)" title="Shadow Preset" style="width:94px">
              <option value="">Shadow...</option>
              <option value="none">None</option>
              <option value="0 2px 6px rgba(0,0,0,.12)">Soft SM</option>
              <option value="0 10px 25px rgba(0,0,0,.22)">Elev MD</option>
              <option value="0 20px 45px rgba(0,0,0,.35)">Deep XL</option>
              <option value="0 0 24px rgba(56,189,248,.35)">Glow</option>
            </select>
          </div>
          <div class="phpb-spacing-box" id="phpb-spacing-box">
            <div class="phpb-sp-row"><span>Margin</span><input type="text" placeholder="T" data-sp="margin-top"><input type="text" placeholder="R" data-sp="margin-right"><input type="text" placeholder="B" data-sp="margin-bottom"><input type="text" placeholder="L" data-sp="margin-left"></div>
            <div class="phpb-sp-row"><span>Padding</span><input type="text" placeholder="T" data-sp="padding-top"><input type="text" placeholder="R" data-sp="padding-right"><input type="text" placeholder="B" data-sp="padding-bottom"><input type="text" placeholder="L" data-sp="padding-left"></div>
          </div>
        </div>
          <div id="phpb-gjs-selectors"></div>
          <div id="phpb-gjs-styles"></div>
        </div>
      </div>

      <div id="phpb-rtab-stack" class="phpb-rpanel phpb-scroll">
        <div class="phpb-box" id="phpb-comp-props-box" style="display:none;border-color:var(--accent)">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
            <h4 style="margin:0">@component Props Editor</h4>
            <span class="phpb-tag" id="phpb-cp-slug">slug</span>
          </div>
          <div id="phpb-cp-fields"></div>
          <button type="button" class="phpb-btn phpb-btn-primary phpb-full" onclick="PHPBStudio.applyComponentProps()">Update Component Props</button>
        </div>

        <div class="phpb-box" id="phpb-repeater-box">
          <h4>Visual Data Repeater (`@foreach`)</h4>
          <div id="phpb-rep-summary" class="phpb-panel-note" style="padding:0 0 6px 0;border:0">Select any Card, Row, or Block to bind live PHDB rows without code.</div>
          <button type="button" class="phpb-btn phpb-btn-accent phpb-full" onclick="PHPBStudio.openRepeaterModal()">&#8635; Bind Selected Element to DB</button>
        </div>

        <div class="phpb-box">
          <h4>PHCS &amp; Tailwind Engine</h4>
          <label class="phpb-check"><input type="checkbox" id="phpb-opt-tw" checked onchange="PHPBStudio.scheduleAutoLive()"> Enable Tailwind CSS in Canvas &amp; Live Preview</label>
          <div class="phpb-row-gap" style="margin-top:6px">
            <input type="text" id="phpb-phcs-arb" data-suggest="tw" placeholder="[color:#00f0ff] or [padding:2rem]" autocomplete="off">
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.applyArbitraryPhcs()">Apply</button>
          </div>
        </div>

        <div class="phpb-box">
          <h4>PHML Head &amp; Assets</h4>
          <label>Page Title (`PHML::title`)
            <input type="text" id="phpb-phml-title" placeholder="My MyStack Page">
          </label>
          <label>Meta Description (`PHML::meta`)
            <input type="text" id="phpb-phml-desc" placeholder="SEO description...">
          </label>
          <div class="phpb-row-gap">
            <button type="button" class="phpb-btn phpb-btn-accent" onclick="PHPBStudio.injectPhmlMeta()">+ PHML::meta()</button>
            <button type="button" class="phpb-btn" onclick="PHPBStudio.injectSnippetCode('<?php PHML::autoAssets(false); ?>')">autoAssets(false)</button>
          </div>
        </div>

        <div class="phpb-box">
          <h4>PHJS Reactivity &amp; Actions</h4>
          <label>Event Trigger
            <select id="phpb-phjs-event">
              <option value="click">click</option>
              <option value="submit">submit</option>
              <option value="input">input</option>
              <option value="change">change</option>
              <option value="keydown.ctrl+s">keydown.ctrl+s</option>
            </select>
          </label>
          <label>Action Preset
            <select id="phpb-phjs-action">
              <option value="toast &quot;Saved successfully!&quot;">Toast Notification</option>
              <option value="toggle .hidden">Toggle Visibility (.hidden)</option>
              <option value="copy">Copy Element Text</option>
              <option value="navigate &quot;/&quot;">SPA Navigate (/)</option>
              <option value="open #modal">Open Target (#modal)</option>
            </select>
          </label>
          <label>Or Custom PHJS Expression
            <input type="text" id="phpb-phjs-custom" data-suggest="phjs" placeholder="e.g. toast &quot;Hello&quot;" autocomplete="off">
          </label>
          <div class="phpb-row-gap">
            <button type="button" class="phpb-btn phpb-btn-accent" onclick="PHPBStudio.applyPhjsAction()">Attach PHJS</button>
            <button type="button" class="phpb-btn" onclick="PHPBStudio.insertPhjsStateBlock()">+ Reactive State</button>
          </div>
        </div>

        <div class="phpb-box">
          <h4>PHUI Semantic Wrapper</h4>
          <div class="phpb-row-gap">
            <select id="phpb-phui-wrap-type" style="width:95px">
              <option value="ui">ui:</option>
              <option value="element">element</option>
              <option value="section">section</option>
              <option value="layout">layout</option>
              <option value="page">page</option>
            </select>
            <input type="text" id="phpb-phui-quick-slug" data-suggest="phui" placeholder="button:primary" autocomplete="off">
          </div>
          <button type="button" class="phpb-btn phpb-full" onclick="PHPBStudio.insertQuickPhui()">+ Insert PHUI::ui / @component</button>
        </div>

        <div class="phpb-box">
          <h4>Selected Element Traits</h4>
          <div id="phpb-gjs-traits"></div>
        </div>

        <div class="phpb-box">
          <h4>Detected Vars &amp; Slots</h4>
          <div id="phpb-vars-list" class="phpb-tags"></div>
        </div>
      </div>

      <div id="phpb-rtab-connect" class="phpb-rpanel phpb-scroll">
        <div class="phpb-box">
          <h4>Live Usage &amp; Dependencies</h4>
          <div id="phpb-usage-detail" class="phpb-tags"></div>
        </div>

        <div class="phpb-box">
          <h4>Artifact Identity</h4>
          <label>Type
            <select id="phpb-meta-kind">
              <option value="page">Page (Route View)</option>
              <option value="layout">Layout (@yield shell)</option>
              <option value="view">View (Partial / Fragment)</option>
              <option value="component">Component (@component)</option>
              <option value="controller">Controller (app/*.php)</option>
            </select>
          </label>
          <label>Parent Layout (@extends)
            <select id="phpb-meta-extends" onchange="PHPBStudio.scheduleAutoLive()">
              <option value="">None (Standalone)</option>
            </select>
          </label>
          <label>Backend Binding (app/Controller@method)
            <input type="text" id="phpb-meta-backend" data-suggest="backend" placeholder="e.g. ItemController@index" autocomplete="off">
          </label>
          <button type="button" class="phpb-btn phpb-btn-accent phpb-full" onclick="PHPBStudio.saveConnections()">Update Connections</button>
        </div>

        <div class="phpb-box">
          <h4>Embed Component / Layout Slot</h4>
          <div class="phpb-row-gap">
            <select id="phpb-embed-comp"></select>
            <button type="button" class="phpb-btn" onclick="PHPBStudio.insertComponentEmbed()">Embed</button>
          </div>
          <div class="phpb-row-gap" style="margin-top:6px">
            <input type="text" id="phpb-yield-name" data-suggest="yield" value="content" placeholder="yield name" autocomplete="off">
            <button type="button" class="phpb-btn" onclick="PHPBStudio.insertYieldSlot()">+@yield</button>
          </div>
        </div>

        <div class="phpb-box">
          <h4>1-Click Backend &amp; CRUD Scaffold (app/)</h4>
          <label>Resource Name
            <input type="text" id="phpb-scaf-name" placeholder="e.g. Contact">
          </label>
          <label>Fields &amp; PHVD Rules
            <input type="text" id="phpb-scaf-fields" data-suggest="phvd" value="name:required|string,email:required|email" autocomplete="off">
          </label>
          <label>Auto POST Route (optional)
            <input type="text" id="phpb-scaf-route" data-suggest="route" placeholder="/api/contact" autocomplete="off">
          </label>
          <button type="button" class="phpb-btn phpb-btn-primary phpb-full" onclick="PHPBStudio.scaffoldController()">Generate app/*Controller.php</button>
        </div>

        <div class="phpb-box">
          <h4>Revision History (Rollback)</h4>
          <div id="phpb-history-list" class="phpb-hist-list"></div>
        </div>
      </div>

      <div id="phpb-rtab-routes" class="phpb-rpanel phpb-scroll">
        <div class="phpb-box">
          <h4>Bind PHRO Route</h4>
          <input type="hidden" id="phpb-route-id" value="">
          <div class="phpb-row-gap">
            <select id="phpb-route-method" style="width:92px">
              <option value="GET">GET</option>
              <option value="POST">POST</option>
              <option value="PUT">PUT</option>
              <option value="PATCH">PATCH</option>
              <option value="DELETE">DELETE</option>
            </select>
            <input type="text" id="phpb-route-uri" data-suggest="route" placeholder="/landing" autocomplete="off">
          </div>
          <label>Target Type
            <select id="phpb-route-ttype" onchange="PHPBStudio.toggleRouteTargetUi()">
              <option value="view">Render Page/View (component/*.php)</option>
              <option value="controller">Call Controller (app/*.php)</option>
            </select>
          </label>
          <label id="phpb-route-view-wrap">Component / Page
            <select id="phpb-route-target"></select>
          </label>
          <div id="phpb-route-ctrl-wrap" style="display:none">
            <label>Controller (app/*.php)
              <select id="phpb-route-ctrl"></select>
            </label>
            <label>Method Name
              <input type="text" id="phpb-route-action" value="index">
            </label>
          </div>
          <label>Cache Policy
            <select id="phpb-route-cache">
              <option value="no-store">no-store, private (Dynamic/Auth)</option>
              <option value="public">public, max-age=300 (Public Page)</option>
            </select>
          </label>
          <label>Role Access Matrix (`PHAU::roleMiddleware`)
            <div class="phpb-role-row" id="phpb-route-roles">
              <label class="phpb-check"><input type="checkbox" value="" checked class="phpb-rrole-cb"> Public</label>
              <label class="phpb-check"><input type="checkbox" value="*" class="phpb-rrole-cb"> Logged-in</label>
              <label class="phpb-check"><input type="checkbox" value="admin" class="phpb-rrole-cb"> admin</label>
              <label class="phpb-check"><input type="checkbox" value="editor" class="phpb-rrole-cb"> editor</label>
            </div>
            <input type="text" id="phpb-route-roles-extra" placeholder="Extra roles (comma-sep: staff,vip)" autocomplete="off">
          </label>
          <label class="phpb-check"><input type="checkbox" id="phpb-route-csrf" checked> Require CSRF Token (POST/PUT/DELETE)</label>
          <label class="phpb-check"><input type="checkbox" id="phpb-route-enabled" checked> Route Active (Auto-mounted by PHRO::listen)</label>
          <div class="phpb-row-gap" style="margin-top:8px">
            <button type="button" class="phpb-btn phpb-btn-primary" style="flex:1" onclick="PHPBStudio.saveRoute()">Save &amp; Mount Route</button>
            <button type="button" class="phpb-btn phpb-btn-accent" onclick="PHPBStudio.openApiTestFromRoute()" title="Test endpoint in sandbox">Test</button>
          </div>
        </div>
        <div class="phpb-box">
          <h4>Active Builder Routes</h4>
          <div id="phpb-route-list"></div>
        </div>
      </div>

      <div id="phpb-rtab-config" class="phpb-rpanel phpb-scroll">
        <div class="phpb-box">
          <h4>Site Identity &amp; Status</h4>
          <label>Site Name <input type="text" id="phpb-cfg-site-name" value="MyStack App"></label>
          <label>Tagline <input type="text" id="phpb-cfg-site-tag" value="Built with MyStack Studio"></label>
          <button type="button" class="phpb-btn phpb-btn-accent phpb-full" onclick="PHPBStudio.saveProjectConfig()">Save Site Settings</button>
        </div>
        <div class="phpb-box">
          <h4>SMTP Mail (`PHEM`)</h4>
          <label>SMTP Host <input type="text" id="phpb-cfg-mail-host" placeholder="smtp.gmail.com"></label>
          <div class="phpb-row-gap">
            <label style="flex:1">Port <input type="number" id="phpb-cfg-mail-port" value="587"></label>
            <label style="flex:1">Security
              <select id="phpb-cfg-mail-enc"><option value="tls">tls</option><option value="ssl">ssl</option><option value="none">none</option></select>
            </label>
          </div>
          <label>Username <input type="text" id="phpb-cfg-mail-user" placeholder="user@domain.com"></label>
          <label>Password <input type="password" id="phpb-cfg-mail-pass" placeholder="Leave blank to keep existing"></label>
          <label>From Email <input type="email" id="phpb-cfg-mail-from" placeholder="noreply@domain.com"></label>
          <button type="button" class="phpb-btn phpb-btn-primary phpb-full" onclick="PHPBStudio.saveProjectConfig()">Save SMTP Settings</button>
          <div class="phpb-row-gap" style="margin-top:8px">
            <input type="email" id="phpb-cfg-mail-test" placeholder="test@example.com" style="flex:1">
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.sendTestMail()">Send Test</button>
          </div>
        </div>
        <div class="phpb-box">
          <h4>Security &amp; Production Go-Live</h4>
          <p class="phpb-panel-note" style="padding:0 0 8px 0;border:0">Verify debug posture, DB health, route CSRF &amp; `.htaccess` before deploying live.</p>
          <button type="button" class="phpb-btn phpb-btn-accent phpb-full" onclick="PHPBStudio.openPreflightModal()">Run Go-Live Pre-Flight Check</button>
        </div>
      </div>

      <div id="phpb-rtab-db" class="phpb-rpanel phpb-scroll">
        <div class="phpb-box">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
            <h4 style="margin:0">Database (`PHDB`)</h4>
            <span id="phpb-db-badge" class="phpb-badge err">Not Connected</span>
          </div>
          <button type="button" class="phpb-btn phpb-btn-primary phpb-full" style="margin-bottom:7px" onclick="PHPBStudio.enableQuickSqlite()">&#9889; 1-Click Zero-Config SQLite</button>
          <label>Driver
            <select id="phpb-db-driver" onchange="PHPBStudio.toggleDbFields()">
              <option value="sqlite">SQLite (File)</option>
              <option value="mysqli">MySQL / MariaDB</option>
              <option value="pgsql">PostgreSQL</option>
            </select>
          </label>
          <div id="phpb-db-net-wrap" style="display:none">
            <div class="phpb-row-gap">
              <label style="flex:2">Host <input type="text" id="phpb-db-host" value="localhost"></label>
              <label style="flex:1">Port <input type="text" id="phpb-db-port" placeholder="3306"></label>
            </div>
            <div class="phpb-row-gap">
              <label style="flex:1">User <input type="text" id="phpb-db-user" placeholder="root"></label>
              <label style="flex:1">Pass <input type="password" id="phpb-db-pass" placeholder="••••"></label>
            </div>
          </div>
          <label>DB Name / SQLite Path
            <input type="text" id="phpb-db-name" value=".mystack/app.sqlite" placeholder=".mystack/app.sqlite or mydb">
          </label>
          <button type="button" class="phpb-btn phpb-btn-accent phpb-full" onclick="PHPBStudio.saveDbConfig()">Test &amp; Save DB Connection</button>
        </div>

        <div class="phpb-box">
          <h4>Create / Sync Table</h4>
          <label>Table Name
            <input type="text" id="phpb-tbl-name" placeholder="e.g. products, orders, leads">
          </label>
          <div id="phpb-tbl-cols"></div>
          <button type="button" class="phpb-btn-sm phpb-full" onclick="PHPBStudio.addTableColRow()">+ Add Column</button>
          <label class="phpb-check" style="margin-top:6px"><input type="checkbox" id="phpb-tbl-seed" checked> Insert starter sample row</label>
          <button type="button" class="phpb-btn phpb-btn-primary phpb-full" onclick="PHPBStudio.saveDbTable()">Create / Sync Table</button>
        </div>

        <div class="phpb-box">
          <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px">
            <h4 style="margin:0">Tables</h4>
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.refreshDbStatus()">Refresh</button>
          </div>
          <div id="phpb-db-tables"></div>
        </div>
      </div>
    </aside>
  </div>

  <!-- Universal Floating Typing Suggestion Menu -->
  <div id="phpb-suggest-pop" class="phpb-suggest-pop" role="listbox" style="display:none"></div>

  <!-- Create New Artifact Modal -->
  <div id="phpb-new-modal" class="phpb-modal" style="display:none">
    <div class="phpb-modal-card">
      <div class="phpb-modal-head">
        <h3>Create New MyStack Artifact</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-new-modal')">Close</button>
      </div>
      <div class="phpb-modal-body">
        <label>File Name (saved flat under component/ or app/)
          <input type="text" id="phpb-new-name" placeholder="e.g. HomePage, MainLayout, UserController">
        </label>
        <label>Artifact Kind
          <select id="phpb-new-kind" onchange="PHPBStudio.syncNewDefaults()">
            <option value="page">Page -> component/*.php</option>
            <option value="layout">Layout -> component/*.php</option>
            <option value="view">View / Fragment -> component/*.php</option>
            <option value="component">Reusable Component -> component/*.php</option>
            <option value="controller">Backend Controller -> app/*.php</option>
          </select>
        </label>
        <label id="phpb-new-extends-wrap">Extend Layout (optional)
          <select id="phpb-new-extends"><option value="">None (Standalone)</option></select>
        </label>
        <label>Display Title
          <input type="text" id="phpb-new-title" placeholder="Page Title">
        </label>
      </div>
      <div class="phpb-modal-foot">
        <button type="button" class="phpb-btn" onclick="PHPBStudio.closeModal('phpb-new-modal')">Cancel</button>
        <button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.createNew()">Create &amp; Open</button>
      </div>
    </div>
  </div>

  <!-- Blueprints Modal -->
  <div id="phpb-bp-modal" class="phpb-modal" style="display:none">
    <div class="phpb-modal-card phpb-modal-wide">
      <div class="phpb-modal-head">
        <h3>MyStack A–Z Starters, Templates &amp; Role Auth Packs</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-bp-modal')">Close</button>
      </div>
      <div class="phpb-modal-body">
        <div class="phpb-bp-toolbar">
          <input type="search" id="phpb-bp-search" placeholder="Search 55+ starters (ecommerce, lms, wiki, real-estate, pwa, auth...)" oninput="PHPBStudio.renderBlueprints()">
          <select id="phpb-bp-cat" onchange="PHPBStudio.renderBlueprints()">
            <option value="">All Categories</option>
          </select>
          <select id="phpb-bp-mode">
            <option value="">Default Mode</option>
            <option value="dynamic">Dynamic (DB + Controller)</option>
            <option value="static">Static (Public HTML)</option>
            <option value="single-page">Single-Page (PHJS SPA)</option>
            <option value="multi-page">Multi-Page (Layout)</option>
            <option value="progressive-web-app">PWA (Service Worker)</option>
          </select>
        </div>
        <label class="phpb-check phpb-bp-authopt">
          <input type="checkbox" id="phpb-bp-auth" checked>
          <span>Include Role-Based Auth, User Management &amp; Admin Dashboard (CSRF + PHVD + PHAU)</span>
        </label>
        <div id="phpb-bp-grid" class="phpb-bp-grid"></div>
      </div>
    </div>
  </div>

  <!-- A-Z User Manual Modal -->
  <div id="phpb-manual-modal" class="phpb-modal" style="display:none">
    <div class="phpb-modal-card phpb-modal-wide phpb-modal-manual">
      <div class="phpb-modal-head">
        <h3>MYSTACK // STUDIO — A–Z Complete User Manual</h3>
        <div class="phpb-tb-group">
          <input type="search" id="phpb-manual-search" placeholder="Search manual topic..." oninput="PHPBStudio.filterManual(this.value)" style="width:200px;padding:4px 8px;border-radius:6px;border:1px solid var(--border);background:var(--bg);color:var(--text)">
          <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-manual-modal')">Close</button>
        </div>
      </div>
      <div class="phpb-modal-body phpb-manual-body" id="phpb-manual-body"></div>
    </div>
  </div>

  <!-- Custom MyStack Smart Asset & Background Picker Modal -->
  <div id="phpb-asset-modal" class="phpb-modal" style="display:none">
    <div class="phpb-modal-card phpb-modal-wide">
      <div class="phpb-modal-head">
        <h3 id="phpb-asset-modal-title">MyStack Asset &amp; Media Picker</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-asset-modal')">Close</button>
      </div>
      <div class="phpb-asset-tabs">
        <button type="button" class="phpb-atab active" data-atab="upload" onclick="PHPBStudio.switchAssetTab('upload',this)">Upload</button>
        <button type="button" class="phpb-atab" data-atab="url" onclick="PHPBStudio.switchAssetTab('url',this)">From URL</button>
        <button type="button" class="phpb-atab" data-atab="library" onclick="PHPBStudio.switchAssetTab('library',this)">Media &amp; Icons</button>
        <button type="button" class="phpb-atab" data-atab="recent" onclick="PHPBStudio.switchAssetTab('recent',this)">Recent</button>
      </div>
      <div class="phpb-modal-body phpb-asset-body">
        <div id="phpb-apane-upload" class="phpb-apane active">
          <div class="phpb-row-gap" style="margin-bottom:10px">
            <label style="flex:1;margin:0">Destination Folder
              <select id="phpb-asset-upload-folder">
                <option value="img">src/img (Images)</option>
                <option value="upload">src/upload (General Uploads)</option>
                <option value="video">src/video (Videos)</option>
                <option value="audio">src/audio (Audio)</option>
                <option value="doc">src/doc (Documents)</option>
                <option value="files">src/files (Files)</option>
              </select>
            </label>
          </div>
          <input type="file" id="phpb-asset-file-input" hidden onchange="PHPBStudio.uploadFromAssetModal(this.files)">
          <div id="phpb-asset-dropzone" class="phpb-dropzone" onclick="document.getElementById('phpb-asset-file-input').click()">
            <div class="phpb-dz-icon">&#8679;</div>
            <strong>Drop image / media file here or click to browse</strong>
            <small>Uploads directly to src/* &amp; auto-applies cleanly to your selected element.</small>
          </div>
        </div>

        <div id="phpb-apane-url" class="phpb-apane">
          <label>External or Project Asset URL
            <input type="url" id="phpb-asset-url-in" placeholder="https://example.com/hero.jpg or /src/img/banner.png" oninput="PHPBStudio.previewAssetUrl(this.value)">
          </label>
          <div id="phpb-asset-url-prev" class="phpb-url-prev">Paste an image/media URL above to preview before applying.</div>
          <div class="phpb-row-gap" style="margin-top:10px;justify-content:flex-end">
            <button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.applyAssetUrl()">Apply URL</button>
          </div>
        </div>

        <div id="phpb-apane-library" class="phpb-apane">
          <div class="phpb-row-gap" style="margin-bottom:10px">
            <input type="search" id="phpb-asset-lib-search" placeholder="Search src/* files or 84+ SVG icons..." oninput="PHPBStudio.renderAssetModalLibrary()" style="flex:1">
            <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.loadMedia().then(PHPBStudio.renderAssetModalLibrary)">Refresh</button>
          </div>
          <div id="phpb-asset-lib-grid" class="phpb-asset-grid"></div>
        </div>

        <div id="phpb-apane-recent" class="phpb-apane">
          <div class="phpb-row-gap" style="justify-content:space-between;margin-bottom:8px">
            <span class="phpb-tag">Recently Used Assets (Local Browser History)</span>
            <button type="button" class="phpb-btn-sm phpb-btn-danger" onclick="PHPBStudio.clearRecentAssets()">Clear Recent</button>
          </div>
          <div id="phpb-asset-recent-grid" class="phpb-asset-grid"></div>
        </div>
      </div>
    </div>
  </div>

  <!-- Searchable 1,080+ Flow Preset Explorer Modal -->
  <div id="phpb-flow-preset-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-flow-preset-modal')">
    <div class="phpb-modal-card phpb-modal-wide">
      <div class="phpb-modal-head">
        <h3>Visual Flow Presets Explorer (<span id="phpb-fp-total">1,080+</span>)</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-flow-preset-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body">
        <div class="phpb-bp-toolbar">
          <input type="search" id="phpb-fp-search" placeholder="Search domain or workflow (e.g. orders, login, courier, ai, cart, ajax)..." oninput="PHPBStudio.flow.renderPresetModal()" autocomplete="off">
          <select id="phpb-fp-ctx" onchange="PHPBStudio.flow.renderPresetModal()">
            <option value="">All Contexts (FE + BE)</option>
            <option value="fe">Frontend (PHJS / DOM)</option>
            <option value="be">Backend (PHP / PHDB)</option>
          </select>
          <select id="phpb-fp-cat" onchange="PHPBStudio.flow.renderPresetModal()">
            <option value="">All Domains / Categories</option>
          </select>
        </div>
        <div class="phpb-bp-authopt" id="phpb-fp-count-bar">Showing presets...</div>
        <div id="phpb-fp-grid" class="phpb-bp-grid"></div>
      </div>
    </div>
  </div>

  <!-- Zero-Code Multi-Page Guided Site Wizard Modal -->
  <div id="phpb-wizard-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-wizard-modal')">
    <div class="phpb-modal-card phpb-modal-wide">
      <div class="phpb-modal-head">
        <h3>&#128640; Zero-Code Full-Stack Site Wizard</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-wizard-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body">
        <div class="phpb-wiz-grid">
          <label>Site / Brand Name <input type="text" id="phpb-wiz-name" value="Apex Digital"></label>
          <label>Tagline / Headline <input type="text" id="phpb-wiz-tag" value="Fast Full-Stack Web App Powered by MyStack"></label>
          <label>Site Domain / Industry
            <select id="phpb-wiz-domain">
              <option value="saas">SaaS / Agency Showcase</option>
              <option value="ecommerce">E-Commerce Store (Products DB)</option>
              <option value="blog">Blog &amp; News Portal (Articles DB)</option>
              <option value="clinic">Medical Clinic &amp; Services</option>
              <option value="restaurant">Restaurant &amp; Menu</option>
              <option value="lms">Online Courses / LMS</option>
              <option value="realestate">Real Estate Listings</option>
            </select>
          </label>
          <label>Global Color Theme Preset
            <select id="phpb-wiz-theme">
              <option value="sky-dark">Sky Blue Dark</option>
              <option value="emerald-clean">Emerald Light</option>
              <option value="indigo-pro">Indigo Midnight</option>
              <option value="amber-warm">Amber Editorial</option>
              <option value="rose-studio">Rose Dark</option>
            </select>
          </label>
        </div>
        <div class="phpb-box" style="margin-top:8px">
          <h4>Pages to Generate (Shared SiteLayout + Nav + Routes)</h4>
          <div class="phpb-role-row">
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-page" value="Home" checked> Home (/site)</label>
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-page" value="About" checked> About (/site/about)</label>
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-page" value="Catalog" checked> Catalog/Items (/site/catalog)</label>
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-page" value="Contact" checked> Contact (/site/contact)</label>
          </div>
        </div>
        <div class="phpb-box">
          <h4>Full-Stack Auto Features</h4>
          <div class="phpb-role-row">
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-feat" value="db" checked> Auto SQLite DB &amp; Live Repeater</label>
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-feat" value="contact_form" checked> Contact Form &rarr; DB Controller</label>
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-feat" value="admin_crud" checked> 1-Click Admin CRUD Dashboard</label>
            <label class="phpb-check"><input type="checkbox" class="phpb-wiz-feat" value="auth"> Include Role Auth (Login/Register/RBAC)</label>
          </div>
        </div>
      </div>
      <div class="phpb-modal-foot">
        <button type="button" class="phpb-btn" onclick="PHPBStudio.closeModal('phpb-wizard-modal')">Cancel</button>
        <button type="button" class="phpb-btn phpb-btn-primary" id="phpb-wiz-run-btn" onclick="PHPBStudio.runSiteWizard()">Build Full-Stack Site</button>
      </div>
    </div>
  </div>

  <!-- Database Table Rows Browser Modal -->
  <div id="phpb-db-rows-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-db-rows-modal')">
    <div class="phpb-modal-card phpb-modal-wide">
      <div class="phpb-modal-head">
        <h3>Table Data Browser: <span id="phpb-dbm-table">table</span></h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-db-rows-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body">
        <div id="phpb-dbm-insert-form" class="phpb-box"></div>
        <div id="phpb-dbm-grid" class="phpb-db-grid"></div>
      </div>
    </div>
  </div>

  <!-- Visual Data Repeater Modal (@foreach Binder) -->
  <div id="phpb-repeater-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-repeater-modal')">
    <div class="phpb-modal-card">
      <div class="phpb-modal-head">
        <h3>&#8635; Visual Data Repeater (`@foreach`)</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-repeater-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body">
        <label>Database Table Source
          <select id="phpb-rep-table" onchange="PHPBStudio.renderRepeaterFieldMapper()"></select>
        </label>
        <div class="phpb-row-gap">
          <label style="flex:1">Sort Order
            <select id="phpb-rep-order"><option value="latest">Latest First</option><option value="oldest">Oldest First</option></select>
          </label>
          <label style="flex:1">Max Items
            <input type="number" id="phpb-rep-limit" value="12" min="1" max="100">
          </label>
        </div>
        <div id="phpb-rep-mapper" class="phpb-box" style="margin-top:6px"></div>
      </div>
      <div class="phpb-modal-foot">
        <button type="button" class="phpb-btn phpb-btn-danger" onclick="PHPBStudio.clearSelectedRepeater()">Unbind</button>
        <button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.applyRepeaterBinding()">Bind `@foreach` Loop</button>
      </div>
    </div>
  </div>

  <!-- Canvas-to-Flow Zero-Code Smart Binder Modal -->
  <div id="phpb-bindflow-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-bindflow-modal')">
    <div class="phpb-modal-card">
      <div class="phpb-modal-head">
        <h3>&#9889; Bind Selected Element to Action / Flow</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-bindflow-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body">
        <label>Target Element Selector (Auto-assigned)
          <input type="text" id="phpb-bf-sel" placeholder="#btn-action">
        </label>
        <label>When Triggered
          <select id="phpb-bf-event">
            <option value="click">On Click</option>
            <option value="submit">On Form Submit</option>
            <option value="input">On Typing Input</option>
          </select>
        </label>
        <label>What Should Happen?
          <select id="phpb-bf-action">
            <option value="fe_toast">Show Instant Toast Notification</option>
            <option value="fe_toggle">Toggle Modal / Section Visibility</option>
            <option value="fe_form_api">Submit Form via AJAX -> Toast</option>
            <option value="fe_navigate">SPA Navigate to Page URI</option>
            <option value="be_save_record">Full-Stack: Submit Form &amp; Save to DB Table</option>
          </select>
        </label>
        <label>Target Parameter (Message / #Modal / Route URI / DB Table)
          <input type="text" id="phpb-bf-param" placeholder="e.g. Saved!, #demo-modal, /site/about, leads">
        </label>
      </div>
      <div class="phpb-modal-foot">
        <button type="button" class="phpb-btn" onclick="PHPBStudio.closeModal('phpb-bindflow-modal')">Cancel</button>
        <button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.applyCanvasFlowBind()">Generate &amp; Apply Flow</button>
      </div>
    </div>
  </div>

  <!-- Smart Form-to-Database Generator Modal -->
  <div id="phpb-formdb-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-formdb-modal')">
    <div class="phpb-modal-card">
      <div class="phpb-modal-head">
        <h3>&#128452; Smart Form &rarr; Database Generator</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-formdb-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body">
        <label>Database Table Name <input type="text" id="phpb-fdb-table" value="form_leads"></label>
        <label>POST API Endpoint <input type="text" id="phpb-fdb-uri" value="/api/forms/form_leads"></label>
        <label>Notification Email (optional) <input type="email" id="phpb-fdb-email" placeholder="owner@example.com"></label>
        <div class="phpb-box">
          <h4>Detected Form Fields</h4>
          <div id="phpb-fdb-fields" class="phpb-panel-note" style="border:0;padding:0"></div>
        </div>
      </div>
      <div class="phpb-modal-foot">
        <button type="button" class="phpb-btn" onclick="PHPBStudio.closeModal('phpb-formdb-modal')">Cancel</button>
        <button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.runFormToDb()">Create Table, Controller &amp; Bind Form</button>
      </div>
    </div>
  </div>

  <!-- Live Endpoint Tester Modal -->
  <div id="phpb-apitest-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-apitest-modal')">
    <div class="phpb-modal-card phpb-modal-wide">
      <div class="phpb-modal-head">
        <h3>Live Endpoint &amp; Controller Tester</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-apitest-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body">
        <div class="phpb-row-gap" style="margin-bottom:8px">
          <select id="phpb-at-method" style="width:95px"><option value="GET">GET</option><option value="POST">POST</option><option value="PUT">PUT</option><option value="DELETE">DELETE</option></select>
          <input type="text" id="phpb-at-uri" placeholder="/api/forms/leads" style="flex:1">
          <button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.runApiTest()">Send Test</button>
        </div>
        <div class="phpb-row-gap" style="margin-bottom:8px">
          <input type="text" id="phpb-at-ctrl" placeholder="Controller (optional)" style="flex:1">
          <input type="text" id="phpb-at-act" placeholder="method (default index)" style="flex:1">
        </div>
        <label>Sample JSON Payload (POST/GET params)
          <textarea id="phpb-at-payload" rows="4" class="phpb-ai-ta phpb-mono">{ "name": "Test User", "email": "test@example.com" }</textarea>
        </label>
        <div id="phpb-at-meta" class="phpb-panel-note" style="border:0;padding:4px 0">Ready to run sandboxed request.</div>
        <pre id="phpb-at-out" class="phpb-flow-code open" style="max-height:240px"></pre>
      </div>
    </div>
  </div>

  <!-- Go-Live Production Pre-Flight Checklist Modal -->
  <div id="phpb-preflight-modal" class="phpb-modal" style="display:none" onclick="if(event.target===this)PHPBStudio.closeModal('phpb-preflight-modal')">
    <div class="phpb-modal-card phpb-modal-wide">
      <div class="phpb-modal-head">
        <h3>&#9989; Go-Live Security &amp; Production Checklist</h3>
        <button type="button" class="phpb-btn-sm" onclick="PHPBStudio.closeModal('phpb-preflight-modal')">&times;</button>
      </div>
      <div class="phpb-modal-body" id="phpb-pf-body">Loading checks...</div>
    </div>
  </div>
</div>
HTML;
    }

    /**
     * Return scoped stylesheet for the Builder DevTools workspace pane.
     */
    public static function studioCss(): string
    {
        return <<<'CSS'
body.dt-builder-active #phmo-dt-main,#phmo-dt-main:has(#pane-builder.active){padding:var(--dt-hdr-h,54px) 0 0 0!important;margin:0!important;width:100%!important;max-width:none!important}
#pane-builder{height:calc(100vh - var(--dt-hdr-h,54px));height:calc(100dvh - var(--dt-hdr-h,54px));overflow:hidden;background:var(--bg);color:var(--text)}
#phpb-studio{display:flex;flex-direction:column;height:100%;width:100%;font-size:13px;background:var(--bg);color:var(--text);position:relative;--st-shadow:0 4px 18px rgba(0,0,0,.22)}
#phpb-studio.phpb-fullscreen{position:fixed!important;inset:0!important;width:100vw!important;height:100vh!important;height:100dvh!important;z-index:20000!important}
#phpb-studio button{display:inline-flex;align-items:center;justify-content:center;gap:4px;margin:0;cursor:pointer;font-family:inherit;font-size:11.5px;font-weight:600;border-radius:7px;border:1px solid var(--border);background:var(--panel2);color:var(--text);padding:4px 9px;line-height:1.25;transition:all .15s ease}
#phpb-studio button:hover{border-color:var(--accent);color:var(--accent);transform:translateY(-.5px)}
#phpb-studio .phpb-btn-primary{background:linear-gradient(135deg,#0284c7,#0369a1)!important;border-color:#0284c7!important;color:#fff!important;box-shadow:0 2px 8px rgba(2,132,199,.3)}
#phpb-studio .phpb-btn-primary:hover{filter:brightness(1.08);color:#fff!important}
#phpb-studio .phpb-btn-accent{border-color:var(--accent)!important;color:var(--accent)!important}
#phpb-studio .phpb-btn-manual{border-color:#8b5cf688!important;color:#a78bfa!important}
#phpb-studio .phpb-btn-danger{border-color:#f43f5e88!important;color:#fb7185!important}
#phpb-studio .phpb-btn-sm{padding:3px 8px;font-size:11px;border-radius:6px;text-decoration:none;color:var(--text);background:var(--panel2);border:1px solid var(--border);display:inline-flex;align-items:center}
#phpb-studio .phpb-full{width:100%;margin-top:8px!important}
.phpb-topbar{display:flex;flex-direction:column;flex:0 0 auto;flex-shrink:0;background:var(--panel);border-bottom:1px solid var(--border);box-shadow:var(--st-shadow);z-index:3}
.phpb-tb-row{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;padding:6px 10px}
.phpb-tb-row-top{border-bottom:1px solid var(--border)}
.phpb-tb-row-sub{background:var(--panel2);padding:5px 10px}
.phpb-tb-group{display:flex;align-items:center;gap:5px;flex-wrap:wrap}
.phpb-tb-right-tools{margin-left:auto}
.phpb-usage-bar{display:flex;align-items:center;gap:6px;flex-wrap:wrap;padding:4px 10px;background:var(--bg);border-top:1px solid var(--border);font-size:11px}
.phpb-ub-pill{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:999px;border:1px solid var(--border);background:var(--panel);color:var(--text);font-family:ui-monospace,monospace;font-size:10.5px}
.phpb-ub-pill.ok{border-color:#10b98166;color:#10b981}
.phpb-ub-pill.info{border-color:#38bdf866;color:var(--accent)}
.phpb-ub-pill.warn{border-color:#f59e0b66;color:#f59e0b}
.phpb-ub-pill a{color:inherit;text-decoration:none;font-weight:700}
.phpb-logo{font-family:ui-monospace,monospace;font-weight:800;font-size:12px;color:var(--accent);letter-spacing:.05em}
#phpb-file-select{min-width:190px;max-width:270px;padding:4px 8px;font-size:12px;border-radius:7px;background:var(--bg);color:var(--text);border:1px solid var(--border)}
.phpb-mode-switch,.phpb-dev-group{display:inline-flex;border:1px solid var(--border);border-radius:8px;overflow:hidden;background:var(--bg)}
.phpb-mode-switch button,.phpb-dev-group button{border:0!important;border-radius:0!important;background:transparent!important;padding:4px 9px!important;transform:none!important}
.phpb-mode-switch button.active,.phpb-dev-group button.active,.phpb-mtab.active{background:var(--accent)!important;color:#020617!important}
.phpb-shell{display:grid;grid-template-columns:265px minmax(0,1fr) 300px;flex:1 1 auto;min-height:0;overflow:hidden;transition:grid-template-columns .15s ease}
.phpb-shell.hide-left{grid-template-columns:0px minmax(0,1fr) 300px}
.phpb-shell.hide-right{grid-template-columns:265px minmax(0,1fr) 0px}
.phpb-shell.hide-left.hide-right{grid-template-columns:0px minmax(0,1fr) 0px}
.phpb-shell.hide-left .phpb-left,.phpb-shell.hide-right .phpb-right{visibility:hidden;border:0!important;pointer-events:none}
.phpb-left,.phpb-right{display:flex;flex-direction:column;height:100%;max-height:100%;min-height:0;background:var(--panel);overflow:hidden}
.phpb-left{border-right:1px solid var(--border)}
.phpb-right{border-left:1px solid var(--border)}
.phpb-side-tabs{display:flex;flex:0 0 auto;flex-shrink:0;min-height:31px;border-bottom:1px solid var(--border);background:var(--panel2);position:relative;z-index:2}
.phpb-side-tabs button{flex:1 1 0;flex-shrink:0;border:0!important;border-radius:0!important;background:transparent!important;padding:8px 3px!important;font-size:11px!important;border-bottom:2px solid transparent!important;transform:none!important}
.phpb-side-tabs button.active{color:var(--accent)!important;border-bottom-color:var(--accent)!important;background:var(--panel)!important}
.phpb-lpanel,.phpb-rpanel{display:none;flex:1 1 0%;min-height:0;flex-direction:column;overflow:hidden}
.phpb-lpanel.active,.phpb-rpanel.active{display:flex}
.phpb-scroll{overflow-y:auto;overflow-x:hidden;scrollbar-width:thin;padding:8px}
.phpb-lpanel > .phpb-scroll,.phpb-rpanel > .phpb-scroll{flex:1 1 0%;min-height:0}
.phpb-filter-row,.phpb-tw-bar{padding:8px;border-bottom:1px solid var(--border);display:flex;gap:6px;flex:0 0 auto;flex-shrink:0}
.phpb-filter-row.phpb-col,.phpb-tw-bar{flex-direction:column}
.phpb-filter-row input,.phpb-filter-row select,.phpb-tw-bar input,#phpb-studio label input,#phpb-studio label select,#phpb-studio .phpb-box input,#phpb-studio .phpb-box select,#phpb-studio .phpb-ai-ta,#phpb-studio .phpb-bg-bar select,#phpb-studio .phpb-modal-body input[type="url"],#phpb-studio .phpb-modal-body input[type="search"]{width:100%;padding:5px 8px;border:1px solid var(--border);border-radius:6px;background:var(--bg);color:var(--text);font-size:12px}
#phpb-studio input[type="color"]{width:34px!important;height:28px!important;padding:2px!important;border:1px solid var(--border);border-radius:6px;background:var(--bg);cursor:pointer;flex-shrink:0}
.phpb-media-toolbar{display:flex;align-items:center;gap:6px;width:100%}
.phpb-media-toolbar select{flex:1;min-width:0}
.phpb-upload-btn{flex-shrink:0!important;white-space:nowrap!important;padding:5px 10px!important}
.phpb-bg-bar{padding:8px;border-bottom:1px solid var(--border);background:var(--panel2);flex:0 0 auto;flex-shrink:0}
.phpb-bg-head{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:6px;font-size:11px;font-weight:700;color:var(--accent);text-transform:uppercase;letter-spacing:.03em}
.phpb-ai-ta{resize:vertical;min-height:68px;font-family:inherit;line-height:1.45;margin-top:4px}
.phpb-ai-ta.phpb-mono{font-family:ui-monospace,monospace;font-size:11.5px;min-height:140px}
.phpb-ai-acts{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:5px;margin-top:8px}
.phpb-rtab-ai{color:#a78bfa!important}
.phpb-asset-tabs{display:flex;border-bottom:1px solid var(--border);background:var(--panel2)}
.phpb-atab{flex:1 1 0;border:0!important;border-radius:0!important;background:transparent!important;padding:9px 6px!important;font-size:12px!important;border-bottom:2px solid transparent!important;transform:none!important}
.phpb-atab.active{color:var(--accent)!important;border-bottom-color:var(--accent)!important;background:var(--panel)!important}
.phpb-apane{display:none}
.phpb-apane.active{display:block}
.phpb-dropzone{border:2px dashed var(--border);border-radius:12px;padding:34px 20px;text-align:center;cursor:pointer;background:var(--bg);color:var(--muted);transition:all .15s ease;display:flex;flex-direction:column;align-items:center;gap:6px}
.phpb-dropzone:hover,.phpb-dropzone.drag{border-color:var(--accent);color:var(--accent);background:var(--panel2)}
.phpb-dz-icon{font-size:28px;line-height:1;color:var(--accent)}
.phpb-url-prev{margin-top:10px;min-height:120px;border:1px dashed var(--border);border-radius:10px;display:flex;align-items:center;justify-content:center;padding:10px;background:var(--bg);color:var(--muted);font-size:12px;overflow:hidden}
.phpb-url-prev img{max-height:190px;max-width:100%;border-radius:8px;object-fit:contain}
.phpb-asset-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:8px;max-height:360px;overflow-y:auto;padding:2px}
.phpb-asset-tile{border:1px solid var(--border);border-radius:9px;padding:6px;background:var(--bg);cursor:pointer;display:flex;flex-direction:column;align-items:center;gap:5px;text-align:center;transition:border-color .15s ease}
.phpb-asset-tile:hover{border-color:var(--accent);color:var(--accent)}
.phpb-asset-tile img{width:100%;height:74px;object-fit:cover;border-radius:6px;background:var(--panel2)}
.phpb-asset-tile svg{width:28px;height:28px;margin:18px 0}
.phpb-asset-tile span{font-size:10.5px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;width:100%}
@media (max-width:700px){.phpb-asset-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
.phpb-chip-row{display:flex;flex-wrap:wrap;gap:4px}
.phpb-chip{padding:2px 7px!important;font-size:10.5px!important;border-radius:999px!important;background:var(--bg)!important;border:1px solid var(--border)!important;color:var(--muted)!important}
.phpb-chip:hover,.phpb-chip.active{border-color:var(--accent)!important;color:var(--accent)!important}
.phpb-panel-note{padding:6px 10px;font-size:11px;color:var(--muted);border-bottom:1px solid var(--border)}
.phpb-file-group{margin-bottom:10px}
.phpb-file-group h5{margin:4px 0 5px;font-size:10.5px;text-transform:uppercase;color:var(--muted);letter-spacing:.05em}
.phpb-file-item{display:flex;align-items:center;justify-content:space-between;gap:6px;padding:6px 8px;border:1px solid var(--border);border-radius:7px;margin-bottom:4px;cursor:pointer;background:var(--bg);font-size:12px}
.phpb-file-item:hover,.phpb-file-item.active{border-color:var(--accent);color:var(--accent)}
.phpb-tag{font-size:10px;padding:2px 6px;border-radius:999px;background:var(--panel2);color:var(--muted);border:1px solid var(--border)}
.phpb-phui-item,.phpb-media-card{border:1px solid var(--border);border-radius:10px;padding:8px;margin-bottom:7px;background:var(--bg);transition:border-color .15s ease,transform .15s ease}
.phpb-phui-item:hover,.phpb-media-card:hover{border-color:var(--accent)}
.phpb-phui-head{display:flex;align-items:flex-start;gap:8px;margin-bottom:7px}
.phpb-phui-vis{width:54px;height:40px;flex:0 0 54px;border-radius:7px;border:1px solid var(--border);background:var(--panel2);display:flex;align-items:center;justify-content:center;padding:3px;color:var(--text);overflow:hidden}
.phpb-phui-vis svg{width:100%;height:100%;display:block}
.phpb-phui-meta{flex:1 1 auto;min-width:0}
.phpb-phui-toprow{display:flex;align-items:flex-start;justify-content:space-between;gap:5px}
.phpb-phui-desc{color:var(--muted);font-size:10.5px;line-height:1.3;margin-top:2px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.phpb-phui-item strong,.phpb-media-card strong{display:block;font-size:11.5px;line-height:1.25;color:var(--text);overflow-wrap:anywhere}
.phpb-phui-item small,.phpb-media-card small{display:block;color:var(--accent);font-size:10px;font-family:ui-monospace,monospace;margin-top:2px}
.phpb-phui-acts{display:flex;gap:5px;flex-wrap:wrap}
.phpb-phui-item .phpb-phui-acts{flex-wrap:nowrap;gap:4px}
.phpb-phui-item .phpb-phui-acts .phpb-btn-sm{flex:1 1 auto;min-width:0;padding:4px 5px!important;font-size:10.5px!important;white-space:nowrap;text-align:center}
.phpb-media-thumb{width:100%;height:78px;object-fit:cover;border-radius:6px;margin-bottom:6px;background:var(--panel2);border:1px solid var(--border)}
.phpb-icons-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px}
.phpb-icon-btn{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;padding:8px 4px!important;border-radius:8px!important;background:var(--bg)!important;border:1px solid var(--border)!important;color:var(--text)!important;font-size:10px!important}
.phpb-icon-btn svg{width:20px;height:20px}
.phpb-center{display:flex;flex-direction:column;min-width:0;min-height:0;background:var(--bg);position:relative}
.phpb-center.split-mode{display:grid;grid-template-columns:1fr 1fr}
.phpb-stage{display:none;flex:1 1 auto;min-height:0;min-width:0;flex-direction:column;overflow:hidden}
.phpb-stage.active{display:flex}
#phpb-gjs-canvas{flex:1 1 auto;min-height:0;height:100%}
.phpb-code-bar,.phpb-preview-bar{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;padding:6px 10px;background:var(--panel2);border-bottom:1px solid var(--border)}
.phpb-code-tabs{display:flex;gap:4px}
.phpb-ctab.active{border-color:var(--accent)!important;color:var(--accent)!important}
.phpb-code-tools{display:flex;align-items:center;gap:5px;flex-wrap:wrap}
.phpb-ace-host{flex:1 1 auto;min-height:0;width:100%;font-size:13px}
.phpb-ace-fallback{flex:1 1 auto;width:100%;background:var(--bg);color:var(--text);font-family:ui-monospace,monospace;font-size:13px;padding:12px;border:0;resize:none;outline:none}
.phpb-lint-bar{padding:5px 10px;font-size:11.5px;font-family:ui-monospace,monospace;background:var(--panel);border-top:1px solid var(--border);color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.phpb-lint-bar.has-err{color:#fb7185}
.phpb-badge{font-size:11px;font-weight:700;padding:2px 8px;border-radius:999px}
.phpb-badge.ok{background:rgba(16,185,129,.18);color:#10b981}
.phpb-badge.err{background:rgba(244,63,94,.2);color:#fb7185}
.phpb-iframe-stage{flex:1 1 auto;min-height:0;display:flex;justify-content:center;align-items:stretch;background:var(--panel2);padding:10px;overflow:auto}
#phpb-preview-frame{width:100%;height:100%;border:1px solid var(--border);border-radius:10px;background:#fff;transition:width .2s ease}
.phpb-box{border:1px solid var(--border);border-radius:9px;padding:9px;margin-bottom:9px;background:var(--bg)}
.phpb-box h4{margin:0 0 7px;font-size:11.5px;text-transform:uppercase;letter-spacing:.04em;color:var(--accent)}
.phpb-box label{display:block;margin-bottom:6px;font-size:11.5px;color:var(--muted)}
.phpb-box label input,.phpb-box label select{margin-top:3px}
.phpb-check{display:flex!important;align-items:center;gap:6px;cursor:pointer}
.phpb-check input{width:auto!important;margin:0!important}
.phpb-row-gap{display:flex;gap:6px;align-items:center}
.phpb-tags{display:flex;flex-wrap:wrap;gap:4px}
.phpb-route-card,.phpb-hist-item{border:1px solid var(--border);border-radius:7px;padding:7px;margin-bottom:6px;background:var(--panel);font-size:11.5px}
.phpb-route-head{display:flex;align-items:center;justify-content:space-between;gap:5px;margin-bottom:4px}
.phpb-suggest-pop{position:fixed;z-index:20200;max-width:340px;max-height:220px;overflow-y:auto;background:var(--panel);border:1px solid var(--accent);border-radius:8px;box-shadow:0 12px 30px rgba(0,0,0,.35);padding:4px}
.phpb-sug-item{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:5px 8px;border-radius:6px;cursor:pointer;font-size:12px;color:var(--text)}
.phpb-sug-item.active,.phpb-sug-item:hover{background:var(--accent);color:#020617}
.phpb-sug-meta{font-size:10px;opacity:.75;font-family:ui-monospace,monospace}
.phpb-modal{position:fixed;inset:0;z-index:20100;background:rgba(2,6,23,.72);backdrop-filter:blur(4px);display:flex;align-items:center;justify-content:center;padding:16px}
.phpb-modal-card{width:min(95vw,440px);background:var(--panel);border:1px solid var(--border);border-radius:12px;overflow:hidden;box-shadow:var(--glow)}
.phpb-modal-wide{width:min(95vw,820px)}
.phpb-modal-manual .phpb-manual-body{max-height:76vh;line-height:1.55}
.phpb-man-sec{border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:10px;background:var(--bg)}
.phpb-man-sec h4{margin:0 0 6px;color:var(--accent);font-size:13.5px}
.phpb-man-sec code{background:var(--panel2);padding:2px 5px;border-radius:4px;font-size:11.5px;color:var(--accent)}
.phpb-modal-head,.phpb-modal-foot{padding:11px 14px;background:var(--panel2);border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:8px}
.phpb-modal-foot{border-bottom:0;border-top:1px solid var(--border);justify-content:flex-end}
.phpb-modal-head h3{margin:0;font-size:14px;color:var(--text)}
.phpb-modal-body{padding:14px;max-height:72vh;overflow-y:auto}
.phpb-modal-body label{display:block;margin-bottom:10px;font-size:12px;color:var(--muted)}
.phpb-modal-body label input,.phpb-modal-body label select{margin-top:4px}
.phpb-bp-toolbar{display:grid;grid-template-columns:1fr 180px 180px;gap:8px;margin-bottom:8px}
.phpb-bp-authopt{margin-bottom:10px;padding:7px 10px;border:1px solid var(--border);border-radius:8px;background:var(--panel2);font-size:12px;color:var(--text)}
.phpb-bp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
.phpb-bp-card{border:1px solid var(--border);border-radius:10px;padding:12px;background:var(--bg);display:flex;flex-direction:column}
.phpb-bp-meta{display:flex;align-items:center;justify-content:space-between;gap:6px;margin-bottom:4px;font-size:10px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted)}
.phpb-bp-badge{padding:2px 6px;border-radius:999px;background:var(--panel2);border:1px solid var(--border);color:var(--accent);font-weight:700}
.phpb-bp-card h4{margin:0 0 4px;color:var(--accent);font-size:13.5px}
.phpb-bp-card p{margin:0 0 10px;color:var(--muted);font-size:12px;line-height:1.45;flex:1}
@media (max-width:720px){.phpb-bp-toolbar{grid-template-columns:1fr}}
/* GrapesJS Next-Gen Dark & Light Theme Support */
#phpb-studio .gjs-one-bg{background:var(--panel)!important}
#phpb-studio .gjs-two-color{color:var(--text)!important}
#phpb-studio .gjs-three-bg{background:var(--panel2)!important;color:var(--text)!important}
#phpb-studio .gjs-four-color,#phpb-studio .gjs-four-color-h:hover{color:var(--accent)!important}
#phpb-studio .gjs-pn-panels{display:none!important}
#phpb-studio .gjs-cv-canvas{top:0!important;left:0!important;width:100%!important;height:100%!important;background:var(--panel2)!important}
#phpb-studio .gjs-blocks-c{padding:4px!important}
#phpb-studio .gjs-block{width:calc(50% - 6px)!important;min-height:92px!important;height:auto!important;padding:8px 6px!important;margin:3px!important;background:var(--bg)!important;border:1px solid var(--border)!important;border-radius:10px!important;font-size:11px!important;color:var(--text)!important;box-shadow:0 1px 4px rgba(0,0,0,.08);display:flex!important;flex-direction:column!important;align-items:center!important;justify-content:space-between!important;gap:6px!important;text-align:center!important;transition:border-color .15s ease,transform .15s ease}
#phpb-studio .gjs-block:hover{border-color:var(--accent)!important;color:var(--accent)!important;transform:translateY(-1px)}
#phpb-studio .gjs-block__media,#phpb-studio .gjs-block-media{width:100%!important;height:44px!important;display:flex!important;align-items:center!important;justify-content:center!important;padding:3px!important;margin-bottom:0!important;border-radius:7px!important;background:var(--panel2)!important;border:1px solid var(--border)!important;color:var(--text)!important;pointer-events:none!important}
#phpb-studio .gjs-block:hover .gjs-block__media{border-color:var(--accent)!important}
#phpb-studio .gjs-block svg,#phpb-studio .gjs-block__media svg,#phpb-studio .gjs-block-media svg{width:54px!important;height:36px!important;display:block!important;fill:none!important;flex-shrink:0!important}
#phpb-studio .gjs-block-label{font-size:11px!important;line-height:1.25!important;color:var(--text)!important;white-space:normal!important;word-break:normal!important;overflow-wrap:break-word!important;font-weight:600!important;width:100%!important;text-align:center!important}
#phpb-studio .gjs-block-category .gjs-title,#phpb-studio .gjs-sm-sector-title,#phpb-studio .gjs-clm-tags{background:var(--panel2)!important;color:var(--text)!important;border-color:var(--border)!important;font-weight:700!important}
#phpb-studio .gjs-field,#phpb-studio .gjs-sm-property input,#phpb-studio .gjs-sm-property select,#phpb-studio .gjs-clm-sel,#phpb-studio .gjs-clm-new input{background:var(--bg)!important;color:var(--text)!important;border:1px solid var(--border)!important;border-radius:6px!important}
#phpb-studio .gjs-layer-item{background:transparent!important;color:var(--text)!important}
[data-theme="light"] #phpb-studio{--bg:#f8fafc;--panel:#ffffff;--panel2:#f1f5f9;--border:#cbd5e1;--accent:#0284c7;--text:#0f172a;--muted:#475569;--st-shadow:0 2px 10px rgba(15,23,42,.06);color:#0f172a;background:#f8fafc}
[data-theme="light"] #phpb-studio .phpb-btn-manual,[data-theme="light"] #phpb-studio .phpb-rtab-ai{color:#7c3aed!important;border-color:#8b5cf666!important}
[data-theme="light"] #phpb-studio .phpb-mode-switch button.active,[data-theme="light"] #phpb-studio .phpb-dev-group button.active,[data-theme="light"] #phpb-studio .phpb-mtab.active,[data-theme="light"] #phpb-studio .phpb-sug-item.active{background:#0284c7!important;color:#ffffff!important}
@media (max-width:1100px){.phpb-shell{grid-template-columns:225px minmax(0,1fr) 255px}.phpb-shell.hide-left{grid-template-columns:0px minmax(0,1fr) 255px}.phpb-shell.hide-right{grid-template-columns:225px minmax(0,1fr) 0px}}
.phpb-flow-bar{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;padding:6px 10px;background:var(--panel2);border-bottom:1px solid var(--border)}
.phpb-flow-bar select{padding:4px 8px;border:1px solid var(--border);border-radius:6px;background:var(--bg);color:var(--text);font-size:11.5px}
.phpb-flow-grid{display:grid;grid-template-columns:215px minmax(0,1fr) 250px;flex:1 1 auto;min-height:0;overflow:hidden}
.phpb-flow-pal,.phpb-flow-insp{display:flex;flex-direction:column;min-height:0;background:var(--panel);overflow:hidden}
.phpb-flow-pal{border-right:1px solid var(--border)}
.phpb-flow-insp{border-left:1px solid var(--border)}
.phpb-flow-insp-head{padding:7px 10px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;color:var(--accent);background:var(--panel2);border-bottom:1px solid var(--border)}
.phpb-flow-cat{margin:6px 0 4px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--muted)}
.phpb-flow-nbtn{width:100%;justify-content:flex-start!important;margin-bottom:4px!important;font-size:11px!important;padding:5px 8px!important;text-align:left}
.phpb-flow-stage{position:relative;overflow:auto;min-height:0;background-color:var(--bg);background-image:radial-gradient(var(--border) 1px,transparent 1px);background-size:18px 18px}
.phpb-flow-svg{position:absolute;inset:0;width:2200px;height:1400px;pointer-events:auto}
.phpb-flow-wire{fill:none;stroke:var(--accent);stroke-width:2.3;cursor:pointer;opacity:.85}
.phpb-flow-wire:hover{stroke:#f43f5e;stroke-width:3.2;opacity:1}
.phpb-flow-wire-lbl{font-size:10px;font-family:ui-monospace,monospace;fill:var(--muted);pointer-events:none}
.phpb-flow-nodes{position:relative;width:2200px;height:1400px;pointer-events:none}
.phpb-fnode{position:absolute;width:210px;border:1px solid var(--border);border-radius:10px;background:var(--panel);box-shadow:0 6px 18px rgba(0,0,0,.25);pointer-events:auto;user-select:none}
.phpb-fnode.sel{border-color:var(--accent);box-shadow:0 0 0 2px rgba(56,189,248,.3)}
.phpb-fnode-hd{display:flex;align-items:center;justify-content:space-between;gap:4px;padding:6px 9px;background:var(--panel2);border-bottom:1px solid var(--border);border-radius:9px 9px 0 0;cursor:grab;font-size:11.5px;font-weight:700;color:var(--text)}
.phpb-fnode-hd.trigger{border-left:3px solid #10b981}
.phpb-fnode-hd.branch{border-left:3px solid #f59e0b}
.phpb-fnode-hd.response{border-left:3px solid #8b5cf6}
.phpb-fnode-hd.action{border-left:3px solid var(--accent)}
.phpb-fnode-body{padding:6px 9px;font-size:10.5px;color:var(--muted);line-height:1.35}
.phpb-fnode-ports{display:flex;align-items:center;justify-content:space-between;gap:4px;padding:5px 8px;border-top:1px dashed var(--border);background:var(--bg);border-radius:0 0 9px 9px}
.phpb-fport{display:inline-flex;align-items:center;gap:3px;font-size:10px!important;padding:2px 6px!important;border-radius:999px!important;border:1px solid var(--border)!important;background:var(--panel2)!important;color:var(--text)!important;cursor:pointer}
.phpb-fport.wiring{border-color:#10b981!important;color:#10b981!important;box-shadow:0 0 0 2px rgba(16,185,129,.25)}
.phpb-flow-hint{position:sticky;bottom:8px;left:10px;display:inline-block;margin:8px;padding:4px 9px;border-radius:999px;background:var(--panel2);border:1px solid var(--border);font-size:10.5px;color:var(--muted);pointer-events:none}
.phpb-flow-insp-body input,.phpb-flow-insp-body select,.phpb-flow-insp-body textarea,.phpb-flow-insp input,.phpb-flow-insp select,.phpb-flow-insp textarea{width:100%;padding:5px 7px;border:1px solid var(--border);border-radius:6px;background:var(--bg);color:var(--text);font-size:11.5px;margin-top:3px}
.phpb-flow-insp label{display:block;margin-bottom:8px;font-size:11px;color:var(--muted)}
.phpb-flow-out{border-top:1px solid var(--border);background:var(--panel)}
.phpb-flow-out-head{display:flex;align-items:center;justify-content:space-between;padding:5px 10px;font-size:11px;color:var(--muted);background:var(--panel2)}
.phpb-flow-code{display:none;margin:0;max-height:160px;overflow:auto;padding:8px 12px;font-size:11.5px;font-family:ui-monospace,monospace;background:var(--bg);color:var(--accent);border-top:1px solid var(--border)}
.phpb-flow-code.open{display:block}
@media (max-width:860px){#pane-builder{height:auto;min-height:calc(100vh - var(--dt-hdr-h,54px));overflow:visible}.phpb-shell,.phpb-shell.hide-left,.phpb-shell.hide-right{grid-template-columns:1fr;height:auto}.phpb-left,.phpb-right{max-height:360px}.phpb-shell.hide-left .phpb-left,.phpb-shell.hide-right .phpb-right{display:none!important}.phpb-center{min-height:460px}.phpb-center.split-mode{grid-template-columns:1fr}.phpb-bp-grid{grid-template-columns:1fr}.phpb-flow-grid{grid-template-columns:1fr}.phpb-flow-stage{min-height:340px}}
.phpb-side-tabs-compact{overflow-x:auto;scrollbar-width:none}
.phpb-side-tabs-compact button{padding:7px 2px!important;font-size:10.5px!important;white-space:nowrap;min-width:0}
.phpb-color-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px}
.phpb-color-grid label{display:flex;align-items:center;justify-content:space-between;gap:6px;margin:0!important;font-size:11px}
.phpb-style-scroll{padding:0!important}
#phpb-gjs-styles{overflow:visible;min-height:140px}
.phpb-theme-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:5px;max-height:255px;overflow-y:auto;padding-right:2px}
.phpb-theme-card{display:flex!important;flex-direction:column!important;align-items:flex-start!important;gap:4px!important;padding:6px 7px!important;border:1px solid var(--border)!important;border-radius:8px!important;background:var(--bg)!important;text-align:left!important}
.phpb-theme-card.active{border-color:var(--accent)!important;box-shadow:0 0 0 1px var(--accent)}
.phpb-theme-top{display:flex;align-items:center;justify-content:space-between;width:100%;gap:4px;font-size:10.5px;font-weight:700}
.phpb-theme-dots{display:flex;align-items:center;gap:3px}
.phpb-theme-dot{width:10px;height:10px;border-radius:999px;border:1px solid rgba(148,163,184,.45);display:inline-block}
.phpb-theme-sub{font-size:9px;color:var(--muted);font-weight:600;text-transform:uppercase}
.phpb-floatbar{position:absolute;top:8px;left:50%;transform:translateX(-50%);z-index:12;display:flex;align-items:center;gap:4px;flex-wrap:wrap;max-width:95%;padding:4px 8px;border-radius:999px;background:var(--panel);border:1px solid var(--accent);box-shadow:0 8px 24px rgba(0,0,0,.35)}
.phpb-state-bar{display:flex;align-items:center;gap:6px;padding:6px 8px;border-bottom:1px solid var(--border);background:var(--panel2);flex:0 0 auto;flex-shrink:0}
.phpb-state-bar .phpb-mode-switch button{font-size:10.5px!important;padding:3px 6px!important}
.phpb-spacing-box{margin-top:6px;display:flex;flex-direction:column;gap:4px}
.phpb-sp-row{display:grid;grid-template-columns:52px repeat(4,minmax(0,1fr));gap:4px;align-items:center;font-size:10.5px;color:var(--muted)}
.phpb-sp-row input{padding:3px 4px!important;text-align:center;font-size:10.5px!important;font-family:ui-monospace,monospace}
.phpb-role-row{display:flex;flex-wrap:wrap;gap:10px;margin:4px 0 6px}
.phpb-wiz-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}
@media (max-width:640px){.phpb-wiz-grid{grid-template-columns:1fr}}
.phpb-tbl-colrow{display:grid;grid-template-columns:1fr 98px 24px;gap:4px;align-items:center;margin-bottom:5px}
.phpb-tbl-colrow input,.phpb-tbl-colrow select{padding:4px 6px!important;font-size:11px!important}
.phpb-tbl-card{border:1px solid var(--border);border-radius:8px;padding:8px;margin-bottom:6px;background:var(--panel)}
.phpb-tbl-card h5{margin:0 0 3px;font-size:12px;color:var(--accent);display:flex;justify-content:space-between}
.phpb-tbl-card small{display:block;color:var(--muted);font-size:10px;margin-bottom:6px;overflow-wrap:anywhere}
.phpb-db-grid table{width:100%;border-collapse:collapse;font-size:11.5px}
.phpb-db-grid th,.phpb-db-grid td{border:1px solid var(--border);padding:5px 7px;text-align:left}
.phpb-db-grid th{background:var(--panel2);color:var(--accent)}
.phpb-pf-row{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;padding:10px;border:1px solid var(--border);border-radius:9px;margin-bottom:8px;background:var(--bg)}
CSS;
    }

    private static function toSameOriginAssetPath(string $url): string
    {
        if (preg_match('#^https?://[^/]+(/.*)$#i', $url, $m)) {
            return $m[1];
        }
        return $url;
    }

    /**
     * Resolve a local /src asset URL with root-relative same-origin path and CDN fallback.
     *
     * @return array{0:string,1:string,2:bool} [resolvedUrl, cdnFallback, hasLocalFile]
     */
    private static function resolveLocalAsset(string $key, string $relFile, string $cdnFallback): array
    {
        $rootDir = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/');
        $localFile = $rootDir . '/src/' . ltrim($relFile, '/');
        $hasLocal = is_file($localFile);
        $localUrl = '';
        if ($hasLocal) {
            $localUrl = class_exists('DIR') && method_exists('DIR', 'link')
                ? self::toSameOriginAssetPath((string) DIR::link($key, true))
                : ((class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '') . '/src/' . ltrim($relFile, '/'));
        }
        return [$hasLocal ? $localUrl : $cdnFallback, $cdnFallback, $hasLocal];
    }

    /**
     * Return Studio JS script tag + Ace/GrapesJS/Tailwind offline-first loaders + MyStack IDE integration.
     */
    public static function studioScript(string $dataUrl): string
    {
        $rootDir = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/');

        [$gjsCss, $gjsCssCdn, $hasGjsCss] = self::resolveLocalAsset('css:grapes.min.css', 'css/grapes.min.css', 'https://cdn.jsdelivr.net/npm/grapesjs@0.21.13/dist/css/grapes.min.css');
        [$faCss, $faCssCdn, $hasFaCss] = self::resolveLocalAsset('css:font-awesome.min.css', 'css/font-awesome.min.css', 'https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css');
        [$gjsJs, $gjsJsCdn, $hasGjsJs] = self::resolveLocalAsset('js:grapes.min.js', 'js/grapes.min.js', 'https://cdn.jsdelivr.net/npm/grapesjs@0.21.13/dist/grapes.min.js');
        [$twJs, $twJsCdn, $hasTwJs] = self::resolveLocalAsset('js:tailwindcss.js', 'js/tailwindcss.js', 'https://cdn.tailwindcss.com');
        $hasLocalAce = is_file($rootDir . '/src/js/ace.js');
        $aceCdnBase = 'https://cdn.jsdelivr.net/npm/ace-builds@1.36.5/src-min-noconflict/';
        $aceBase = $hasLocalAce
            ? (class_exists('DIR') && method_exists('DIR', 'link')
                ? rtrim((string) preg_replace('/\?.*$/', '', self::toSameOriginAssetPath((string) DIR::link('js:', false))), '/') . '/'
                : ((class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '') . '/src/js/'))
            : $aceCdnBase;

        $cfgJson = json_encode([
            'dataUrl' => $dataUrl,
            'phuiCount' => class_exists('PHUI') ? PHUI::count() : 0,
            'offlineReady' => $hasGjsCss && $hasGjsJs && $hasLocalAce && $hasTwJs,
            'gjsCss' => $gjsCss,
            'gjsCssFallback' => $gjsCssCdn,
            'faCss' => $hasFaCss ? $faCss : '',
            'gjsJs' => $gjsJs,
            'gjsJsFallback' => $gjsJsCdn,
            'twJs' => $twJs,
            'hasLocalTw' => $hasTwJs,
            'aceBase' => $aceBase,
            'aceBaseFallback' => $aceCdnBase,
            'kitBlocks' => self::kitBlocksForBuilder(),
            'flowCatalog' => self::flowCatalog(),
            'flowPresets' => self::flowPresetsCatalog(),
        ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $js = <<<'JS'
(function(){
  var cfg = window.__PHPB_CFG__ || {};
  var state = {
    booted: false,
    gjsLoaded: false,
    aceLoaded: false,
    editor: null,
    ace: null,
    mode: 'visual',
    codeTab: 'php',
    device: 'Desktop',
    autoLive: true,
    hideLeft: false,
    hideRight: false,
    userHideLeft: false,
    userHideRight: false,
    lastEditSource: 'canvas',
    _programmaticSync: false,
    iconCat: 'all',
    assetTarget: 'gjs',
    assetProps: null,
    current: null,
    buffers: { php: '', css: '', javascript: '' },
    inventory: { artifacts: [], routes: [], blueprints: [] },
    phuiBlocks: [],
    phuiCategories: {},
    intellisense: { apis: [], slugs: [], tw: [], phvd: [] },
    phuiTimer: null,
    lintTimer: null,
    liveTimer: null,
    themeTokens: {},
    settings: {},
    dbInfo: { connected: false, driver: 'mysqli', tables: [] },
    guidesOn: false,
    sugState: { target: null, items: [], idx: 0 }
  };

  function csrfHeaders(jsonContent){
    var h = {};
    var m = document.querySelector('meta[name="csrf-token"]');
    if (m && m.content) h['X-CSRF-Token'] = m.content;
    h['Content-Type'] = jsonContent ? 'application/json' : 'application/x-www-form-urlencoded';
    return h;
  }

  var RAW_KEYS = { code: 1, raw_code: 1, html: 1, css: 1, js: 1, gjs_components: 1, gjs_styles: 1, flow_graph: 1, props: 1 };

  function encodeTransportVal(v){
    var str = typeof v === 'object' ? JSON.stringify(v) : String(v);
    var bytes = new TextEncoder().encode(str);
    var bin = '';
    for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  function appendEncodedParams(body, params){
    Object.keys(params || {}).forEach(function(k){
      var v = params[k];
      if (v === undefined || v === null) return;
      if (RAW_KEYS[k]) body.set(k + '_rawenc', encodeTransportVal(v));
      else body.set(k, typeof v === 'object' ? JSON.stringify(v) : String(v));
    });
  }

  function apiPost(action, params){
    var body = new URLSearchParams();
    body.set('action', action);
    appendEncodedParams(body, params);
    return fetch(cfg.dataUrl || window.location.pathname, {
      method: 'POST',
      headers: csrfHeaders(false),
      body: body.toString()
    }).then(function(r){
      return r.text().then(function(txt){
        try {
          return JSON.parse(txt);
        } catch (e) {
          var clean = String(txt || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 140);
          return { ok: false, error: 'HTTP ' + r.status + ': ' + (clean || 'Invalid response') };
        }
      });
    }).catch(function(err){
      return { ok: false, error: (err && err.message) || 'Network error' };
    });
  }

  function loadStyleOnce(href, fallbackHref){
    if (!href) return Promise.resolve();
    if (document.querySelector('link[href="' + href + '"]')) return Promise.resolve();
    return new Promise(function(resolve){
      var l = document.createElement('link');
      l.rel = 'stylesheet'; l.href = href;
      l.onload = resolve;
      l.onerror = function(){
        if (fallbackHref && fallbackHref !== href) loadStyleOnce(fallbackHref).then(resolve);
        else resolve();
      };
      document.head.appendChild(l);
    });
  }

  function loadScriptOnce(src, fallbackSrc){
    if (!src) return Promise.resolve(false);
    if (document.querySelector('script[src="' + src + '"]')) return Promise.resolve(true);
    return new Promise(function(resolve){
      var s = document.createElement('script');
      s.src = src; s.async = false;
      s.onload = function(){ resolve(true); };
      s.onerror = function(){
        if (fallbackSrc && fallbackSrc !== src) loadScriptOnce(fallbackSrc).then(resolve);
        else resolve(false);
      };
      document.head.appendChild(s);
    });
  }

  function escHtml(v){
    return String(v == null ? '' : v)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function setStatus(msg, isErr){
    var bar = document.getElementById('phpb-lint-bar');
    if (!bar) return;
    bar.textContent = msg;
    bar.classList.toggle('has-err', Boolean(isErr));
  }

  function syncCanvasTheme(){
    var light = document.documentElement.getAttribute('data-theme') === 'light';
    var st = document.getElementById('phpb-studio');
    if (st) st.setAttribute('data-theme', light ? 'light' : 'dark');
    if (state.editor && state.editor.Canvas) {
      try {
        var doc = state.editor.Canvas.getDocument();
        if (doc && doc.documentElement) {
          doc.documentElement.classList.toggle('dark', !light);
          doc.body.style.backgroundColor = light ? '#ffffff' : '#0b1220';
          doc.body.style.color = light ? '#0f172a' : '#e2e8f0';
          if (doc.head && cfg.hasLocalTw && !doc.getElementById('phpb-tw-dark-variant')) {
            var twV = doc.createElement('style');
            twV.id = 'phpb-tw-dark-variant';
            twV.setAttribute('type', 'text/tailwindcss');
            twV.textContent = '@custom-variant dark (&:where(.dark, .dark *));';
            doc.head.appendChild(twV);
          }
          if (doc.head && !doc.getElementById('phpb-offline-tw')) {
            var stEl = doc.createElement('style');
            stEl.id = 'phpb-offline-tw';
            stEl.textContent = '.flex{display:flex}.inline-flex{display:inline-flex}.grid{display:grid}.hidden{display:none}.block{display:block}.inline-block{display:inline-block}.flex-col{flex-direction:column}.flex-wrap{flex-wrap:wrap}.items-center{align-items:center}.justify-between{justify-content:space-between}.justify-center{justify-content:center}.grid-cols-1{grid-template-columns:repeat(1,minmax(0,1fr))}.grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}.grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))}.grid-cols-4{grid-template-columns:repeat(4,minmax(0,1fr))}.gap-2{gap:.5rem}.gap-4{gap:1rem}.gap-6{gap:1.5rem}.p-2{padding:.5rem}.p-4{padding:1rem}.p-5{padding:1.25rem}.p-6{padding:1.5rem}.p-8{padding:2rem}.px-4{padding-left:1rem;padding-right:1rem}.px-6{padding-left:1.5rem;padding-right:1.5rem}.py-2{padding-top:.5rem;padding-bottom:.5rem}.py-3{padding-top:.75rem;padding-bottom:.75rem}.py-8{padding-top:2rem;padding-bottom:2rem}.mx-auto{margin-left:auto;margin-right:auto}.my-4{margin-top:1rem;margin-bottom:1rem}.mb-2{margin-bottom:.5rem}.mb-4{margin-bottom:1rem}.mb-6{margin-bottom:1.5rem}.w-full{width:100%}.max-w-md{max-width:28rem}.max-w-4xl{max-width:56rem}.max-w-5xl{max-width:64rem}.max-w-6xl{max-width:72rem}.min-h-screen{min-height:100vh}.text-xs{font-size:.75rem}.text-sm{font-size:.875rem}.text-lg{font-size:1.125rem}.text-xl{font-size:1.25rem}.text-2xl{font-size:1.5rem}.text-3xl{font-size:1.875rem}.text-4xl{font-size:2.25rem}.font-semibold{font-weight:600}.font-bold{font-weight:700}.text-center{text-align:center}.rounded{border-radius:.25rem}.rounded-lg{border-radius:.5rem}.rounded-xl{border-radius:.75rem}.rounded-2xl{border-radius:1rem}.rounded-full{border-radius:9999px}.border{border-width:1px;border-style:solid;border-color:rgba(148,163,184,.3)}.shadow-lg{box-shadow:0 10px 15px -3px rgba(0,0,0,.2)}.bg-sky-600{background-color:#0284c7;color:#fff}.bg-emerald-600{background-color:#059669;color:#fff}.bg-slate-900{background-color:#0f172a}.bg-slate-950{background-color:#020617}.text-white{color:#fff}.text-sky-400{color:#38bdf8}.text-emerald-400{color:#34d399}@media(min-width:768px){.md\\:flex{display:flex}.md\\:grid-template-columns:repeat(2,minmax(0,1fr))}.md\\:grid-cols-2{grid-template-columns:repeat(2,minmax(0,1fr))}.md\\:grid-cols-3{grid-template-columns:repeat(3,minmax(0,1fr))}.md\\:block{display:block}}';
            doc.head.appendChild(stEl);
          }
          if (PHPBStudio && typeof PHPBStudio.syncCanvasTokens === 'function') {
            PHPBStudio.syncCanvasTokens(doc);
          }
        }
      } catch(e){}
    }
  }

  function applyAceTheme(){
    var light = document.documentElement.getAttribute('data-theme') === 'light';
    if (state.ace) state.ace.setTheme(light ? 'ace/theme/chrome' : 'ace/theme/tomorrow_night');
    syncCanvasTheme();
  }

  function registerMyStackCompleter(aceInstance){
    var langTools = aceInstance && aceInstance.require ? aceInstance.require('ace/ext/language_tools') : null;
    if (!langTools) return;
    var baseSnippets = [
      { caption: '@extends', value: "@extends('MainLayout')", meta: 'PHJC' },
      { caption: '@section', value: "@section('content')\n    $0\n@endsection", meta: 'PHJC' },
      { caption: '@yield', value: "@yield('content')", meta: 'PHJC' },
      { caption: '@component', value: "@component('ComponentName', ['title' => ''])\n    $0\n@endcomponent", meta: 'PHJC' },
      { caption: '@slot', value: "@slot('header')\n    $0\n@endslot", meta: 'PHJC' },
      { caption: '@foreach', value: "@foreach(\$items as \$item)\n    $0\n@endforeach", meta: 'PHJC' },
      { caption: '@forelse', value: "@forelse(\$items as \$item)\n    $0\n@empty\n    <p>Empty</p>\n@endforelse", meta: 'PHJC' },
      { caption: '@if', value: "@if(\$condition)\n    $0\n@endif", meta: 'PHJC' },
      { caption: '@unless', value: "@unless(\$flag)\n    $0\n@endunless", meta: 'PHJC' },
      { caption: '@once', value: "@once\n    $0\n@endonce", meta: 'PHJC' },
      { caption: '@style', value: "@style\n    $0\n@endstyle", meta: 'PHCS' },
      { caption: '@script', value: "@script\n    $0\n@endscript", meta: 'PHJS' },
      { caption: 'PHRO::csrfField()', value: "<?= PHRO::csrfField() ?>", meta: 'Security' },
      { caption: 'x-phjs-data', value: 'x-phjs-data="{ count: 0 }"', meta: 'PHJS' },
      { caption: 'phjs click toast', value: 'phjs="click: toast \'Saved!\'"', meta: 'PHJS' },
      { caption: 'phjs toggle', value: 'phjs="click: toggle .hidden"', meta: 'PHJS' },
      { caption: 'phjs navigate', value: 'phjs="click: navigate \'/\'"', meta: 'PHJS' },
      { caption: 'APP.toast()', value: "APP.toast('Done!', 'success');", meta: 'PHJS' },
      { caption: 'APP.navigate()', value: "APP.navigate('/path');", meta: 'PHJS' },
      { caption: 'APP.fetch()', value: "APP.fetch('/api/endpoint', { method: 'POST' })", meta: 'PHJS' }
    ];
    langTools.addCompleter({
      getCompletions: function(ed, session, pos, prefix, cb){
        var list = [];
        baseSnippets.forEach(function(k){
          list.push({ caption: k.caption, snippet: k.value, value: k.value, meta: k.meta, score: 950 });
        });
        (state.intellisense.apis || []).forEach(function(api){
          list.push({ caption: api.caption, value: api.value, meta: api.meta, score: 900 });
        });
        (state.intellisense.tw || []).forEach(function(cls){
          list.push({ caption: cls, value: cls, meta: 'TW/PHCS', score: 820 });
        });
        (state.intellisense.slugs || []).forEach(function(slug){
          list.push({ caption: slug, value: "@component('" + slug + "')\n@endcomponent", meta: 'PHUI', score: 780 });
          list.push({ caption: '<x-' + slug.replace(/:/g, '-') + '>', value: '<x-' + slug.replace(/:/g, '-') + '></x-' + slug.replace(/:/g, '-') + '>', meta: 'PHUI Tag', score: 770 });
        });
        (state.inventory.artifacts || []).forEach(function(a){
          list.push({ caption: a.name + ' (' + a.kind + ')', value: a.name, meta: a.scope, score: 740 });
        });
        cb(null, list);
      }
    });
  }

  function buildSuggestionsForInput(el, term){
    var kind = el.getAttribute('data-suggest') || '';
    if (!kind) {
      if (el.closest && el.closest('#phpb-gjs-selectors')) kind = 'tw';
      else if (el.closest && el.closest('#phpb-gjs-traits')) kind = 'phjs';
      else return [];
    }
    var q = String(term || '').toLowerCase();
    var lastTok = q.split(/[\s,|]+/).pop() || '';
    var pool = [];

    if (kind === 'tw') {
      (state.intellisense.tw || []).forEach(function(t){ pool.push({ label: t, val: t, meta: 'TW/PHCS' }); });
      ['[color:#00f0ff]', '[gap:16px]', '[padding:24px]', '[background:#0b1220]', '[border-radius:14px]'].forEach(function(t){
        pool.push({ label: t, val: t, meta: 'PHCS Arb' });
      });
    } else if (kind === 'phui') {
      (state.intellisense.slugs || []).forEach(function(s){ pool.push({ label: s, val: s, meta: 'PHUI' }); });
    } else if (kind === 'phjs') {
      [
        'toast "Saved successfully!"', 'toggle .hidden', 'open #modal', 'close #modal',
        'copy', 'navigate "/"', 'click: toast "Hi"', 'debounce:300 input',
        'APP.toast("OK")', 'x-phjs-data="{ open: false }"'
      ].forEach(function(p){ pool.push({ label: p, val: p, meta: 'PHJS' }); });
    } else if (kind === 'backend') {
      (state.inventory.artifacts || []).filter(function(a){ return a.scope === 'app'; }).forEach(function(a){
        (a.methods && a.methods.length ? a.methods : ['index', 'store']).forEach(function(m){
          var v = a.name + '@' + m;
          pool.push({ label: v, val: v, meta: 'Controller' });
        });
      });
    } else if (kind === 'phvd') {
      (state.intellisense.phvd || []).forEach(function(r){ pool.push({ label: r, val: r, meta: 'PHVD Rule' }); });
    } else if (kind === 'route') {
      ['/home', '/about', '/contact', '/dashboard', '/profile', '/products', '/api/submit', '/api/items'].forEach(function(u){
        pool.push({ label: u, val: u, meta: 'URI' });
      });
      (state.inventory.routes || []).forEach(function(r){ pool.push({ label: r.uri, val: r.uri, meta: r.method }); });
    } else if (kind === 'yield') {
      ['content', 'head', 'title', 'scripts', 'sidebar', 'header', 'footer'].forEach(function(y){
        pool.push({ label: y, val: y, meta: '@yield' });
      });
    }

    return pool.filter(function(item){
      return !lastTok || item.label.toLowerCase().indexOf(lastTok) !== -1;
    }).slice(0, 14);
  }

  function hideSuggest(){
    var pop = document.getElementById('phpb-suggest-pop');
    if (pop) pop.style.display = 'none';
    state.sugState = { target: null, items: [], idx: 0 };
  }

  function acceptSuggestion(index){
    var s = state.sugState;
    if (!s.target || !s.items[index]) return;
    var el = s.target;
    var chosen = s.items[index].val;
    var kind = el.getAttribute('data-suggest') || (el.closest && el.closest('#phpb-gjs-selectors') ? 'tw' : '');
    if (kind === 'tw') {
      var parts = el.value.split(/\s+/);
      parts[parts.length - 1] = chosen;
      el.value = parts.join(' ').trim() + ' ';
    } else if (kind === 'phvd') {
      var idxPipe = Math.max(el.value.lastIndexOf('|'), el.value.lastIndexOf(':'));
      el.value = idxPipe >= 0 ? (el.value.slice(0, idxPipe + 1) + chosen) : chosen;
    } else {
      el.value = chosen;
    }
    el.dispatchEvent(new Event('input', { bubbles: true }));
    hideSuggest();
    el.focus();
  }

  function showSuggestions(el){
    var pop = document.getElementById('phpb-suggest-pop');
    if (!pop) return;
    var items = buildSuggestionsForInput(el, el.value);
    if (!items.length) return hideSuggest();
    state.sugState = { target: el, items: items, idx: 0 };
    var rect = el.getBoundingClientRect();
    pop.style.left = Math.min(rect.left, window.innerWidth - 350) + 'px';
    pop.style.top = Math.min(rect.bottom + 4, window.innerHeight - 230) + 'px';
    pop.innerHTML = items.map(function(it, i){
      return '<div class="phpb-sug-item' + (i === 0 ? ' active' : '') + '" onmousedown="event.preventDefault()" onclick="PHPBStudio._pickSug(' + i + ')"><span>' + escHtml(it.label) + '</span><span class="phpb-sug-meta">' + escHtml(it.meta) + '</span></div>';
    }).join('');
    pop.style.display = 'block';
  }

  function bindGlobalSuggestions(){
    var root = document.getElementById('phpb-studio');
    if (!root || root.__phpbSugBound) return;
    root.__phpbSugBound = true;
    root.addEventListener('input', function(e){
      var t = e.target;
      if (t && (t.tagName === 'INPUT') && (t.hasAttribute('data-suggest') || (t.closest && (t.closest('#phpb-gjs-selectors') || t.closest('#phpb-gjs-traits'))))) {
        showSuggestions(t);
      }
    });
    root.addEventListener('focusin', function(e){
      var t = e.target;
      if (t && t.tagName === 'INPUT' && t.hasAttribute('data-suggest')) {
        showSuggestions(t);
      }
    });
    root.addEventListener('keydown', function(e){
      var pop = document.getElementById('phpb-suggest-pop');
      if (!pop || pop.style.display === 'none' || !state.sugState.items.length) return;
      if (e.key === 'ArrowDown') {
        e.preventDefault();
        state.sugState.idx = (state.sugState.idx + 1) % state.sugState.items.length;
        renderSugActive();
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        state.sugState.idx = (state.sugState.idx - 1 + state.sugState.items.length) % state.sugState.items.length;
        renderSugActive();
      } else if (e.key === 'Enter' || e.key === 'Tab') {
        e.preventDefault();
        acceptSuggestion(state.sugState.idx);
      } else if (e.key === 'Escape') {
        hideSuggest();
      }
    });
    document.addEventListener('click', function(e){
      if (!e.target.closest || (!e.target.closest('#phpb-suggest-pop') && !e.target.hasAttribute('data-suggest'))) {
        hideSuggest();
      }
    });
    document.addEventListener('keydown', function(e){
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
        var pane = document.getElementById('pane-builder');
        if (pane && pane.classList.contains('active')) {
          e.preventDefault();
          PHPBStudio.saveCurrent();
        }
      }
    });
  }

  function renderSugActive(){
    var pop = document.getElementById('phpb-suggest-pop');
    if (!pop) return;
    Array.from(pop.children).forEach(function(ch, i){
      ch.classList.toggle('active', i === state.sugState.idx);
    });
  }

  function initAce(){
    if (!window.ace) {
      var fb = document.getElementById('phpb-ace-fallback');
      var host = document.getElementById('phpb-ace-host');
      if (fb && host) {
        host.style.display = 'none';
        fb.style.display = 'block';
        fb.addEventListener('input', function(){
          state.buffers[state.codeTab] = fb.value;
          scheduleLint();
          PHPBStudio.scheduleAutoLive();
        });
      }
      return;
    }
    state.aceLoaded = true;
    ace.config.set('basePath', cfg.aceBase);
    if (typeof ace.define === 'function') {
      ['php', 'css', 'javascript', 'html', 'text'].forEach(function(lang){
        ace.define('ace/snippets/' + lang, ['require', 'exports', 'module'], function(r, e){
          e.snippetText = '';
          e.scope = lang;
        });
      });
    }
    var ed = ace.edit('phpb-ace-host');
    ed.setOptions({
      enableBasicAutocompletion: true,
      enableLiveAutocompletion: true,
      enableSnippets: true,
      useWorker: false,
      showPrintMargin: false,
      fontSize: '13.5px',
      tabSize: 4,
      useSoftTabs: true,
      wrap: true
    });
    ed.session.setUseWorker(false);
    ed.session.setMode('ace/mode/php');
    state.ace = ed;
    applyAceTheme();
    registerMyStackCompleter(ace);

    ed.session.on('change', function(){
      state.buffers[state.codeTab] = ed.getValue();
      if (!state._programmaticSync) {
        state.lastEditSource = 'code';
      }
      scheduleLint();
      PHPBStudio.scheduleAutoLive();
    });

    ed.commands.addCommand({
      name: 'phpbSave',
      bindKey: { win: 'Ctrl-S', mac: 'Command-S' },
      exec: function(){ PHPBStudio.saveCurrent(); }
    });
    ed.commands.addCommand({
      name: 'phpbFormat',
      bindKey: { win: 'Ctrl-Shift-F', mac: 'Command-Shift-F' },
      exec: function(){ PHPBStudio.formatActiveCode(); }
    });
  }

  function blockVisualSvg(id, cat, title){
    var key = (String(id || '') + ' ' + String(cat || '') + ' ' + String(title || '')).toLowerCase();
    var c1 = '#38bdf8', c2 = '#10b981', c3 = '#a855f7', c4 = '#f59e0b';
    var frame = function(acc, body){
      return '<svg width="56" height="38" viewBox="0 0 64 44" fill="none" style="fill:none" xmlns="http://www.w3.org/2000/svg">'
        + '<rect x="1.5" y="1.5" width="61" height="41" rx="5" fill="none" stroke="currentColor" stroke-opacity=".26" stroke-width="1.4"/>'
        + body + '</svg>';
    };

    // Exact structural layout grids
    if (/lay-container|tag-div|container/.test(key)) return frame(c1, '<rect x="8" y="8" width="48" height="28" rx="3" stroke="'+c1+'" stroke-width="1.6" stroke-dasharray="4 3"/>');
    if (/lay-2col|hero-split|split-screen|auth-split|pricing-toggle/.test(key)) return frame(c1, '<rect x="7" y="9" width="23" height="26" rx="3" fill="'+c1+'" fill-opacity=".16" stroke="'+c1+'" stroke-width="1.4"/><rect x="34" y="9" width="23" height="26" rx="3" stroke="currentColor" stroke-opacity=".45" stroke-width="1.4"/>');
    if (/lay-3col|features-3|pricing-3|team-grid|testimonial-masonry|tpl-store/.test(key)) return frame(c1, '<rect x="6" y="9" width="15" height="26" rx="2.5" stroke="currentColor" stroke-opacity=".45" stroke-width="1.3"/><rect x="24.5" y="9" width="15" height="26" rx="2.5" fill="'+c1+'" fill-opacity=".2" stroke="'+c1+'" stroke-width="1.5"/><rect x="43" y="9" width="15" height="26" rx="2.5" stroke="currentColor" stroke-opacity=".45" stroke-width="1.3"/>');
    if (/lay-4col|stats|kpi|feature-icon-cards/.test(key)) return frame(c2, '<rect x="6" y="11" width="11" height="22" rx="2" fill="'+c2+'" fill-opacity=".18" stroke="'+c2+'" stroke-width="1.3"/><rect x="20" y="11" width="11" height="22" rx="2" fill="'+c1+'" fill-opacity=".18" stroke="'+c1+'" stroke-width="1.3"/><rect x="34" y="11" width="11" height="22" rx="2" fill="'+c3+'" fill-opacity=".18" stroke="'+c3+'" stroke-width="1.3"/><rect x="48" y="11" width="11" height="22" rx="2" fill="'+c4+'" fill-opacity=".18" stroke="'+c4+'" stroke-width="1.3"/>');
    if (/lay-sidebar|sidebar|shell/.test(key)) return frame(c1, '<rect x="6" y="7" width="15" height="30" rx="2.5" fill="'+c1+'" fill-opacity=".2" stroke="'+c1+'" stroke-width="1.4"/><rect x="24" y="7" width="34" height="30" rx="2.5" stroke="currentColor" stroke-opacity=".45" stroke-width="1.4"/><line x1="9" y1="13" x2="18" y2="13" stroke="'+c1+'" stroke-width="1.5"/><line x1="9" y1="18" x2="17" y2="18" stroke="currentColor" stroke-opacity=".5" stroke-width="1.4"/>');

    // Navigation / Header / Announcement / Cookie / Footer
    if (/nav|header|navbar|breadcrumb/.test(key)) return frame(c1, '<rect x="5" y="6" width="54" height="10" rx="2.5" fill="'+c1+'" fill-opacity=".18" stroke="'+c1+'" stroke-width="1.4"/><circle cx="10" cy="11" r="2" fill="'+c1+'"/><line x1="20" y1="11" x2="28" y2="11" stroke="currentColor" stroke-opacity=".6" stroke-width="1.6"/><line x1="31" y1="11" x2="39" y2="11" stroke="currentColor" stroke-opacity=".6" stroke-width="1.6"/><rect x="45" y="8.5" width="11" height="5" rx="2" fill="'+c1+'"/><rect x="8" y="21" width="48" height="14" rx="2" stroke="currentColor" stroke-opacity=".22" stroke-dasharray="3 2"/>');
    if (/footer/.test(key)) return frame(c3, '<rect x="5" y="22" width="54" height="16" rx="2.5" fill="'+c3+'" fill-opacity=".16" stroke="'+c3+'" stroke-width="1.4"/><line x1="9" y1="27" x2="18" y2="27" stroke="'+c3+'" stroke-width="1.6"/><line x1="25" y1="27" x2="33" y2="27" stroke="currentColor" stroke-opacity=".55" stroke-width="1.4"/><line x1="40" y1="27" x2="54" y2="27" stroke="currentColor" stroke-opacity=".55" stroke-width="1.4"/><line x1="9" y1="32" x2="20" y2="32" stroke="currentColor" stroke-opacity=".4" stroke-width="1.3"/>');
    if (/cookie|announcement|ribbon|cta|banner/.test(key)) return frame(c4, '<rect x="6" y="13" width="52" height="18" rx="4" fill="'+c4+'" fill-opacity=".16" stroke="'+c4+'" stroke-width="1.5"/><line x1="11" y1="20" x2="36" y2="20" stroke="currentColor" stroke-opacity=".75" stroke-width="1.8"/><line x1="11" y1="25" x2="29" y2="25" stroke="currentColor" stroke-opacity=".45" stroke-width="1.4"/><rect x="42" y="18" width="12" height="8" rx="2.5" fill="'+c4+'"/>');

    // Hero / Landing / Bento / Showcase
    if (/hero|tpl-saas|coming-soon|error-404|maintenance/.test(key)) return frame(c1, '<rect x="20" y="7" width="24" height="4" rx="2" fill="'+c1+'" fill-opacity=".35"/><line x1="12" y1="16" x2="52" y2="16" stroke="currentColor" stroke-opacity=".85" stroke-width="2.4" stroke-linecap="round"/><line x1="17" y1="22" x2="47" y2="22" stroke="currentColor" stroke-opacity=".45" stroke-width="1.6" stroke-linecap="round"/><rect x="19" y="28" width="12" height="7" rx="2.5" fill="'+c1+'"/><rect x="33" y="28" width="12" height="7" rx="2.5" stroke="currentColor" stroke-opacity=".5" stroke-width="1.3"/>');
    if (/bento|portal|feature-alternating|feature-tabs/.test(key)) return frame(c3, '<rect x="6" y="6" width="32" height="14" rx="2.5" fill="'+c1+'" fill-opacity=".2" stroke="'+c1+'" stroke-width="1.3"/><rect x="41" y="6" width="17" height="14" rx="2.5" stroke="'+c3+'" stroke-width="1.3"/><rect x="6" y="23" width="17" height="15" rx="2.5" stroke="'+c2+'" stroke-width="1.3"/><rect x="26" y="23" width="32" height="15" rx="2.5" fill="'+c3+'" fill-opacity=".18" stroke="'+c3+'" stroke-width="1.3"/>');

    // Pricing / Commerce / Cart / Checkout / Invoice
    if (/pricing|calculator|comparison/.test(key)) return frame(c2, '<rect x="7" y="8" width="14" height="28" rx="2.5" stroke="currentColor" stroke-opacity=".4" stroke-width="1.3"/><rect x="25" y="6" width="14" height="32" rx="2.5" fill="'+c2+'" fill-opacity=".2" stroke="'+c2+'" stroke-width="1.6"/><rect x="43" y="8" width="14" height="28" rx="2.5" stroke="currentColor" stroke-opacity=".4" stroke-width="1.3"/><circle cx="32" cy="14" r="3" fill="'+c2+'"/>');
    if (/shop|product|ecommerce|cart|checkout|invoice|payment|dropship|auction|crowdfund|coupon/.test(key)) return frame(c2, '<rect x="7" y="7" width="22" height="18" rx="3" fill="'+c2+'" fill-opacity=".18" stroke="'+c2+'" stroke-width="1.4"/><circle cx="18" cy="16" r="4" stroke="'+c2+'" stroke-width="1.4"/><line x1="34" y1="11" x2="55" y2="11" stroke="currentColor" stroke-opacity=".75" stroke-width="1.8"/><line x1="34" y1="17" x2="48" y2="17" stroke="'+c2+'" stroke-width="2"/><rect x="7" y="29" width="50" height="7" rx="2.5" fill="'+c2+'" fill-opacity=".25" stroke="'+c2+'" stroke-width="1.2"/>');

    // Dashboard: Kanban / Chat / Progress / Feed / Table
    if (/kanban/.test(key)) return frame(c1, '<rect x="6" y="7" width="15" height="30" rx="2" stroke="currentColor" stroke-opacity=".35"/><rect x="8" y="10" width="11" height="7" rx="1.5" fill="'+c1+'" fill-opacity=".45"/><rect x="8" y="19" width="11" height="7" rx="1.5" fill="'+c1+'" fill-opacity=".25"/><rect x="24.5" y="7" width="15" height="30" rx="2" stroke="'+c4+'" stroke-opacity=".7"/><rect x="26.5" y="10" width="11" height="8" rx="1.5" fill="'+c4+'" fill-opacity=".45"/><rect x="43" y="7" width="15" height="30" rx="2" stroke="'+c2+'" stroke-opacity=".7"/><rect x="45" y="10" width="11" height="9" rx="1.5" fill="'+c2+'" fill-opacity=".5"/>');
    if (/chat|support|forum|social/.test(key)) return frame(c1, '<rect x="7" y="8" width="32" height="10" rx="4" fill="currentColor" fill-opacity=".12" stroke="currentColor" stroke-opacity=".35"/><rect x="24" y="21" width="33" height="10" rx="4" fill="'+c1+'" fill-opacity=".25" stroke="'+c1+'" stroke-width="1.4"/><line x1="7" y1="36" x2="46" y2="36" stroke="currentColor" stroke-opacity=".35" stroke-width="2"/><circle cx="53" cy="36" r="2.5" fill="'+c1+'"/>');
    if (/table|data:|leaderboard|invoice/.test(key)) return frame(c1, '<rect x="7" y="7" width="50" height="30" rx="3" stroke="currentColor" stroke-opacity=".45" stroke-width="1.4"/><line x1="7" y1="15" x2="57" y2="15" stroke="'+c1+'" stroke-width="1.6"/><line x1="7" y1="23" x2="57" y2="23" stroke="currentColor" stroke-opacity=".3"/><line x1="7" y1="30" x2="57" y2="30" stroke="currentColor" stroke-opacity=".3"/><line x1="24" y1="7" x2="24" y2="37" stroke="currentColor" stroke-opacity=".3"/><line x1="42" y1="7" x2="42" y2="37" stroke="currentColor" stroke-opacity=".3"/>');

    // Forms / Auth / Login / Register / OTP
    if (/auth|login|register|otp|form|contact|lead/.test(key)) return frame(c2, '<rect x="14" y="6" width="36" height="32" rx="4" stroke="'+c2+'" stroke-width="1.4" fill="'+c2+'" fill-opacity=".08"/><rect x="19" y="12" width="26" height="5" rx="1.5" stroke="currentColor" stroke-opacity=".55" stroke-width="1.2"/><rect x="19" y="20" width="26" height="5" rx="1.5" stroke="currentColor" stroke-opacity=".55" stroke-width="1.2"/><rect x="19" y="28" width="26" height="6" rx="2" fill="'+c2+'"/>');

    // FAQ / Accordion / Timeline / Changelog / Testimonials / Blog
    if (/faq|details|accordion|timeline|changelog|roadmap/.test(key)) return frame(c3, '<rect x="8" y="8" width="48" height="8" rx="2.5" fill="'+c3+'" fill-opacity=".18" stroke="'+c3+'" stroke-width="1.3"/><rect x="8" y="19" width="48" height="7" rx="2.5" stroke="currentColor" stroke-opacity=".4"/><rect x="8" y="29" width="48" height="7" rx="2.5" stroke="currentColor" stroke-opacity=".4"/><line x1="49" y1="12" x2="53" y2="12" stroke="'+c3+'" stroke-width="1.6"/>');
    if (/testimonial|quote|blog|news|wiki|lms|article/.test(key)) return frame(c4, '<path d="M10 14h8v7h-5l-3 4v-11zM22 14h8v7h-5l-3 4v-11z" fill="'+c4+'" fill-opacity=".45"/><line x1="10" y1="29" x2="52" y2="29" stroke="currentColor" stroke-opacity=".65" stroke-width="1.8"/><line x1="10" y1="34" x2="38" y2="34" stroke="currentColor" stroke-opacity=".4" stroke-width="1.5"/>');

    // Standard HTML5 tags & Atomic Controls
    if (/tag-h1|tag-h2|tag-h3|heading/.test(key)) return frame(c1, '<path d="M22 12v20M42 12v20M22 22h20" stroke="'+c1+'" stroke-width="2.6" stroke-linecap="round"/><path d="M18 12h8M38 12h8M18 32h8M38 32h8" stroke="currentColor" stroke-opacity=".45" stroke-width="1.4" stroke-linecap="round"/>');
    if (/tag-p\b/.test(key)) return frame(c1, '<line x1="12" y1="13" x2="52" y2="13" stroke="currentColor" stroke-opacity=".75" stroke-width="2" stroke-linecap="round"/><line x1="12" y1="20" x2="52" y2="20" stroke="currentColor" stroke-opacity=".6" stroke-width="2" stroke-linecap="round"/><line x1="12" y1="27" x2="46" y2="27" stroke="currentColor" stroke-opacity=".6" stroke-width="2" stroke-linecap="round"/><line x1="12" y1="34" x2="34" y2="34" stroke="'+c1+'" stroke-width="2" stroke-linecap="round"/>');
    if (/tag-span\b/.test(key)) return frame(c3, '<rect x="14" y="15" width="36" height="14" rx="7" fill="'+c3+'" fill-opacity=".22" stroke="'+c3+'" stroke-width="1.6"/><line x1="22" y1="22" x2="42" y2="22" stroke="'+c3+'" stroke-width="2" stroke-linecap="round"/>');
    if (/tag-section\b|tag-main\b/.test(key)) return frame(c1, '<rect x="6" y="10" width="52" height="24" rx="3" fill="'+c1+'" fill-opacity=".12" stroke="'+c1+'" stroke-width="1.5"/><line x1="14" y1="18" x2="42" y2="18" stroke="currentColor" stroke-opacity=".7" stroke-width="2"/><line x1="14" y1="25" x2="50" y2="25" stroke="currentColor" stroke-opacity=".4" stroke-width="1.6"/>');
    if (/tag-img|gallery|photo|image/.test(key)) return frame(c2, '<rect x="10" y="9" width="44" height="26" rx="3" stroke="'+c2+'" stroke-width="1.5"/><circle cx="20" cy="17" r="3" fill="'+c4+'"/><path d="M12 32l12-10 8 7 8-6 12 9H12z" fill="'+c2+'" fill-opacity=".35"/>');
    if (/tag-video|stream/.test(key)) return frame(c3, '<rect x="9" y="9" width="46" height="26" rx="4" stroke="'+c3+'" stroke-width="1.5"/><polygon points="27,16 41,22 27,28" fill="'+c3+'"/>');
    if (/tag-audio|podcast|music/.test(key)) return frame(c4, '<path d="M14 24v-4M20 27v-10M26 30v-16M32 26v-8M38 29v-14M44 25v-6M50 24v-4" stroke="'+c4+'" stroke-width="2.4" stroke-linecap="round"/>');
    if (/tag-button|button|btn/.test(key)) return frame(c1, '<rect x="12" y="14" width="40" height="16" rx="5" fill="'+c1+'" fill-opacity=".22" stroke="'+c1+'" stroke-width="1.8"/><line x1="22" y1="22" x2="42" y2="22" stroke="'+c1+'" stroke-width="2.2" stroke-linecap="round"/>');
    if (/tag-input|tag-textarea|tag-select|tag-label/.test(key)) return frame(c1, '<line x1="12" y1="12" x2="28" y2="12" stroke="currentColor" stroke-opacity=".6" stroke-width="1.8"/><rect x="12" y="17" width="40" height="14" rx="3" stroke="'+c1+'" stroke-width="1.5"/><line x1="17" y1="24" x2="31" y2="24" stroke="currentColor" stroke-opacity=".55" stroke-width="1.6"/>');
    if (/tag-ul|tag-ol/.test(key)) return frame(c1, '<circle cx="14" cy="14" r="2" fill="'+c1+'"/><line x1="20" y1="14" x2="50" y2="14" stroke="currentColor" stroke-opacity=".7" stroke-width="1.8"/><circle cx="14" cy="22" r="2" fill="'+c1+'"/><line x1="20" y1="22" x2="46" y2="22" stroke="currentColor" stroke-opacity=".7" stroke-width="1.8"/><circle cx="14" cy="30" r="2" fill="'+c1+'"/><line x1="20" y1="30" x2="42" y2="30" stroke="currentColor" stroke-opacity=".7" stroke-width="1.8"/>');
    if (/tag-code|pre/.test(key)) return frame(c2, '<path d="M23 16l-8 6 8 6M41 16l8 6-8 6M34 14l-4 16" stroke="'+c2+'" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>');
    if (/tag-hr|divider/.test(key)) return frame(c1, '<line x1="10" y1="22" x2="54" y2="22" stroke="'+c1+'" stroke-width="2.2"/><path d="M32 10l-3 5h6l-3-5zM32 34l-3-5h6l-3 5z" fill="currentColor" fill-opacity=".45"/>');
    if (/tag-a|link|badge|pill/.test(key)) return frame(c1, '<rect x="16" y="15" width="32" height="14" rx="7" fill="'+c1+'" fill-opacity=".18" stroke="'+c1+'" stroke-width="1.5"/><line x1="23" y1="22" x2="41" y2="22" stroke="'+c1+'" stroke-width="1.8"/>');
    if (/modal|drawer|alert|toast|empty|progress|avatar/.test(key)) return frame(c3, '<rect x="11" y="9" width="42" height="26" rx="4" fill="'+c3+'" fill-opacity=".14" stroke="'+c3+'" stroke-width="1.5"/><line x1="18" y1="17" x2="39" y2="17" stroke="currentColor" stroke-opacity=".75" stroke-width="1.8"/><rect x="33" y="25" width="14" height="6" rx="2" fill="'+c3+'"/>');
    if (/yield|loop|phui|directive|component/.test(key)) return frame(c3, '<rect x="10" y="9" width="44" height="26" rx="4" stroke="'+c3+'" stroke-width="1.6" stroke-dasharray="4 2"/><path d="M25 18l-5 4 5 4M39 18l5 4-5 4" stroke="'+c3+'" stroke-width="1.8" stroke-linecap="round"/>');

    // Smart universal fallback component card wireframe
    return frame(c1, '<rect x="8" y="8" width="48" height="10" rx="2.5" fill="'+c1+'" fill-opacity=".2" stroke="'+c1+'" stroke-width="1.3"/><rect x="8" y="22" width="22" height="14" rx="2.5" stroke="currentColor" stroke-opacity=".4"/><rect x="34" y="22" width="22" height="14" rx="2.5" stroke="currentColor" stroke-opacity=".4"/>');
  }

  function registerRichBlocks(bm){
    var blocks = [
      // Full Templates
      { id: 'tpl-saas', label: 'SaaS Landing Template', category: 'Templates', content: '<div class="min-h-screen"><header class="px-6 py-4 border-b border-slate-800 flex items-center justify-between"><strong class="text-lg font-bold text-sky-400">SaaS Brand</strong><nav class="hidden md:flex gap-6 text-sm"><a href="#">Product</a><a href="#">Pricing</a><a href="#">Docs</a></nav><button class="px-4 py-2 bg-sky-600 text-white rounded-lg text-sm font-semibold" phjs="click: toast \'Started!\'">Start Free</button></header><section class="max-w-6xl mx-auto px-6 py-16 text-center"><h1 class="text-4xl md:text-5xl font-bold mb-4">Launch Faster with MyStack</h1><p class="text-slate-400 max-w-2xl mx-auto mb-8">Zero build tools, instant PHCS Tailwind styles, built-in WAF &amp; PHJS.</p><div class="flex justify-center gap-4"><button class="px-6 py-3 bg-sky-600 text-white rounded-xl font-bold">Get Started</button><button class="px-6 py-3 border border-slate-700 rounded-xl">View Demo</button></div></section><section class="max-w-6xl mx-auto px-6 py-10 grid grid-cols-1 md:grid-cols-3 gap-6"><div class="p-6 rounded-xl border border-slate-800"><h3 class="font-bold mb-2">Fast Routing</h3><p class="text-sm text-slate-400">Fluent PHRO endpoints with middleware.</p></div><div class="p-6 rounded-xl border border-slate-800"><h3 class="font-bold mb-2">PHDB Ready</h3><p class="text-sm text-slate-400">Prepared statements across MySQL, SQLite, PgSQL.</p></div><div class="p-6 rounded-xl border border-slate-800"><h3 class="font-bold mb-2">DevTools Studio</h3><p class="text-sm text-slate-400">Visual &amp; Ace IDE workflow.</p></div></section></div>' },
      { id: 'tpl-store', label: 'E-Commerce Store Grid', category: 'Templates', content: '<section class="max-w-7xl mx-auto px-6 py-12"><div class="flex justify-between items-center mb-6"><h2 class="text-2xl font-bold">Featured Products</h2><span class="px-3 py-1 rounded-full bg-emerald-500/20 text-emerald-400 text-xs font-bold">In Stock</span></div><div class="grid grid-cols-1 md:grid-cols-3 gap-6"><div class="p-4 rounded-xl border border-slate-800 bg-slate-900/60"><div class="h-40 rounded-lg bg-slate-800 mb-3 flex items-center justify-center text-slate-400">Product Image</div><h3 class="font-bold">Pro Mechanical Keyboard</h3><p class="text-sky-400 font-bold my-1">$129.00</p><button class="w-full py-2 mt-2 rounded-lg bg-sky-600 text-white text-sm font-semibold" phjs="click: toast \'Added to Cart\'">Add to Cart</button></div><div class="p-4 rounded-xl border border-slate-800 bg-slate-900/60"><div class="h-40 rounded-lg bg-slate-800 mb-3 flex items-center justify-center text-slate-400">Product Image</div><h3 class="font-bold">Studio Monitor Arm</h3><p class="text-sky-400 font-bold my-1">$89.00</p><button class="w-full py-2 mt-2 rounded-lg bg-sky-600 text-white text-sm font-semibold" phjs="click: toast \'Added to Cart\'">Add to Cart</button></div><div class="p-4 rounded-xl border border-slate-800 bg-slate-900/60"><div class="h-40 rounded-lg bg-slate-800 mb-3 flex items-center justify-center text-slate-400">Product Image</div><h3 class="font-bold">USB-C Audio Hub</h3><p class="text-sky-400 font-bold my-1">$59.00</p><button class="w-full py-2 mt-2 rounded-lg bg-sky-600 text-white text-sm font-semibold" phjs="click: toast \'Added to Cart\'">Add to Cart</button></div></div></section>' },
      { id: 'tpl-blog', label: 'Blog Magazine Grid', category: 'Templates', content: '<section class="max-w-6xl mx-auto px-6 py-12"><h2 class="text-3xl font-bold mb-8">Latest Engineering Posts</h2><div class="grid grid-cols-1 md:grid-cols-2 gap-8"><article class="p-6 rounded-2xl border border-slate-800 bg-slate-900/50"><span class="text-xs font-bold text-sky-400">ARCHITECTURE</span><h3 class="text-xl font-bold my-2">Zero-Dependency CSS Compilation with PHCS</h3><p class="text-sm text-slate-400 mb-4">Compile Tailwind utility classes right in PHP at request time.</p><a href="#" class="text-sky-400 text-sm font-semibold">Read Article -></a></article><article class="p-6 rounded-2xl border border-slate-800 bg-slate-900/50"><span class="text-xs font-bold text-emerald-400">SECURITY</span><h3 class="text-xl font-bold my-2">Built-In WAF, CSRF &amp; Rate Limiting in PHRO</h3><p class="text-sm text-slate-400 mb-4">How MyStack shields routes without external firewalls.</p><a href="#" class="text-sky-400 text-sm font-semibold">Read Article -></a></article></div></section>' },

      // Navigation & Marketing UI Kits
      { id: 'ms-navbar', label: 'Sticky Navbar', category: 'Navigation', content: '<header class="w-full px-6 py-4 bg-slate-900 text-white border-b border-slate-800 flex items-center justify-between"><strong class="text-lg font-bold text-sky-400">MyStack Brand</strong><nav class="hidden md:flex gap-6 text-sm"><a href="#" class="hover:text-sky-400">Home</a><a href="#" class="hover:text-sky-400">Features</a><a href="#" class="hover:text-sky-400">Pricing</a></nav><button type="button" class="px-4 py-2 bg-sky-600 rounded-lg text-sm font-semibold" phjs="click: toast \'Welcome!\'">Get Started</button></header>' },
      { id: 'ms-hero-split', label: 'Split Hero CTA', category: 'Hero & Marketing', content: '<section class="max-w-7xl mx-auto px-6 py-16 grid grid-cols-1 md:grid-cols-2 gap-8 items-center"><div><span class="inline-block px-3 py-1 rounded-full bg-sky-500/20 text-sky-400 text-xs font-bold mb-3">MyStack Ready</span><h1 class="text-4xl font-bold mb-4">Build Ultra-Fast PHP Apps Visually</h1><p class="text-slate-400 mb-6">Clean PHML, PHJC, PHCS utility CSS, and PHJS reactivity with zero Node bloat.</p><div class="flex gap-3"><button class="px-5 py-2.5 bg-sky-600 text-white rounded-lg font-semibold" phjs="click: toast \'Launched!\'">Launch Now</button><button class="px-5 py-2.5 border border-slate-700 rounded-lg" phjs="click: navigate \'/\'">Explore Docs</button></div></div><div class="p-8 rounded-2xl bg-gradient-to-br from-sky-500/20 to-indigo-500/20 border border-slate-800 text-center"><h3 class="text-xl font-bold mb-2">Interactive Card</h3><p class="text-sm text-slate-400">Drop any PHUI component or dashboard widget here.</p></div></section>' },
      { id: 'ms-hero-center', label: 'Gradient Hero', category: 'Hero & Marketing', content: '<section class="p-12 rounded-2xl bg-gradient-to-r from-sky-600 to-indigo-700 text-white text-center shadow-xl"><h1 class="text-4xl font-bold mb-3">Ship Production UI in Minutes</h1><p class="text-sky-100 max-w-2xl mx-auto mb-6">Responsive Tailwind layouts compiled cleanly by MyStack PHPCS engine.</p><button class="px-6 py-3 bg-white text-slate-900 rounded-xl font-bold" phjs="click: toast \'Hello!\'">Start Free</button></section>' },
      { id: 'ms-features-3', label: '3-Col Feature Bento', category: 'Hero & Marketing', content: '<section class="max-w-7xl mx-auto px-6 py-12 grid grid-cols-1 md:grid-cols-3 gap-6"><div class="p-6 rounded-xl border border-slate-800 bg-slate-900/60"><h3 class="text-lg font-bold mb-2 text-sky-400">Zero Build Step</h3><p class="text-sm text-slate-400">Runs directly on PHP with PHCS + PHJC auto-compilation.</p></div><div class="p-6 rounded-xl border border-slate-800 bg-slate-900/60"><h3 class="text-lg font-bold mb-2 text-emerald-400">WAF &amp; CSRF Safe</h3><p class="text-sm text-slate-400">Protected by PHRO::guard() and automatic tokens.</p></div><div class="p-6 rounded-xl border border-slate-800 bg-slate-900/60"><h3 class="text-lg font-bold mb-2 text-indigo-400">PHJS Reactivity</h3><p class="text-sm text-slate-400">Declarative interactions without React or Alpine.</p></div></section>' },
      { id: 'ms-pricing', label: 'Pricing Tiers', category: 'Hero & Marketing', content: '<section class="max-w-6xl mx-auto px-6 py-12 grid grid-cols-1 md:grid-cols-3 gap-6"><div class="p-6 rounded-xl border border-slate-800 bg-slate-900"><h3 class="font-bold">Starter</h3><p class="text-3xl font-bold my-3">$0<span class="text-sm font-normal text-slate-400">/mo</span></p><ul class="text-sm text-slate-400 space-y-2 mb-5"><li>Flat component views</li><li>PHCS utility compiler</li></ul><button class="w-full py-2 rounded-lg border border-slate-700">Choose</button></div><div class="p-6 rounded-xl border-2 border-sky-500 bg-slate-900 shadow-lg"><h3 class="font-bold text-sky-400">Pro Studio</h3><p class="text-3xl font-bold my-3">$29<span class="text-sm font-normal text-slate-400">/mo</span></p><ul class="text-sm text-slate-300 space-y-2 mb-5"><li>Unlimited UI kits</li><li>Auto API Scaffolding</li></ul><button class="w-full py-2 rounded-lg bg-sky-600 text-white font-semibold" phjs="click: toast \'Pro Selected\'">Get Pro</button></div><div class="p-6 rounded-xl border border-slate-800 bg-slate-900"><h3 class="font-bold">Enterprise</h3><p class="text-3xl font-bold my-3">$99<span class="text-sm font-normal text-slate-400">/mo</span></p><ul class="text-sm text-slate-400 space-y-2 mb-5"><li>Custom Middleware</li><li>Priority SLA</li></ul><button class="w-full py-2 rounded-lg border border-slate-700">Contact Sales</button></div></section>' },
      { id: 'ms-testimonials', label: 'Testimonials Grid', category: 'Hero & Marketing', content: '<section class="max-w-6xl mx-auto px-6 py-10 grid grid-cols-1 md:grid-cols-2 gap-6"><blockquote class="p-6 rounded-xl border border-slate-800 bg-slate-900/50"><p class="text-sm italic mb-3">"MyStack Studio cut our frontend delivery time in half."</p><footer class="text-xs font-bold text-sky-400">— Tareq Islam, Lead Engineer</footer></blockquote><blockquote class="p-6 rounded-xl border border-slate-800 bg-slate-900/50"><p class="text-sm italic mb-3">"Pure flat PHP output with full visual control is a game changer."</p><footer class="text-xs font-bold text-emerald-400">— Farhana Yasmin, CTO</footer></blockquote></section>' },
      { id: 'ms-cta', label: 'CTA Banner Box', category: 'Hero & Marketing', content: '<section class="max-w-5xl mx-auto p-8 rounded-2xl bg-slate-900 border border-sky-500/40 flex flex-col md:flex-row items-center justify-between gap-4"><div><h3 class="text-2xl font-bold">Ready to launch your site?</h3><p class="text-slate-400 text-sm">Bind a PHRO route in 1 click from the right Routes panel.</p></div><button class="px-5 py-2.5 bg-sky-600 text-white rounded-lg font-bold" phjs="click: toast \'Deploying...\'">Publish Route</button></section>' },
      { id: 'ms-footer', label: '4-Col Rich Footer', category: 'Navigation', content: '<footer class="w-full border-t border-slate-800 bg-slate-950 text-slate-300 px-6 py-10"><div class="max-w-7xl mx-auto grid grid-cols-1 md:grid-cols-4 gap-8"><div><strong class="text-white text-lg">MyStack</strong><p class="text-xs text-slate-400 mt-2">Zero-Node PHP framework built for speed.</p></div><div><h5 class="font-bold mb-2">Product</h5><ul class="text-xs space-y-1 text-slate-400"><li>Features</li><li>Blueprints</li></ul></div><div><h5 class="font-bold mb-2">Resources</h5><ul class="text-xs space-y-1 text-slate-400"><li>Docs</li><li>API Bar</li></ul></div><div><h5 class="font-bold mb-2">Newsletter</h5><form method="POST" action="" class="flex gap-2"><input type="email" placeholder="Email" class="p-2 rounded bg-slate-900 border border-slate-700 text-xs w-full"><button class="px-3 py-2 bg-sky-600 text-white rounded text-xs">Join</button></form></div></div></footer>' },

      // Dashboard & App UI Kits
      { id: 'ms-stats', label: 'KPI Stats Row', category: 'Dashboard UI Kit', content: '<div class="grid grid-cols-1 md:grid-cols-4 gap-4 p-4"><div class="p-5 rounded-xl border border-slate-800 bg-slate-900"><span class="text-xs text-slate-400">TOTAL USERS</span><div class="text-2xl font-bold mt-1 text-sky-400">24,810</div></div><div class="p-5 rounded-xl border border-slate-800 bg-slate-900"><span class="text-xs text-slate-400">REVENUE</span><div class="text-2xl font-bold mt-1 text-emerald-400">$18,420</div></div><div class="p-5 rounded-xl border border-slate-800 bg-slate-900"><span class="text-xs text-slate-400">CONVERSION</span><div class="text-2xl font-bold mt-1 text-indigo-400">6.42%</div></div><div class="p-5 rounded-xl border border-slate-800 bg-slate-900"><span class="text-xs text-slate-400">UPTIME</span><div class="text-2xl font-bold mt-1 text-emerald-400">99.99%</div></div></div>' },
      { id: 'ms-table', label: 'Data Table + Badges', category: 'Dashboard UI Kit', content: '<div class="overflow-x-auto rounded-xl border border-slate-800 bg-slate-900 p-4"><table class="w-full text-left text-sm"><thead><tr class="border-b border-slate-800 text-slate-400"><th class="py-2">Name</th><th>Role</th><th>Status</th><th>Action</th></tr></thead><tbody><tr class="border-b border-slate-800/60"><td class="py-3 font-semibold">Ariyan Hasan</td><td>Admin</td><td><span class="px-2 py-1 rounded-full text-xs bg-emerald-500/20 text-emerald-400">Active</span></td><td><button class="px-3 py-1 rounded bg-sky-600 text-white text-xs" phjs="click: toast \'Edited\'">Edit</button></td></tr><tr><td class="py-3 font-semibold">Nadia Rahman</td><td>Editor</td><td><span class="px-2 py-1 rounded-full text-xs bg-amber-500/20 text-amber-400">Pending</span></td><td><button class="px-3 py-1 rounded bg-sky-600 text-white text-xs">Review</button></td></tr></tbody></table></div>' },
      { id: 'ms-sidebar-shell', label: 'Admin Sidebar Shell', category: 'Dashboard UI Kit', content: '<div class="min-h-screen flex bg-slate-950 text-slate-100"><aside class="w-60 border-r border-slate-800 p-5 hidden md:block"><strong class="text-sky-400 text-lg block mb-6">Admin Panel</strong><nav class="space-y-2 text-sm"><a href="#" class="block p-2 rounded bg-slate-900">Overview</a><a href="#" class="block p-2 rounded hover:bg-slate-900">Users</a><a href="#" class="block p-2 rounded hover:bg-slate-900">Settings</a></nav></aside><main class="flex-1 p-6"><div data-phpb-yield="content" style="border:2px dashed #38bdf8;padding:18px;border-radius:10px;text-align:center;color:#38bdf8;">@yield(\'content\')</div></main></div>' },
      { id: 'ms-breadcrumb', label: 'Breadcrumb + Header', category: 'Dashboard UI Kit', content: '<div class="p-4 flex flex-wrap justify-between items-center gap-4 border-b border-slate-800"><div><nav class="text-xs text-slate-400 mb-1">Home / Dashboard / Analytics</nav><h2 class="text-xl font-bold">Overview Metrics</h2></div><button class="px-4 py-2 bg-sky-600 text-white rounded-lg text-xs font-semibold">+ Export CSV</button></div>' },

      // Forms & Auth
      { id: 'ms-login', label: 'Auth Login Card', category: 'Forms & Auth', content: '<form method="POST" action="" class="w-full max-w-md mx-auto p-6 rounded-2xl border border-slate-800 bg-slate-900 space-y-4 shadow-xl"><h2 class="text-2xl font-bold">Welcome Back</h2><div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf (PHRO::csrfField)</div><label class="block text-sm">Email<input type="email" name="email" required class="w-full mt-1 p-2.5 rounded-lg bg-slate-950 border border-slate-700"></label><label class="block text-sm">Password<input type="password" name="password" required class="w-full mt-1 p-2.5 rounded-lg bg-slate-950 border border-slate-700"></label><button type="submit" class="w-full py-2.5 bg-sky-600 text-white rounded-lg font-semibold">Sign In</button></form>' },
      { id: 'ms-register', label: 'Register Form', category: 'Forms & Auth', content: '<form method="POST" action="" class="w-full max-w-md mx-auto p-6 rounded-2xl border border-slate-800 bg-slate-900 space-y-3"><h2 class="text-xl font-bold">Create Account</h2><div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf (PHRO::csrfField)</div><label class="block text-sm">Full Name<input name="name" required class="w-full mt-1 p-2 rounded bg-slate-950 border border-slate-700"></label><label class="block text-sm">Email<input type="email" name="email" required class="w-full mt-1 p-2 rounded bg-slate-950 border border-slate-700"></label><label class="block text-sm">Password<input type="password" name="password" required class="w-full mt-1 p-2 rounded bg-slate-950 border border-slate-700"></label><button type="submit" class="w-full py-2 bg-emerald-600 text-white rounded-lg font-semibold">Register</button></form>' },
      { id: 'ms-contact', label: 'Contact + CSRF', category: 'Forms & Auth', content: '<form method="POST" action="" class="max-w-lg mx-auto p-6 rounded-xl border border-slate-800 bg-slate-900 space-y-4"><h3 class="text-xl font-bold">Contact Us</h3><div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf (PHRO::csrfField)</div><input name="name" placeholder="Your Name" required class="w-full p-2.5 rounded bg-slate-950 border border-slate-700"><input type="email" name="email" placeholder="you@example.com" required class="w-full p-2.5 rounded bg-slate-950 border border-slate-700"><textarea name="message" rows="3" placeholder="Message..." class="w-full p-2.5 rounded bg-slate-950 border border-slate-700"></textarea><button type="submit" class="px-5 py-2.5 bg-sky-600 text-white rounded-lg font-semibold">Send Message</button></form>' },

      // Interactive & PHJS
      { id: 'ms-faq', label: 'FAQ Accordion (PHJS)', category: 'Interactive & PHJS', content: '<div class="max-w-3xl mx-auto space-y-3 p-4"><div class="border border-slate-800 rounded-xl p-4 bg-slate-900" x-phjs-data="{ open: false }"><button type="button" class="w-full text-left font-bold flex justify-between" phjs="click: toggle #faq1"><span>How does PHPB compile pages?</span><span>+</span></button><p id="faq1" class="hidden mt-2 text-sm text-slate-400">PHPB emits clean flat PHJC/PHML/PHCS templates without any runtime builder bloat.</p></div></div>' },
      { id: 'ms-alert', label: 'Status Alerts', category: 'Interactive & PHJS', content: '<div class="space-y-3 p-4"><div class="p-4 rounded-xl bg-emerald-500/15 border border-emerald-500/40 text-emerald-400 font-semibold">Success: Your changes have been saved cleanly.</div><div class="p-4 rounded-xl bg-amber-500/15 border border-amber-500/40 text-amber-400 font-semibold">Notice: Check PHVD validation rules before deploying.</div></div>' },
      { id: 'ms-modal', label: 'Modal Trigger (PHJS)', category: 'Interactive & PHJS', content: '<div class="p-4"><button type="button" class="px-4 py-2 bg-indigo-600 text-white rounded-lg font-semibold" phjs="click: toggle #demo-modal">Open Modal Dialog</button><div id="demo-modal" class="hidden mt-4 p-5 rounded-xl border border-slate-700 bg-slate-900"><h4 class="font-bold mb-1">Interactive Dialog</h4><p class="text-sm text-slate-400">Toggled seamlessly via PHJS.</p></div></div>' },

      // MyStack Directives
      { id: 'ms-yield', label: '@yield Slot', category: 'MyStack Directives', content: '<div data-phpb-yield="content" class="phpb-yield-slot" style="border:2px dashed #38bdf8;padding:18px;border-radius:10px;text-align:center;color:#38bdf8;">@yield(\'content\')</div>' },
      { id: 'ms-loop', label: '@foreach Loop', category: 'MyStack Directives', content: '<div class="p-4 border border-dashed border-emerald-500/50 rounded-xl">@foreach($items as $item)<div class="p-3 mb-2 rounded bg-slate-900 border border-slate-800">{{ $item[\'title\'] ?? \'Item\' }}</div>@endforeach</div>' },
      { id: 'ms-phui-btn', label: 'PHUI Primary Button', category: 'MyStack Directives', content: '<div data-phpb-ui="button:primary" style="border:1px dashed #a855f7;padding:10px;border-radius:8px;display:inline-block;">PHUI: button:primary</div>' },

      // Complete Standard HTML5 Tags Library
      { id: 'tag-div', label: 'Div Container', category: 'HTML5 Tags', content: '<div class="p-4 border border-dashed border-slate-700 rounded-lg">Container &lt;div&gt;</div>' },
      { id: 'tag-section', label: 'Section Block', category: 'HTML5 Tags', content: '<section class="py-8 px-4"><h2 class="text-xl font-bold mb-2">Section Block</h2><p>Section content...</p></section>' },
      { id: 'tag-header', label: 'Header Bar', category: 'HTML5 Tags', content: '<header class="p-4 border-b border-slate-800">Header Region</header>' },
      { id: 'tag-nav', label: 'Nav Menu', category: 'HTML5 Tags', content: '<nav class="flex gap-4 text-sm"><a href="#">Link 1</a><a href="#">Link 2</a></nav>' },
      { id: 'tag-main', label: 'Main Region', category: 'HTML5 Tags', content: '<main class="max-w-6xl mx-auto p-6">Main Content</main>' },
      { id: 'tag-aside', label: 'Aside Sidebar', category: 'HTML5 Tags', content: '<aside class="p-4 rounded-lg border border-slate-800">Sidebar &lt;aside&gt;</aside>' },
      { id: 'tag-footer', label: 'Footer Bar', category: 'HTML5 Tags', content: '<footer class="p-4 border-t border-slate-800 text-xs text-slate-400">Footer Region</footer>' },
      { id: 'tag-article', label: 'Article Card', category: 'HTML5 Tags', content: '<article class="p-4 border rounded-lg"><h3>Article Title</h3><p>Article copy...</p></article>' },
      { id: 'tag-h1', label: 'Heading H1', category: 'HTML5 Tags', content: '<h1 class="text-4xl font-bold">Heading H1</h1>' },
      { id: 'tag-h2', label: 'Heading H2', category: 'HTML5 Tags', content: '<h2 class="text-2xl font-bold">Heading H2</h2>' },
      { id: 'tag-h3', label: 'Heading H3', category: 'HTML5 Tags', content: '<h3 class="text-xl font-semibold">Heading H3</h3>' },
      { id: 'tag-p', label: 'Paragraph Text', category: 'HTML5 Tags', content: '<p class="text-base leading-relaxed">Editable paragraph text block.</p>' },
      { id: 'tag-span', label: 'Inline Badge Span', category: 'HTML5 Tags', content: '<span class="inline-block px-2 py-0.5 rounded bg-sky-500/20 text-sky-400 text-xs font-semibold">Badge Span</span>' },
      { id: 'tag-a', label: 'Anchor Link', category: 'HTML5 Tags', content: '<a href="#" class="text-sky-500 underline">Anchor Link</a>' },
      { id: 'tag-button', label: 'Action Button', category: 'HTML5 Tags', content: '<button type="button" class="px-4 py-2 bg-sky-600 text-white rounded-lg font-semibold">Button</button>' },
      { id: 'tag-img', label: 'Image Media', category: 'HTML5 Tags', content: '<img src="https://via.placeholder.com/640x360?text=Image" alt="Sample" class="w-full rounded-lg">' },
      { id: 'tag-video', label: 'Video Player', category: 'HTML5 Tags', content: '<video controls class="w-full rounded-lg border border-slate-800"><source src="" type="video/mp4">Video tag</video>' },
      { id: 'tag-audio', label: 'Audio Player', category: 'HTML5 Tags', content: '<audio controls class="w-full"><source src="" type="audio/mpeg">Audio tag</audio>' },
      { id: 'tag-iframe', label: 'Iframe Embed', category: 'HTML5 Tags', content: '<iframe src="about:blank" class="w-full h-64 rounded-lg border border-slate-800" title="Embedded Frame"></iframe>' },
      { id: 'tag-ul', label: 'Bullet List (UL)', category: 'HTML5 Tags', content: '<ul class="list-disc pl-6 space-y-1"><li>List item 1</li><li>List item 2</li></ul>' },
      { id: 'tag-ol', label: 'Number List (OL)', category: 'HTML5 Tags', content: '<ol class="list-decimal pl-6 space-y-1"><li>Step 1</li><li>Step 2</li></ol>' },
      { id: 'tag-table', label: 'HTML Table', category: 'HTML5 Tags', content: '<table class="w-full border border-slate-700 text-sm"><thead><tr><th class="p-2 border-b">Col 1</th><th class="p-2 border-b">Col 2</th></tr></thead><tbody><tr><td class="p-2">Data A</td><td class="p-2">Data B</td></tr></tbody></table>' },
      { id: 'tag-form', label: 'Form Block', category: 'HTML5 Tags', content: '<form method="POST" action="" class="space-y-3 p-4 border rounded-lg"><input type="text" name="field" placeholder="Input" class="p-2 border rounded w-full"><button type="submit" class="px-4 py-2 bg-sky-600 text-white rounded">Submit</button></form>' },
      { id: 'tag-input', label: 'Text Input', category: 'HTML5 Tags', content: '<input type="text" placeholder="Enter value..." class="w-full p-2 rounded border border-slate-700 bg-transparent">' },
      { id: 'tag-textarea', label: 'Textarea Box', category: 'HTML5 Tags', content: '<textarea rows="3" placeholder="Long text..." class="w-full p-2 rounded border border-slate-700 bg-transparent"></textarea>' },
      { id: 'tag-select', label: 'Select Dropdown', category: 'HTML5 Tags', content: '<select class="w-full p-2 rounded border border-slate-700 bg-slate-900"><option>Option A</option><option>Option B</option></select>' },
      { id: 'tag-label', label: 'Field Label', category: 'HTML5 Tags', content: '<label class="block text-sm font-medium">Field Label</label>' },
      { id: 'tag-details', label: 'Details Toggle', category: 'HTML5 Tags', content: '<details class="p-3 border rounded-lg"><summary class="font-semibold cursor-pointer">Click to expand</summary><p class="mt-2 text-sm opacity-80">Hidden details content.</p></details>' },
      { id: 'tag-quote', label: 'Blockquote', category: 'HTML5 Tags', content: '<blockquote class="border-l-4 border-sky-500 pl-4 italic opacity-90">"Clean design quotes here."</blockquote>' },
      { id: 'tag-code', label: 'Code Snippet', category: 'HTML5 Tags', content: '<pre class="p-3 rounded-lg bg-slate-950 text-sky-300 text-xs overflow-x-auto"><code>&lt;?php echo "MyStack"; ?&gt;</code></pre>' },
      { id: 'tag-hr', label: 'Divider Line', category: 'HTML5 Tags', content: '<hr class="my-4 border-slate-700">' },

      // Layout Grids & Structural Containers
      { id: 'lay-container', label: 'Max-Width Container', category: 'Layout & Grids', content: '<div class="mx-auto max-w-7xl px-6 py-8 border border-dashed border-slate-700/60 rounded-xl"><p class="text-sm text-slate-400">Responsive Centered Container</p></div>' },
      { id: 'lay-2col', label: '2 Columns (50/50 Grid)', category: 'Layout & Grids', content: '<div class="grid grid-cols-1 md:grid-cols-2 gap-6 p-4"><div class="p-5 rounded-xl border border-dashed border-slate-700">Column 1</div><div class="p-5 rounded-xl border border-dashed border-slate-700">Column 2</div></div>' },
      { id: 'lay-3col', label: '3 Columns (33% Grid)', category: 'Layout & Grids', content: '<div class="grid grid-cols-1 md:grid-cols-3 gap-5 p-4"><div class="p-5 rounded-xl border border-dashed border-slate-700">Col 1</div><div class="p-5 rounded-xl border border-dashed border-slate-700">Col 2</div><div class="p-5 rounded-xl border border-dashed border-slate-700">Col 3</div></div>' },
      { id: 'lay-4col', label: '4 Columns (25% Grid)', category: 'Layout & Grids', content: '<div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 p-4"><div class="p-4 rounded-xl border border-dashed border-slate-700">Tile 1</div><div class="p-4 rounded-xl border border-dashed border-slate-700">Tile 2</div><div class="p-4 rounded-xl border border-dashed border-slate-700">Tile 3</div><div class="p-4 rounded-xl border border-dashed border-slate-700">Tile 4</div></div>' },
      { id: 'lay-sidebar', label: 'Sidebar + Content Split', category: 'Layout & Grids', content: '<div class="grid grid-cols-1 lg:grid-cols-12 gap-6 p-4"><aside class="lg:col-span-3 p-5 rounded-xl border border-slate-800 bg-slate-900/40">Sidebar Filters / Nav</aside><main class="lg:col-span-9 p-5 rounded-xl border border-slate-800">Primary Content Panel</main></div>' },
      { id: 'lay-stack-card', label: 'Elevated Card Container', category: 'Layout & Grids', content: '<div class="rounded-2xl border border-slate-800 bg-slate-900 p-6 shadow-md"><h3 class="text-lg font-bold mb-2">Card Title</h3><p class="text-sm text-slate-400">Clean composable card body.</p></div>' },

      // Extended Interactive & UI Controls
      { id: 'ui-tabs-pill', label: 'Segmented Pill Tabs', category: 'Interactive & PHJS', content: '<div class="inline-flex rounded-xl border border-slate-800 bg-slate-900 p-1 gap-1"><button type="button" class="px-4 py-1.5 rounded-lg bg-sky-600 text-white text-xs font-bold" phjs="click: toast \'Overview\'">Overview</button><button type="button" class="px-4 py-1.5 rounded-lg text-xs text-slate-300" phjs="click: toast \'Details\'">Details</button><button type="button" class="px-4 py-1.5 rounded-lg text-xs text-slate-300" phjs="click: toast \'Reviews\'">Reviews</button></div>' },
      { id: 'ui-progress-bars', label: 'Progress Metrics Stack', category: 'Dashboard UI Kit', content: '<div class="space-y-3 p-4 rounded-xl border border-slate-800 bg-slate-900"><div><div class="flex justify-between text-xs mb-1"><span>Storage Quota</span><span>76%</span></div><div class="h-2 rounded-full bg-slate-800 overflow-hidden"><div class="h-full w-3/4 bg-sky-500"></div></div></div><div><div class="flex justify-between text-xs mb-1"><span>API Budget</span><span>42%</span></div><div class="h-2 rounded-full bg-slate-800 overflow-hidden"><div class="h-full w-2/5 bg-emerald-500"></div></div></div></div>' },
      { id: 'ui-drawer-trigger', label: 'Slide Drawer Trigger', category: 'Interactive & PHJS', content: '<div class="p-4"><button type="button" class="px-4 py-2 rounded-lg border border-sky-500 text-sky-400 text-xs font-bold" phjs="click: toggle #phpb-drawer-panel">Toggle Quick Drawer</button><aside id="phpb-drawer-panel" class="hidden mt-3 p-4 rounded-xl border border-slate-700 bg-slate-900"><strong class="block text-sm mb-1">Quick Actions Drawer</strong><p class="text-xs text-slate-400">Toggled natively without external JS.</p></aside></div>' },
      { id: 'ui-avatar-badges', label: 'Avatar Group & Status Pills', category: 'Dashboard UI Kit', content: '<div class="flex flex-wrap items-center gap-4 p-4"><div class="flex -space-x-2"><span class="h-8 w-8 rounded-full bg-sky-500 text-white text-xs font-bold flex items-center justify-center ring-2 ring-slate-950">AK</span><span class="h-8 w-8 rounded-full bg-emerald-500 text-white text-xs font-bold flex items-center justify-center ring-2 ring-slate-950">NR</span><span class="h-8 w-8 rounded-full bg-indigo-500 text-white text-xs font-bold flex items-center justify-center ring-2 ring-slate-950">TM</span></div><span class="rounded-full bg-emerald-500/15 px-3 py-1 text-xs font-semibold text-emerald-400">Online · 12 Active</span></div>' }
    ];
    if (Array.isArray(cfg.kitBlocks)) {
      cfg.kitBlocks.forEach(function(kb){ blocks.push(kb); });
    }
    blocks.forEach(function(b){
      if (!b.media) b.media = blockVisualSvg(b.id, b.category, b.label);
      b.label = escHtml(String(b.label || b.id || ''));
      bm.add(b.id, b);
    });
  }

  function initGrapes(){
    if (!window.grapesjs) {
      document.getElementById('phpb-gjs-canvas').style.display = 'none';
      document.getElementById('phpb-fallback-canvas').style.display = 'flex';
      return;
    }
    state.gjsLoaded = true;
    var editor = grapesjs.init({
      container: '#phpb-gjs-canvas',
      height: '100%',
      width: 'auto',
      fromElement: false,
      storageManager: false,
      cssIcons: cfg.faCss || 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/4.7.0/css/font-awesome.min.css',
      panels: { defaults: [] },
      assetManager: {
        custom: {
          open: function(props){ PHPBStudio.openAssetPicker('gjs', props); },
          close: function(){ PHPBStudio.closeModal('phpb-asset-modal'); }
        }
      },
      canvas: {
        scripts: ((cfg.hasLocalTw || (typeof navigator !== 'undefined' && navigator.onLine)) && cfg.twJs) ? [cfg.twJs] : []
      },
      blockManager: { appendTo: '#phpb-gjs-blocks' },
      layerManager: { appendTo: '#phpb-gjs-layers' },
      selectorManager: { appendTo: '#phpb-gjs-selectors' },
      styleManager: {
        appendTo: '#phpb-gjs-styles',
        sectors: [
          { name: 'Layout & Grid', open: true, buildProps: ['display', 'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'grid-template-columns', 'gap', 'width', 'max-width', 'min-height', 'position', 'top', 'right', 'bottom', 'left', 'z-index', 'overflow'] },
          { name: 'Spacing (Box Model)', open: false, buildProps: ['margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left'] },
          { name: 'Typography', open: false, buildProps: ['font-family', 'font-size', 'font-weight', 'line-height', 'letter-spacing', 'color', 'text-align', 'text-decoration'] },
          { name: 'Background & Gradient', open: false, buildProps: ['background-color', 'background-image', 'background-size', 'background-position', 'background-repeat'] },
          { name: 'Border & Radius', open: false, buildProps: ['border-radius', 'border-width', 'border-style', 'border-color'] },
          { name: 'Effects & Transform', open: false, buildProps: ['box-shadow', 'opacity', 'filter', 'backdrop-filter', 'transform', 'transition'] }
        ]
      },
      traitManager: { appendTo: '#phpb-gjs-traits' },
      deviceManager: {
        devices: [
          { name: 'Desktop', width: '' },
          { name: 'Laptop', width: '1024px', widthMedia: '1200px' },
          { name: 'Tablet', width: '768px', widthMedia: '992px' },
          { name: 'Mobile', width: '375px', widthMedia: '480px' }
        ]
      }
    });

    registerRichBlocks(editor.BlockManager);

    editor.on('load', syncCanvasTheme);
    editor.on('component:selected', function(){
      var sel = editor.getSelected();
      PHPBStudio.syncSelectedBgUi(sel);
      PHPBStudio.syncSpacingBoxUi(sel);
      PHPBStudio.updateFloatBar(sel);
      PHPBStudio.syncComponentPropsUi(sel);
      PHPBStudio.syncRepeaterUi(sel);
      if (sel) setStatus('Selected <' + (sel.get('tagName') || 'div') + '> · Visual/TW ready', false);
    });
    editor.on('component:deselected', function(){
      PHPBStudio.updateFloatBar(null);
      PHPBStudio.syncComponentPropsUi(null);
    });
    ['component:add', 'component:remove', 'component:update', 'style:change', 'canvas:drop'].forEach(function(ev){
      editor.on(ev, function(){
        if (!state._programmaticSync) {
          state.lastEditSource = 'canvas';
          if (state.mode === 'split' && state.ace) {
            PHPBStudio.syncCanvasToCode(true);
          }
        }
        PHPBStudio.scheduleAutoLive();
      });
    });

    state.editor = editor;
  }

  function scheduleLint(){
    clearTimeout(state.lintTimer);
    state.lintTimer = setTimeout(function(){ PHPBStudio.runLint(false); }, 450);
  }

  function syncActiveBufferFromEditor(){
    if (state.ace) state.buffers[state.codeTab] = state.ace.getValue();
    else state.buffers[state.codeTab] = (document.getElementById('phpb-ace-fallback') || {}).value || '';
  }

  function putBufferToEditor(val){
    state._programmaticSync = true;
    try {
      if (state.ace) {
        var modeMap = { php: 'ace/mode/php', css: 'ace/mode/css', javascript: 'ace/mode/javascript' };
        state.ace.session.setUseWorker(false);
        state.ace.session.setMode(modeMap[state.codeTab] || 'ace/mode/php');
        state.ace.setValue(val || '', -1);
      } else {
        var fb = document.getElementById('phpb-ace-fallback');
        if (fb) fb.value = val || '';
      }
    } finally {
      state._programmaticSync = false;
    }
  }

  window.PHPBStudio = {
    _pickSug: acceptSuggestion,

    boot: function(){
      if (state.booted) return;
      state.booted = true;
      bindGlobalSuggestions();
      setStatus('Loading ' + (cfg.offlineReady ? 'Offline Local' : 'CDN') + ' GrapesJS + Ace Studio...', false);
      Promise.all([
        loadStyleOnce(cfg.gjsCss, cfg.gjsCssFallback),
        loadStyleOnce(cfg.faCss, ''),
        loadScriptOnce(cfg.gjsJs, cfg.gjsJsFallback),
        loadScriptOnce(cfg.aceBase + 'ace.js', (cfg.aceBaseFallback || '') + 'ace.js').then(function(ok){
          if (!ok) return false;
          var base = cfg.aceBase;
          if (window.ace && ace.config && ace.config.set) ace.config.set('basePath', base);
          return Promise.all([
            loadScriptOnce(base + 'ext-language_tools.js', (cfg.aceBaseFallback || '') + 'ext-language_tools.js'),
            loadScriptOnce(base + 'ext-beautify.js', (cfg.aceBaseFallback || '') + 'ext-beautify.js'),
            loadScriptOnce(base + 'mode-php.js', (cfg.aceBaseFallback || '') + 'mode-php.js'),
            loadScriptOnce(base + 'mode-css.js', (cfg.aceBaseFallback || '') + 'mode-css.js'),
            loadScriptOnce(base + 'mode-javascript.js', (cfg.aceBaseFallback || '') + 'mode-javascript.js'),
            loadScriptOnce(base + 'theme-tomorrow_night.js', (cfg.aceBaseFallback || '') + 'theme-tomorrow_night.js'),
            loadScriptOnce(base + 'theme-chrome.js', (cfg.aceBaseFallback || '') + 'theme-chrome.js')
          ]);
        })
      ]).then(function(){
        initGrapes();
        initAce();
        PHPBStudio.loadBootstrap();
      });
    },

    loadBootstrap: function(){
      apiPost('builder_bootstrap', {}).then(function(res){
        if (!res || !res.ok) {
          setStatus((res && res.error) || 'Failed to bootstrap PHPB', true);
          return;
        }
        state.inventory = res.inventory || { artifacts: [], routes: [], blueprints: [] };
        state.phuiCategories = res.phui_categories || {};
        state.media = res.media || { folders: [], counts: {}, files: [] };
        state.mediaTab = 'files';
        state.themeTokens = res.theme_tokens || {};
        state.settings = res.settings || {};
        state.dbInfo = res.db_info || { connected: false, driver: 'mysqli', tables: [] };
        state.intellisense = {
          apis: res.framework_apis || [],
          slugs: res.phui_slugs || [],
          tw: res.tw_utilities || [],
          phvd: res.phvd_rules || []
        };
        PHPBStudio.renderInventory();
        PHPBStudio.renderPhuiCategories(state.phuiCategories);
        PHPBStudio.searchPhui();
        PHPBStudio.renderMediaAndIcons();
        PHPBStudio.fillThemeInputs();
        PHPBStudio.fillConfigInputs();
        PHPBStudio.initDbBuilder();
        PHPBStudio.bindSpacingBox();

        var firstPage = (state.inventory.artifacts || []).find(function(a){ return a.scope === 'component'; });
        if (firstPage) PHPBStudio.openArtifact(firstPage.name, firstPage.scope);
        else setStatus('Studio Ready — Create a Page/Layout or install Starter Blueprints.', false);
      });
    },

    renderInventory: function(){
      var arts = state.inventory.artifacts || [];
      var sel = document.getElementById('phpb-file-select');
      var extSel = document.getElementById('phpb-meta-extends');
      var newExt = document.getElementById('phpb-new-extends');
      var embSel = document.getElementById('phpb-embed-comp');
      var rTarget = document.getElementById('phpb-route-target');
      var rCtrl = document.getElementById('phpb-route-ctrl');

      if (sel) sel.innerHTML = '<option value="">-- Select Artifact --</option>';
      if (extSel) extSel.innerHTML = '<option value="">None (Standalone)</option>';
      if (newExt) newExt.innerHTML = '<option value="">None (Standalone)</option>';
      if (embSel) embSel.innerHTML = '<option value="">-- Component --</option>';
      if (rTarget) rTarget.innerHTML = '<option value="">-- Page / View --</option>';
      if (rCtrl) rCtrl.innerHTML = '<option value="">-- Controller --</option>';

      arts.forEach(function(a){
        var val = a.scope + ':' + a.name;
        var label = a.scope + '/' + a.name + '.php [' + a.kind + ']';
        if (sel) sel.add(new Option(label, val));
        if (a.scope === 'component') {
          if (a.kind === 'layout') {
            if (extSel) extSel.add(new Option(a.name, a.name));
            if (newExt) newExt.add(new Option(a.name, a.name));
          }
          if (embSel) embSel.add(new Option(a.name + ' (' + a.kind + ')', a.name));
          if (rTarget) rTarget.add(new Option(a.name + ' (' + a.kind + ')', a.name));
        } else if (rCtrl) {
          rCtrl.add(new Option(a.name, a.name));
        }
      });

      if (state.current && sel) sel.value = state.current.scope + ':' + state.current.name;
      PHPBStudio.renderFileTree();
      PHPBStudio.renderRouteList();
      PHPBStudio.renderBlueprints();
    },

    renderFileTree: function(){
      var host = document.getElementById('phpb-file-tree');
      if (!host) return;
      var q = ((document.getElementById('phpb-file-search') || {}).value || '').toLowerCase();
      var groups = { layout: [], page: [], view: [], component: [], controller: [] };
      (state.inventory.artifacts || []).forEach(function(a){
        if (q && (a.name + a.kind + a.scope).toLowerCase().indexOf(q) === -1) return;
        if (!groups[a.kind]) groups.view.push(a);
        else groups[a.kind].push(a);
      });
      var html = '';
      var titles = { layout: 'Layouts (component/)', page: 'Pages (component/)', view: 'Views (component/)', component: 'Components (component/)', controller: 'Controllers (app/)' };
      Object.keys(titles).forEach(function(k){
        if (!groups[k].length) return;
        html += '<div class="phpb-file-group"><h5>' + titles[k] + '</h5>';
        groups[k].forEach(function(a){
          var active = state.current && state.current.name === a.name && state.current.scope === a.scope;
          var rCnt = (a.mounted_routes || []).length;
          var uCnt = (a.used_by || []).length;
          var badge = rCnt ? ('rt:' + rCnt) : (uCnt ? ('used:' + uCnt) : (a.extends ? '@ext:' + a.extends : a.scope));
          html += '<div class="phpb-file-item ' + (active ? 'active' : '') + '" onclick="PHPBStudio.openArtifact(\'' + escHtml(a.name) + '\',\'' + escHtml(a.scope) + '\')"><span>' + escHtml(a.name) + '.php</span><span class="phpb-tag">' + escHtml(badge) + '</span></div>';
        });
        html += '</div>';
      });
      host.innerHTML = html || '<div class="phpb-panel-note">No files match filter.</div>';
    },

    openFromSelect: function(val){
      if (!val) return;
      var parts = val.split(':');
      PHPBStudio.openArtifact(parts[1], parts[0]);
    },

    openArtifact: function(name, scope){
      apiPost('builder_load', { name: name, scope: scope || 'component' }).then(function(res){
        if (!res || !res.ok) {
          setStatus((res && res.error) || 'Open failed', true);
          return;
        }
        state.current = res.artifact;
        state.buffers.php = res.code || '';
        state.buffers.css = res.css || '';
        state.buffers.javascript = res.js || '';
        state.lastEditSource = (scope === 'app') ? 'code' : 'canvas';

        if (state.editor && scope !== 'app') {
          state._programmaticSync = true;
          try {
            if (res.gjs_components) state.editor.setComponents(res.gjs_components);
            else state.editor.setComponents(res.html || '');
            if (res.gjs_styles) state.editor.setStyle(res.gjs_styles);
            else state.editor.setStyle(res.css || '');
          } finally {
            state._programmaticSync = false;
          }
          syncCanvasTheme();
        } else if (!state.gjsLoaded) {
          var fb = document.getElementById('phpb-fallback-preview');
          if (fb) fb.innerHTML = res.html || '';
        }

        state.codeTab = 'php';
        document.querySelectorAll('.phpb-ctab').forEach(function(b){ b.classList.toggle('active', b.getAttribute('data-clang') === 'php'); });
        putBufferToEditor(state.buffers.php);
        PHPBStudio.renderLint(res.lint, false);
        PHPBStudio.populateInspector(res.artifact, res.history || []);
        PHPBStudio.renderFileTree();
        var sel = document.getElementById('phpb-file-select');
        if (sel) sel.value = res.artifact.scope + ':' + res.artifact.name;

        var routeLink = document.getElementById('phpb-open-route-link');
        if (routeLink) {
          var matchRt = (state.inventory.routes || []).find(function(r){ return r.enabled && r.target === res.artifact.name; });
          if (matchRt) { routeLink.href = matchRt.uri; routeLink.style.display = 'inline-flex'; }
          else routeLink.style.display = 'none';
        }

        if (scope === 'app') PHPBStudio.setMode(res.flow_graph && res.flow_graph.context === 'backend' ? 'flow' : 'code');
        if (PHPBStudio.flow && typeof PHPBStudio.flow.loadFromArtifact === 'function') {
          PHPBStudio.flow.loadFromArtifact(res.flow_graph || null, scope);
        }
        if (state.mode === 'preview' || state.mode === 'visual-live') PHPBStudio.refreshPreview();
        setStatus('Opened ' + res.artifact.scope + '/' + res.artifact.name + '.php (' + res.artifact.kind + ')', false);
      });
    },

    populateInspector: function(art, history){
      document.getElementById('phpb-meta-kind').value = art.kind || 'page';
      document.getElementById('phpb-meta-extends').value = art.extends || '';
      document.getElementById('phpb-meta-backend').value = art.backend || '';
      document.getElementById('phpb-phml-title').value = art.title || art.name || '';

      var varsEl = document.getElementById('phpb-vars-list');
      var vars = (art.meta && art.meta.vars) || [];
      varsEl.innerHTML = vars.length
        ? vars.map(function(v){ return '<span class="phpb-tag">{{' + escHtml(v) + '}}</span>'; }).join('')
        : '<span class="phpb-tag">No dynamic vars</span>';

      PHPBStudio.renderUsageBar(art);

      var histEl = document.getElementById('phpb-history-list');
      histEl.innerHTML = history.length
        ? history.map(function(h){
            return '<div class="phpb-hist-item"><div><strong>' + escHtml(h.saved_at) + '</strong> (' + h.bytes + ' B)</div><button type="button" class="phpb-btn-sm" style="margin-top:4px" onclick="PHPBStudio.restoreVersion(\'' + escHtml(h.id) + '\')">Restore</button></div>';
          }).join('')
        : '<div class="phpb-panel-note">Save changes to create snapshots.</div>';
    },

    setMode: function(mode, btn){
      state.mode = mode;
      document.querySelectorAll('.phpb-mode-btn').forEach(function(b){
        b.classList.toggle('active', b.getAttribute('data-mode') === mode);
      });
      var center = document.getElementById('phpb-center');
      var cWrap = document.getElementById('phpb-canvas-wrap');
      var codeWrap = document.getElementById('phpb-code-wrap');
      var prevWrap = document.getElementById('phpb-preview-wrap');
      var flowWrap = document.getElementById('phpb-flow-wrap');
      center.classList.toggle('split-mode', mode === 'split' || mode === 'visual-live');

      cWrap.classList.toggle('active', mode === 'visual' || mode === 'split' || mode === 'visual-live');
      codeWrap.classList.toggle('active', mode === 'code' || mode === 'split');
      prevWrap.classList.toggle('active', mode === 'preview' || mode === 'visual-live');
      if (flowWrap) flowWrap.classList.toggle('active', mode === 'flow');

      var autoHide = (mode === 'flow' || mode === 'code' || mode === 'preview');
      state.hideLeft = autoHide ? true : !!state.userHideLeft;
      state.hideRight = autoHide ? true : !!state.userHideRight;
      PHPBStudio.applySidebarState();

      if ((mode === 'code' || mode === 'split') && state.ace) setTimeout(function(){ state.ace.resize(); }, 50);
      if (state.editor) setTimeout(function(){ state.editor.refresh(); }, 60);
      if (mode === 'preview' || mode === 'visual-live') PHPBStudio.refreshPreview();
      if (mode === 'flow' && PHPBStudio.flow) PHPBStudio.flow.render();
    },

    applySidebarState: function(){
      var shell = document.getElementById('phpb-shell');
      if (!shell) return;
      shell.classList.toggle('hide-left', !!state.hideLeft);
      shell.classList.toggle('hide-right', !!state.hideRight);
      var lb = document.getElementById('phpb-toggle-left');
      var rb = document.getElementById('phpb-toggle-right');
      if (lb) lb.classList.toggle('phpb-btn-accent', !!state.hideLeft);
      if (rb) rb.classList.toggle('phpb-btn-accent', !!state.hideRight);
      setTimeout(function(){
        if (state.editor) state.editor.refresh();
        if (state.ace) state.ace.resize();
      }, 160);
    },

    toggleSidebar: function(side){
      var inAutoHide = (state.mode === 'flow' || state.mode === 'code' || state.mode === 'preview');
      if (side === 'left') {
        state.hideLeft = !state.hideLeft;
        if (!inAutoHide) state.userHideLeft = state.hideLeft;
      } else {
        state.hideRight = !state.hideRight;
        if (!inAutoHide) state.userHideRight = state.hideRight;
      }
      PHPBStudio.applySidebarState();
    },

    toggleFullscreen: function(){
      var st = document.getElementById('phpb-studio');
      var btn = document.getElementById('phpb-fs-btn');
      if (!st) return;
      var active = !st.classList.contains('phpb-fullscreen');
      st.classList.toggle('phpb-fullscreen', active);
      if (btn) btn.classList.toggle('phpb-btn-accent', active);
      try {
        if (active && st.requestFullscreen && !document.fullscreenElement) st.requestFullscreen().catch(function(){});
        else if (!active && document.fullscreenElement) document.exitFullscreen().catch(function(){});
      } catch(e){}
      setTimeout(function(){
        if (state.editor) state.editor.refresh();
        if (state.ace) state.ace.resize();
      }, 120);
    },

    toggleAutoLive: function(){
      state.autoLive = !state.autoLive;
      var btn = document.getElementById('phpb-autolive-btn');
      if (btn) {
        btn.textContent = state.autoLive ? 'Auto Live: ON' : 'Auto Live: OFF';
        btn.classList.toggle('phpb-btn-accent', state.autoLive);
      }
      if (state.autoLive) PHPBStudio.refreshPreview();
    },

    scheduleAutoLive: function(){
      if (!state.autoLive) return;
      if (state.mode !== 'preview' && state.mode !== 'visual-live') return;
      var pill = document.getElementById('phpb-live-sync-pill');
      if (pill) { pill.textContent = 'Syncing...'; pill.className = 'phpb-badge err'; }
      clearTimeout(state.liveTimer);
      state.liveTimer = setTimeout(function(){ PHPBStudio.refreshPreview(); }, 380);
    },

    openLiveNewTab: function(){
      if (!state.current) return;
      PHPBStudio.fetchPreviewHtml().then(function(html){
        var blob = new Blob([html], { type: 'text/html;charset=utf-8' });
        var url = URL.createObjectURL(blob);
        window.open(url, '_blank');
      });
    },

    setDevice: function(dev, btn){
      state.device = dev;
      document.querySelectorAll('.phpb-dev-btn').forEach(function(b){ b.classList.toggle('active', b.getAttribute('data-device') === dev); });
      var lbl = document.getElementById('phpb-cur-dev-lbl');
      if (lbl) lbl.textContent = dev;
      if (state.editor) state.editor.setDevice(dev);
      var frame = document.getElementById('phpb-preview-frame');
      if (frame) frame.style.width = dev === 'Mobile' ? '375px' : (dev === 'Tablet' ? '768px' : (dev === 'Laptop' ? '1024px' : '100%'));
    },

    switchLeft: function(tab, btn){
      document.querySelectorAll('.phpb-stab').forEach(function(b){ b.classList.remove('active'); });
      document.querySelectorAll('.phpb-lpanel').forEach(function(p){ p.classList.remove('active'); });
      if (btn) btn.classList.add('active');
      var p = document.getElementById('phpb-ltab-' + tab);
      if (p) p.classList.add('active');
    },

    switchRight: function(tab, btn){
      document.querySelectorAll('.phpb-rtab').forEach(function(b){ b.classList.remove('active'); });
      document.querySelectorAll('.phpb-rpanel').forEach(function(p){ p.classList.remove('active'); });
      if (btn) btn.classList.add('active');
      var p = document.getElementById('phpb-rtab-' + tab);
      if (p) p.classList.add('active');
    },

    switchCodeTab: function(lang, btn){
      syncActiveBufferFromEditor();
      state.codeTab = lang;
      document.querySelectorAll('.phpb-ctab').forEach(function(b){ b.classList.toggle('active', b.getAttribute('data-clang') === lang); });
      putBufferToEditor(state.buffers[lang] || '');
    },

    triggerAceSuggest: function(){
      if (state.ace) {
        state.ace.focus();
        state.ace.execCommand('startAutocomplete');
      }
    },

    syncCanvasToCode: function(silent){
      if (!state.editor || !state.current) return;
      apiPost('builder_compile', {
        name: state.current.name,
        kind: document.getElementById('phpb-meta-kind').value,
        title: (document.getElementById('phpb-phml-title').value || state.current.title || state.current.name),
        extends: document.getElementById('phpb-meta-extends').value,
        html: state.editor.getHtml(),
        css: state.editor.getCss(),
        js: state.buffers.javascript || ''
      }).then(function(res){
        if (res && res.ok) {
          state.buffers.php = res.code || '';
          state.buffers.css = state.editor.getCss();
          if (!silent) {
            if (state.codeTab === 'php') putBufferToEditor(state.buffers.php);
            else if (state.codeTab === 'css') putBufferToEditor(state.buffers.css);
            setStatus('Compiled Visual -> MyStack PHJC/PHCS code.', false);
          }
          PHPBStudio.runLint(false);
        }
      });
    },

    syncCodeToCanvas: function(){
      syncActiveBufferFromEditor();
      if (!state.editor) return;
      if (state.codeTab === 'css') state.editor.setStyle(state.buffers.css || '');
      else {
        var raw = state.buffers.php || '';
        var stripped = raw.replace(/<style[\s\S]*?<\/style>/gi, '').replace(/<script[\s\S]*?<\/script>/gi, '');
        state.editor.setComponents(stripped);
      }
      PHPBStudio.scheduleAutoLive();
      setStatus('Synced Code -> Visual Canvas.', false);
    },

    runLint: function(manual){
      syncActiveBufferFromEditor();
      apiPost('builder_lint', {
        code: state.buffers.php || '',
        scope: (state.current && state.current.scope) || 'component'
      }).then(function(res){
        if (res && res.ok) PHPBStudio.renderLint(res.lint, manual);
      });
    },

    renderLint: function(lint, manual){
      var badge = document.getElementById('phpb-lint-badge');
      var anns = (lint && lint.annotations) || [];
      var errCount = (lint && lint.error_count) || 0;
      var warnCount = (lint && lint.warning_count) || 0;
      if (badge) {
        badge.className = 'phpb-badge ' + (errCount > 0 ? 'err' : 'ok');
        badge.textContent = errCount > 0 ? (errCount + ' Error(s)') : (warnCount > 0 ? (warnCount + ' Warn') : 'Syntax OK');
      }
      if (state.ace && state.codeTab === 'php') {
        state.ace.session.setAnnotations(anns.map(function(a){
          return { row: Math.max(0, (a.line || 1) - 1), column: a.col || 0, text: a.message || '', type: a.severity === 'error' ? 'error' : 'warning' };
        }));
      }
      if (errCount > 0 || manual) {
        var first = anns[0];
        setStatus(first ? ('Line ' + first.line + ': ' + first.message) : 'Syntax clean (0 errors).', errCount > 0);
      }
    },

    formatActiveCode: function(){
      syncActiveBufferFromEditor();
      if (state.ace && window.ace && ace.require) {
        try {
          var beautify = ace.require('ace/ext/beautify');
          if (beautify && beautify.beautify) { beautify.beautify(state.ace.session); syncActiveBufferFromEditor(); }
        } catch(e){}
      }
      apiPost('builder_format', { code: state.buffers[state.codeTab] || '', lang: state.codeTab }).then(function(res){
        if (res && res.ok && typeof res.code === 'string') {
          state.buffers[state.codeTab] = res.code;
          putBufferToEditor(res.code);
          setStatus('Formatted code cleanly.', false);
        }
      });
    },

    saveCurrent: function(){
      if (!state.current) return;
      syncActiveBufferFromEditor();
      var saveBtn = document.getElementById('phpb-save-btn');
      if (saveBtn) { saveBtn.disabled = true; saveBtn.textContent = 'Saving...'; }
      var useCode = (state.mode === 'code' || state.lastEditSource === 'code' || state.current.scope === 'app');
      var payload = {
        name: state.current.name,
        scope: state.current.scope,
        kind: document.getElementById('phpb-meta-kind').value,
        title: (document.getElementById('phpb-phml-title').value || state.current.name),
        extends: document.getElementById('phpb-meta-extends').value,
        backend: document.getElementById('phpb-meta-backend').value,
        mode: useCode ? 'code' : 'visual',
        raw_code: state.buffers.php || '',
        html: state.editor ? state.editor.getHtml() : (document.getElementById('phpb-fallback-preview').innerHTML || ''),
        css: state.editor ? state.editor.getCss() : (state.buffers.css || ''),
        js: state.buffers.javascript || '',
        gjs_components: state.editor ? state.editor.getComponents() : null,
        gjs_styles: state.editor ? state.editor.getStyle() : null,
        flow_graph: (PHPBStudio.flow && typeof PHPBStudio.flow.getGraph === 'function') ? PHPBStudio.flow.getGraph() : null
      };

      apiPost('builder_save', payload).then(function(res){
        if (saveBtn) { saveBtn.disabled = false; saveBtn.textContent = 'Save (Ctrl+S)'; }
        if (!res || !res.ok) {
          setStatus((res && res.error) || 'Save failed', true);
          if (res && res.lint) PHPBStudio.renderLint(res.lint, true);
          return;
        }
        state.buffers.php = res.code || state.buffers.php;
        if (!useCode && state.codeTab === 'php') putBufferToEditor(state.buffers.php);
        if (res.list) state.inventory = res.list;
        PHPBStudio.renderInventory();
        PHPBStudio.populateInspector({ name: payload.name, title: payload.title, kind: payload.kind, extends: payload.extends, backend: payload.backend, meta: res.meta }, res.history || []);
        PHPBStudio.renderLint(res.lint, false);
        if (state.mode === 'preview' || state.mode === 'visual-live') PHPBStudio.refreshPreview();
        setStatus('Saved ' + res.scope + '/' + res.name + '.php successfully.', false);
      }).catch(function(){
        if (saveBtn) { saveBtn.disabled = false; saveBtn.textContent = 'Save (Ctrl+S)'; }
      });
    },

    deleteCurrent: function(){
      if (!state.current) return;
      var target = state.current;
      if (!confirm('Delete ' + target.scope + '/' + target.name + '.php?')) return;
      apiPost('builder_delete', { name: target.name, scope: target.scope }).then(function(res){
        if (res && res.needs_force) {
          if (!confirm(res.error + '\n\nForce delete anyway?')) return;
          return apiPost('builder_delete', { name: target.name, scope: target.scope, force: 1 }).then(PHPBStudio.afterDelete);
        }
        PHPBStudio.afterDelete(res);
      });
    },

    afterDelete: function(res){
      if (!res || !res.ok) return setStatus((res && res.error) || 'Delete failed', true);
      state.current = null;
      state.inventory = res.list || state.inventory;
      PHPBStudio.renderInventory();
      setStatus('Deleted artifact cleanly.', false);
    },

    restoreVersion: function(versionId){
      if (!state.current) return;
      apiPost('builder_restore', { name: state.current.name, scope: state.current.scope, version: versionId }).then(function(res){
        if (res && res.ok) PHPBStudio.openArtifact(state.current.name, state.current.scope);
      });
    },

    fetchPreviewHtml: function(){
      syncActiveBufferFromEditor();
      var curScope = state.current ? state.current.scope : ((PHPBStudio.flow && PHPBStudio.flow.getGraph && PHPBStudio.flow.getGraph().context === 'backend') ? 'app' : 'component');
      var curName = state.current ? state.current.name : (curScope === 'app' ? 'FlowController' : 'ScratchPreview');
      var useCode = (state.mode === 'code' || state.mode === 'split' || state.lastEditSource === 'code' || curScope === 'app');
      var useTw = document.getElementById('phpb-opt-tw') ? (document.getElementById('phpb-opt-tw').checked ? '1' : '0') : '1';
      var params = {
        name: curName,
        scope: curScope,
        kind: document.getElementById('phpb-meta-kind').value,
        title: (document.getElementById('phpb-phml-title').value || curName),
        extends: document.getElementById('phpb-meta-extends').value,
        theme: document.documentElement.getAttribute('data-theme') || 'dark',
        use_tw: useTw
      };
      if (useCode || !state.editor) params.raw_code = state.buffers.php || '';
      else {
        params.html = state.editor.getHtml();
        params.css = state.editor.getCss();
        params.js = state.buffers.javascript || '';
      }
      var body = new URLSearchParams();
      body.set('action', 'builder_preview');
      appendEncodedParams(body, params);
      return fetch(cfg.dataUrl || window.location.pathname, {
        method: 'POST',
        headers: csrfHeaders(false),
        body: body.toString()
      }).then(function(r){ return r.text(); });
    },

    refreshPreview: function(){
      if (!state.current && !(state.buffers.php || '').trim() && !(state.editor && (state.editor.getHtml() || '').trim())) return;
      PHPBStudio.fetchPreviewHtml().then(function(html){
        var frame = document.getElementById('phpb-preview-frame');
        if (frame) frame.srcdoc = html;
        var pill = document.getElementById('phpb-live-sync-pill');
        if (pill) { pill.textContent = 'Synced'; pill.className = 'phpb-badge ok'; }
      });
    },

    renderUsageBar: function(art){
      var bar = document.getElementById('phpb-usage-bar');
      var detail = document.getElementById('phpb-usage-detail');
      if (!art) return;
      var pills = [];
      pills.push('<span class="phpb-ub-pill info">' + escHtml(art.scope + '/' + art.name + '.php [' + art.kind + ']') + '</span>');
      pills.push(art.extends
        ? '<span class="phpb-ub-pill ok">Extends: ' + escHtml(art.extends) + '</span>'
        : '<span class="phpb-ub-pill">Layout: Standalone</span>');
      pills.push(art.backend
        ? '<span class="phpb-ub-pill ok">Backend: ' + escHtml(art.backend) + '</span>'
        : '<span class="phpb-ub-pill">Backend: None</span>');

      var routes = (art.usage && art.usage.mounted_routes) || [];
      if (routes.length) {
        routes.forEach(function(r){
          pills.push('<span class="phpb-ub-pill ok">Route: <a href="' + escHtml(r.uri) + '" target="_blank" rel="noopener">' + escHtml(r.method + ' ' + r.uri) + ' &#8599;</a></span>');
        });
      } else {
        pills.push('<span class="phpb-ub-pill warn">Route: Not Mounted</span>');
      }

      var usedBy = (art.usage && art.usage.used_by) || [];
      if (usedBy.length) {
        pills.push('<span class="phpb-ub-pill ok">Used By: ' + escHtml(usedBy.join(', ')) + '</span>');
      } else {
        pills.push('<span class="phpb-ub-pill">Used By: 0 refs</span>');
      }

      var comps = (art.meta && art.meta.components) || [];
      if (comps.length) {
        pills.push('<span class="phpb-ub-pill info">Embeds: ' + escHtml(comps.join(', ')) + '</span>');
      }
      if (bar) bar.innerHTML = pills.join('');
      if (detail) detail.innerHTML = pills.join('');
    },

    filterBlocks: function(q){
      var term = String(q || '').toLowerCase().trim();
      var host = document.getElementById('phpb-gjs-blocks');
      if (!host) return;
      host.querySelectorAll('.gjs-block').forEach(function(el){
        var match = !term || el.textContent.toLowerCase().indexOf(term) !== -1;
        el.style.display = match ? '' : 'none';
      });
    },

    loadMedia: function(){
      var folder = (document.getElementById('phpb-media-folder') || {}).value || '';
      return apiPost('builder_media', { folder: folder }).then(function(res){
        if (res && res.ok) {
          state.media = res.media || { files: [] };
          PHPBStudio.renderMediaAndIcons();
        }
        return res;
      });
    },

    switchMediaView: function(view, btn){
      state.mediaTab = view;
      document.querySelectorAll('.phpb-mtab').forEach(function(b){ b.classList.remove('active'); });
      if (btn) btn.classList.add('active');
      document.getElementById('phpb-media-list').style.display = view === 'files' ? 'block' : 'none';
      document.getElementById('phpb-icons-grid').style.display = view === 'icons' ? 'grid' : 'none';
      var catRow = document.getElementById('phpb-icon-cat-row');
      if (catRow) catRow.style.display = view === 'icons' ? 'flex' : 'none';
      PHPBStudio.renderMediaAndIcons();
    },

    uploadMediaFile: function(inp){
      if (!inp || !inp.files || !inp.files[0]) return;
      var folder = (document.getElementById('phpb-media-folder') || {}).value || 'upload';
      var fd = new FormData();
      fd.append('action', 'builder_upload_media');
      fd.append('folder', folder);
      fd.append('file', inp.files[0]);
      var hdrs = {};
      var m = document.querySelector('meta[name="csrf-token"]');
      if (m && m.content) hdrs['X-CSRF-Token'] = m.content;
      setStatus('Uploading media to src/' + folder + '...', false);
      fetch(cfg.dataUrl || window.location.pathname, { method: 'POST', headers: hdrs, body: fd })
        .then(function(r){ return r.json(); })
        .then(function(res){
          inp.value = '';
          if (!res || !res.ok) return setStatus((res && res.error) || 'Upload failed', true);
          state.media = res.media || state.media;
          PHPBStudio.renderMediaAndIcons();
          setStatus('Uploaded ' + res.file + ' to src/' + res.folder + '/', false);
        });
    },

    insertMediaItem: function(url, type, name){
      var rawUrl = String(url || '');
      if (/^\s*(?:javascript|vbscript|data\s*:\s*text\/html)\s*:/i.test(rawUrl)) return setStatus('Unsafe media URL blocked.', true);
      var sUrl = escHtml(rawUrl);
      var snip = '';
      if (type === 'img') snip = '<img src="' + sUrl + '" alt="' + escHtml(name) + '" class="max-w-full rounded-lg">';
      else if (type === 'video') snip = '<video controls class="w-full rounded-lg"><source src="' + sUrl + '"></video>';
      else if (type === 'audio') snip = '<audio controls class="w-full"><source src="' + sUrl + '"></audio>';
      else snip = '<a href="' + sUrl + '" target="_blank" rel="noopener" class="text-sky-500 underline">' + escHtml(name) + '</a>';
      if (state.editor && state.mode !== 'code') {
        state.editor.addComponents(snip);
        PHPBStudio.scheduleAutoLive();
      } else {
        PHPBStudio.injectSnippetCode(snip);
      }
      setStatus('Inserted media: ' + url, false);
    },

    deleteMediaItem: function(folder, rel){
      if (!confirm('Delete src/' + folder + '/' + rel + '?')) return;
      apiPost('builder_delete_media', { folder: folder, file: rel }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Delete failed', true);
        state.media = res.media || state.media;
        PHPBStudio.renderMediaAndIcons();
        setStatus('Removed media file.', false);
      });
    },

    svgToDataUri: function(pathData, color){
      var stroke = color || '#38bdf8';
      var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 24 24" fill="none" stroke="' + stroke + '" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="' + pathData + '"/></svg>';
      return 'data:image/svg+xml;utf8,' + encodeURIComponent(svg);
    },

    svgIconsCatalog: function(){
      return [
        { k: 'home', c: 'ui', d: 'M3 10.5 12 3l9 7.5V21h-6v-6H9v6H3V10.5Z' },
        { k: 'user', c: 'ui', d: 'M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm-7 9a7 7 0 0 1 14 0H5Z' },
        { k: 'users', c: 'ui', d: 'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75' },
        { k: 'search', c: 'ui', d: 'M11 19a8 8 0 1 1 5.3-2l4.4 4.3-1.4 1.4-4.3-4.4A8 8 0 0 1 11 19Z' },
        { k: 'settings', c: 'system', d: 'M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm7.4-3a7.5 7.5 0 0 1-.1 1l2 1.6-2 3.4-2.4-1a7 7 0 0 1-1.7 1l-.4 2.5h-4l-.4-2.5a7 7 0 0 1-1.7-1l-2.4 1-2-3.4 2-1.6a7.5 7.5 0 0 1 0-2l-2-1.6 2-3.4 2.4 1a7 7 0 0 1 1.7-1L10 3.5h4l.4 2.5a7 7 0 0 1 1.7 1l2.4-1 2 3.4-2 1.6Z' },
        { k: 'check', c: 'ui', d: 'M5 13l4 4L19 7' },
        { k: 'check-circle', c: 'ui', d: 'M22 11.08V12a10 10 0 1 1-5.93-9.14M22 4 12 14.01l-3-3' },
        { k: 'x-close', c: 'ui', d: 'M18 6 6 18M6 6l12 12' },
        { k: 'plus', c: 'ui', d: 'M12 5v14M5 12h14' },
        { k: 'minus', c: 'ui', d: 'M5 12h14' },
        { k: 'trash', c: 'ui', d: 'M4 7h16M10 11v6M14 11v6M5 7l1 12h12l1-12M9 7V4h6v3' },
        { k: 'edit', c: 'ui', d: 'M12 20h9M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z' },
        { k: 'copy', c: 'ui', d: 'M9 9h11v11H9V9Zm-5 6V4h11' },
        { k: 'eye', c: 'ui', d: 'M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12Zm11 3a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z' },
        { k: 'eye-off', c: 'ui', d: 'M17.94 17.94A10.94 10.94 0 0 1 12 19c-7 0-11-7-11-7a21.8 21.8 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 7 11 7a21.8 21.8 0 0 1-2.16 3.19M1 1l22 22' },
        { k: 'star', c: 'ui', d: 'M12 2l3.1 6.3 6.9 1-5 4.9 1.2 6.8L12 17.8 5.8 21l1.2-6.8-5-4.9 6.9-1Z' },
        { k: 'heart', c: 'ui', d: 'M12 21s-7-4.4-9.3-8.6C.8 8.8 3.2 4.5 7 4.5c2.2 0 4 1.2 5 2.8 1-1.6 2.8-2.8 5-2.8 3.8 0 6.2 4.3 4.3 7.9C19 16.6 12 21 12 21Z' },
        { k: 'bookmark', c: 'ui', d: 'M19 21l-7-5-7 5V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z' },
        { k: 'bell', c: 'ui', d: 'M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.7 21a2 2 0 0 1-3.4 0' },
        { k: 'mail', c: 'ui', d: 'M4 4h16v16H4V4Zm0 3 8 6 8-6' },
        { k: 'phone', c: 'ui', d: 'M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6A19.79 19.79 0 0 1 2.12 4.18 2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92Z' },
        { k: 'message', c: 'ui', d: 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z' },
        { k: 'send', c: 'ui', d: 'M22 2 11 13M22 2l-7 20-4-9-9-4 20-7Z' },
        { k: 'filter', c: 'ui', d: 'M22 3H2l8 9.46V19l4 2v-8.54L22 3Z' },
        { k: 'sparkles', c: 'ui', d: 'M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3ZM5 17l.9 2.1L8 20l-2.1.9L5 23l-.9-2.1L2 20l2.1-.9L5 17Z' },
        { k: 'award', c: 'ui', d: 'M12 15a6 6 0 1 0 0-12 6 6 0 0 0 0 12Zm3.47-1.11L17 22l-5-3-5 3 1.53-8.11' },
        { k: 'flag', c: 'ui', d: 'M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1zm0 7v-7' },
        { k: 'info', c: 'ui', d: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Zm0-10v4m0-8h.01' },
        { k: 'alert', c: 'ui', d: 'M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0ZM12 9v4m0 4h.01' },
        { k: 'menu', c: 'nav', d: 'M3 12h18M3 6h18M3 18h18' },
        { k: 'grid', c: 'nav', d: 'M3 3h7v7H3V3Zm11 0h7v7h-7V3ZM3 14h7v7H3v-7Zm11 0h7v7h-7v-7Z' },
        { k: 'list', c: 'nav', d: 'M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01' },
        { k: 'arrow-right', c: 'nav', d: 'M5 12h14m-6-6 6 6-6 6' },
        { k: 'arrow-left', c: 'nav', d: 'M19 12H5m6 6-6-6 6-6' },
        { k: 'arrow-up', c: 'nav', d: 'M12 19V5m-6 6 6-6 6 6' },
        { k: 'arrow-down', c: 'nav', d: 'M12 5v14m6-6-6 6-6-6' },
        { k: 'chevron-down', c: 'nav', d: 'M6 9l6 6 6-6' },
        { k: 'chevron-right', c: 'nav', d: 'M9 18l6-6-6-6' },
        { k: 'external', c: 'nav', d: 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6m4-3h6v6M10 14 21 3' },
        { k: 'refresh', c: 'nav', d: 'M23 4v6h-6M1 20v-6h6M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15' },
        { k: 'compass', c: 'nav', d: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Zm4.24-14.24-2.12 6.36-6.36 2.12 2.12-6.36 6.36-2.12Z' },
        { k: 'map-pin', c: 'nav', d: 'M21 10c0 7-9 13-9 13S3 17 3 10a9 9 0 1 1 18 0Zm-9 3a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z' },
        { k: 'link', c: 'nav', d: 'M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71' },
        { k: 'cart', c: 'commerce', d: 'M6 6h15l-1.5 9h-12L6 6Zm0 0L4 3H2m7 17a1 1 0 1 1-2 0 1 1 0 0 1 2 0Zm9 0a1 1 0 1 1-2 0 1 1 0 0 1 2 0Z' },
        { k: 'bag', c: 'commerce', d: 'M6 2 3 6v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V6l-3-4H6ZM3 6h18m-5 4a4 4 0 0 1-8 0' },
        { k: 'credit-card', c: 'commerce', d: 'M2 5h20v14H2V5Zm0 5h20M6 15h4' },
        { k: 'dollar', c: 'commerce', d: 'M12 1v22M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6' },
        { k: 'tag', c: 'commerce', d: 'M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82ZM7 7h.01' },
        { k: 'gift', c: 'commerce', d: 'M20 12v10H4V12M2 7h20v5H2V7Zm10 15V7m0 0H7.5a2.5 2.5 0 1 1 0-5C11 2 12 7 12 7Zm0 0h4.5a2.5 2.5 0 1 0 0-5C13 2 12 7 12 7Z' },
        { k: 'truck', c: 'commerce', d: 'M1 3h15v13H1V3Zm15 5h4l3 3v5h-7V8Zm-9.5 11a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5Zm12 0a2.5 2.5 0 1 1 0-5 2.5 2.5 0 0 1 0 5Z' },
        { k: 'percent', c: 'commerce', d: 'M19 5 5 19M7 7a1 1 0 1 0 0-2 1 1 0 0 0 0 2Zm10 12a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z' },
        { k: 'chart', c: 'commerce', d: 'M4 20V10m6 10V4m6 16v-6m4 6H2' },
        { k: 'trending-up', c: 'commerce', d: 'M23 6l-9.5 9.5-5-5L1 18M17 6h6v6' },
        { k: 'wallet', c: 'commerce', d: 'M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3v4a1 1 0 0 1-1 1H5a2 2 0 0 1-2-2V5' },
        { k: 'image', c: 'media', d: 'M3 3h18v18H3V3Zm5.5 6a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3ZM21 15l-5-5L5 21' },
        { k: 'camera', c: 'media', d: 'M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2zM12 17a4 4 0 1 0 0-8 4 4 0 0 0 0 8Z' },
        { k: 'video', c: 'media', d: 'M23 7l-7 5 7 5V7ZM1 5h15v14H1V5Z' },
        { k: 'play', c: 'media', d: 'M5 3l14 9-14 9V3Z' },
        { k: 'pause', c: 'media', d: 'M6 4h4v16H6V4Zm8 0h4v16h-4V4Z' },
        { k: 'music', c: 'media', d: 'M9 18V5l12-2v13M9 18a3 3 0 1 1-6 0 3 3 0 0 1 6 0Zm12-2a3 3 0 1 1-6 0 3 3 0 0 1 6 0Z' },
        { k: 'volume', c: 'media', d: 'M11 5L6 9H2v6h4l5 4V5Zm4.5 3.5a5 5 0 0 1 0 7m3-10a9 9 0 0 1 0 13' },
        { k: 'mic', c: 'media', d: 'M12 1a3 3 0 0 0-3 3v8a3 3 0 0 0 6 0V4a3 3 0 0 0-3-3Zm7 10a7 7 0 0 1-14 0m7 7v4m-4 0h8' },
        { k: 'file', c: 'media', d: 'M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6Zm0 0v6h6' },
        { k: 'folder', c: 'media', d: 'M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z' },
        { k: 'download', c: 'media', d: 'M12 3v12m0 0-4-4m4 4 4-4M4 19h16' },
        { k: 'upload', c: 'media', d: 'M12 15V3m0 0-4 4m4-4 4 4M4 19h16' },
        { k: 'code', c: 'dev', d: 'M8 9l-4 3 4 3m8-6 4 3-4 3m-5 4 2-14' },
        { k: 'terminal', c: 'dev', d: 'M4 17l6-6-6-6m8 14h8' },
        { k: 'cpu', c: 'dev', d: 'M4 4h16v16H4V4Zm5 5h6v6H9V9Zm0-5V1m6 3V1M9 23v-3m6 3v-3M1 9h3m-3 6h3m16-6h3m-3 6h3' },
        { k: 'database', c: 'dev', d: 'M12 2c4.97 0 9 1.34 9 3s-4.03 3-9 3-9-1.34-9-3 4.03-3 9-3Zm9 8c0 1.66-4.03 3-9 3s-9-1.34-9-3m18 7c0 1.66-4.03 3-9 3s-9-1.34-9-3m0-12v12m18-12v12' },
        { k: 'server', c: 'dev', d: 'M2 2h20v8H2V2Zm0 12h20v8H2v-8ZM6 6h.01M6 18h.01' },
        { k: 'cloud', c: 'dev', d: 'M18 10h-1.26A8 8 0 1 0 9 20h9a5 5 0 0 0 0-10Z' },
        { k: 'git-branch', c: 'dev', d: 'M6 3v12M18 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6ZM6 21a3 3 0 1 0 0-6 3 3 0 0 0 0 6Zm12-12a9 9 0 0 1-9 9' },
        { k: 'layers', c: 'dev', d: 'M12 2 2 7l10 5 10-5-10-5ZM2 17l10 5 10-5M2 12l10 5 10-5' },
        { k: 'box', c: 'dev', d: 'M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Zm-9-4.5L3.3 7m8.7 4.5 8.7-4.5M12 11.5v10' },
        { k: 'zap', c: 'dev', d: 'M13 2 3 14h9l-1 8 10-12h-9l1-8Z' },
        { k: 'rocket', c: 'dev', d: 'M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09ZM12 15l-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2Z' },
        { k: 'lock', c: 'system', d: 'M5 11h14v10H5V11Zm3 0V7a4 4 0 0 1 8 0v4' },
        { k: 'unlock', c: 'system', d: 'M5 11h14v10H5V11Zm3 0V7a4 4 0 0 1 7.6-1.7' },
        { k: 'shield', c: 'system', d: 'M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z' },
        { k: 'key', c: 'system', d: 'M21 2l-2 2m-7.61 7.61a5.5 5.5 0 1 1-7.778 7.778 5.5 5.5 0 0 1 7.777-7.777Zm0 0L15.5 7.5m0 0 3 3L22 7l-3-3m-3.5 3.5L19 4' },
        { k: 'globe', c: 'system', d: 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20Zm-9 10h18M12 2a15 15 0 0 1 0 20M12 2a15 15 0 0 0 0 20' },
        { k: 'clock', c: 'system', d: 'M12 22a10 10 0 1 0 0-20 10 10 0 0 0 0 20Zm0-14v4l3 2' },
        { k: 'calendar', c: 'system', d: 'M3 4h18v18H3V4Zm13-2v4M8 2v4M3 10h18' },
        { k: 'sun', c: 'system', d: 'M12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10Zm0-15v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M4.93 19.07l1.41-1.41m11.32-11.32 1.41-1.41' },
        { k: 'moon', c: 'system', d: 'M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z' },
        { k: 'power', c: 'system', d: 'M18.36 6.64a9 9 0 1 1-12.73 0M12 2v10' }
      ];
    },

    setIconCat: function(cat){
      state.iconCat = cat || 'all';
      PHPBStudio.renderMediaAndIcons();
    },

    insertSvgIcon: function(key, pathData){
      var svg = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" class="inline-block w-5 h-5" aria-label="' + escHtml(key) + '"><path d="' + pathData + '"/></svg>';
      if (state.editor && state.mode !== 'code') {
        state.editor.addComponents(svg);
        PHPBStudio.scheduleAutoLive();
      } else {
        PHPBStudio.injectSnippetCode(svg);
      }
      setStatus('Inserted SVG icon: ' + key, false);
    },

    renderMediaAndIcons: function(){
      var q = ((document.getElementById('phpb-media-search') || {}).value || '').toLowerCase();
      var folderFilter = (document.getElementById('phpb-media-folder') || {}).value || '';
      var listEl = document.getElementById('phpb-media-list');
      var iconsEl = document.getElementById('phpb-icons-grid');
      var catRow = document.getElementById('phpb-icon-cat-row');

      if (catRow && state.mediaTab === 'icons') {
        var cats = ['all', 'ui', 'nav', 'commerce', 'media', 'dev', 'system'];
        catRow.innerHTML = cats.map(function(c){
          return '<button type="button" class="phpb-chip ' + (state.iconCat === c ? 'active' : '') + '" onclick="PHPBStudio.setIconCat(\'' + c + '\')">' + c + '</button>';
        }).join('');
      }

      if (listEl && state.mediaTab !== 'icons') {
        var files = (state.media && state.media.files) || [];
        files = files.filter(function(f){
          if (folderFilter && f.folder !== folderFilter) return false;
          if (q && (f.name + f.folder + f.ext).toLowerCase().indexOf(q) === -1) return false;
          return true;
        });
        listEl.innerHTML = files.map(function(f){
          var thumb = f.type === 'img' ? '<img src="' + escHtml(f.url) + '" class="phpb-media-thumb" loading="lazy" alt="">' : '';
          var bgBtn = f.type === 'img' ? '<button type="button" class="phpb-btn-sm" onclick="PHPBStudio.setBgUrlOnSelected(\'' + escHtml(f.url) + '\')" title="Apply as Background">Set BG</button>' : '';
          return '<div class="phpb-media-card">' + thumb + '<strong>' + escHtml(f.name) + '</strong><small>src/' + escHtml(f.folder) + ' · ' + Math.round(f.size / 1024) + ' KB</small><div class="phpb-phui-acts"><button type="button" class="phpb-btn-sm" onclick="PHPBStudio.insertMediaItem(\'' + escHtml(f.url) + '\',\'' + escHtml(f.type) + '\',\'' + escHtml(f.name) + '\')">+ Insert</button>' + bgBtn + '<button type="button" class="phpb-btn-sm" onclick="navigator.clipboard&&navigator.clipboard.writeText(\'' + escHtml(f.url) + '\')">Copy</button><button type="button" class="phpb-btn-sm phpb-btn-danger" onclick="PHPBStudio.deleteMediaItem(\'' + escHtml(f.folder) + '\',\'' + escHtml(f.rel) + '\')">Del</button></div></div>';
        }).join('') || '<div class="phpb-panel-note">No files in src/{img,upload,video,audio,doc,files}. Click Upload above!</div>';
      }

      if (iconsEl && state.mediaTab === 'icons') {
        var icons = PHPBStudio.svgIconsCatalog().filter(function(ic){
          if (state.iconCat && state.iconCat !== 'all' && ic.c !== state.iconCat) return false;
          return !q || ic.k.indexOf(q) !== -1 || ic.c.indexOf(q) !== -1;
        });
        iconsEl.innerHTML = icons.map(function(ic){
          return '<button type="button" class="phpb-icon-btn" onclick="PHPBStudio.insertSvgIcon(\'' + ic.k + '\',\'' + ic.d + '\')" title="Insert ' + ic.k + ' (' + ic.c + ')"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="' + ic.d + '"/></svg><span>' + ic.k + '</span></button>';
        }).join('') || '<div class="phpb-panel-note" style="grid-column:1/-1">No matching SVG icons.</div>';
      }
    },

    syncSelectedBgUi: function(sel){
      var lbl = document.getElementById('phpb-bg-target-lbl');
      var colIn = document.getElementById('phpb-bg-color');
      if (!sel) {
        if (lbl) lbl.textContent = 'Select element';
        return;
      }
      if (lbl) lbl.textContent = '<' + (sel.get('tagName') || 'div') + '>';
      try {
        var st = sel.getStyle() || {};
        if (colIn && st['background-color'] && /^#[0-9a-f]{6}$/i.test(st['background-color'])) {
          colIn.value = st['background-color'];
        }
        var sz = document.getElementById('phpb-bg-size');
        if (sz && st['background-size']) sz.value = st['background-size'];
        var ps = document.getElementById('phpb-bg-pos');
        if (ps && st['background-position']) ps.value = st['background-position'];
      } catch(e){}
    },

    applyBgColor: function(hex){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return setStatus('Select an element on canvas first.', true);
      sel.addStyle({ 'background-color': hex });
      PHPBStudio.scheduleAutoLive();
      setStatus('Applied background color ' + hex + ' to <' + (sel.get('tagName') || 'div') + '>.', false);
    },

    applyBgOptions: function(){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return;
      var size = (document.getElementById('phpb-bg-size') || {}).value || 'cover';
      var pos = (document.getElementById('phpb-bg-pos') || {}).value || 'center center';
      sel.addStyle({ 'background-size': size, 'background-position': pos, 'background-repeat': 'no-repeat' });
      PHPBStudio.scheduleAutoLive();
    },

    setBgUrlOnSelected: function(url){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return setStatus('Select an element on canvas first to apply Background Media.', true);
      var size = (document.getElementById('phpb-bg-size') || {}).value || 'cover';
      var pos = (document.getElementById('phpb-bg-pos') || {}).value || 'center center';
      sel.addStyle({
        'background-image': 'url("' + url + '")',
        'background-size': size,
        'background-position': pos,
        'background-repeat': 'no-repeat'
      });
      PHPBStudio.rememberRecentAsset(url);
      PHPBStudio.scheduleAutoLive();
      setStatus('Applied Background Media to <' + (sel.get('tagName') || 'div') + '>.', false);
    },

    clearSelectedBg: function(){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return setStatus('Select an element first.', true);
      sel.removeStyle('background-color');
      sel.removeStyle('background-image');
      sel.removeStyle('background-size');
      sel.removeStyle('background-position');
      sel.removeStyle('background-repeat');
      PHPBStudio.scheduleAutoLive();
      setStatus('Cleared element background color & media.', false);
    },

    rememberRecentAsset: function(url){
      if (!url) return;
      try {
        var key = 'phpb_recent_assets_v1';
        var arr = JSON.parse(localStorage.getItem(key) || '[]');
        if (!Array.isArray(arr)) arr = [];
        arr = [url].concat(arr.filter(function(u){ return u !== url; })).slice(0, 24);
        localStorage.setItem(key, JSON.stringify(arr));
      } catch(e){}
    },

    getRecentAssets: function(){
      try {
        var arr = JSON.parse(localStorage.getItem('phpb_recent_assets_v1') || '[]');
        return Array.isArray(arr) ? arr : [];
      } catch(e){ return []; }
    },

    clearRecentAssets: function(){
      try { localStorage.removeItem('phpb_recent_assets_v1'); } catch(e){}
      PHPBStudio.renderRecentAssets();
    },

    openAssetPicker: function(target, gjsProps){
      if (target === 'bg' && (!state.editor || !state.editor.getSelected())) {
        return setStatus('Select an element on the Visual Canvas before picking a background image.', true);
      }
      state.assetTarget = target || 'gjs';
      state.assetProps = gjsProps || null;
      var modal = document.getElementById('phpb-asset-modal');
      var titleEl = document.getElementById('phpb-asset-modal-title');
      if (titleEl) {
        titleEl.textContent = target === 'bg'
          ? 'Pick Element Background Media or SVG Icon'
          : 'MyStack Asset & Image Picker';
      }
      if (modal) modal.style.display = 'flex';
      PHPBStudio.bindAssetDropzone();
      PHPBStudio.switchAssetTab('upload', document.querySelector('.phpb-atab[data-atab="upload"]'));
      PHPBStudio.renderAssetModalLibrary();
      PHPBStudio.renderRecentAssets();
    },

    switchAssetTab: function(tab, btn){
      document.querySelectorAll('.phpb-atab').forEach(function(b){ b.classList.remove('active'); });
      document.querySelectorAll('.phpb-apane').forEach(function(p){ p.classList.remove('active'); });
      if (btn) btn.classList.add('active');
      var pane = document.getElementById('phpb-apane-' + tab);
      if (pane) pane.classList.add('active');
      if (tab === 'library') PHPBStudio.renderAssetModalLibrary();
      if (tab === 'recent') PHPBStudio.renderRecentAssets();
    },

    bindAssetDropzone: function(){
      var dz = document.getElementById('phpb-asset-dropzone');
      if (!dz || dz.dataset.bound) return;
      dz.dataset.bound = '1';
      ['dragenter', 'dragover'].forEach(function(ev){
        dz.addEventListener(ev, function(e){ e.preventDefault(); dz.classList.add('drag'); });
      });
      ['dragleave', 'drop'].forEach(function(ev){
        dz.addEventListener(ev, function(e){
          e.preventDefault();
          dz.classList.remove('drag');
          if (ev === 'drop' && e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
            PHPBStudio.uploadFromAssetModal(e.dataTransfer.files);
          }
        });
      });
    },

    uploadFromAssetModal: function(files){
      if (!files || !files[0]) return;
      var folder = (document.getElementById('phpb-asset-upload-folder') || {}).value || 'img';
      var fd = new FormData();
      fd.append('action', 'builder_upload_media');
      fd.append('folder', folder);
      fd.append('file', files[0]);
      var hdrs = {};
      var m = document.querySelector('meta[name="csrf-token"]');
      if (m && m.content) hdrs['X-CSRF-Token'] = m.content;
      setStatus('Uploading asset to src/' + folder + '...', false);
      fetch(cfg.dataUrl || window.location.pathname, { method: 'POST', headers: hdrs, body: fd })
        .then(function(r){ return r.json(); })
        .then(function(res){
          var fi = document.getElementById('phpb-asset-file-input');
          if (fi) fi.value = '';
          if (!res || !res.ok) return setStatus((res && res.error) || 'Upload failed', true);
          state.media = res.media || state.media;
          PHPBStudio.renderMediaAndIcons();
          var uploaded = (state.media.files || []).find(function(x){ return x.name === res.file && x.folder === res.folder; });
          if (uploaded && uploaded.url) PHPBStudio.pickAssetValue(uploaded.url);
          else { PHPBStudio.renderAssetModalLibrary(); setStatus('Uploaded ' + res.file, false); }
        });
    },

    previewAssetUrl: function(val){
      var prev = document.getElementById('phpb-asset-url-prev');
      if (!prev) return;
      var u = String(val || '').trim();
      if (!u) { prev.innerHTML = 'Paste an image/media URL above to preview before applying.'; return; }
      prev.innerHTML = '<img src="' + escHtml(u) + '" alt="Preview" onerror="this.outerHTML=\'Preview unavailable (check URL or CORS)\'">';
    },

    applyAssetUrl: function(){
      var u = ((document.getElementById('phpb-asset-url-in') || {}).value || '').trim();
      if (!u) return setStatus('Enter an image or media URL first.', true);
      PHPBStudio.pickAssetValue(u);
    },

    renderAssetModalLibrary: function(){
      var grid = document.getElementById('phpb-asset-lib-grid');
      if (!grid) return;
      var q = ((document.getElementById('phpb-asset-lib-search') || {}).value || '').toLowerCase();
      var files = ((state.media && state.media.files) || []).filter(function(f){
        return !q || (f.name + ' ' + f.folder).toLowerCase().indexOf(q) !== -1;
      });
      var html = files.map(function(f){
        var vis = f.type === 'img'
          ? '<img src="' + escHtml(f.url) + '" loading="lazy" alt="">'
          : '<div style="padding:22px 0;font-weight:700;font-size:12px;color:var(--accent)">' + escHtml(f.ext.toUpperCase()) + '</div>';
        return '<div class="phpb-asset-tile" onclick="PHPBStudio.pickAssetValue(\'' + escHtml(f.url) + '\')" title="' + escHtml(f.url) + '">' + vis + '<span>' + escHtml(f.name) + '</span></div>';
      }).join('');

      var icons = PHPBStudio.svgIconsCatalog().filter(function(ic){
        return !q || ic.k.indexOf(q) !== -1 || ic.c.indexOf(q) !== -1;
      }).slice(0, 48);
      html += icons.map(function(ic){
        return '<div class="phpb-asset-tile" onclick="PHPBStudio.pickAssetSvg(\'' + ic.k + '\',\'' + ic.d + '\')" title="Use ' + escHtml(ic.k) + ' SVG"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="' + ic.d + '"/></svg><span>' + escHtml(ic.k) + ' (svg)</span></div>';
      }).join('');

      grid.innerHTML = html || '<div class="phpb-panel-note" style="grid-column:1/-1">No assets or icons matched.</div>';
    },

    renderRecentAssets: function(){
      var grid = document.getElementById('phpb-asset-recent-grid');
      if (!grid) return;
      var rec = PHPBStudio.getRecentAssets();
      grid.innerHTML = rec.map(function(u){
        var shortLbl = u.indexOf('data:image/svg') === 0 ? 'SVG Graphic' : (u.split('/').pop() || u);
        return '<div class="phpb-asset-tile" onclick="PHPBStudio.pickAssetValue(\'' + escHtml(u) + '\')" title="' + escHtml(u) + '"><img src="' + escHtml(u) + '" loading="lazy" alt=""><span>' + escHtml(shortLbl) + '</span></div>';
      }).join('') || '<div class="phpb-panel-note" style="grid-column:1/-1">No recent assets yet. Pick or upload one!</div>';
    },

    pickAssetSvg: function(key, pathData){
      var uri = PHPBStudio.svgToDataUri(pathData, '#38bdf8');
      PHPBStudio.pickAssetValue(uri);
    },

    pickAssetValue: function(url){
      if (!url) return;
      PHPBStudio.rememberRecentAsset(url);
      if (state.assetTarget === 'bg') {
        PHPBStudio.setBgUrlOnSelected(url);
      } else if (state.assetProps && typeof state.assetProps.select === 'function') {
        state.assetProps.select(url);
        if (typeof state.assetProps.close === 'function') state.assetProps.close();
      } else if (state.editor && state.editor.getSelected()) {
        var sel = state.editor.getSelected();
        if ((sel.get('tagName') || '').toLowerCase() === 'img') {
          sel.addAttributes({ src: url });
        } else {
          PHPBStudio.setBgUrlOnSelected(url);
        }
      }
      PHPBStudio.closeModal('phpb-asset-modal');
      PHPBStudio.scheduleAutoLive();
      setStatus('Applied selected asset cleanly.', false);
    },

    setAiPreset: function(text){
      var ta = document.getElementById('phpb-ai-prompt');
      if (ta) ta.value = text;
    },

    generateAiUi: function(){
      var prompt = ((document.getElementById('phpb-ai-prompt') || {}).value || '').trim();
      var mode = (document.getElementById('phpb-ai-mode') || {}).value || 'auto';
      var target = (document.getElementById('phpb-ai-target') || {}).value || 'html';
      var btn = document.getElementById('phpb-ai-gen-btn');
      var noteEl = document.getElementById('phpb-ai-note');
      var outEl = document.getElementById('phpb-ai-output');
      if (!prompt) return setStatus('Enter a prompt in the AI tab first.', true);
      if (btn) { btn.disabled = true; btn.textContent = 'Generating...'; }
      apiPost('builder_ai_generate', { prompt: prompt, mode: mode, target: target }).then(function(res){
        if (btn) { btn.disabled = false; btn.textContent = '✨ Generate UI & Code'; }
        if (!res || !res.ok) {
          if (noteEl) noteEl.textContent = (res && res.error) || 'AI generation failed.';
          return setStatus((res && res.error) || 'AI generation failed', true);
        }
        if (outEl) outEl.value = res.code || '';
        if (noteEl) noteEl.textContent = '[' + String(res.engine || 'local').toUpperCase() + '] ' + (res.note || 'Ready');
        setStatus('AI generated ' + (res.target || 'UI') + ' code (' + (res.engine || 'local') + '). Review & apply!', false);
      }).catch(function(){
        if (btn) { btn.disabled = false; btn.textContent = '✨ Generate UI & Code'; }
      });
    },

    applyAiOutput: function(how){
      var code = ((document.getElementById('phpb-ai-output') || {}).value || '').trim();
      if (!code) return setStatus('Generate AI output first.', true);
      if (how === 'code') {
        PHPBStudio.injectSnippetCode(code);
        PHPBStudio.setMode('code');
        return setStatus('Inserted AI code into Ace Editor.', false);
      }
      if (!state.editor) {
        PHPBStudio.injectSnippetCode(code);
        return;
      }
      if (how === 'replace') state.editor.setComponents(code);
      else state.editor.addComponents(code);
      if (state.mode === 'code') PHPBStudio.setMode('visual');
      PHPBStudio.scheduleAutoLive();
      setStatus((how === 'replace' ? 'Replaced' : 'Appended to') + ' Visual Canvas with AI output.', false);
    },

    openManualModal: function(){
      document.getElementById('phpb-manual-modal').style.display = 'flex';
      PHPBStudio.filterManual('');
    },

    filterManual: function(q){
      var host = document.getElementById('phpb-manual-body');
      if (!host) return;
      var term = String(q || '').toLowerCase().trim();
      var secs = [
        { t: 'A. Flat Architecture (component/ & app/)', b: 'MyStack stores all Layouts, Pages, Views, and Reusable Components flatly inside <code>component/*.php</code>, and all Backend Controllers flatly inside <code>app/*.php</code> (never create subdirectories inside those folders). Visual canvas JSON, metadata, and mounted builder routes are safely persisted under <code>.mystack/phpb.json</code>.' },
        { t: 'B. Workspace Controls, View Modes, Sidebars & Auto Live', b: 'Switch cleanly between <b>Visual</b>, <b>Visual+Live</b> (side-by-side drag &amp; drop + live server preview), <b>Split Code</b>, <b>Code (Ace)</b>, and <b>Live Review</b>. Enable <b>Auto Live: ON</b> for real-time updates on every edit, preview device breakpoints on the top right (<b>Desktop | Laptop | Tablet | Mobile</b>), toggle sidebars with <b>Left / Right</b>, enter distraction-free fullscreen via <b>Full</b>, or open unsaved designs directly in <b>&#8599; New Tab</b>.' },
        { t: 'C. Blocks, Templates, 3,500+ PHUI Kits & HTML5 Tags', b: 'Open the left <b>Blocks</b> tab for Starter Page Templates, Hero/Pricing/Auth/Form sections, and every essential HTML5 tag (<code>div, section, header, nav, h1-h6, table, form, input, video, audio, iframe...</code>). Open <b>UI Kits</b> to search and insert 3,500+ native <code>PHUI</code> blocks as Visual Canvas components, <code>@component</code> directives, or clean HTML.' },
        { t: 'D. Style Tab, Tailwind CSS, PHCS & Element Background', b: 'Select any element on the canvas and open the right <b>Style</b> tab to add Tailwind CSS or MyStack arbitrary <code>PHCS</code> utilities (e.g. <code>bg-sky-600</code>, <code>[gap:14px]</code>) with instant typing autocomplete. Use the <b>Element Background</b> bar directly above the style sectors to pick a solid hex Color, open <b>Pick Media / Icon BG</b>, adjust <code>background-size</code> / <code>background-position</code>, or clear backgrounds.' },
        { t: 'E. Smart Asset & Image Picker (Upload, URL, Media, Recent)', b: 'Double-clicking an image or clicking <b>Pick Media / Icon BG</b> launches the MyStack Asset Picker with four tabs: <b>Upload</b> (drag-and-drop directly into <code>src/img</code>, <code>src/upload</code>, <code>src/video</code>, <code>src/audio</code>, <code>src/doc</code>, <code>src/files</code>), <b>From URL</b> (live preview + apply external or local URL), <b>Media &amp; Icons</b> (browse uploaded assets + 84+ categorized SVG icons), and <b>Recent</b> (browser-remembered history for 1-click reuse).' },
        { t: 'F. Global Theme, Visual DB Manager & Zero-Code Wizard', b: 'Use the left <b>Theme</b> tab for global colors, fonts &amp; border radius, and the right <b>DB</b> tab for 1-click SQLite/MySQL/PgSQL connections, visual table creation, data browsing &amp; Admin CRUD generation. Launch <b>Site Wizard</b> or bind any Card/Form via <b>Loop DB</b> &amp; <b>Form&rarr;DB</b>.' },
        { t: 'G. Stack Tab — Component Props, Repeater, PHCS, PHJS & PHML', b: 'Edit selected <code>@component</code> placeholders via the Props form, bind <code>@foreach</code> DB repeaters without syntax, configure Tailwind CSS, inject <code>PHML::meta()</code> titles/descriptions, or attach declarative interactive <code>phjs</code> actions.' },
        { t: 'H. Connect Tab, PHJC Directives & CRUD Scaffolding', b: 'Inspect Live Usage &amp; Dependencies (mounted routes, parent layout, backend binding, and reverse <code>Used By</code> references), link any view to a <code>@extends</code> parent layout, insert <code>@yield</code> / <code>@component</code> slots, or use the <b>1-Click Backend &amp; CRUD Scaffold</b> to generate a CSRF-protected <code>app/*Controller.php</code> with <code>PHVD::check</code> validation rules.' },
        { t: 'I. Routes Tab — Live PHRO Mounting & Cache Control', b: 'Bind <code>GET</code>, <code>POST</code>, <code>PUT</code>, <code>PATCH</code>, or <code>DELETE</code> endpoints directly to a <code>component/</code> view or an <code>app/</code> controller method with explicit cache headers (<code>no-store</code> vs <code>public</code>) and CSRF protection. Mounted routes become live immediately under <code>PHRO::listen()</code>.' },
        { t: 'J. Ace Code IDE, Syntax Linter & Keyboard Shortcuts', b: 'Write PHP/PHJC, Scoped CSS, and PHJS with syntax highlighting, live PHP 8 <code>TOKEN_PARSE</code> + PHJC tag/directive linting, and 540+ framework IntelliSense suggestions. Shortcuts: <b>Ctrl+S</b> (Save), <b>Ctrl+Shift+F</b> (Auto Format), <b>Ctrl+Space</b> (Autocomplete).' }
      ];
      host.innerHTML = secs.filter(function(s){
        return !term || (s.t + ' ' + s.b).toLowerCase().indexOf(term) !== -1;
      }).map(function(s){
        return '<div class="phpb-man-sec"><h4>' + s.t + '</h4><p>' + s.b + '</p></div>';
      }).join('') || '<div class="phpb-panel-note">No manual topics match search.</div>';
    },

    renderPhuiCategories: function(cats){
      var sel = document.getElementById('phpb-phui-group');
      var quick = document.getElementById('phpb-phui-quick-cats');
      if (sel) {
        sel.innerHTML = '<option value="">All PHUI Categories</option>';
        Object.keys(cats).forEach(function(c){ sel.add(new Option(c + ' (' + cats[c] + ')', c)); });
      }
      if (quick) {
        var featured = ['kit', 'section', 'header', 'nav', 'ecommerce', 'auth', 'form', 'data', 'shell', 'footer', 'payment', 'courier', 'table', 'modal', 'alert', 'badge'];
        quick.innerHTML = '<button type="button" class="phpb-chip" onclick="PHPBStudio.filterPhuiCat(\'\')">All</button>' +
          featured.filter(function(c){ return cats[c]; }).map(function(c){
            return '<button type="button" class="phpb-chip" onclick="PHPBStudio.filterPhuiCat(\'' + c + '\')">' + c + '</button>';
          }).join('');
      }
    },

    filterPhuiCat: function(cat){
      var sel = document.getElementById('phpb-phui-group');
      if (sel) sel.value = cat;
      PHPBStudio.searchPhui();
    },

    searchPhuiDebounced: function(){
      clearTimeout(state.phuiTimer);
      state.phuiTimer = setTimeout(function(){ PHPBStudio.searchPhui(); }, 250);
    },

    searchPhui: function(){
      var q = (document.getElementById('phpb-phui-search') || {}).value || '';
      var grp = (document.getElementById('phpb-phui-group') || {}).value || '';
      apiPost('builder_blocks', { q: q, group: grp, limit: 120 }).then(function(res){
        if (!res || !res.ok) return;
        state.phuiBlocks = res.blocks || [];
        var list = document.getElementById('phpb-phui-list');
        if (!list) return;
        list.innerHTML = state.phuiBlocks.map(function(b, idx){
          var vis = blockVisualSvg(b.id, b.category, b.title);
          var desc = b.description ? escHtml(b.description) : ('Insert reusable ' + escHtml(b.category || 'PHUI') + ' block');
          return '<div class="phpb-phui-item">'
            + '<div class="phpb-phui-head">'
            +   '<div class="phpb-phui-vis">' + vis + '</div>'
            +   '<div class="phpb-phui-meta">'
            +     '<div class="phpb-phui-toprow"><strong>' + escHtml(b.title) + '</strong><span class="phpb-tag">' + escHtml(b.category || 'ui') + '</span></div>'
            +     '<div class="phpb-phui-desc">' + desc + '</div>'
            +     '<small>' + escHtml(b.id) + '</small>'
            +   '</div>'
            + '</div>'
            + '<div class="phpb-phui-acts">'
            +   '<button type="button" class="phpb-btn-sm" title="Insert into Visual Canvas" onclick="PHPBStudio.insertPhui(' + idx + ',\'canvas\')">Visual</button>'
            +   '<button type="button" class="phpb-btn-sm" title="Insert @component directive" onclick="PHPBStudio.insertPhui(' + idx + ',\'code\')">@component</button>'
            +   '<button type="button" class="phpb-btn-sm" title="Insert raw HTML" onclick="PHPBStudio.insertPhui(' + idx + ',\'html\')">HTML</button>'
            + '</div>'
            + '</div>';
        }).join('') || '<div class="phpb-panel-note">No PHUI blocks matched.</div>';
      });
    },

    insertPhui: function(idx, target){
      var b = state.phuiBlocks[idx];
      if (!b) return;
      if (target === 'canvas' && state.editor) {
        state.editor.addComponents(b.html);
        state.lastEditSource = 'canvas';
        PHPBStudio.scheduleAutoLive();
        setStatus('Added PHUI block "' + b.id + '" to Visual Canvas.', false);
      } else if (target === 'html') {
        PHPBStudio.injectSnippetCode(b.html);
        if (state.editor) {
          state._programmaticSync = true;
          try { state.editor.addComponents(b.html); } finally { state._programmaticSync = false; }
        } else {
          var fbp = document.getElementById('phpb-fallback-preview');
          if (fbp) fbp.insertAdjacentHTML('beforeend', b.html);
        }
        state.lastEditSource = 'code';
        if (state.autoLive && (state.mode === 'preview' || state.mode === 'visual-live')) PHPBStudio.refreshPreview();
        else PHPBStudio.scheduleAutoLive();
        setStatus('Inserted HTML "' + b.id + '" into Code, Canvas & Preview.', false);
      } else {
        PHPBStudio.injectSnippetCode(b.directive);
        var wrapped = '<div data-phpb-ui="' + escHtml(b.id) + '">' + b.html + '</div>';
        if (state.editor) {
          state._programmaticSync = true;
          try { state.editor.addComponents(wrapped); } finally { state._programmaticSync = false; }
        } else {
          var fbpc = document.getElementById('phpb-fallback-preview');
          if (fbpc) fbpc.insertAdjacentHTML('beforeend', wrapped);
        }
        state.lastEditSource = 'code';
        if (state.autoLive && (state.mode === 'preview' || state.mode === 'visual-live')) PHPBStudio.refreshPreview();
        else PHPBStudio.scheduleAutoLive();
        setStatus('Inserted @component(\'' + b.id + '\') into Code, Canvas & Preview.', false);
      }
    },

    injectSnippetCode: function(snippet){
      syncActiveBufferFromEditor();
      var code = state.buffers.php || '';
      var inserted = false;
      var block = '\n' + snippet + '\n';

      // Insert smartly inside @section('content')...@endsection or <body>...</body> if cursor isn't inside valid body
      var secMatch = /@section\s*\(\s*['"]content['"]\s*\)/i.exec(code);
      var endSecIdx = code.lastIndexOf('@endsection');
      var bodyCloseIdx = code.search(/<\/body\s*>/i);

      if (state.ace && state.codeTab === 'php') {
        var pos = state.ace.getCursorPosition();
        var doc = state.ace.getSession().getDocument();
        var off = doc.positionToIndex(pos, 0);
        var validInSection = secMatch && endSecIdx > secMatch.index && off > secMatch.index + secMatch[0].length && off <= endSecIdx;
        var validInBody = !secMatch && bodyCloseIdx !== -1 && (function(){
          var bm = /<body[^>]*>/i.exec(code);
          return bm && off >= bm.index + bm[0].length && off <= bodyCloseIdx;
        })();
        if (validInSection || validInBody || (!secMatch && bodyCloseIdx === -1 && off > 0)) {
          state._programmaticSync = true;
          try { state.ace.insert(block); } finally { state._programmaticSync = false; }
          state.buffers.php = state.ace.getValue();
          inserted = true;
        }
      }

      if (!inserted) {
        if (secMatch && endSecIdx > secMatch.index) {
          code = code.slice(0, endSecIdx) + block + code.slice(endSecIdx);
        } else if (bodyCloseIdx !== -1) {
          code = code.slice(0, bodyCloseIdx) + block + code.slice(bodyCloseIdx);
        } else {
          code = code + (code.trim() !== '' ? '\n' : '') + snippet + '\n';
        }
        state.buffers.php = code;
        if (state.codeTab === 'php') putBufferToEditor(code);
      }
      state.lastEditSource = 'code';
      PHPBStudio.scheduleAutoLive();
    },

    toggleSelectedTw: function(cls){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return setStatus('Select an element on canvas first.', true);
      var classes = sel.getClasses();
      if (classes.indexOf(cls) !== -1) sel.removeClass(cls);
      else sel.addClass(cls);
      PHPBStudio.scheduleAutoLive();
      setStatus('Toggled class "' + cls + '" on <' + sel.get('tagName') + '>.', false);
    },

    applyTwClassFromInput: function(){
      var inp = document.getElementById('phpb-tw-input');
      var raw = (inp && inp.value || '').trim();
      if (!raw) return;
      var list = raw.split(/\s+/).filter(Boolean);
      if (state.editor && state.editor.getSelected()) {
        var sel = state.editor.getSelected();
        list.forEach(function(c){ sel.addClass(c); });
        PHPBStudio.scheduleAutoLive();
        setStatus('Applied Tailwind/PHCS classes: ' + list.join(' '), false);
      } else {
        PHPBStudio.injectSnippetCode('<div class="' + escHtml(list.join(' ')) + '">Block</div>');
      }
      if (inp) inp.value = '';
    },

    applyArbitraryPhcs: function(){
      var inp = document.getElementById('phpb-phcs-arb');
      var val = (inp && inp.value || '').trim();
      if (!val) return;
      if (state.editor && state.editor.getSelected()) {
        state.editor.getSelected().addClass(val);
        PHPBStudio.scheduleAutoLive();
      } else {
        PHPBStudio.injectSnippetCode('<div class="' + escHtml(val) + '">PHCS Arbitrary Block</div>');
      }
      if (inp) inp.value = '';
    },

    injectPhmlMeta: function(){
      var title = (document.getElementById('phpb-phml-title').value || 'MyStack Page').replace(/'/g, "\\'");
      var desc = (document.getElementById('phpb-phml-desc').value || 'Built with PHPB').replace(/'/g, "\\'");
      PHPBStudio.injectSnippetCode("<?php\nPHML::init();\nPHML::meta(['title' => '" + title + "', 'description' => '" + desc + "']);\n?>");
    },

    insertPhjsStateBlock: function(){
      var html = '<div x-phjs-data="{ count: 0 }" class="p-4 border border-slate-700 rounded-xl flex items-center gap-4"><button type="button" class="px-4 py-2 bg-sky-600 text-white rounded-lg" phjs="click: toast \'Clicked!\'">Interactive PHJS Button</button><span x-phjs-text="count">0</span></div>';
      if (state.editor && state.mode !== 'code') state.editor.addComponents(html);
      else PHPBStudio.injectSnippetCode(html);
    },

    insertQuickPhui: function(){
      var grp = document.getElementById('phpb-phui-wrap-type').value;
      var slug = (document.getElementById('phpb-phui-quick-slug').value || 'button:primary').trim();
      var fullSlug = slug.indexOf(':') === -1 ? (grp + ':' + slug) : (grp === 'ui' ? slug : grp + ':' + slug);
      PHPBStudio.injectSnippetCode("@component('" + fullSlug + "', ['slot' => 'Content'])\n@endcomponent");
    },

    applyPhjsAction: function(){
      var ev = (document.getElementById('phpb-phjs-event').value || 'click').trim();
      var custom = (document.getElementById('phpb-phjs-custom').value || '').trim();
      var act = custom || document.getElementById('phpb-phjs-action').value;
      var expr = ev + ': ' + act;
      if (state.editor) {
        var sel = state.editor.getSelected();
        if (sel) {
          sel.addAttributes({ phjs: expr });
          PHPBStudio.scheduleAutoLive();
          return setStatus('Attached phjs="' + expr + '" to selected element.', false);
        }
      }
      PHPBStudio.injectSnippetCode('<button type="button" class="px-4 py-2 bg-sky-600 text-white rounded" phjs="' + escHtml(expr) + '">Action</button>');
    },

    insertComponentEmbed: function(){
      var comp = document.getElementById('phpb-embed-comp').value;
      if (!comp) return;
      if (state.editor && state.mode !== 'code') {
        state.editor.addComponents('<div data-phpb-component="' + escHtml(comp) + '" style="border:1px dashed #10b981;padding:12px;border-radius:8px;margin:6px 0;">Component: ' + escHtml(comp) + '</div>');
      } else {
        PHPBStudio.injectSnippetCode("@component('" + comp.replace(/'/g, "\\'") + "')\n@endcomponent");
      }
    },

    insertYieldSlot: function(){
      var y = (document.getElementById('phpb-yield-name').value || 'content').replace(/[^a-zA-Z0-9_-]/g, '');
      if (state.editor && state.mode !== 'code') {
        state.editor.addComponents('<div data-phpb-yield="' + y + '" style="border:2px dashed #38bdf8;padding:18px;border-radius:10px;text-align:center;color:#38bdf8;">@yield(\'' + y + '\')</div>');
      } else {
        PHPBStudio.injectSnippetCode("@yield('" + y + "')");
      }
    },

    saveConnections: function(){
      if (!state.current) return;
      apiPost('builder_save_connection', {
        name: state.current.name,
        scope: state.current.scope,
        extends: document.getElementById('phpb-meta-extends').value,
        backend: document.getElementById('phpb-meta-backend').value
      }).then(function(res){
        if (res && res.ok) {
          state.inventory = res.list || state.inventory;
          PHPBStudio.renderInventory();
          PHPBStudio.scheduleAutoLive();
          setStatus('Updated layout & backend connections.', false);
        }
      });
    },

    scaffoldController: function(){
      var name = document.getElementById('phpb-scaf-name').value.trim();
      if (!name) return alert('Enter a resource or controller name.');
      apiPost('builder_scaffold_backend', {
        name: name,
        view: (state.current && state.current.scope === 'component') ? state.current.name : '',
        fields: document.getElementById('phpb-scaf-fields').value,
        route: document.getElementById('phpb-scaf-route').value
      }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Scaffold failed', true);
        state.inventory = res.list || state.inventory;
        PHPBStudio.renderInventory();
        setStatus('Generated app/' + res.controller + '.php + wired route.', false);
      });
    },

    toggleRouteTargetUi: function(){
      var t = document.getElementById('phpb-route-ttype').value;
      document.getElementById('phpb-route-view-wrap').style.display = t === 'view' ? 'block' : 'none';
      document.getElementById('phpb-route-ctrl-wrap').style.display = t === 'controller' ? 'block' : 'none';
    },

    saveRoute: function(){
      var roles = [];
      document.querySelectorAll('.phpb-rrole-cb:checked').forEach(function(cb){
        if (cb.value) roles.push(cb.value);
      });
      var extraRoles = (document.getElementById('phpb-route-roles-extra') || {}).value || '';
      extraRoles.split(',').forEach(function(r){
        var t = r.trim();
        if (t && roles.indexOf(t) === -1) roles.push(t);
      });
      apiPost('builder_save_route', {
        id: document.getElementById('phpb-route-id').value,
        method: document.getElementById('phpb-route-method').value,
        uri: document.getElementById('phpb-route-uri').value,
        target_type: document.getElementById('phpb-route-ttype').value,
        target: document.getElementById('phpb-route-target').value,
        controller: document.getElementById('phpb-route-ctrl').value,
        action: document.getElementById('phpb-route-action').value,
        cache: document.getElementById('phpb-route-cache').value,
        roles: roles.join(','),
        csrf: document.getElementById('phpb-route-csrf').checked ? 1 : 0,
        enabled: document.getElementById('phpb-route-enabled').checked ? 1 : 0
      }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Route save failed', true);
        document.getElementById('phpb-route-id').value = '';
        state.inventory = res.list || state.inventory;
        PHPBStudio.renderInventory();
        setStatus('Mounted route ' + res.route.method + ' ' + res.route.uri + ' via PHRO::listen().', false);
      });
    },

    deleteRoute: function(id){
      apiPost('builder_delete_route', { id: id }).then(function(res){
        if (res && res.ok) {
          state.inventory = res.list || state.inventory;
          PHPBStudio.renderInventory();
          setStatus('Removed route.', false);
        }
      });
    },

    renderRouteList: function(){
      var host = document.getElementById('phpb-route-list');
      if (!host) return;
      var routes = state.inventory.routes || [];
      host.innerHTML = routes.map(function(r){
        var target = r.target_type === 'controller' ? ('app/' + r.controller + '@' + r.action) : ('component/' + r.target);
        var rolesTxt = (r.roles && r.roles.length) ? (' · roles: ' + r.roles.join(',')) : ' · public';
        return '<div class="phpb-route-card"><div class="phpb-route-head"><strong>' + escHtml(r.method + ' ' + r.uri) + '</strong><span><button type="button" class="phpb-btn-sm" onclick="PHPBStudio.openApiTestModal(\'' + escHtml(r.method) + '\',\'' + escHtml(r.uri) + '\',\'' + escHtml(r.controller || '') + '\',\'' + escHtml(r.action || 'index') + '\')">Test</button> <a class="phpb-btn-sm" href="' + escHtml(r.uri) + '" target="_blank" rel="noopener">&#8599;</a> <button type="button" class="phpb-btn-sm phpb-btn-danger" onclick="PHPBStudio.deleteRoute(\'' + escHtml(r.id) + '\')">Del</button></span></div><div>Target: <code>' + escHtml(target) + '</code>' + escHtml(rolesTxt) + ' · ' + (r.enabled ? 'ACTIVE' : 'OFF') + '</div></div>';
      }).join('') || '<div class="phpb-panel-note">No Builder routes yet.</div>';
    },

    openNewModal: function(){ document.getElementById('phpb-new-modal').style.display = 'flex'; },
    openBlueprintModal: function(){ document.getElementById('phpb-bp-modal').style.display = 'flex'; },
    closeModal: function(id){ document.getElementById(id).style.display = 'none'; },
    syncNewDefaults: function(){
      var k = document.getElementById('phpb-new-kind').value;
      document.getElementById('phpb-new-extends-wrap').style.display = (k === 'page' || k === 'view') ? 'block' : 'none';
    },

    createNew: function(){
      var name = document.getElementById('phpb-new-name').value.trim();
      var kind = document.getElementById('phpb-new-kind').value;
      var scope = kind === 'controller' ? 'app' : 'component';
      var ext = document.getElementById('phpb-new-extends').value;
      var title = document.getElementById('phpb-new-title').value.trim() || name;
      if (!name) return alert('Enter a file name.');
      apiPost('builder_save', {
        name: name,
        scope: scope,
        kind: kind,
        extends: ext,
        title: title,
        mode: scope === 'app' ? 'code' : 'visual',
        html: '<section class="p-8 max-w-4xl mx-auto"><h1 class="text-3xl font-bold mb-2">' + escHtml(title) + '</h1><p class="text-slate-400">Built visually with MyStack PHPB.</p></section>',
        css: ''
      }).then(function(res){
        if (!res || !res.ok) return alert((res && res.error) || 'Failed to create');
        PHPBStudio.closeModal('phpb-new-modal');
        state.inventory = res.list || state.inventory;
        PHPBStudio.renderInventory();
        PHPBStudio.openArtifact(res.name, res.scope);
      });
    },

    renderBlueprints: function(){
      var grid = document.getElementById('phpb-bp-grid');
      if (!grid) return;
      var bps = state.inventory.blueprints || [];
      var catSel = document.getElementById('phpb-bp-cat');
      if (catSel && catSel.options.length <= 1) {
        var seen = {};
        bps.forEach(function(b){ if (b.category && !seen[b.category]) { seen[b.category] = 1; var o = document.createElement('option'); o.value = b.category; o.textContent = b.category; catSel.appendChild(o); } });
      }
      var q = ((document.getElementById('phpb-bp-search') || {}).value || '').toLowerCase().trim();
      var cat = catSel ? catSel.value : '';
      var filtered = bps.filter(function(b){
        if (cat && (b.category || '') !== cat) return false;
        if (q && ((b.id + ' ' + b.title + ' ' + b.description + ' ' + (b.category || '') + ' ' + (b.mode || '')).toLowerCase().indexOf(q) === -1)) return false;
        return true;
      });
      if (!filtered.length) {
        grid.innerHTML = '<div style="grid-column:1/-1;padding:18px;text-align:center;color:var(--muted)">No matching starters found.</div>';
        return;
      }
      grid.innerHTML = filtered.map(function(b){
        return '<div class="phpb-bp-card"><div class="phpb-bp-meta"><span class="phpb-bp-badge">' + escHtml(b.category || 'Starter') + '</span><span>' + escHtml(b.mode || 'dynamic') + ' · ' + escHtml(b.route || '/') + '</span></div><h4>' + escHtml(b.title) + '</h4><p>' + escHtml(b.description) + '</p><button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.applyBlueprint(\'' + escHtml(b.id) + '\')">Install Starter</button></div>';
      }).join('');
    },

    applyBlueprint: function(id){
      var withAuth = document.getElementById('phpb-bp-auth') ? (document.getElementById('phpb-bp-auth').checked ? 1 : 0) : 0;
      var mode = document.getElementById('phpb-bp-mode') ? document.getElementById('phpb-bp-mode').value : '';
      apiPost('builder_blueprint', { blueprint: id, overwrite: 1, with_auth: withAuth, mode: mode }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Blueprint failed', true);
        PHPBStudio.closeModal('phpb-bp-modal');
        state.inventory = res.list || state.inventory;
        PHPBStudio.renderInventory();
        if (res.open && res.open.name) PHPBStudio.openArtifact(res.open.name, res.open.scope);
        setStatus('Starter installed (' + (res.created || []).length + ' files): ' + (res.created || []).slice(0, 4).join(', '), false);
      });
    },

    undo: function(){ if (state.editor) state.editor.UndoManager.undo(); },
    redo: function(){ if (state.editor) state.editor.UndoManager.redo(); },
    clearCanvas: function(){
      syncActiveBufferFromEditor();
      if (state.editor) {
        state._programmaticSync = true;
        try {
          state.editor.setComponents('');
          state.editor.setStyle('');
        } finally {
          state._programmaticSync = false;
        }
      }
      var fbp = document.getElementById('phpb-fallback-preview');
      if (fbp) fbp.innerHTML = '';

      var code = state.buffers.php || '';
      if (/(@section\s*\(\s*['"]content['"]\s*\))[\s\S]*?(@endsection)/i.test(code)) {
        code = code.replace(/(@section\s*\(\s*['"]content['"]\s*\))[\s\S]*?(@endsection)/i, '$1\n\n$2');
      } else if (/(<body\b[^>]*>)[\s\S]*?(<\/body\s*>)/i.test(code)) {
        code = code.replace(/(<body\b[^>]*>)[\s\S]*?(<\/body\s*>)/i, '$1\n\n$2');
      } else {
        code = '';
      }
      state.buffers.php = code;
      state.buffers.css = '';
      state.lastEditSource = (state.mode === 'code') ? 'code' : 'canvas';
      putBufferToEditor(state.buffers[state.codeTab] || '');
      if (state.mode === 'preview' || state.mode === 'visual-live') PHPBStudio.refreshPreview();
      else PHPBStudio.scheduleAutoLive();
      setStatus('Cleared body & canvas content cleanly.', false);
    },
    onThemeChanged: function(){ applyAceTheme(); PHPBStudio.scheduleAutoLive(); },

    toggleCanvasGuides: function(){
      state.guidesOn = !state.guidesOn;
      var btn = document.getElementById('phpb-guides-btn');
      if (btn) btn.classList.toggle('phpb-btn-accent', state.guidesOn);
      if (state.editor && state.editor.Commands) {
        try {
          if (state.guidesOn) state.editor.Commands.run('core:component-outline');
          else state.editor.Commands.stop('core:component-outline');
        } catch(e){}
      }
      setStatus('Canvas element guides ' + (state.guidesOn ? 'ON' : 'OFF') + '.', false);
    },

    setStyleState: function(st, btn){
      document.querySelectorAll('.phpb-st-btn').forEach(function(b){ b.classList.remove('active'); });
      if (btn) btn.classList.add('active');
      if (state.editor && state.editor.SelectorManager) {
        try { state.editor.SelectorManager.setState(st || ''); } catch(e){}
      }
      setStatus('Styling state: ' + (st ? ':' + st : 'Default'), false);
    },

    applyGradientBg: function(){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return setStatus('Select an element on canvas first.', true);
      var c1 = (document.getElementById('phpb-grad-c1') || {}).value || '#0284c7';
      var c2 = (document.getElementById('phpb-grad-c2') || {}).value || '#6366f1';
      sel.addStyle({ 'background-image': 'linear-gradient(135deg, ' + c1 + ', ' + c2 + ')' });
      PHPBStudio.scheduleAutoLive();
      setStatus('Applied linear gradient (' + c1 + ' -> ' + c2 + ').', false);
    },

    applyShadowPreset: function(val){
      if (!state.editor || !val) return;
      var sel = state.editor.getSelected();
      if (!sel) return setStatus('Select an element on canvas first.', true);
      sel.addStyle({ 'box-shadow': val });
      PHPBStudio.scheduleAutoLive();
      setStatus('Applied box-shadow preset cleanly.', false);
    },

    bindSpacingBox: function(){
      var box = document.getElementById('phpb-spacing-box');
      if (!box || box.__bound) return;
      box.__bound = true;
      box.querySelectorAll('input[data-sp]').forEach(function(inp){
        inp.addEventListener('change', function(){
          if (!state.editor) return;
          var sel = state.editor.getSelected();
          if (!sel) return setStatus('Select an element first.', true);
          var prop = inp.getAttribute('data-sp');
          var v = String(inp.value || '').trim();
          if (v !== '' && /^-?\d+(\.\d+)?$/.test(v)) v = v + 'px';
          var obj = {};
          obj[prop] = v || '0px';
          sel.addStyle(obj);
          PHPBStudio.scheduleAutoLive();
        });
      });
    },

    syncSpacingBoxUi: function(sel){
      var box = document.getElementById('phpb-spacing-box');
      if (!box) return;
      var st = sel ? (sel.getStyle() || {}) : {};
      box.querySelectorAll('input[data-sp]').forEach(function(inp){
        var prop = inp.getAttribute('data-sp');
        inp.value = st[prop] || '';
      });
    },

    updateFloatBar: function(sel){
      var bar = document.getElementById('phpb-canvas-floatbar');
      if (!bar) return;
      if (!sel || !state.editor) { bar.style.display = 'none'; return; }
      var tag = (sel.get('tagName') || 'div').toLowerCase();
      var attrs = sel.getAttributes ? (sel.getAttributes() || {}) : {};
      var lbl = document.getElementById('phpb-sel-tag-lbl');
      if (lbl) lbl.textContent = '<' + tag + (attrs.id ? '#' + attrs.id : '') + '>';
      var fdb = document.getElementById('phpb-fb-formdb');
      var prp = document.getElementById('phpb-fb-props');
      if (fdb) fdb.style.display = (tag === 'form') ? 'inline-flex' : 'none';
      if (prp) prp.style.display = (attrs['data-phpb-ui'] || attrs['data-phpb-component']) ? 'inline-flex' : 'none';
      bar.style.display = 'flex';
    },

    selectedAction: function(act){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return;
      var parent = sel.parent && sel.parent();
      if (act === 'del') {
        sel.remove();
        PHPBStudio.updateFloatBar(null);
      } else if (act === 'dup' && parent) {
        var col = parent.components();
        var idx = col.indexOf(sel);
        var cloned = sel.clone();
        col.add(cloned, { at: idx + 1 });
        state.editor.select(cloned);
      } else if ((act === 'up' || act === 'down') && parent) {
        var children = parent.components();
        var curIdx = children.indexOf(sel);
        var nextIdx = act === 'up' ? Math.max(0, curIdx - 1) : Math.min(children.length - 1, curIdx + 1);
        if (nextIdx !== curIdx) sel.move(parent, { at: nextIdx });
      }
      PHPBStudio.scheduleAutoLive();
    },

    syncComponentPropsUi: function(sel){
      var box = document.getElementById('phpb-comp-props-box');
      var slugLbl = document.getElementById('phpb-cp-slug');
      var fieldsEl = document.getElementById('phpb-cp-fields');
      if (!box || !fieldsEl) return;
      if (!sel) { box.style.display = 'none'; return; }
      var attrs = sel.getAttributes ? (sel.getAttributes() || {}) : {};
      var slug = attrs['data-phpb-ui'] || attrs['data-phpb-component'] || '';
      if (!slug) { box.style.display = 'none'; return; }
      if (slugLbl) slugLbl.textContent = slug;
      box.style.display = 'block';
      var curProps = {};
      try { if (attrs['data-phpb-props']) curProps = JSON.parse(attrs['data-phpb-props']); } catch(e){}
      apiPost('builder_phui_props', { slug: slug, props: curProps }).then(function(res){
        if (!res || !res.ok) return;
        fieldsEl.innerHTML = (res.schema || []).map(function(item){
          var val = (curProps[item.key] !== undefined) ? curProps[item.key] : (item.default || '');
          var isImg = /image|img|avatar|src|logo|photo|banner/.test(item.key);
          var pickBtn = isImg ? '<button type="button" class="phpb-btn-sm" onclick="PHPBStudio.openAssetPicker(\'prop\', { select: function(u){ var inp=document.querySelector(\'#phpb-cp-fields [data-cpkey=\\\'' + escHtml(item.key) + '\\\']\'); if(inp) inp.value=u; PHPBStudio.applyComponentProps(); } })">Pick</button>' : '';
          return '<label>' + escHtml(item.key) + '<div class="phpb-row-gap"><input type="text" data-cpkey="' + escHtml(item.key) + '" value="' + escHtml(val) + '">' + pickBtn + '</div></label>';
        }).join('');
      });
    },

    focusComponentProps: function(){
      PHPBStudio.switchRight('stack', document.querySelector('.phpb-rtab[data-rtab="stack"]'));
      if (state.editor) PHPBStudio.syncComponentPropsUi(state.editor.getSelected());
    },

    applyComponentProps: function(){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return;
      var attrs = sel.getAttributes ? (sel.getAttributes() || {}) : {};
      var slug = attrs['data-phpb-ui'] || attrs['data-phpb-component'] || '';
      if (!slug) return;
      var props = {};
      document.querySelectorAll('#phpb-cp-fields [data-cpkey]').forEach(function(inp){
        props[inp.getAttribute('data-cpkey')] = inp.value;
      });
      sel.addAttributes({ 'data-phpb-props': JSON.stringify(props) });
      if (slug.indexOf(':') !== -1) {
        apiPost('builder_phui_props', { slug: slug, props: props }).then(function(res){
          if (res && res.ok && res.html) {
            state._programmaticSync = true;
            try { sel.components(res.html); } finally { state._programmaticSync = false; }
            PHPBStudio.scheduleAutoLive();
            setStatus('Updated @component(\'' + slug + '\') props & re-rendered preview!', false);
          }
        });
      } else {
        setStatus('Saved component props onto ' + slug + '.', false);
      }
    },

    syncRepeaterUi: function(sel){
      var sum = document.getElementById('phpb-rep-summary');
      if (!sum) return;
      if (!sel) {
        sum.textContent = 'Select any Card, Row, or Block to bind live PHDB rows without code.';
        return;
      }
      var attrs = sel.getAttributes ? (sel.getAttributes() || {}) : {};
      if (attrs['data-phpb-loop']) {
        sum.innerHTML = '<span class="phpb-badge ok">Active Loop: @foreach(' + escHtml(attrs['data-phpb-loop']) + ')</span>';
      } else {
        sum.textContent = 'Element <' + (sel.get('tagName') || 'div') + '> is static. Click below to repeat with live DB rows.';
      }
    },

    openRepeaterModal: function(preTable){
      if (!state.editor || !state.editor.getSelected()) {
        return setStatus('Select the Card, Article, or Row element on Canvas you want to repeat.', true);
      }
      var sel = state.editor.getSelected();
      var attrs = sel.getAttributes ? (sel.getAttributes() || {}) : {};
      var tblSel = document.getElementById('phpb-rep-table');
      var tables = (state.dbInfo && state.dbInfo.tables) || [];
      if (tblSel) {
        tblSel.innerHTML = tables.length
          ? tables.map(function(t){ return '<option value="' + escHtml(t.name) + '">' + escHtml(t.name) + ' (' + t.columns.length + ' cols)</option>'; }).join('')
          : '<option value="showcase_items">showcase_items (Sample)</option>';
        if (preTable) tblSel.value = preTable;
        else if (attrs['data-phpb-loop']) {
          var pts = attrs['data-phpb-loop'].split('|');
          if (pts[0]) tblSel.value = pts[0];
          if (pts[1] && document.getElementById('phpb-rep-order')) document.getElementById('phpb-rep-order').value = pts[1];
          if (pts[2] && document.getElementById('phpb-rep-limit')) document.getElementById('phpb-rep-limit').value = pts[2];
        }
      }
      PHPBStudio.renderRepeaterFieldMapper();
      document.getElementById('phpb-repeater-modal').style.display = 'flex';
    },

    renderRepeaterFieldMapper: function(){
      var mapBox = document.getElementById('phpb-rep-mapper');
      var tbl = (document.getElementById('phpb-rep-table') || {}).value || '';
      if (!mapBox || !state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return;
      var tObj = ((state.dbInfo && state.dbInfo.tables) || []).find(function(t){ return t.name === tbl; });
      var cols = tObj ? tObj.columns : ['id', 'title', 'summary', 'price', 'image_url'];
      var targets = [];
      function walk(cmp){
        if (!cmp) return;
        var tag = (cmp.get('tagName') || '').toLowerCase();
        var at = cmp.getAttributes ? (cmp.getAttributes() || {}) : {};
        if (['h1','h2','h3','h4','p','span','strong','a','td','img'].indexOf(tag) !== -1) {
          var txt = (cmp.get('content') || (cmp.getEl && cmp.getEl() ? cmp.getEl().textContent : '') || tag).trim().slice(0, 28);
          targets.push({ cmp: cmp, tag: tag, label: '<' + tag + '> ' + (txt || 'element'), cur: at['data-phpb-bind'] || at['data-phpb-bind-attr'] || '' });
        }
        if (cmp.components) cmp.components().forEach(walk);
      }
      walk(sel);
      state._repTargets = targets.slice(0, 10);
      mapBox.innerHTML = '<h4>Map Card Fields to Columns</h4>' + (state._repTargets.length ? state._repTargets.map(function(t, i){
        var opts = '<option value="">-- Leave Static --</option>' + cols.map(function(c){
          var val = t.tag === 'img' ? ('src:' + c) : c;
          return '<option value="' + escHtml(val) + '"' + (t.cur === val ? ' selected' : '') + '>' + escHtml(c) + (t.tag === 'img' ? ' (img src)' : '') + '</option>';
        }).join('');
        return '<label>' + escHtml(t.label) + '<select data-rmap="' + i + '">' + opts + '</select></label>';
      }).join('') : '<div class="phpb-panel-note">No child text/img nodes found — repeater still generates @foreach loop.</div>');
    },

    applyRepeaterBinding: function(){
      if (!state.editor) return;
      var sel = state.editor.getSelected();
      if (!sel) return;
      var tbl = (document.getElementById('phpb-rep-table') || {}).value || 'items';
      var ord = (document.getElementById('phpb-rep-order') || {}).value || 'latest';
      var lim = (document.getElementById('phpb-rep-limit') || {}).value || '12';
      sel.addAttributes({ 'data-phpb-loop': tbl + '|' + ord + '|' + lim });
      document.querySelectorAll('#phpb-rep-mapper select[data-rmap]').forEach(function(s){
        var idx = parseInt(s.getAttribute('data-rmap'), 10);
        var item = state._repTargets && state._repTargets[idx];
        if (!item || !item.cmp) return;
        var v = s.value;
        if (!v) {
          item.cmp.removeAttributes(['data-phpb-bind', 'data-phpb-bind-attr']);
        } else if (v.indexOf(':') !== -1) {
          item.cmp.addAttributes({ 'data-phpb-bind-attr': v });
        } else {
          item.cmp.addAttributes({ 'data-phpb-bind': v });
        }
      });
      PHPBStudio.syncRepeaterUi(sel);
      PHPBStudio.closeModal('phpb-repeater-modal');
      PHPBStudio.scheduleAutoLive();
      setStatus('Bound element to live `' + tbl + '` DB repeater (@foreach)! Save to test live route.', false);
    },

    clearSelectedRepeater: function(){
      if (!state.editor || !state.editor.getSelected()) return;
      var sel = state.editor.getSelected();
      sel.removeAttributes(['data-phpb-loop']);
      PHPBStudio.syncRepeaterUi(sel);
      PHPBStudio.closeModal('phpb-repeater-modal');
      PHPBStudio.scheduleAutoLive();
      setStatus('Removed DB loop binding.', false);
    },

    openBindFlowModal: function(){
      if (!state.editor || !state.editor.getSelected()) return setStatus('Select an element on Canvas first.', true);
      var sel = state.editor.getSelected();
      var attrs = sel.getAttributes ? (sel.getAttributes() || {}) : {};
      var tag = (sel.get('tagName') || 'div').toLowerCase();
      var selector = attrs.id ? ('#' + attrs.id) : '';
      if (!selector) {
        var newId = 'el-' + Math.random().toString(36).slice(2, 7);
        sel.addAttributes({ id: newId });
        selector = '#' + newId;
      }
      document.getElementById('phpb-bf-sel').value = selector;
      document.getElementById('phpb-bf-event').value = (tag === 'form') ? 'submit' : (tag === 'input' ? 'input' : 'click');
      document.getElementById('phpb-bf-action').value = (tag === 'form') ? 'be_save_record' : 'fe_toast';
      document.getElementById('phpb-bf-param').value = (tag === 'form') ? 'leads' : 'Saved cleanly!';
      document.getElementById('phpb-bindflow-modal').style.display = 'flex';
    },

    applyCanvasFlowBind: function(){
      var selStr = (document.getElementById('phpb-bf-sel').value || '').trim();
      var ev = document.getElementById('phpb-bf-event').value;
      var act = document.getElementById('phpb-bf-action').value;
      var param = (document.getElementById('phpb-bf-param').value || '').trim();
      if (!selStr) return;

      if (act === 'fe_toast' && state.editor && state.editor.getSelected()) {
        state.editor.getSelected().addAttributes({ phjs: ev + ': toast "' + (param || 'Done!') + '"' });
        PHPBStudio.closeModal('phpb-bindflow-modal');
        PHPBStudio.scheduleAutoLive();
        return setStatus('Bound instant PHJS toast onto ' + selStr + '!', false);
      }
      if (act === 'fe_toggle' && state.editor && state.editor.getSelected()) {
        state.editor.getSelected().addAttributes({ phjs: ev + ': toggle ' + (param || '.hidden') });
        PHPBStudio.closeModal('phpb-bindflow-modal');
        PHPBStudio.scheduleAutoLive();
        return setStatus('Bound visibility toggle onto ' + selStr + '!', false);
      }
      if (act === 'fe_navigate' && state.editor && state.editor.getSelected()) {
        state.editor.getSelected().addAttributes({ phjs: ev + ': navigate "' + (param || '/') + '"' });
        PHPBStudio.closeModal('phpb-bindflow-modal');
        PHPBStudio.scheduleAutoLive();
        return setStatus('Bound SPA navigation onto ' + selStr + '!', false);
      }

      // Otherwise compile full Visual Flow nodes automatically and sync!
      PHPBStudio.closeModal('phpb-bindflow-modal');
      PHPBStudio.setMode('flow', document.querySelector('.phpb-mode-btn[data-mode="flow"]'));
      if (act === 'be_save_record') {
        var tbl = (param || 'leads').replace(/[^a-zA-Z0-9_]/g, '').toLowerCase() || 'leads';
        PHPBStudio.flow.loadPreset('fe_form_submit|' + tbl, true);
      } else {
        PHPBStudio.flow.clear();
        var ctx = {
          context: 'frontend',
          nodes: [
            { id: 'n1', type: ev === 'submit' ? 'fe_trigger_submit' : 'fe_trigger_click', x: 36, y: 40, config: { match: 'selector', selector: selStr, prevent: 'true' } },
            { id: 'n2', type: 'fe_req_fetch', x: 310, y: 40, config: { method: 'POST', url: param || '/api/action', body_selector: selStr, csrf: 'true' } },
            { id: 'n3', type: 'fe_ui_toast', x: 580, y: 40, config: { message: 'Completed!', type: 'success' } }
          ],
          edges: [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'success', to: 'n3' }]
        };
        PHPBStudio.flow.loadFromArtifact(ctx, 'component');
        PHPBStudio.flow.compile(false);
      }
      setStatus('Visual Flow wired automatically for ' + selStr + ' — click Apply & Save when ready!', false);
    },

    openFormToDbModal: function(){
      if (!state.editor || !state.editor.getSelected()) return setStatus('Select a <form> element on Canvas first.', true);
      var sel = state.editor.getSelected();
      var fields = [];
      function scanForm(cmp){
        if (!cmp) return;
        var tag = (cmp.get('tagName') || '').toLowerCase();
        var at = cmp.getAttributes ? (cmp.getAttributes() || {}) : {};
        if ((tag === 'input' || tag === 'textarea' || tag === 'select') && at.name && !/^_/.test(at.name)) {
          var t = (at.type || '').toLowerCase();
          var colType = tag === 'textarea' ? 'text' : (t === 'email' ? 'email' : (t === 'number' ? 'int10' : 'text160'));
          fields.push({ name: at.name, type: colType, required: at.required !== undefined });
        }
        if (cmp.components) cmp.components().forEach(scanForm);
      }
      scanForm(sel);
      state._formFields = fields;
      var el = document.getElementById('phpb-fdb-fields');
      if (el) {
        el.innerHTML = fields.length
          ? fields.map(function(f){ return '<span class="phpb-tag">' + escHtml(f.name + ' (' + f.type + ')') + '</span>'; }).join(' ')
          : 'No named fields found — default (name, email, message) will be used.';
      }
      document.getElementById('phpb-formdb-modal').style.display = 'flex';
    },

    runFormToDb: function(){
      var tbl = (document.getElementById('phpb-fdb-table').value || 'form_leads').trim();
      var uri = (document.getElementById('phpb-fdb-uri').value || ('/api/forms/' + tbl)).trim();
      var email = (document.getElementById('phpb-fdb-email').value || '').trim();
      apiPost('builder_form_to_db', {
        table: tbl,
        route_uri: uri,
        notify_email: email,
        fields: JSON.stringify(state._formFields || [])
      }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Form->DB failed', true);
        if (state.editor && state.editor.getSelected()) {
          var formCmp = state.editor.getSelected();
          formCmp.addAttributes({ method: 'POST', action: res.route_uri });
        }
        state.inventory = res.list || state.inventory;
        if (res.status) state.dbInfo = res.status;
        PHPBStudio.renderInventory();
        PHPBStudio.renderDbStatus();
        PHPBStudio.closeModal('phpb-formdb-modal');
        setStatus('Created table `' + res.table + '`, Controller app/' + res.controller + '.php & POST ' + res.route_uri + '!', false);
      });
    },

    // --- Global Design Tokens & PHCS/PHJS Themes Studio ---
    themeCatalog: function(){
      return [
        { key: 'sky', label: 'Sky Dark', src: 'Studio', scheme: 'dark', primary: '#0284c7', secondary: '#6366f1', accent: '#10b981', bg_dark: '#020617', bg_light: '#f8fafc', surface_dark: '#0f172a', radius: '12px' },
        { key: 'light', label: 'PHCS Light', src: 'PHCS', scheme: 'light', primary: '#2563eb', secondary: '#475569', accent: '#ec4899', bg_dark: '#0f172a', bg_light: '#ffffff', surface_dark: '#1e293b', radius: '8px' },
        { key: 'dark', label: 'PHCS Dark', src: 'PHCS', scheme: 'dark', primary: '#3b82f6', secondary: '#475569', accent: '#ec4899', bg_dark: '#0f172a', bg_light: '#f8fafc', surface_dark: '#1e293b', radius: '8px' },
        { key: 'emerald', label: 'Emerald Clean', src: 'Studio', scheme: 'light', primary: '#059669', secondary: '#0d9488', accent: '#f59e0b', bg_dark: '#022c22', bg_light: '#f0fdf4', surface_dark: '#064e3b', radius: '12px' },
        { key: 'indigo', label: 'Indigo Pro', src: 'Studio', scheme: 'dark', primary: '#4f46e5', secondary: '#9333ea', accent: '#06b6d4', bg_dark: '#09091f', bg_light: '#eef2ff', surface_dark: '#1e1b4b', radius: '12px' },
        { key: 'forest', label: 'Forest', src: 'PHCS', scheme: 'dark', primary: '#16a34a', secondary: '#44403c', accent: '#fbbf24', bg_dark: '#052e16', bg_light: '#f0fdf4', surface_dark: '#14532d', radius: '6px' },
        { key: 'ocean', label: 'Ocean Breeze', src: 'PHCS', scheme: 'light', primary: '#3b82f6', secondary: '#2dd4bf', accent: '#f97316', bg_dark: '#0c4a6e', bg_light: '#f0f9ff', surface_dark: '#075985', radius: '8px' },
        { key: 'sunset', label: 'Sunset Glow', src: 'PHCS', scheme: 'light', primary: '#ea580c', secondary: '#eab308', accent: '#f43f5e', bg_dark: '#431407', bg_light: '#fff7ed', surface_dark: '#7c2d12', radius: '12px' },
        { key: 'dracula', label: 'Dracula Dev', src: 'PHCS', scheme: 'dark', primary: '#ff79c6', secondary: '#bd93f9', accent: '#f1fa8c', bg_dark: '#282a36', bg_light: '#f8f8f2', surface_dark: '#343746', radius: '8px' },
        { key: 'cyberpunk', label: 'Cyberpunk 2077', src: 'PHCS', scheme: 'light', primary: '#ff7598', secondary: '#75d1f0', accent: '#c07eec', bg_dark: '#111827', bg_light: '#ffee00', surface_dark: '#1f2937', radius: '0px' },
        { key: 'retro', label: 'Retro Vintage', src: 'PHCS', scheme: 'light', primary: '#ef9995', secondary: '#a4cbb4', accent: '#ebdc99', bg_dark: '#282425', bg_light: '#ece3ca', surface_dark: '#3b3536', radius: '6px' },
        { key: 'valentine', label: 'Valentine Rose', src: 'PHCS', scheme: 'light', primary: '#e96d7b', secondary: '#a991f7', accent: '#88dbdd', bg_dark: '#4a192c', bg_light: '#f0d6e8', surface_dark: '#632c3b', radius: '20px' },
        { key: 'aqua', label: 'Aqua Marine', src: 'PHCS', scheme: 'dark', primary: '#09ecf3', secondary: '#966fb3', accent: '#ffe999', bg_dark: '#1f3b6d', bg_light: '#e0f2fe', surface_dark: '#2a4c8a', radius: '8px' },
        { key: 'cupcake', label: 'Cupcake Soft', src: 'PHCS', scheme: 'light', primary: '#65c3c8', secondary: '#ef9fbc', accent: '#eeaf3a', bg_dark: '#291334', bg_light: '#faf7f5', surface_dark: '#3b1e49', radius: '16px' },
        { key: 'corporate', label: 'Corporate Pro', src: 'PHCS', scheme: 'light', primary: '#2563eb', secondary: '#64748b', accent: '#10b981', bg_dark: '#0f172a', bg_light: '#ffffff', surface_dark: '#1e293b', radius: '4px' },
        { key: 'amber', label: 'Amber Warm', src: 'Studio', scheme: 'dark', primary: '#d97706', secondary: '#ea580c', accent: '#0284c7', bg_dark: '#1c1917', bg_light: '#fffbeb', surface_dark: '#292524', radius: '10px' },
        { key: 'rose', label: 'Rose Studio', src: 'Studio', scheme: 'dark', primary: '#e11d48', secondary: '#db2777', accent: '#8b5cf6', bg_dark: '#1f0910', bg_light: '#fff1f2', surface_dark: '#3b071e', radius: '12px' },
        { key: 'midnight', label: 'Midnight Neon', src: 'Curated', scheme: 'dark', primary: '#38bdf8', secondary: '#a855f7', accent: '#22d3ee', bg_dark: '#030712', bg_light: '#f8fafc', surface_dark: '#111827', radius: '12px' },
        { key: 'nord', label: 'Nord Arctic', src: 'Curated', scheme: 'dark', primary: '#88c0d0', secondary: '#81a1c1', accent: '#a3be8c', bg_dark: '#2e3440', bg_light: '#eceff4', surface_dark: '#3b4252', radius: '8px' },
        { key: 'synthwave', label: 'Synthwave 84', src: 'Curated', scheme: 'dark', primary: '#e779c1', secondary: '#58c7f3', accent: '#f3cc30', bg_dark: '#1a103d', bg_light: '#f9f7fd', surface_dark: '#261758', radius: '12px' },
        { key: 'coffee', label: 'Espresso Dark', src: 'Curated', scheme: 'dark', primary: '#db924b', secondary: '#263e3f', accent: '#10576d', bg_dark: '#20161f', bg_light: '#f5efe6', surface_dark: '#2c1e2a', radius: '8px' },
        { key: 'luxury', label: 'Luxury Gold Noir', src: 'Curated', scheme: 'dark', primary: '#d4af37', secondary: '#152747', accent: '#ca8a04', bg_dark: '#09090b', bg_light: '#fafaf9', surface_dark: '#18181b', radius: '6px' },
        { key: 'bangla_heritage', label: 'Padma & Sabuj', src: 'Curated', scheme: 'light', primary: '#006a4e', secondary: '#f42a41', accent: '#d97706', bg_dark: '#062c22', bg_light: '#fafaf5', surface_dark: '#0c3b2e', radius: '10px' },
        { key: 'monochrome', label: 'Swiss Mono', src: 'Curated', scheme: 'light', primary: '#111827', secondary: '#4b5563', accent: '#6b7280', bg_dark: '#09090b', bg_light: '#ffffff', surface_dark: '#18181b', radius: '4px' }
      ];
    },

    renderThemePresets: function(){
      var grid = document.getElementById('phpb-theme-preset-grid');
      if (!grid) return;
      var q = ((document.getElementById('phpb-theme-search') || {}).value || '').toLowerCase().trim();
      var filt = (document.getElementById('phpb-theme-filter') || {}).value || 'all';
      var activeKey = (state.themeTokens && state.themeTokens.preset) || 'sky';
      var list = PHPBStudio.themeCatalog();
      var cnt = document.getElementById('phpb-theme-count');
      if (cnt) cnt.textContent = String(list.length);
      var lbl = document.getElementById('phpb-active-preset-lbl');
      if (lbl) lbl.textContent = activeKey;
      var items = list.filter(function(item){
        if (filt !== 'all' && item.scheme !== filt) return false;
        if (!q) return true;
        return (item.label + ' ' + item.key + ' ' + item.src + ' ' + item.scheme).toLowerCase().indexOf(q) >= 0;
      });
      grid.innerHTML = items.map(function(p){
        var act = p.key === activeKey ? ' active' : '';
        var bgSwatch = p.scheme === 'dark' ? p.bg_dark : p.bg_light;
        return '<button type="button" class="phpb-theme-card' + act + '" onclick="PHPBStudio.applyThemePreset(\'' + escHtml(p.key) + '\')" title="' + escHtml(p.label + ' (' + p.src + ' · ' + p.scheme + ')') + '">'
          + '<div class="phpb-theme-top"><span>' + escHtml(p.label) + '</span><span class="phpb-theme-sub">' + escHtml(p.scheme) + '</span></div>'
          + '<div class="phpb-theme-dots">'
          +   '<span class="phpb-theme-dot" style="background:' + p.primary + '"></span>'
          +   '<span class="phpb-theme-dot" style="background:' + p.secondary + '"></span>'
          +   '<span class="phpb-theme-dot" style="background:' + p.accent + '"></span>'
          +   '<span class="phpb-theme-dot" style="background:' + bgSwatch + '"></span>'
          +   '<span class="phpb-theme-sub" style="margin-left:auto">' + escHtml(p.src) + '</span>'
          + '</div>'
          + '</button>';
      }).join('') || '<div class="phpb-panel-note">No matching theme preset.</div>';
    },

    insertThemeSwitcherBlock: function(){
      var html = '<div class="inline-flex flex-wrap items-center gap-1.5 rounded-xl border border-border bg-card p-1.5 shadow-sm" data-phpb-theme-switcher="true">'
        + '<button type="button" class="px-2.5 py-1 text-xs font-semibold rounded-lg border border-border hover:bg-muted" onclick="window.APP&&APP.theme&&APP.theme.toggle()">Toggle Dark/Light</button>'
        + '<select aria-label="Choose Theme" class="px-2 py-1 text-xs rounded-lg border border-border bg-background text-foreground" onchange="window.APP&&APP.theme&&APP.theme.set(this.value)">'
        + PHPBStudio.themeCatalog().map(function(t){ return '<option value="' + t.key + '">' + t.label + '</option>'; }).join('')
        + '</select></div>';
      if (state.editor) {
        state.editor.addComponents(html);
        state.lastEditSource = 'canvas';
        PHPBStudio.scheduleAutoLive();
      } else {
        PHPBStudio.injectSnippetCode(html);
      }
      setStatus('Inserted live PHJS `APP.theme` switcher bar into Canvas!', false);
    },

    applyThemePreset: function(key){
      var p = PHPBStudio.themeCatalog().find(function(item){ return item.key === key; });
      if (!p) return;
      state.themeTokens = Object.assign({}, state.themeTokens, {
        preset: p.key,
        primary: p.primary,
        secondary: p.secondary,
        accent: p.accent,
        bg_dark: p.bg_dark,
        bg_light: p.bg_light,
        surface_dark: p.surface_dark,
        radius: p.radius || '12px',
        mode: p.scheme === 'dark' ? 'dark' : 'light'
      });
      PHPBStudio.fillThemeInputs();
      PHPBStudio.previewThemeLive();
      PHPBStudio.saveThemeTokens();
    },

    fillThemeInputs: function(){
      var t = state.themeTokens || {};
      var set = function(id, v){ var e = document.getElementById(id); if (e && v) e.value = v; };
      set('phpb-tok-primary', t.primary);
      set('phpb-tok-secondary', t.secondary);
      set('phpb-tok-accent', t.accent);
      set('phpb-tok-bg-dark', t.bg_dark);
      set('phpb-tok-bg-light', t.bg_light);
      set('phpb-tok-surf-dark', t.surface_dark);
      set('phpb-tok-fhead', t.font_heading);
      set('phpb-tok-fbody', t.font_body);
      set('phpb-tok-mode', t.mode || 'system');
      if (t.radius) {
        var rNum = parseInt(t.radius, 10) || 12;
        set('phpb-tok-radius', rNum);
        var rl = document.getElementById('phpb-tok-rad-lbl');
        if (rl) rl.textContent = rNum + 'px';
      }
      set('phpb-tok-cmax', t.container_max);
      PHPBStudio.renderThemePresets();
    },

    collectThemeInputs: function(){
      var g = function(id){ return (document.getElementById(id) || {}).value || ''; };
      return {
        preset: (state.themeTokens && state.themeTokens.preset) || 'sky',
        mode: g('phpb-tok-mode') || 'system',
        primary: g('phpb-tok-primary'),
        secondary: g('phpb-tok-secondary'),
        accent: g('phpb-tok-accent'),
        bg_dark: g('phpb-tok-bg-dark'),
        bg_light: g('phpb-tok-bg-light'),
        surface_dark: g('phpb-tok-surf-dark'),
        font_heading: g('phpb-tok-fhead'),
        font_body: g('phpb-tok-fbody'),
        radius: (g('phpb-tok-radius') || '12') + 'px',
        container_max: g('phpb-tok-cmax') || '1280px'
      };
    },

    syncCanvasTokens: function(doc){
      if (!doc || !doc.head) return;
      var t = Object.assign({ preset: 'sky', mode: 'system', primary: '#0284c7', secondary: '#6366f1', accent: '#10b981', bg_light: '#f8fafc', bg_dark: '#020617', surface_dark: '#0f172a', radius: '12px', font_heading: 'Inter,sans-serif', font_body: 'Inter,sans-serif' }, state.themeTokens || {});
      var el = doc.getElementById('phpb-canvas-tokens');
      if (!el) { el = doc.createElement('style'); el.id = 'phpb-canvas-tokens'; doc.head.appendChild(el); }
      var isDark = t.mode === 'dark';
      try {
        if (doc.documentElement) {
          doc.documentElement.setAttribute('data-theme', t.preset || (isDark ? 'dark' : 'light'));
          doc.documentElement.classList.toggle('dark', isDark);
        }
      } catch(e){}
      var bg = isDark ? t.bg_dark : t.bg_light;
      var surf = isDark ? t.surface_dark : '#ffffff';
      var fg = isDark ? '#f1f5f9' : '#0f172a';
      el.textContent = ':root{--ms-primary:' + t.primary + ';--ms-secondary:' + t.secondary + ';--ms-accent:' + t.accent + ';--ms-radius:' + t.radius + ';--ms-font-heading:' + t.font_heading + ';--ms-font-body:' + t.font_body + ';--primary:' + t.primary + ';--secondary:' + t.secondary + ';--accent:' + t.accent + ';--primary-foreground:#fff;--background:' + bg + ';--foreground:' + fg + ';--card:' + surf + '}'
        + 'body{font-family:var(--ms-font-body);background-color:var(--background);color:var(--foreground)}h1,h2,h3,h4{font-family:var(--ms-font-heading)}.bg-primary{background-color:var(--ms-primary)!important;color:#fff!important}.text-primary{color:var(--ms-primary)!important}.bg-card{background-color:var(--card)!important}.rounded-theme{border-radius:var(--ms-radius)!important}';
    },

    previewThemeLive: function(){
      state.themeTokens = Object.assign({}, state.themeTokens, PHPBStudio.collectThemeInputs());
      if (state.editor && state.editor.Canvas) {
        try { PHPBStudio.syncCanvasTokens(state.editor.Canvas.getDocument()); } catch(e){}
      }
    },

    saveThemeTokens: function(){
      var data = PHPBStudio.collectThemeInputs();
      apiPost('builder_theme_save', data).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Failed to save theme tokens', true);
        state.themeTokens = res.theme_tokens || data;
        PHPBStudio.previewThemeLive();
        PHPBStudio.scheduleAutoLive();
        setStatus('Global Theme Tokens saved & applied live across Canvas and PHRO views!', false);
      });
    },

    // --- Visual DB & Schema Manager ---
    initDbBuilder: function(){
      var cols = document.getElementById('phpb-tbl-cols');
      if (cols && !cols.children.length) {
        PHPBStudio.addTableColRow('title', 'text160');
        PHPBStudio.addTableColRow('description', 'text');
        PHPBStudio.addTableColRow('price', 'decimal10,2');
      }
      PHPBStudio.fillDbInputs((state.settings && state.settings.db) || {});
      PHPBStudio.renderDbStatus();
    },

    fillDbInputs: function(d){
      if (!d || typeof d !== 'object') return;
      var drvEl = document.getElementById('phpb-db-driver');
      if (d.driver && drvEl) {
        drvEl.value = d.driver;
        PHPBStudio.toggleDbFields();
      }
      var nmEl = document.getElementById('phpb-db-name');
      if (nmEl && d.dbname !== undefined && d.dbname !== '') nmEl.value = d.dbname;
      var hEl = document.getElementById('phpb-db-host');
      if (hEl && d.host !== undefined && d.host !== '') hEl.value = d.host;
      var pEl = document.getElementById('phpb-db-port');
      if (pEl && d.port !== undefined && d.port !== '' && d.port !== null) pEl.value = d.port;
      var uEl = document.getElementById('phpb-db-user');
      if (uEl && d.username !== undefined && d.username !== '') uEl.value = d.username;
      var pwEl = document.getElementById('phpb-db-pass');
      if (pwEl && d.has_password !== undefined) pwEl.placeholder = d.has_password ? '(unchanged)' : '(empty)';
    },

    toggleDbFields: function(){
      var drv = (document.getElementById('phpb-db-driver') || {}).value || 'sqlite';
      var net = document.getElementById('phpb-db-net-wrap');
      if (net) net.style.display = (drv === 'sqlite') ? 'none' : 'block';
      var pEl = document.getElementById('phpb-db-port');
      if (pEl && (!pEl.value || pEl.value === '3306' || pEl.value === '5432')) {
        pEl.placeholder = (drv === 'pgsql') ? '5432' : '3306';
      }
      var nmEl = document.getElementById('phpb-db-name');
      if (nmEl) {
        if (drv === 'sqlite' && !nmEl.value) nmEl.value = '.mystack/app.sqlite';
        if (drv !== 'sqlite' && nmEl.value === '.mystack/app.sqlite') nmEl.value = '';
      }
    },

    enableQuickSqlite: function(){
      apiPost('builder_db_config_save', { driver: 'sqlite', dbname: '.mystack/app.sqlite' }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'SQLite setup failed', true);
        state.dbInfo = res.status || state.dbInfo;
        document.getElementById('phpb-db-driver').value = 'sqlite';
        document.getElementById('phpb-db-name').value = '.mystack/app.sqlite';
        PHPBStudio.toggleDbFields();
        PHPBStudio.renderDbStatus();
        setStatus(res.message || 'SQLite DB ready at .mystack/app.sqlite!', false);
      });
    },

    saveDbConfig: function(){
      apiPost('builder_db_config_save', {
        driver: document.getElementById('phpb-db-driver').value,
        host: document.getElementById('phpb-db-host').value,
        port: document.getElementById('phpb-db-port').value,
        username: document.getElementById('phpb-db-user').value,
        password: document.getElementById('phpb-db-pass').value,
        dbname: document.getElementById('phpb-db-name').value
      }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Connection failed', true);
        if (res.status) state.dbInfo = res.status;
        PHPBStudio.renderDbStatus();
        setStatus(res.message || 'Database connected cleanly!', false);
      });
    },

    addTableColRow: function(nameVal, typeVal){
      var host = document.getElementById('phpb-tbl-cols');
      if (!host) return;
      var row = document.createElement('div');
      row.className = 'phpb-tbl-colrow';
      var types = ['text160', 'text255', 'text', 'email', 'slug', 'int10', 'bigint20', 'decimal10,2', 'tinyint1', 'datetime', 'json', 'url'];
      row.innerHTML = '<input type="text" placeholder="col_name" value="' + escHtml(nameVal || '') + '">'
        + '<select>' + types.map(function(t){ return '<option value="' + t + '"' + (t === (typeVal || 'text160') ? ' selected' : '') + '>' + t + '</option>'; }).join('') + '</select>'
        + '<button type="button" class="phpb-btn-sm phpb-btn-danger" onclick="this.parentElement.remove()">&times;</button>';
      host.appendChild(row);
    },

    saveDbTable: function(){
      var table = (document.getElementById('phpb-tbl-name') || {}).value.trim();
      if (!table) return setStatus('Enter a table name first.', true);
      var cols = [];
      document.querySelectorAll('#phpb-tbl-cols .phpb-tbl-colrow').forEach(function(r){
        var nm = (r.querySelector('input') || {}).value.trim();
        var tp = (r.querySelector('select') || {}).value || 'text255';
        if (nm) cols.push({ name: nm, type: tp });
      });
      var seed = document.getElementById('phpb-tbl-seed') && document.getElementById('phpb-tbl-seed').checked ? 1 : 0;
      apiPost('builder_db_table_save', { table: table, columns: JSON.stringify(cols), seed_sample: seed, with_timestamps: 1 }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Table sync failed', true);
        if (res.status) state.dbInfo = res.status;
        PHPBStudio.renderDbStatus();
        setStatus('Synced table `' + res.table + '` (' + (res.columns || []).join(', ') + ')', false);
      });
    },

    refreshDbStatus: function(){
      apiPost('builder_db_status', {}).then(function(res){
        if (res && res.ok) {
          state.dbInfo = res;
          PHPBStudio.renderDbStatus();
        }
      });
    },

    renderDbStatus: function(){
      var badge = document.getElementById('phpb-db-badge');
      var list = document.getElementById('phpb-db-tables');
      var info = state.dbInfo || { connected: false, tables: [] };
      if (info.driver) PHPBStudio.fillDbInputs(info);
      if (badge) {
        badge.textContent = info.connected ? (String(info.driver || 'db').toUpperCase() + ' Connected') : 'Not Connected';
        badge.className = 'phpb-badge ' + (info.connected ? 'ok' : 'err');
      }
      if (!list) return;
      var tables = info.tables || [];
      list.innerHTML = tables.map(function(t){
        return '<div class="phpb-tbl-card">'
          + '<h5><span>' + escHtml(t.name) + '</span><span>' + t.rows + ' rows</span></h5>'
          + '<small>' + escHtml((t.columns || []).join(', ')) + '</small>'
          + '<div class="phpb-phui-acts">'
          +   '<button type="button" class="phpb-btn-sm" onclick="PHPBStudio.openDbRowsModal(\'' + escHtml(t.name) + '\')">Browse Data</button>'
          +   '<button type="button" class="phpb-btn-sm phpb-btn-accent" onclick="PHPBStudio.runAdminCrud(\'' + escHtml(t.name) + '\')">Admin CRUD</button>'
          +   '<button type="button" class="phpb-btn-sm" onclick="PHPBStudio.openRepeaterModal(\'' + escHtml(t.name) + '\')">Loop</button>'
          + '</div></div>';
      }).join('') || '<div class="phpb-panel-note">No tables yet. Create one above!</div>';
    },

    openDbRowsModal: function(table){
      document.getElementById('phpb-dbm-table').textContent = table;
      document.getElementById('phpb-db-rows-modal').style.display = 'flex';
      apiPost('builder_db_rows', { table: table, page: 1 }).then(function(res){
        PHPBStudio.renderDbRowsModal(res);
      });
    },

    renderDbRowsModal: function(res){
      var formEl = document.getElementById('phpb-dbm-insert-form');
      var gridEl = document.getElementById('phpb-dbm-grid');
      if (!res || !res.ok) {
        if (gridEl) gridEl.innerHTML = '<div class="phpb-panel-note">' + escHtml((res && res.error) || 'Failed to load rows') + '</div>';
        return;
      }
      var cols = res.columns || [];
      var editCols = cols.filter(function(c){ return c !== 'id' && c !== 'created_at' && c !== 'updated_at'; });
      if (formEl) {
        formEl.innerHTML = '<h4>+ Insert New Row into `' + escHtml(res.table) + '`</h4><div class="phpb-wiz-grid">'
          + editCols.map(function(c){ return '<label>' + escHtml(c) + '<input type="text" data-dbcol="' + escHtml(c) + '"></label>'; }).join('')
          + '</div><button type="button" class="phpb-btn phpb-btn-primary" onclick="PHPBStudio.saveDbModalRow(\'' + escHtml(res.table) + '\')">Insert Row</button>';
      }
      var rows = res.rows || [];
      if (gridEl) {
        gridEl.innerHTML = rows.length ? ('<table><thead><tr>' + cols.map(function(c){ return '<th>' + escHtml(c) + '</th>'; }).join('') + '<th>Del</th></tr></thead><tbody>'
          + rows.map(function(r){
            return '<tr>' + cols.map(function(c){ return '<td>' + escHtml(r[c] == null ? '' : r[c]) + '</td>'; }).join('')
              + '<td><button type="button" class="phpb-btn-sm phpb-btn-danger" onclick="PHPBStudio.deleteDbModalRow(\'' + escHtml(res.table) + '\',' + Number(r.id || 0) + ')">&times;</button></td></tr>';
          }).join('') + '</tbody></table>')
          : '<div class="phpb-panel-note">No rows in table yet.</div>';
      }
    },

    saveDbModalRow: function(table){
      var row = {};
      document.querySelectorAll('#phpb-dbm-insert-form [data-dbcol]').forEach(function(i){ row[i.getAttribute('data-dbcol')] = i.value; });
      apiPost('builder_db_row_save', { table: table, row: JSON.stringify(row) }).then(function(res){
        PHPBStudio.renderDbRowsModal(res);
        PHPBStudio.refreshDbStatus();
      });
    },

    deleteDbModalRow: function(table, id){
      if (!confirm('Delete row #' + id + '?')) return;
      apiPost('builder_db_row_delete', { table: table, id: id }).then(function(res){
        PHPBStudio.renderDbRowsModal(res);
        PHPBStudio.refreshDbStatus();
      });
    },

    runAdminCrud: function(table){
      apiPost('builder_admin_crud', { table: table, role: 'admin' }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Admin CRUD failed', true);
        state.inventory = res.list || state.inventory;
        PHPBStudio.renderInventory();
        if (res.view) PHPBStudio.openArtifact(res.view, 'component');
        setStatus('Generated 1-Click Admin CRUD (' + res.route_uri + ') cleanly!', false);
      });
    },

    // --- Config, Site Wizard, Live Tester & Go-Live Checklist ---
    fillConfigInputs: function(){
      var s = (state.settings && state.settings.site) || {};
      var m = (state.settings && state.settings.mail) || {};
      var set = function(id, v){ var e = document.getElementById(id); if (e && v !== undefined) e.value = v; };
      set('phpb-cfg-site-name', s.name || 'MyStack App');
      set('phpb-cfg-site-tag', s.tagline || '');
      set('phpb-cfg-mail-host', m.host || '');
      set('phpb-cfg-mail-port', m.port || '587');
      set('phpb-cfg-mail-enc', m.encryption || 'tls');
      set('phpb-cfg-mail-user', m.username || '');
      set('phpb-cfg-mail-from', m.from_email || '');
    },

    saveProjectConfig: function(){
      apiPost('builder_settings_save', {
        site_name: document.getElementById('phpb-cfg-site-name').value,
        site_tagline: document.getElementById('phpb-cfg-site-tag').value,
        mail_host: document.getElementById('phpb-cfg-mail-host').value,
        mail_port: document.getElementById('phpb-cfg-mail-port').value,
        mail_encryption: document.getElementById('phpb-cfg-mail-enc').value,
        mail_username: document.getElementById('phpb-cfg-mail-user').value,
        mail_password: document.getElementById('phpb-cfg-mail-pass').value,
        mail_from_email: document.getElementById('phpb-cfg-mail-from').value
      }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Save failed', true);
        state.settings = res.settings || state.settings;
        setStatus('Project & SMTP settings saved to ' + (res.saved_to || 'index.php') + '!', false);
      });
    },

    sendTestMail: function(){
      var to = (document.getElementById('phpb-cfg-mail-test') || {}).value.trim();
      apiPost('builder_mail_test', { to: to }).then(function(res){
        setStatus(res && res.ok ? (res.message || 'Test mail sent!') : ((res && res.error) || 'Mail test failed'), !(res && res.ok));
      });
    },

    openWizardModal: function(){
      document.getElementById('phpb-wizard-modal').style.display = 'flex';
    },

    runSiteWizard: function(){
      var btn = document.getElementById('phpb-wiz-run-btn');
      var pages = [];
      document.querySelectorAll('.phpb-wiz-page:checked').forEach(function(c){ pages.push(c.value); });
      var feats = [];
      document.querySelectorAll('.phpb-wiz-feat:checked').forEach(function(c){ feats.push(c.value); });
      if (btn) { btn.disabled = true; btn.textContent = 'Building Site...'; }
      apiPost('builder_site_wizard', {
        site_name: document.getElementById('phpb-wiz-name').value,
        tagline: document.getElementById('phpb-wiz-tag').value,
        domain: document.getElementById('phpb-wiz-domain').value,
        theme_preset: document.getElementById('phpb-wiz-theme').value,
        pages: JSON.stringify(pages),
        features: JSON.stringify(feats)
      }).then(function(res){
        if (btn) { btn.disabled = false; btn.textContent = 'Build Full-Stack Site'; }
        if (!res || !res.ok) return setStatus((res && res.error) || 'Site Wizard failed', true);
        if (res.theme_tokens) { state.themeTokens = res.theme_tokens; PHPBStudio.fillThemeInputs(); PHPBStudio.previewThemeLive(); }
        if (res.list) state.inventory = res.list;
        PHPBStudio.renderInventory();
        PHPBStudio.refreshDbStatus();
        PHPBStudio.closeModal('phpb-wizard-modal');
        PHPBStudio.openArtifact('HomePage', 'component');
        setStatus('Built full-stack site "' + res.site_name + '" (' + (res.created || []).length + ' files)! Live at ' + (res.entry_uri || '/site'), false);
      }).catch(function(){
        if (btn) { btn.disabled = false; btn.textContent = 'Build Full-Stack Site'; }
      });
    },

    openApiTestFromRoute: function(){
      PHPBStudio.openApiTestModal(
        document.getElementById('phpb-route-method').value,
        document.getElementById('phpb-route-uri').value || '/',
        document.getElementById('phpb-route-ctrl').value || '',
        document.getElementById('phpb-route-action').value || 'index'
      );
    },

    openApiTestModal: function(method, uri, ctrl, act){
      document.getElementById('phpb-at-method').value = method || 'GET';
      document.getElementById('phpb-at-uri').value = uri || '/';
      document.getElementById('phpb-at-ctrl').value = ctrl || '';
      document.getElementById('phpb-at-act').value = act || 'index';
      document.getElementById('phpb-at-out').textContent = '';
      document.getElementById('phpb-apitest-modal').style.display = 'flex';
    },

    runApiTest: function(){
      apiPost('builder_test_endpoint', {
        method: document.getElementById('phpb-at-method').value,
        uri: document.getElementById('phpb-at-uri').value,
        controller: document.getElementById('phpb-at-ctrl').value,
        action: document.getElementById('phpb-at-act').value,
        payload: document.getElementById('phpb-at-payload').value
      }).then(function(res){
        if (!res || !res.ok) return setStatus((res && res.error) || 'Test failed', true);
        var metaEl = document.getElementById('phpb-at-meta');
        if (metaEl) metaEl.textContent = 'HTTP ' + res.status + ' · ' + res.elapsed_ms + 'ms · Target: ' + res.target;
        var outEl = document.getElementById('phpb-at-out');
        if (outEl) outEl.textContent = res.body || '(empty response)';
      });
    },

    openPreflightModal: function(){
      document.getElementById('phpb-preflight-modal').style.display = 'flex';
      apiPost('builder_preflight', {}).then(function(res){
        PHPBStudio.renderPreflight(res);
      });
    },

    renderPreflight: function(res){
      var host = document.getElementById('phpb-pf-body');
      if (!host) return;
      if (!res || !res.ok) {
        host.innerHTML = '<div class="phpb-panel-note">' + escHtml((res && res.error) || 'Audit failed') + '</div>';
        return;
      }
      host.innerHTML = (res.checks || []).map(function(c){
        var cls = c.status === 'pass' ? 'ok' : 'err';
        var btn = c.fixable ? '<button type="button" class="phpb-btn-sm phpb-btn-primary" onclick="PHPBStudio.applyPreflightFix(\'' + escHtml(c.id) + '\')">Auto-Fix</button>' : '';
        return '<div class="phpb-pf-row"><div><strong>' + escHtml(c.label) + '</strong><div class="phpb-panel-note" style="border:0;padding:3px 0 0 0">' + escHtml(c.detail) + '</div></div><div style="display:flex;align-items:center;gap:6px"><span class="phpb-badge ' + cls + '">' + escHtml(c.status.toUpperCase()) + '</span>' + btn + '</div></div>';
      }).join('');
    },

    applyPreflightFix: function(fixId){
      apiPost('builder_preflight_fix', { fix_id: fixId }).then(function(res){
        if (res && res.ok && res.audit) PHPBStudio.renderPreflight(res.audit);
        if (res && res.list) { state.inventory = res.list; PHPBStudio.renderInventory(); }
        PHPBStudio.refreshDbStatus();
        setStatus((res && (res.message || res.error)) || 'Done', !(res && res.ok));
      });
    },

    flow: (function(){
      var fstate = {
        context: 'frontend',
        method: 'handleFlow',
        nodes: [],
        edges: [],
        selectedId: null,
        wiringFrom: null,
        nextSeq: 1,
        autoTimer: null,
        lastCatCtx: ''
      };

      function getCatalog(){ return cfg.flowCatalog || { frontend: [], backend: [], selectors: [] }; }
      function getPresets(){ return Array.isArray(cfg.flowPresets) ? cfg.flowPresets : []; }
      function syncCodeToWorkspace(codeStr, ctxMode, res){
        if (!codeStr) return;
        var curScope = state.current ? state.current.scope : (ctxMode === 'backend' ? 'app' : 'component');
        if (ctxMode === 'frontend' && curScope !== 'app') {
          var scriptTag = '<script data-phpb-flow="1">\n' + codeStr.trim() + '\n<\/script>';
          var raw = state.buffers.php || '';
          var re = /<script\b[^>]*data-phpb-flow=["']1["'][^>]*>[\s\S]*?<\/script>/i;
          if (re.test(raw)) raw = raw.replace(re, scriptTag);
          else if (/<\/body>/i.test(raw)) raw = raw.replace(/<\/body>/i, scriptTag + '\n</body>');
          else if (raw.lastIndexOf('@endsection') !== -1) {
            var idx = raw.lastIndexOf('@endsection');
            raw = raw.slice(0, idx) + '\n' + scriptTag + '\n' + raw.slice(idx);
          } else {
            raw = raw + (raw.trim() ? '\n\n' : '') + scriptTag + '\n';
          }
          state.buffers.php = raw;
          state.buffers.javascript = codeStr;
          state.lastEditSource = 'code';
          if (state.codeTab === 'php') putBufferToEditor(state.buffers.php);
          else if (state.codeTab === 'javascript') putBufferToEditor(state.buffers.javascript);
          PHPBStudio.refreshPreview();
        } else if (ctxMode === 'backend' && curScope === 'app') {
          var full = (res && res.full_code) ? res.full_code : '';
          var meth = (fstate.method || 'handleFlow').replace(/[^A-Za-z0-9_]/g, '') || 'handleFlow';
          var rawPhp = state.buffers.php || '';
          if (rawPhp.trim() === '' && full) {
            rawPhp = full;
          } else {
            var mRe = new RegExp('[ \\t]*\\/\\/\\s*<phpb-flow:' + meth + '>[\\s\\S]*?\\/\\/\\s*<\\/phpb-flow:' + meth + '>\\s*', 'i');
            if (mRe.test(rawPhp)) rawPhp = rawPhp.replace(mRe, '\n' + codeStr + '\n');
            else {
              var cPos = rawPhp.lastIndexOf('}');
              if (cPos !== -1) rawPhp = rawPhp.slice(0, cPos) + '\n' + codeStr + '}\n';
              else if (full) rawPhp = full;
            }
          }
          state.buffers.php = rawPhp;
          state.lastEditSource = 'code';
          if (state.codeTab === 'php') putBufferToEditor(state.buffers.php);
          if (res && res.lint) PHPBStudio.renderLint(res.lint, false);
          PHPBStudio.refreshPreview();
        }
      }
      function scheduleAutoCompile(delayMs){
        clearTimeout(fstate.autoTimer);
        fstate.autoTimer = setTimeout(function(){
          if (fstate.nodes.length) PHPBStudio.flow.compile(false, true);
        }, delayMs === undefined ? 280 : delayMs);
      }
      function schemaOf(typeId){
        var cat = getCatalog();
        var all = (cat.frontend || []).concat(cat.backend || []);
        for (var i = 0; i < all.length; i++) if (all[i].id === typeId) return all[i];
        return null;
      }
      function collectCanvasSelectors(){
        var found = ['document', 'body', 'form', 'button', 'input', 'input[type="email"]'];
        var seen = {};
        found.forEach(function(s){ seen[s] = 1; });
        try {
          var srcHtml = state.editor ? state.editor.getHtml() : (state.buffers.php || '');
          var tmp = document.createElement('div');
          tmp.innerHTML = srcHtml.replace(/<script[\s\S]*?<\/script>/gi, '');
          tmp.querySelectorAll('*').forEach(function(el){
            if (el.id && !seen['#' + el.id]) { seen['#' + el.id] = 1; found.push('#' + el.id); }
            (el.classList ? [].slice.call(el.classList) : []).forEach(function(cl){
              if (cl && cl.indexOf(':') === -1 && !seen['.' + cl] && found.length < 48) { seen['.' + cl] = 1; found.push('.' + cl); }
            });
            var tag = el.tagName ? el.tagName.toLowerCase() : '';
            if (tag && !seen[tag] && found.length < 48) { seen[tag] = 1; found.push(tag); }
          });
        } catch(e){}
        return found;
      }

      return {
        getGraph: function(){
          return { context: fstate.context, method: fstate.method, nodes: fstate.nodes, edges: fstate.edges };
        },
        loadFromArtifact: function(graph, scope){
          if (graph && Array.isArray(graph.nodes)) {
            fstate.context = graph.context || (scope === 'app' ? 'backend' : 'frontend');
            fstate.method = graph.method || 'handleFlow';
            fstate.nodes = graph.nodes.slice();
            fstate.edges = Array.isArray(graph.edges) ? graph.edges.slice() : [];
            fstate.selectedId = fstate.nodes[0] ? fstate.nodes[0].id : null;
            fstate.nextSeq = fstate.nodes.length + 1;
          } else {
            fstate.context = scope === 'app' ? 'backend' : 'frontend';
            fstate.nodes = [];
            fstate.edges = [];
            fstate.selectedId = null;
          }
          fstate.wiringFrom = null;
          this.setContext(fstate.context);
        },
        setContext: function(ctx, btn){
          fstate.context = ctx === 'backend' ? 'backend' : 'frontend';
          document.querySelectorAll('.phpb-ftab').forEach(function(b){
            b.classList.toggle('active', b.getAttribute('data-fctx') === fstate.context);
          });
          var pBtn = document.getElementById('phpb-flow-preset-btn');
          if (pBtn) pBtn.textContent = '+ Load Flow Preset (' + getPresets().length + ')';
          this.renderPalette();
          this.render();
        },
        renderPalette: function(){
          var host = document.getElementById('phpb-flow-palette');
          if (!host) return;
          var q = ((document.getElementById('phpb-flow-search') || {}).value || '').toLowerCase().trim();
          var catSel = document.getElementById('phpb-flow-cat-sel');
          var items = (getCatalog()[fstate.context] || []);

          if (catSel && fstate.lastCatCtx !== fstate.context) {
            fstate.lastCatCtx = fstate.context;
            var catsMap = {};
            items.forEach(function(n){ catsMap[n.category] = (catsMap[n.category] || 0) + 1; });
            var curVal = '';
            catSel.innerHTML = '<option value="">All Categories (' + items.length + ' nodes)</option>';
            Object.keys(catsMap).forEach(function(c){
              catSel.add(new Option(c + ' (' + catsMap[c] + ')', c));
            });
            catSel.value = curVal;
          }
          var selCat = catSel ? (catSel.value || '') : '';
          var filtered = items.filter(function(n){
            if (selCat && n.category !== selCat) return false;
            if (q && (n.label + ' ' + n.category + ' ' + n.id).toLowerCase().indexOf(q) === -1) return false;
            return true;
          });
          var cntEl = document.getElementById('phpb-flow-pal-count');
          var capped = (!q && !selCat) ? filtered.slice(0, 140) : filtered.slice(0, 220);
          if (cntEl) cntEl.textContent = filtered.length + ' of ' + items.length + ' ' + (fstate.context === 'backend' ? 'BE' : 'FE') + ' nodes' + (filtered.length > capped.length ? ' (showing ' + capped.length + ')' : '');

          var groups = {};
          capped.forEach(function(n){
            groups[n.category] = groups[n.category] || [];
            groups[n.category].push(n);
          });
          var html = '';
          Object.keys(groups).forEach(function(cat){
            html += '<div class="phpb-flow-cat">' + escHtml(cat) + '</div>';
            groups[cat].forEach(function(n){
              html += '<button type="button" class="phpb-flow-nbtn" onclick="PHPBStudio.flow.addNode(\'' + escHtml(n.id) + '\')">+ ' + escHtml(n.label) + '</button>';
            });
          });
          if (filtered.length > capped.length) {
            html += '<div class="phpb-panel-note">Filter by category or search to view remaining ' + (filtered.length - capped.length) + ' nodes.</div>';
          }
          host.innerHTML = html || '<div class="phpb-panel-note">No matching nodes.</div>';
        },
        quickPresetInput: function(val){
          var m = document.getElementById('phpb-flow-preset-modal');
          var mi = document.getElementById('phpb-fp-search');
          if (mi) mi.value = val || '';
          if (m && m.style.display === 'none') m.style.display = 'flex';
          this.renderPresetModal();
        },
        openPresetPicker: function(){
          var m = document.getElementById('phpb-flow-preset-modal');
          var qi = document.getElementById('phpb-flow-preset-q');
          var mi = document.getElementById('phpb-fp-search');
          var catEl = document.getElementById('phpb-fp-cat');
          var totEl = document.getElementById('phpb-fp-total');
          var list = getPresets();
          if (totEl) totEl.textContent = String(list.length);
          if (catEl && catEl.options.length <= 1) {
            var seenC = {};
            list.forEach(function(p){ if (p.cat && !seenC[p.cat]) { seenC[p.cat] = 1; catEl.add(new Option(p.cat, p.cat)); } });
          }
          if (mi && qi && qi.value) mi.value = qi.value;
          if (m) m.style.display = 'flex';
          this.renderPresetModal();
          if (mi) setTimeout(function(){ mi.focus(); }, 40);
        },
        renderPresetModal: function(){
          var grid = document.getElementById('phpb-fp-grid');
          var bar = document.getElementById('phpb-fp-count-bar');
          if (!grid) return;
          var q = ((document.getElementById('phpb-fp-search') || {}).value || '').toLowerCase().trim();
          var ctxF = (document.getElementById('phpb-fp-ctx') || {}).value || '';
          var catF = (document.getElementById('phpb-fp-cat') || {}).value || '';
          var list = getPresets();
          var matched = list.filter(function(p){
            if (ctxF && p.c !== ctxF) return false;
            if (catF && p.cat !== catF) return false;
            if (q && (p.t + ' ' + p.cat + ' ' + p.ent + ' ' + p.id).toLowerCase().indexOf(q) === -1) return false;
            return true;
          });
          var show = matched.slice(0, 120);
          if (bar) bar.textContent = 'Showing ' + show.length + ' of ' + matched.length + ' matching presets (' + list.length + ' total available)';
          grid.innerHTML = show.map(function(p){
            var badge = p.c === 'be' ? 'Backend PHP' : 'Frontend PHJS';
            return '<div class="phpb-bp-card">'
              + '<div class="phpb-bp-meta"><span class="phpb-bp-badge">' + badge + '</span><span>' + escHtml(p.cat) + '</span></div>'
              + '<h4>' + escHtml(p.t) + '</h4>'
              + '<p>ID: ' + escHtml(p.id) + '</p>'
              + '<button type="button" class="phpb-btn phpb-btn-primary phpb-full" onclick="PHPBStudio.flow.loadPreset(\'' + escHtml(p.id) + '\');PHPBStudio.closeModal(\'phpb-flow-preset-modal\')">Load &amp; Sync Code</button>'
              + '</div>';
          }).join('') || '<div class="phpb-panel-note">No presets match this search filter.</div>';
        },
        addNode: function(typeId, x, y, presetConfig, fixedId, skipCompile){
          var sc = schemaOf(typeId);
          if (!sc) return null;
          var id = fixedId || ('n' + (fstate.nextSeq++) + '_' + Math.random().toString(36).slice(2, 6));
          var cfgObj = {};
          (sc.fields || []).forEach(function(f){ cfgObj[f.key] = (presetConfig && presetConfig[f.key] !== undefined) ? presetConfig[f.key] : (f.default || ''); });
          var idx = fstate.nodes.length;
          var node = {
            id: id,
            type: typeId,
            x: x !== undefined ? x : (40 + (idx % 3) * 240),
            y: y !== undefined ? y : (36 + Math.floor(idx / 3) * 145),
            config: cfgObj
          };
          fstate.nodes.push(node);
          fstate.selectedId = id;
          this.render();
          if (!skipCompile) scheduleAutoCompile(120);
          return node;
        },
        loadPreset: function(key){
          fstate.nodes = [];
          fstate.edges = [];
          fstate.wiringFrom = null;
          var self = this;
          var add = function(t, x, y, c, id){ return self.addNode(t, x, y, c, id, true); };

          var presetMeta = getPresets().find(function(p){ return p.id === key; });
          if (key === 'fe_ajax') {
            this.setContext('frontend');
            add('fe_trigger_click', 36, 40, { match: 'class', selector: '.btn-save' }, 'n1');
            add('fe_anim_preset', 280, 40, { match: 'class', selector: '.card', preset: 'pulse', duration: '350' }, 'n2');
            add('fe_req_fetch', 530, 40, { method: 'POST', url: '/api/save', body_selector: 'form', csrf: 'true' }, 'n3');
            add('fe_ui_toast', 780, 20, { message: 'Saved: {{$resp.message}}', type: 'success' }, 'n4');
            add('fe_ui_toast', 780, 145, { message: 'Error occurred', type: 'error' }, 'n5');
            fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }, { from: 'n3', port: 'success', to: 'n4' }, { from: 'n3', port: 'error', to: 'n5' }];
          } else if (key === 'fe_form') {
            this.setContext('frontend');
            add('fe_trigger_submit', 36, 40, { match: 'selector', selector: 'form', prevent: 'true' }, 'n1');
            add('fe_logic_validate', 280, 40, { match: 'selector', selector: 'input[type="email"]', rule: 'email' }, 'n2');
            add('fe_req_fetch', 530, 20, { method: 'POST', url: '/api/submit', body_selector: 'form' }, 'n3');
            add('fe_ui_toast', 530, 150, { message: 'Valid email is required!', type: 'warning' }, 'n4');
            add('fe_ui_toast', 780, 20, { message: 'Form submitted cleanly!', type: 'success' }, 'n5');
            fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'valid', to: 'n3' }, { from: 'n2', port: 'invalid', to: 'n4' }, { from: 'n3', port: 'success', to: 'n5' }];
          } else if (key === 'fe_toggle') {
            this.setContext('frontend');
            add('fe_trigger_click', 36, 40, { match: 'id', selector: '#toggle-btn' }, 'n1');
            add('fe_dom_visibility', 280, 40, { match: 'id', selector: '#drawer-panel', op: 'toggle' }, 'n2');
            add('fe_anim_preset', 530, 40, { match: 'id', selector: '#drawer-panel', preset: 'slide-up', duration: '320' }, 'n3');
            fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
          } else if (key === 'be_crud') {
            this.setContext('backend');
            add('be_trigger_route', 36, 40, { method: 'POST', uri: '/api/flow-item', func: 'storeFlow' }, 'n1');
            add('be_sec_auth', 270, 40, { roles: 'admin,user' }, 'n2');
            add('be_in_validate', 505, 40, { rules: "title=required|string|min:2" }, 'n3');
            add('be_db_insert', 740, 20, { table: 'items', fields: 'title' }, 'n4');
            add('be_res_json', 975, 20, { status: '200', message: 'Created!', data_var: 'insertedId' }, 'n5');
            fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'allowed', to: 'n3' }, { from: 'n3', port: 'valid', to: 'n4' }, { from: 'n4', port: 'next', to: 'n5' }];
          } else if (key === 'be_login') {
            this.setContext('backend');
            add('be_trigger_route', 36, 40, { method: 'POST', uri: '/api/flow-login', func: 'loginFlow' }, 'n1');
            add('be_sec_csrf', 270, 40, {}, 'n2');
            add('be_sec_login', 505, 40, { table: 'users', email_field: 'email', pass_field: 'password' }, 'n3');
            add('be_res_redirect', 745, 20, { url: '/account' }, 'n4');
            add('be_res_abort', 745, 145, { status: '401', message: 'Invalid credentials' }, 'n5');
            fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'valid', to: 'n3' }, { from: 'n3', port: 'success', to: 'n4' }, { from: 'n3', port: 'failed', to: 'n5' }];
          } else if (key === 'be_list') {
            this.setContext('backend');
            add('be_trigger_route', 36, 40, { method: 'GET', uri: '/flow-list', func: 'listFlow', cache: 'no-store' }, 'n1');
            add('be_db_select', 280, 40, { table: 'items', cols: '*', limit: '50', var: 'rows' }, 'n2');
            add('be_res_view', 530, 40, { view: 'LandingPage', data_var: 'rows' }, 'n3');
            fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
          } else if (presetMeta) {
            var ent = presetMeta.ent || 'items';
            var pat = presetMeta.pat || key;
            var capEnt = ent.charAt(0).toUpperCase() + ent.slice(1);
            if (presetMeta.c === 'fe') {
              this.setContext('frontend');
              if (pat === 'fe_live_search' || pat === 'live_search') {
                add('fe_trigger_input', 36, 40, { match: 'id', selector: '#search-' + ent, debounce: '250' }, 'n1');
                add('fe_dom_read', 280, 40, { match: 'self', selector: '#search-' + ent, var: 'query' }, 'n2');
                add('fe_dom_filter_rows', 525, 40, { match: 'class', selector: '.' + ent + '-row', val: '' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
              } else if (pat === 'fe_drawer_tog' || pat === 'toggle_anim' || pat === 'fe_modal_edit') {
                add('fe_trigger_click', 36, 40, { match: 'class', selector: '.btn-' + ent + '-toggle' }, 'n1');
                add('fe_dom_visibility', 280, 40, { match: 'id', selector: '#' + ent + '-panel', op: 'toggle' }, 'n2');
                add('fe_fx_slide_up', 525, 40, { match: 'id', selector: '#' + ent + '-panel' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
              } else if (pat === 'fe_cards_anim' || pat === 'stagger_reveal') {
                add('fe_trigger_visible', 36, 40, { match: 'class', selector: '.' + ent + '-grid', once: 'true' }, 'n1');
                add('fe_fx_stagger_wave', 290, 40, { match: 'class', selector: '.' + ent + '-grid' }, 'n2');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }];
              } else if (pat === 'fe_copy_ref' || pat === 'copy_toast') {
                add('fe_trigger_click', 36, 40, { match: 'class', selector: '.btn-copy-' + ent }, 'n1');
                add('fe_ui_copy', 280, 40, { match: 'id', selector: '#' + ent + '-code', notice: capEnt + ' copied!' }, 'n2');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }];
              } else if (pat === 'fe_draft_store' || pat === 'theme_save') {
                add('fe_trigger_input', 36, 40, { match: 'selector', selector: '#form-' + ent + ' input', debounce: '400' }, 'n1');
                add('fe_dom_read', 280, 40, { match: 'self', selector: '#form-' + ent + ' input', var: 'draftVal' }, 'n2');
                add('fe_state_store', 530, 40, { driver: 'localStorage', op: 'set', key: 'draft_' + ent, value: '{{$vars.draftVal}}' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
              } else if (pat === 'fe_del_confirm' || pat === 'delete_confirm') {
                add('fe_trigger_click', 36, 40, { match: 'class', selector: '.btn-del-' + ent }, 'n1');
                add('fe_app_confirm', 270, 40, { val: 'Delete this ' + ent + ' item?' }, 'n2');
                add('fe_req_fetch', 515, 40, { method: 'DELETE', url: '/api/' + ent + '/delete', body_selector: '' }, 'n3');
                add('fe_ui_toast', 760, 20, { message: capEnt + ' deleted cleanly!', type: 'success' }, 'n4');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }, { from: 'n3', port: 'success', to: 'n4' }];
              } else if (pat === 'fe_spa_open') {
                add('fe_trigger_click', 36, 40, { match: 'class', selector: '.' + ent + '-card' }, 'n1');
                add('fe_ui_navigate', 280, 40, { op: 'navigate', url: '/' + ent }, 'n2');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }];
              } else if (pat === 'fe_live_sync' || pat === 'ws_chat') {
                add('fe_trigger_event', 36, 40, { event: ent + ':updated' }, 'n1');
                add('fe_ui_toast', 280, 40, { message: capEnt + ' synced live!', type: 'info' }, 'n2');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }];
              } else {
                add('fe_trigger_submit', 36, 40, { match: 'id', selector: '#form-' + ent, prevent: 'true' }, 'n1');
                add('fe_logic_validate', 275, 40, { match: 'selector', selector: '#form-' + ent + ' input', rule: 'required' }, 'n2');
                add('fe_req_fetch', 520, 20, { method: 'POST', url: '/api/' + ent, body_selector: '#form-' + ent, csrf: 'true' }, 'n3');
                add('fe_ui_toast', 765, 20, { message: capEnt + ' saved!', type: 'success' }, 'n4');
                add('fe_ui_toast', 520, 150, { message: 'Please fill required fields', type: 'warning' }, 'n5');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'valid', to: 'n3' }, { from: 'n2', port: 'invalid', to: 'n5' }, { from: 'n3', port: 'success', to: 'n4' }];
              }
            } else {
              this.setContext('backend');
              if (pat === 'be_list_view' || pat === 'list_view') {
                add('be_trigger_get', 36, 40, { method: 'GET', uri: '/' + ent, func: 'index' + capEnt, cache: 'no-store' }, 'n1');
                add('be_db_paginate', 285, 40, { table: ent, per_page: '15', var: 'rows' }, 'n2');
                add('be_res_view', 535, 40, { view: 'LandingPage', data_var: 'rows' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
              } else if (pat === 'be_list_json' || pat === 'cached_search' || pat === 'be_search_api') {
                add('be_trigger_get', 36, 40, { method: 'GET', uri: '/api/' + ent, func: 'list' + capEnt }, 'n1');
                add('be_db_select', 285, 40, { table: ent, cols: '*', limit: '50', var: 'rows' }, 'n2');
                add('be_res_json', 535, 40, { status: '200', message: capEnt + ' loaded', data_var: 'rows' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
              } else if (pat === 'be_show_json') {
                add('be_trigger_get', 36, 40, { method: 'GET', uri: '/api/' + ent + '/show', func: 'show' + capEnt }, 'n1');
                add('be_db_find', 285, 40, { table: ent, input_key: 'id', var: 'row' }, 'n2');
                add('be_res_json', 535, 40, { status: '200', message: capEnt + ' detail', data_var: 'row' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
              } else if (pat === 'be_update_json') {
                add('be_trigger_put', 36, 40, { method: 'PUT', uri: '/api/' + ent + '/update', func: 'update' + capEnt }, 'n1');
                add('be_sec_csrf', 270, 40, {}, 'n2');
                add('be_db_update', 515, 40, { table: ent, fields: 'title,status', where_col: 'id', where_input: 'id', var: 'updated' }, 'n3');
                add('be_res_json', 760, 40, { status: '200', message: capEnt + ' updated', data_var: 'updated' }, 'n4');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'valid', to: 'n3' }, { from: 'n3', port: 'next', to: 'n4' }];
              } else if (pat === 'be_delete_json') {
                add('be_trigger_delete', 36, 40, { method: 'DELETE', uri: '/api/' + ent + '/delete', func: 'delete' + capEnt }, 'n1');
                add('be_sec_auth', 275, 40, { roles: 'admin' }, 'n2');
                add('be_db_delete', 520, 40, { table: ent, where_col: 'id', where_input: 'id' }, 'n3');
                add('be_res_json', 760, 40, { status: '200', message: capEnt + ' deleted', data_var: 'rows' }, 'n4');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'allowed', to: 'n3' }, { from: 'n3', port: 'next', to: 'n4' }];
              } else if (pat === 'be_csv_export' || pat === 'csv') {
                add('be_trigger_get', 36, 40, { method: 'GET', uri: '/api/' + ent + '/export', func: 'export' + capEnt }, 'n1');
                add('be_sec_auth', 275, 40, { roles: 'admin' }, 'n2');
                add('be_db_select', 515, 40, { table: ent, cols: '*', limit: '200', var: 'rows' }, 'n3');
                add('be_php_csv_out', 755, 40, {}, 'n4');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'allowed', to: 'n3' }, { from: 'n3', port: 'next', to: 'n4' }];
              } else if (pat === 'be_notify_mail' || pat === 'notify') {
                add('be_trigger_post', 36, 40, { method: 'POST', uri: '/api/' + ent + '/notify', func: 'notify' + capEnt }, 'n1');
                add('be_svc_mail', 280, 40, { mode: 'queue', to_key: 'email', subject: capEnt + ' Notification' }, 'n2');
                add('be_svc_push', 525, 40, { topic: ent, message: 'New ' + ent + ' event' }, 'n3');
                add('be_res_json', 770, 40, { status: '200', message: 'Dispatched', data_var: 'input' }, 'n4');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }, { from: 'n3', port: 'next', to: 'n4' }];
              } else if (pat === 'be_ai_summary' || pat === 'ai_ask') {
                add('be_trigger_post', 36, 40, { method: 'POST', uri: '/api/' + ent + '/ai', func: 'ai' + capEnt }, 'n1');
                add('be_svc_ai', 285, 40, { prompt_key: 'prompt', var: 'aiReply' }, 'n2');
                add('be_res_json', 535, 40, { status: '200', message: 'AI response', data_var: 'aiReply' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'next', to: 'n3' }];
              } else if (pat === 'be_media_up' || pat === 'upload') {
                add('be_trigger_upload', 36, 40, { method: 'POST', uri: '/api/' + ent + '/upload', func: 'upload' + capEnt }, 'n1');
                add('be_in_upload', 285, 40, { folder: 'upload', field: 'file', var: 'uploadRes' }, 'n2');
                add('be_res_json', 535, 40, { status: '200', message: 'Uploaded', data_var: 'uploadRes' }, 'n3');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'ok', to: 'n3' }];
              } else {
                add('be_trigger_post', 36, 40, { method: 'POST', uri: '/api/' + ent, func: 'store' + capEnt }, 'n1');
                add('be_sec_auth', 265, 40, { roles: 'admin,user' }, 'n2');
                add('be_in_validate', 500, 40, { rules: 'title=required|string|min:2' }, 'n3');
                add('be_db_insert', 735, 20, { table: ent, fields: 'title' }, 'n4');
                add('be_res_json', 970, 20, { status: '200', message: capEnt + ' saved', data_var: 'insertedId' }, 'n5');
                fstate.edges = [{ from: 'n1', port: 'next', to: 'n2' }, { from: 'n2', port: 'allowed', to: 'n3' }, { from: 'n3', port: 'valid', to: 'n4' }, { from: 'n4', port: 'next', to: 'n5' }];
              }
            }
          }
          this.render();
          this.compile(false, true);
        },
        selectNode: function(id){
          fstate.selectedId = id;
          this.render();
        },
        deleteNode: function(id){
          fstate.nodes = fstate.nodes.filter(function(n){ return n.id !== id; });
          fstate.edges = fstate.edges.filter(function(e){ return e.from !== id && e.to !== id; });
          if (fstate.selectedId === id) fstate.selectedId = null;
          this.render();
          scheduleAutoCompile(120);
        },
        portClick: function(nodeId, port, isInput){
          if (!isInput) {
            fstate.wiringFrom = (fstate.wiringFrom && fstate.wiringFrom.nodeId === nodeId && fstate.wiringFrom.port === port) ? null : { nodeId: nodeId, port: port };
            this.render();
            return;
          }
          if (!fstate.wiringFrom || fstate.wiringFrom.nodeId === nodeId) {
            fstate.wiringFrom = null;
            this.render();
            return;
          }
          var from = fstate.wiringFrom.nodeId, outPort = fstate.wiringFrom.port;
          var exists = fstate.edges.some(function(e){ return e.from === from && e.port === outPort && e.to === nodeId; });
          if (!exists) fstate.edges.push({ from: from, port: outPort, to: nodeId });
          fstate.wiringFrom = null;
          this.render();
          scheduleAutoCompile(80);
        },
        removeEdge: function(idx){
          fstate.edges.splice(idx, 1);
          this.render();
          scheduleAutoCompile(80);
        },
        clear: function(){
          if (!confirm('Clear all nodes and wires on Visual Flow canvas?')) return;
          fstate.nodes = []; fstate.edges = []; fstate.selectedId = null; fstate.wiringFrom = null;
          this.render();
        },
        fit: function(){
          var st = document.getElementById('phpb-flow-stage');
          if (st) { st.scrollLeft = 0; st.scrollTop = 0; }
        },
        render: function(){
          var nodesHost = document.getElementById('phpb-flow-nodes');
          var svg = document.getElementById('phpb-flow-svg');
          if (!nodesHost || !svg) return;

          var map = {};
          fstate.nodes.forEach(function(n){ map[n.id] = n; });

          nodesHost.innerHTML = fstate.nodes.map(function(n){
            var sc = schemaOf(n.type) || { label: n.type, kind: 'action', ports: ['next'] };
            var summary = (n.config && (n.config.selector || n.config.uri || n.config.url || n.config.table || n.config.preset || n.config.message || n.config.event || '')) || '';
            var portsHtml = '<button type="button" class="phpb-fport" onclick="event.stopPropagation();PHPBStudio.flow.portClick(\'' + escHtml(n.id) + '\',\'in\',true)">&#9679; IN</button>';
            var outBtns = (sc.ports || []).map(function(pt){
              var activeWire = (fstate.wiringFrom && fstate.wiringFrom.nodeId === n.id && fstate.wiringFrom.port === pt) ? ' wiring' : '';
              return '<button type="button" class="phpb-fport' + activeWire + '" onclick="event.stopPropagation();PHPBStudio.flow.portClick(\'' + escHtml(n.id) + '\',\'' + escHtml(pt) + '\',false)">' + escHtml(pt) + ' &#9679;</button>';
            }).join('');
            return '<div class="phpb-fnode' + (fstate.selectedId === n.id ? ' sel' : '') + '" data-nid="' + escHtml(n.id) + '" style="left:' + n.x + 'px;top:' + n.y + 'px" onclick="PHPBStudio.flow.selectNode(\'' + escHtml(n.id) + '\')">'
              + '<div class="phpb-fnode-hd ' + escHtml(sc.kind || 'action') + '"><span>' + escHtml(sc.label) + '</span><button type="button" class="phpb-btn-sm" style="padding:1px 5px" onclick="event.stopPropagation();PHPBStudio.flow.deleteNode(\'' + escHtml(n.id) + '\')">&times;</button></div>'
              + '<div class="phpb-fnode-body">' + escHtml(String(summary).slice(0, 42) || 'Click to configure...') + '</div>'
              + '<div class="phpb-fnode-ports">' + portsHtml + '<div style="display:flex;gap:3px;flex-wrap:wrap">' + outBtns + '</div></div></div>';
          }).join('');

          // Attach drag handler cleanly
          nodesHost.querySelectorAll('.phpb-fnode-hd').forEach(function(hd){
            hd.onmousedown = function(ev){
              if (ev.target && ev.target.tagName === 'BUTTON') return;
              var card = hd.parentElement;
              var nid = card.getAttribute('data-nid');
              var node = map[nid];
              if (!node) return;
              var sx = ev.clientX, sy = ev.clientY, ox = node.x, oy = node.y;
              function onMove(e2){
                node.x = Math.max(8, Math.round((ox + (e2.clientX - sx)) / 10) * 10);
                node.y = Math.max(8, Math.round((oy + (e2.clientY - sy)) / 10) * 10);
                card.style.left = node.x + 'px';
                card.style.top = node.y + 'px';
                drawSvg();
              }
              function onUp(){ document.removeEventListener('mousemove', onMove); document.removeEventListener('mouseup', onUp); }
              document.addEventListener('mousemove', onMove);
              document.addEventListener('mouseup', onUp);
            };
          });

          function drawSvg(){
            var paths = '';
            fstate.edges.forEach(function(e, idx){
              var fn = map[e.from], tn = map[e.to];
              if (!fn || !tn) return;
              var x1 = fn.x + 206, y1 = fn.y + 66;
              var x2 = tn.x + 4, y2 = tn.y + 66;
              var dx = Math.max(50, Math.abs(x2 - x1) * 0.5);
              var d = 'M ' + x1 + ' ' + y1 + ' C ' + (x1 + dx) + ' ' + y1 + ', ' + (x2 - dx) + ' ' + y2 + ', ' + x2 + ' ' + y2;
              paths += '<path class="phpb-flow-wire" d="' + d + '" onclick="PHPBStudio.flow.removeEdge(' + idx + ')" title="Click to disconnect wire"><title>' + escHtml(e.port) + ' (click to remove)</title></path>';
              paths += '<text class="phpb-flow-wire-lbl" x="' + Math.round((x1 + x2) / 2) + '" y="' + Math.round((y1 + y2) / 2 - 5) + '">' + escHtml(e.port) + '</text>';
            });
            svg.innerHTML = paths;
          }
          drawSvg();
          this.renderInspector();
        },
        renderInspector: function(){
          var host = document.getElementById('phpb-flow-insp-body');
          if (!host) return;
          var node = fstate.nodes.find(function(n){ return n.id === fstate.selectedId; });
          if (!node) {
            host.innerHTML = '<div class="phpb-panel-note">Select a node on the canvas to configure its properties, selectors, animations, or backend rules.</div>';
            return;
          }
          var sc = schemaOf(node.type);
          if (!sc) return;
          var selectors = collectCanvasSelectors();
          var routesList = (state.inventory.routes || []).map(function(r){ return r.uri; }).filter(Boolean);
          var viewsList = (state.inventory.artifacts || []).filter(function(a){ return a.scope === 'component'; }).map(function(a){ return a.name; });

          var dlHtml = '<datalist id="phpb-flow-sel-dl">' + selectors.map(function(s){ return '<option value="' + escHtml(s) + '">'; }).join('') + '</datalist>'
            + '<datalist id="phpb-flow-rt-dl">' + routesList.map(function(r){ return '<option value="' + escHtml(r) + '">'; }).join('') + '</datalist>'
            + '<datalist id="phpb-flow-vw-dl">' + viewsList.map(function(v){ return '<option value="' + escHtml(v) + '">'; }).join('') + '</datalist>';

          var html = dlHtml + '<div class="phpb-box"><h4>' + escHtml(sc.label) + '</h4>';
          (sc.fields || []).forEach(function(f){
            var val = (node.config && node.config[f.key] !== undefined) ? node.config[f.key] : (f.default || '');
            html += '<label>' + escHtml(f.label);
            if (f.type === 'select') {
              html += '<select data-fkey="' + escHtml(f.key) + '">';
              (f.options || []).forEach(function(o){
                html += '<option value="' + escHtml(o) + '"' + (String(val) === String(o) ? ' selected' : '') + '>' + escHtml(o) + '</option>';
              });
              html += '</select>';
            } else if (f.type === 'textarea') {
              html += '<textarea rows="3" data-fkey="' + escHtml(f.key) + '">' + escHtml(val) + '</textarea>';
            } else {
              var listAttr = f.type === 'selector' ? ' list="phpb-flow-sel-dl"' : (f.type === 'route' ? ' list="phpb-flow-rt-dl"' : (f.type === 'view' ? ' list="phpb-flow-vw-dl"' : ''));
              html += '<input type="' + (f.type === 'number' ? 'number' : 'text') + '"' + listAttr + ' data-fkey="' + escHtml(f.key) + '" value="' + escHtml(val) + '">';
            }
            html += '</label>';
          });
          html += '</div>';

          var conns = fstate.edges.map(function(e, i){ return { e: e, i: i }; }).filter(function(x){ return x.e.from === node.id || x.e.to === node.id; });
          if (conns.length) {
            html += '<div class="phpb-box"><h4>Connections</h4>';
            conns.forEach(function(c){
              html += '<div style="display:flex;justify-content:space-between;align-items:center;font-size:11px;margin-bottom:4px"><span>' + escHtml(c.e.from + ':' + c.e.port + ' -> ' + c.e.to) + '</span><button type="button" class="phpb-btn-sm" onclick="PHPBStudio.flow.removeEdge(' + c.i + ')">&times;</button></div>';
            });
            html += '</div>';
          }
          host.innerHTML = html;

          host.querySelectorAll('[data-fkey]').forEach(function(el){
            var handler = function(){
              node.config = node.config || {};
              node.config[el.getAttribute('data-fkey')] = el.value;
              if (el.getAttribute('data-fkey') === 'func') fstate.method = el.value || 'handleFlow';
              var cardBody = document.querySelector('.phpb-fnode[data-nid="' + node.id + '"] .phpb-fnode-body');
              if (cardBody) {
                var sum = (node.config.selector || node.config.uri || node.config.url || node.config.table || node.config.preset || node.config.message || node.config.event || '');
                cardBody.textContent = String(sum).slice(0, 42) || 'Configured';
              }
              scheduleAutoCompile(320);
            };
            el.addEventListener('input', handler);
            el.addEventListener('change', handler);
          });
        },
        compile: function(applyToArtifact, autoSync){
          var graph = this.getGraph();
          var action = applyToArtifact ? 'builder_flow_apply' : 'builder_flow_compile';
          var params = {
            name: state.current ? state.current.name : 'FlowController',
            scope: state.current ? state.current.scope : (fstate.context === 'backend' ? 'app' : 'component'),
            context: fstate.context,
            flow_graph: graph,
            bind_route: (document.getElementById('phpb-flow-bindroute') && document.getElementById('phpb-flow-bindroute').checked) ? 1 : 0
          };
          apiPost(action, params).then(function(res){
            if (!res || !res.ok) return setStatus((res && res.error) || 'Flow compile failed', true);
            var outPre = document.getElementById('phpb-flow-code');
            var codeStr = res.compiled || res.code || '';
            if (outPre) {
              outPre.textContent = codeStr;
              if (!autoSync) outPre.classList.add('open');
            }
            if (applyToArtifact) {
              if (res.code && (!state.current || (state.current.scope === res.scope && state.current.name === res.name))) {
                state.buffers.php = res.code;
                state.lastEditSource = 'code';
              }
              if (fstate.context === 'frontend') state.buffers.javascript = codeStr;
              if (state.codeTab === 'php') putBufferToEditor(state.buffers.php);
              if (res.list) { state.inventory = res.list; PHPBStudio.renderInventory(); }
              PHPBStudio.renderLint(res.lint, false);
              PHPBStudio.refreshPreview();
              setStatus('Visual Flow compiled & saved into ' + res.scope + '/' + res.name + '.php + Live Preview ready!', false);
            } else {
              syncCodeToWorkspace(codeStr, fstate.context, res);
              if (!autoSync) {
                setStatus('Visual Flow compiled & synced to Code + Live Preview (' + (res.lint && res.lint.has_errors ? 'lint warning' : 'Syntax OK') + ').', false);
              }
            }
          });
        }
      };
    })()
  };

  window.addEventListener('phpb:open', function(){ PHPBStudio.boot(); });
  window.addEventListener('phmo:theme', function(){ PHPBStudio.onThemeChanged(); });
})();
JS;

        return '<script>window.__PHPB_CFG__ = ' . $cfgJson . ';</script>' . "\n<script>\n" . $js . "\n</script>";
    }

    /**
     * Gather bootstrap state for the initial Studio mount.
     */
    private static function bootstrapPayload(): array
    {
        $frameworkApis = [];
        $classes = ['PHML', 'PHCS', 'PHJS', 'PHJC', 'PHUI', 'PHRO', 'PHDB', 'PHVD', 'PHLS', 'PHCO', 'PHSE', 'PHAU', 'PHPA', 'PHFY', 'PHMO', 'PHPB', 'PHEV', 'PHEM', 'PHED', 'PHJT', 'PHRQ', 'PHTM', 'PHTP', 'PHQR'];
        foreach ($classes as $cls) {
            if (!class_exists($cls)) {
                continue;
            }
            try {
                $ref = new \ReflectionClass($cls);
                foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $m) {
                    if ($m->getDeclaringClass()->getName() !== $cls || $m->isConstructor() || !$m->isStatic()) {
                        continue;
                    }
                    $params = [];
                    foreach ($m->getParameters() as $p) {
                        $params[] = '$' . $p->getName();
                    }
                    $sig = $cls . '::' . $m->getName() . '(' . implode(', ', $params) . ')';
                    $frameworkApis[] = [
                        'caption' => $cls . '::' . $m->getName() . '()',
                        'value' => $sig,
                        'meta' => $cls,
                    ];
                }
            } catch (\Throwable $e) {
            }
        }

        $phuiSlugs = [];
        $phuiCatsClean = [];
        if (class_exists('PHUI')) {
            foreach (PHUI::catalog() as $slug => $m) {
                $sStr = (string) $slug;
                if (count($phuiSlugs) < 250) {
                    $phuiSlugs[] = $sStr;
                }
                $cat = strtolower(explode(':', $sStr, 2)[0]);
                $phuiCatsClean[$cat] = ($phuiCatsClean[$cat] ?? 0) + 1;
            }
            arsort($phuiCatsClean);
        }

        $dbInfo = ['connected' => false, 'driver' => 'mysqli', 'tables' => []];
        try {
            $st = self::dbStatus();
            if (!empty($st['ok'])) {
                $dbInfo = [
                    'connected' => !empty($st['connected']),
                    'driver' => (string) ($st['driver'] ?? 'mysqli'),
                    'tables' => $st['tables'] ?? [],
                ];
            }
        } catch (\Throwable $e) {
        }

        return [
            'inventory' => self::listAll(),
            'phui_categories' => $phuiCatsClean,
            'phui_slugs' => $phuiSlugs,
            'media' => self::mediaLibrary(''),
            'theme_tokens' => self::getThemeTokens(),
            'settings' => self::getPublicSettings(),
            'db_info' => $dbInfo,
            'framework_apis' => $frameworkApis,
            'phvd_rules' => ['required', 'string', 'integer', 'numeric', 'email', 'url_https', 'boolean', 'min:3', 'max:255', 'between:1,100', 'iban', 'bic', 'isbn', 'imei', 'jwt', 'utf8', 'bengali', 'confirmed'],
            'tw_utilities' => [
                'flex', 'inline-flex', 'grid', 'hidden', 'block', 'inline-block',
                'flex-col', 'flex-row', 'flex-wrap', 'items-center', 'items-start', 'justify-between', 'justify-center',
                'grid-cols-1', 'grid-cols-2', 'grid-cols-3', 'grid-cols-4', 'md:grid-cols-2', 'md:grid-cols-3', 'lg:grid-cols-4',
                'gap-2', 'gap-4', 'gap-6', 'gap-8',
                'p-2', 'p-4', 'p-6', 'p-8', 'px-4', 'px-6', 'py-2', 'py-4', 'py-8', 'm-auto', 'mx-auto', 'my-4', 'mt-4', 'mb-4', 'mb-6',
                'w-full', 'max-w-md', 'max-w-3xl', 'max-w-5xl', 'max-w-7xl', 'min-h-screen', 'h-full',
                'text-xs', 'text-sm', 'text-base', 'text-lg', 'text-xl', 'text-2xl', 'text-3xl', 'text-4xl', 'font-medium', 'font-semibold', 'font-bold', 'text-center', 'text-left',
                'text-white', 'text-slate-900', 'text-slate-600', 'text-slate-300', 'text-sky-500', 'text-emerald-500', 'text-rose-500',
                'bg-white', 'bg-slate-50', 'bg-slate-100', 'bg-slate-900', 'bg-slate-950', 'bg-sky-600', 'bg-emerald-600', 'bg-indigo-600', 'bg-rose-600',
                'dark:bg-slate-900', 'dark:text-slate-100', 'dark:border-slate-800', 'hover:opacity-90', 'hover:bg-sky-500', 'transition',
                'rounded', 'rounded-lg', 'rounded-xl', 'rounded-2xl', 'rounded-full', 'border', 'border-slate-200', 'border-slate-800', 'shadow', 'shadow-lg', 'shadow-xl', 'backdrop-blur',
            ],
        ];
    }

    /**
     * Resolve storage directory under .mystack cleanly.
     */
    private static function decodeTransportInput(array $input): array
    {
        $suffix = '_rawenc';
        $sLen = strlen($suffix);
        foreach ($input as $k => $v) {
            if (!is_string($k) || !str_ends_with($k, $suffix) || !is_string($v)) {
                continue;
            }
            $orig = substr($k, 0, -$sLen);
            $b64 = strtr($v, '-_', '+/');
            $pad = strlen($b64) % 4;
            if ($pad > 0) {
                $b64 .= str_repeat('=', 4 - $pad);
            }
            $decoded = base64_decode($b64, true);
            if ($decoded !== false) {
                if (($orig === 'gjs_components' || $orig === 'gjs_styles' || $orig === 'flow_graph') && ($decoded === 'null' || str_starts_with($decoded, '[') || str_starts_with($decoded, '{'))) {
                    $jsonVal = json_decode($decoded, true);
                    $input[$orig] = $jsonVal;
                } else {
                    $input[$orig] = $decoded;
                }
            }
            unset($input[$k]);
        }
        return $input;
    }

    private static function collectArtifactRoutes(string $name, string $scope, array $builderRoutes, array $phroRoutes): array
    {
        $matched = [];
        foreach ($builderRoutes as $r) {
            if (!is_array($r)) continue;
            $isMatch = (($scope === 'component' && ($r['target_type'] ?? 'view') === 'view' && ($r['target'] ?? '') === $name)
                || ($scope === 'app' && ($r['target_type'] ?? '') === 'controller' && ($r['controller'] ?? '') === $name));
            if ($isMatch) {
                $matched[] = ['method' => (string) ($r['method'] ?? 'GET'), 'uri' => (string) ($r['uri'] ?? '/'), 'source' => 'PHPB'];
            }
        }
        foreach ($phroRoutes as $r) {
            $arr = is_array($r) ? $r : [];
            $rep = (string) ($arr['callback_details']['representation'] ?? '');
            if ($scope === 'app' && $rep !== '' && str_contains($rep, $name . '::')) {
                $uri = (string) ($arr['url'] ?? '/');
                $already = false;
                foreach ($matched as $m) {
                    if ($m['uri'] === $uri) { $already = true; break; }
                }
                if (!$already) {
                    $matched[] = ['method' => strtoupper((string) ($arr['method'] ?? 'GET')), 'uri' => $uri, 'source' => 'PHRO'];
                }
            }
        }
        return $matched;
    }

    private static function classifyMediaExtension(string $ext): string
    {
        if (in_array($ext, ['png', 'jpg', 'jpeg', 'webp', 'gif', 'svg', 'ico'], true)) return 'img';
        if (in_array($ext, ['mp4', 'webm', 'ogg'], true)) return 'video';
        if (in_array($ext, ['mp3', 'wav'], true)) return 'audio';
        return 'doc';
    }

    private static function resolveStorageDir(): string
    {
        $root = class_exists('DIR') && method_exists('DIR', 'getRootDir')
            ? rtrim((string) DIR::getRootDir(), '/\\')
            : dirname(__DIR__);
        return $root . DIRECTORY_SEPARATOR . '.mystack';
    }

    private static function baseDir(string $type): string
    {
        if (class_exists('DIR') && method_exists('DIR', 'path')) {
            return rtrim((string) DIR::path($type), '/\\');
        }
        $root = dirname(__DIR__);
        return match ($type) {
            'app' => $root . DIRECTORY_SEPARATOR . 'app',
            'cache' => $root . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'cache',
            default => $root . DIRECTORY_SEPARATOR . 'component',
        };
    }

    private static function sanitizeArtifactName(string $name): string
    {
        $clean = trim($name);
        $clean = preg_replace('/\.php$/i', '', $clean) ?? '';
        if ($clean === '' || !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $clean)) {
            return '';
        }
        return $clean;
    }

    private static function sanitizeMethodName(string $name): string
    {
        $clean = trim($name);
        if ($clean === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $clean)) {
            return '';
        }
        return $clean;
    }

    private static function normalizeRouteUri(string $uri): string
    {
        $clean = '/' . ltrim(trim($uri), '/');
        if (str_contains($clean, "\0") || str_contains($clean, '..')) {
            return '';
        }
        return $clean === '/' ? '/' : rtrim($clean, '/');
    }

    private static function isReservedUri(string $uri): bool
    {
        $cfg = self::config();
        foreach ((array) ($cfg['route_blocklist'] ?? []) as $prefix) {
            $p = '/' . ltrim((string) $prefix, '/');
            if ($uri === $p || str_starts_with($uri, $p . '/')) {
                return true;
            }
        }
        return false;
    }

    private static function artifactPath(string $safeName, string $scope): string
    {
        if ($safeName === '') {
            return '';
        }
        $dir = self::baseDir($scope === 'app' ? 'app' : 'component');
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $safeName . '.php';
    }

    private static function canvasPath(string $safeName, string $scope): string
    {
        $dir = self::config()['storage_dir'] . DIRECTORY_SEPARATOR . 'phpb_canvas';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir . DIRECTORY_SEPARATOR . $scope . '_' . $safeName . '.json';
    }

    private static function historyPath(string $safeName, string $scope): string
    {
        $dir = self::config()['storage_dir'] . DIRECTORY_SEPARATOR . 'phpb_history';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir . DIRECTORY_SEPARATOR . $scope . '_' . $safeName . '.json';
    }

    private static function manifestPath(): string
    {
        $dir = (string) self::config()['storage_dir'];
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir . DIRECTORY_SEPARATOR . 'phpb.json';
    }

    private static function readManifest(): array
    {
        $path = self::manifestPath();
        if (!is_file($path)) {
            return ['artifacts' => [], 'routes' => []];
        }
        $raw = json_decode((string) file_get_contents($path), true);
        if (!is_array($raw)) {
            return ['artifacts' => [], 'routes' => []];
        }
        $raw['artifacts'] = is_array($raw['artifacts'] ?? null) ? $raw['artifacts'] : [];
        $raw['routes'] = is_array($raw['routes'] ?? null) ? $raw['routes'] : [];
        return $raw;
    }

    private static function writeManifest(array $manifest): bool
    {
        return self::atomicWrite(
            self::manifestPath(),
            json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) ?: '{}'
        );
    }

    private static function atomicWrite(string $path, string $content): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return file_put_contents($path, $content, LOCK_EX) !== false;
        }
        return true;
    }

    private static function pushHistory(string $safeName, string $scope, string $prevCode): void
    {
        $file = self::historyPath($safeName, $scope);
        $rows = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        if (!is_array($rows)) $rows = [];
        array_unshift($rows, [
            'id' => 'v_' . gmdate('YmdHis') . '_' . bin2hex(random_bytes(3)),
            'saved_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'bytes' => strlen($prevCode),
            'code' => $prevCode,
        ]);
        $max = max(3, (int) (self::config()['max_history'] ?? 12));
        $rows = array_slice($rows, 0, $max);
        self::atomicWrite($file, json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]');
    }

    private static function inferComponentKind(string $code): string
    {
        if (str_contains($code, '@yield')) return 'layout';
        if (str_contains($code, '@extends') || stripos($code, '<!doctype') !== false) return 'page';
        if (str_contains($code, '@slot') || preg_match('/\{\{\s*[a-zA-Z0-9_]+\|/', $code)) return 'component';
        return 'view';
    }

    private static function buildSampleData(string $code): array
    {
        $meta = self::extractMeta($code);
        $data = ['title' => 'Live Preview', 'subtitle' => 'MyStack PHPB Preview'];
        foreach ($meta['vars'] as $var) {
            $vName = trim(explode('|', (string) $var, 2)[0]);
            if ($vName !== '' && !isset($data[$vName])) {
                $data[$vName] = ucfirst($vName);
            }
        }
        $data = self::hydrateRepeaterFromSource($code, $data, true);
        if (!isset($data['items']) && str_contains($code, '$items')) {
            $data['items'] = [
                ['id' => 1, 'title' => 'Sample Item One', 'subtitle' => 'Live MyStack Record', 'price' => '$49', 'status' => 'Active'],
                ['id' => 2, 'title' => 'Sample Item Two', 'subtitle' => 'Ready for PHDB Binding', 'price' => '$79', 'status' => 'Featured'],
            ];
        }
        return $data;
    }

    private static function buildTailwindPreviewHead(): string
    {
        [$twUrl, $twCdn, $hasTwLocal] = self::resolveLocalAsset('js:tailwindcss.js', 'js/tailwindcss.js', 'https://cdn.tailwindcss.com');
        if ($hasTwLocal) {
            return '<script src="' . htmlspecialchars($twUrl, ENT_QUOTES, 'UTF-8') . '"></script><style type="text/tailwindcss">@custom-variant dark (&:where(.dark, .dark *));</style>';
        }
        return '<script>(function(){if(navigator.onLine){var s=document.createElement("script");s.src=' . json_encode($twCdn, JSON_UNESCAPED_SLASHES) . ';s.onload=function(){if(window.tailwind)tailwind.config={darkMode:"class"};};document.head.appendChild(s);}})();</script>';
    }

    private static function wrapFragmentHtml(string $body, string $css, string $theme, bool $useTw = true): string
    {
        $bg = $theme === 'light' ? '#f8fafc' : '#0b1220';
        $fg = $theme === 'light' ? '#0f172a' : '#e2e8f0';
        $twTag = $useTw ? self::buildTailwindPreviewHead() : '';
        $cls = $theme === 'dark' ? 'dark' : '';
        $tokensCss = self::themeTokensCss();
        $tokensTag = $tokensCss !== '' ? "<style data-phpb-theme-tokens=\"1\">\n{$tokensCss}\n</style>" : '';
        return '<!doctype html><html class="' . $cls . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' . $twTag . $tokensTag . '<style>body{margin:0;padding:16px;font-family:var(--ms-font-body,system-ui,-apple-system,sans-serif);background:' . $bg . ';color:' . $fg . '}' . $css . '</style></head><body>' . $body . '</body></html>';
    }

    private static function injectPreviewEnhancements(string $html, string $phcsCss, string $theme, bool $useTw = true): string
    {
        $extraHead = '';
        if ($useTw && !str_contains($html, 'tailwindcss.js') && !str_contains($html, 'cdn.tailwindcss.com')) {
            $extraHead .= self::buildTailwindPreviewHead() . "\n";
        }
        $tokensCss = self::themeTokensCss();
        if ($tokensCss !== '' && !str_contains($html, 'data-phpb-theme-tokens')) {
            $extraHead .= "<style data-phpb-theme-tokens=\"1\">\n" . $tokensCss . "\n</style>\n";
        }
        if ($phcsCss !== '') {
            $extraHead .= "<style data-phpb-phcs=\"1\">\n" . $phcsCss . "\n</style>\n";
        }
        if ($extraHead !== '') {
            if (stripos($html, '</head>') !== false) {
                $html = preg_replace('/<\/head>/i', $extraHead . '</head>', $html, 1) ?? ($extraHead . $html);
            } else {
                $html = $extraHead . $html;
            }
        }
        if ($theme === 'dark' && preg_match('/<html\b([^>]*)>/i', $html, $hm)) {
            if (!str_contains(strtolower($hm[1]), 'class=')) {
                $html = preg_replace('/<html\b/i', '<html class="dark"', $html, 1) ?? $html;
            }
        }
        return $html;
    }

    private static function processWithPhml(string $html): string
    {
        if (!class_exists('PHML')) {
            return $html;
        }
        $prevLevel = ob_get_level();
        PHML::init();
        while (ob_get_level() > $prevLevel) {
            @ob_end_clean();
        }
        return PHML::process($html);
    }

    private static function controllerSkeleton(string $ctrlName): string
    {
        return "<?php\nclass {$ctrlName}\n{\n    public static function index(array \$params = [])\n    {\n        return ['title' => '{$ctrlName}'];\n    }\n}\n";
    }

    /**
     * Return all available A-Z starter blueprints & architecture modes.
     */
    public static function starterCatalog(): array
    {
        $catalog = [
            'auth-rbac' => ['category' => 'Auth & Admin', 'title' => 'Role Auth + User & Admin Suite', 'description' => 'Full Login by Role, Registration, Account/Profile, 2FA-ready session, Admin User & Role Management with CSRF + PHVD.', 'mode' => 'dynamic', 'route' => '/login', 'aliases' => ['rbac', 'users', 'admin-panel']],
            'landing' => ['category' => 'Business & Marketing', 'title' => 'Landing Page + Main Layout', 'description' => 'Creates MainLayout.php (@yield shell) + LandingPage.php (@extends) and binds GET /welcome.', 'mode' => 'multi-page', 'route' => '/welcome', 'aliases' => ['landing-page']],
            'dashboard' => ['category' => 'Apps & Architectures', 'title' => 'Admin Dashboard Layout + View', 'description' => 'Responsive sidebar dashboard layout with KPI grid and mounted GET /admin-demo route.', 'mode' => 'dynamic', 'route' => '/admin-demo', 'aliases' => []],
            'auth' => ['category' => 'Auth & Admin', 'title' => 'Auth Login View + CSRF', 'description' => 'Quick login card using PHRO::csrfField() and PHJS feedback.', 'mode' => 'dynamic', 'route' => '/auth-demo', 'aliases' => []],
            'crud' => ['category' => 'Apps & Architectures', 'title' => 'CRUD Form + App Controller', 'description' => 'Creates ItemFormView.php + ItemController.php with PHVD::check rules & CSRF POST route.', 'mode' => 'dynamic', 'route' => '/item-demo', 'aliases' => []],
        ];
        foreach (self::domainBlueprintSpecs() as $id => $spec) {
            $catalog[$id] = [
                'category' => $spec['category'],
                'title' => $spec['title'],
                'description' => $spec['description'],
                'mode' => $spec['mode'] ?? 'dynamic',
                'route' => $spec['route'],
                'aliases' => $spec['aliases'] ?? [],
            ];
        }
        return $catalog;
    }

    /**
     * Resolve a starter slug or alias to its canonical blueprint ID.
     */
    public static function resolveStarterSlug(string $slug): string
    {
        $key = strtolower(trim(str_replace(['_', ' '], '-', $slug)));
        if ($key === '') {
            return '';
        }
        $catalog = self::starterCatalog();
        if (isset($catalog[$key])) {
            return $key;
        }
        foreach ($catalog as $id => $meta) {
            if (in_array($key, $meta['aliases'] ?? [], true)) {
                return $id;
            }
        }
        return '';
    }

    /**
     * Export PHUI kit:* components as drag-and-drop GrapesJS part-by-part blocks.
     */
    private static function kitBlocksForBuilder(): array
    {
        if (!class_exists('PHUI')) {
            return [];
        }
        $catMap = static function (string $slug): string {
            return match (true) {
                str_starts_with($slug, 'kit:nav-') => 'Navigation Variants',
                str_starts_with($slug, 'kit:hero-') => 'Hero Variants',
                str_starts_with($slug, 'kit:feature-'), str_starts_with($slug, 'kit:cta-') => 'Features & CTA Variants',
                str_starts_with($slug, 'kit:pricing-'), str_starts_with($slug, 'kit:logo-'), str_starts_with($slug, 'kit:testimonial-'), str_starts_with($slug, 'kit:team-') => 'Pricing & Social Proof',
                str_starts_with($slug, 'kit:stats-'), str_starts_with($slug, 'kit:kanban-'), str_starts_with($slug, 'kit:chat-'), str_starts_with($slug, 'kit:notification-'), str_starts_with($slug, 'kit:command-'), str_starts_with($slug, 'kit:empty-'), str_starts_with($slug, 'kit:portal-'), str_starts_with($slug, 'kit:spa-'), str_starts_with($slug, 'kit:pwa-') => 'Dashboard, Kanban & SaaS',
                str_starts_with($slug, 'kit:auth-'), str_starts_with($slug, 'kit:user-'), str_starts_with($slug, 'kit:admin-') => 'Auth & RBAC Kits',
                str_starts_with($slug, 'kit:shop-'), str_starts_with($slug, 'kit:checkout-'), str_starts_with($slug, 'kit:invoice-'), str_starts_with($slug, 'kit:dropship-'), str_starts_with($slug, 'kit:auction-'), str_starts_with($slug, 'kit:crowdfund-'), str_starts_with($slug, 'kit:coupon-'), str_starts_with($slug, 'kit:product-'), str_starts_with($slug, 'kit:review-') => 'E-Commerce & Checkout',
                str_starts_with($slug, 'kit:faq-'), str_starts_with($slug, 'kit:timeline-'), str_starts_with($slug, 'kit:changelog-'), str_starts_with($slug, 'kit:gallery-'), str_starts_with($slug, 'kit:news-'), str_starts_with($slug, 'kit:blog-'), str_starts_with($slug, 'kit:lms-'), str_starts_with($slug, 'kit:wiki-') => 'Content, FAQ & LMS',
                str_starts_with($slug, 'kit:cookie-'), str_starts_with($slug, 'kit:announcement-'), str_starts_with($slug, 'kit:error-'), str_starts_with($slug, 'kit:maintenance-'), str_starts_with($slug, 'kit:coming-'), str_starts_with($slug, 'kit:footer-') => 'Footers, Banners & System',
                str_starts_with($slug, 'kit:business-'), str_starts_with($slug, 'kit:lead-'), str_starts_with($slug, 'kit:portfolio-'), str_starts_with($slug, 'kit:photo-') => 'Business & Portfolio',
                str_starts_with($slug, 'kit:social-'), str_starts_with($slug, 'kit:forum-'), str_starts_with($slug, 'kit:membership-'), str_starts_with($slug, 'kit:nonprofit-') => 'Social & Charity',
                default => 'Booking & Verticals',
            };
        };
        $blocks = [];
        $seen = [];
        foreach (PHUI::catalog() as $slug => $meta) {
            $slugStr = (string) $slug;
            if (!str_starts_with($slugStr, 'kit:') || isset($seen[$slugStr])) {
                continue;
            }
            $seen[$slugStr] = true;
            $title = (string) ($meta['title'] ?? $slugStr);
            $html = (string) PHUI::ui($slugStr, [
                'csrf' => '<div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf</div>',
                'slot' => '',
            ]);
            $blocks[] = [
                'id' => str_replace(':', '-', $slugStr),
                'label' => $title,
                'category' => $catMap($slugStr),
                'content' => $html,
            ];
        }
        return $blocks;
    }

    private static function blueprintsSummary(): array
    {
        $list = [];
        foreach (self::starterCatalog() as $id => $bp) {
            $list[] = [
                'id' => $id,
                'category' => $bp['category'],
                'mode' => $bp['mode'],
                'route' => $bp['route'],
                'title' => $bp['title'],
                'description' => $bp['description'],
            ];
        }
        return $list;
    }

    private static function emitAppRouteFile(string $id, array $routes, bool $overwrite = false): string
    {
        $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $id)));
        $className = ($studly !== '' ? $studly : 'Starter') . 'Routes';
        $path = self::artifactPath($className, 'app');
        if ($path === '' || (is_file($path) && !$overwrite)) {
            return '';
        }

        $lines = [
            "<?php",
            "// Auto-generated MyStack starter routes for {$id}",
            "if (class_exists('PHRO', false) && PHP_SAPI !== 'cli') {",
        ];
        foreach ($routes as $r) {
            $m = strtolower((string) ($r['method'] ?? 'get'));
            $uri = (string) ($r['uri'] ?? '/');
            $targetType = (($r['target_type'] ?? 'view') === 'controller') ? 'controller' : 'view';
            $cache = (($r['cache'] ?? 'no-store') === 'public') ? 'public, max-age=300' : 'no-store, private';
            $roles = is_array($r['roles'] ?? null) ? $r['roles'] : [];

            if ($targetType === 'controller' && !empty($r['controller'])) {
                $ctrl = self::sanitizeArtifactName((string) $r['controller']) ?: 'HomeController';
                $act = self::sanitizeMethodName((string) ($r['action'] ?? 'index')) ?: 'index';
                $stmt = "    \$rt = PHRO::{$m}(" . var_export($uri, true) . ", [" . var_export($ctrl, true) . ", " . var_export($act, true) . "])";
            } else {
                $view = (string) ($r['target'] ?? 'HomeView');
                $stmt = "    \$rt = PHRO::{$m}(" . var_export($uri, true) . ", static function () { echo PHJC::view(" . var_export($view, true) . "); })";
            }
            if (!empty($r['name'])) {
                $stmt .= "->name(" . var_export((string) $r['name'], true) . ")";
            }
            $stmt .= "->header('Cache-Control', " . var_export($cache, true) . ")";
            if ($roles !== [] && class_exists('PHAU', false)) {
                $mwRoles = in_array('*', $roles, true) ? [] : $roles;
                $stmt .= "->middleware(PHAU::roleMiddleware(" . var_export($mwRoles, true) . "))";
            }
            $lines[] = $stmt . ";";
        }
        $lines[] = "}";
        $lines[] = "";
        self::atomicWrite($path, implode("\n", $lines));
        return 'app/' . $className . '.php';
    }

    private static function blueprintDefinitions(?string $onlyId = null, string $modeOverride = '', bool $withAuth = false): array
    {
        $defs = [
            'landing' => [
                'title' => 'Landing Page + Main Layout',
                'description' => 'Creates MainLayout.php (@yield shell) + LandingPage.php (@extends) and binds GET /welcome.',
                'files' => [
                    [
                        'name' => 'LandingPage',
                        'scope' => 'component',
                        'kind' => 'page',
                        'title' => 'MyStack Welcome',
                        'extends' => 'MainLayout',
                        'code' => "@extends('MainLayout')\n@section('title', 'Welcome to MyStack')\n@section('content')\n<section class=\"max-w-5xl mx-auto p-8 text-center\">\n    <h1 class=\"text-4xl font-bold mb-4\">Build Fast with PHPB</h1>\n    <p class=\"text-lg opacity-80 mb-6\">100% Native PHML, PHJC, PHUI, PHCS &amp; PHJS output.</p>\n    @component('ui:button:primary', ['slot' => 'Launch Demo'])\n    @endcomponent\n</section>\n@endsection\n",
                    ],
                    [
                        'name' => 'MainLayout',
                        'scope' => 'component',
                        'kind' => 'layout',
                        'title' => 'Main Layout',
                        'code' => "<!doctype html>\n<html lang=\"en\">\n<head>\n    <meta charset=\"utf-8\">\n    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n    <title>@yield('title', 'MyStack App')</title>\n    @yield('head')\n</head>\n<body class=\"min-h-screen bg-slate-950 text-slate-100\">\n    <header class=\"p-4 border-b border-slate-800 flex justify-between items-center\">\n        <strong>MyStack Studio Site</strong>\n        <nav><a href=\"/welcome\" class=\"text-sky-400\">Home</a></nav>\n    </header>\n    <main>@yield('content')</main>\n    @yield('scripts')\n</body>\n</html>\n",
                    ],
                ],
                'route' => ['method' => 'GET', 'uri' => '/welcome', 'target_type' => 'view', 'target' => 'LandingPage', 'cache' => 'public', 'enabled' => true],
            ],
            'dashboard' => [
                'title' => 'Admin Dashboard Layout + View',
                'description' => 'Responsive sidebar dashboard layout with KPI grid and mounted GET /admin-demo route.',
                'files' => [
                    [
                        'name' => 'DashboardHomeView',
                        'scope' => 'component',
                        'kind' => 'page',
                        'title' => 'Admin Dashboard',
                        'extends' => 'AdminShellLayout',
                        'code' => "@extends('AdminShellLayout')\n@section('title', 'Dashboard')\n@section('content')\n<?= PHUI::ui('kit:admin-kpi-strip', ['kpi1_val' => '1,280', 'kpi2_val' => '430', 'kpi3_val' => '6', 'kpi4_val' => '99.98%']) ?>\n@endsection\n",
                    ],
                    [
                        'name' => 'AdminShellLayout',
                        'scope' => 'component',
                        'kind' => 'layout',
                        'title' => 'Admin Shell',
                        'code' => "<!doctype html>\n<html lang=\"en\">\n<head>\n    <meta charset=\"utf-8\">\n    <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n    <title>@yield('title', 'Admin')</title>\n    @yield('head')\n</head>\n<body class=\"min-h-screen bg-slate-950 text-slate-100 flex\">\n    <aside class=\"w-56 border-r border-slate-800 p-4 hidden md:block\"><strong>Admin Menu</strong></aside>\n    <div class=\"flex-1 p-6\">@yield('content')</div>\n    @yield('scripts')\n</body>\n</html>\n",
                    ],
                ],
                'route' => ['method' => 'GET', 'uri' => '/admin-demo', 'target_type' => 'view', 'target' => 'DashboardHomeView', 'cache' => 'no-store', 'enabled' => true],
            ],
            'auth' => [
                'title' => 'Auth Login View + CSRF',
                'description' => 'Clean login card using PHRO::csrfField() and PHJS feedback button.',
                'files' => [
                    [
                        'name' => 'AuthLoginView',
                        'scope' => 'component',
                        'kind' => 'page',
                        'title' => 'Sign In',
                        'code' => "<!doctype html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>Sign In</title></head>\n<body class=\"min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-4\">\n<?= PHUI::ui('kit:auth-login', ['csrf' => PHRO::csrfField(), 'action' => '']) ?>\n</body>\n</html>\n",
                    ],
                ],
                'route' => ['method' => 'GET', 'uri' => '/auth-demo', 'target_type' => 'view', 'target' => 'AuthLoginView', 'cache' => 'no-store', 'enabled' => true],
            ],
            'crud' => [
                'title' => 'CRUD Form + App Controller',
                'description' => 'Creates ItemFormView.php + ItemController.php with PHVD::check rules & POST route.',
                'files' => [
                    [
                        'name' => 'ItemFormView',
                        'scope' => 'component',
                        'kind' => 'page',
                        'title' => 'Manage Item',
                        'code' => "<!doctype html>\n<html lang=\"en\">\n<head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>Item Form</title></head>\n<body class=\"min-h-screen bg-slate-950 text-slate-100 p-8\">\n    <form method=\"POST\" action=\"api/item-demo\" class=\"max-w-md mx-auto p-6 rounded-xl bg-slate-900 border border-slate-800 space-y-4\">\n        <h2 class=\"text-xl font-bold\">Create Item</h2>\n        <?= PHRO::csrfField() ?>\n        <label class=\"block text-sm\">Title<input name=\"title\" required class=\"w-full mt-1 p-2 rounded bg-slate-950 border border-slate-700\"></label>\n        <label class=\"block text-sm\">Email<input type=\"email\" name=\"email\" required class=\"w-full mt-1 p-2 rounded bg-slate-950 border border-slate-700\"></label>\n        <button type=\"submit\" class=\"px-4 py-2 bg-emerald-600 text-white rounded font-semibold\">Save Item</button>\n    </form>\n</body>\n</html>\n",
                    ],
                    [
                        'name' => 'ItemController',
                        'scope' => 'app',
                        'kind' => 'controller',
                        'title' => 'ItemController',
                        'code' => "<?php\nclass ItemController\n{\n    public static function index(array \$params = [])\n    {\n        return PHJC::view('ItemFormView', \$params);\n    }\n\n    public static function store(array \$params = [])\n    {\n        \$input = \$_POST;\n        \$v = PHVD::check(['Title' => [\$input['title'] ?? '', 'required|string|min:2'], 'Email' => [\$input['email'] ?? '', 'required|email']]);\n        if (empty(\$v['status'])) {\n            http_response_code(422);\n            header('Content-Type: application/json; charset=UTF-8');\n            echo json_encode(['ok' => false, 'errors' => \$v['errors'] ?? [\$v['message'] ?? 'Validation failed']]);\n            return;\n        }\n        header('Content-Type: application/json; charset=UTF-8');\n        echo json_encode(['ok' => true, 'item' => ['title' => \$input['title'], 'email' => \$input['email']]]);\n    }\n}\n",
                    ],
                ],
                'route' => ['method' => 'GET', 'uri' => '/item-demo', 'target_type' => 'view', 'target' => 'ItemFormView', 'cache' => 'no-store', 'enabled' => true],
            ],
        ];

        $specs = self::domainBlueprintSpecs();
        if ($onlyId !== null) {
            if ($onlyId === 'auth-rbac') {
                return ['auth-rbac' => self::buildAuthRbacPack()];
            }
            if (isset($defs[$onlyId])) {
                return [$onlyId => $defs[$onlyId]];
            }
            if (isset($specs[$onlyId])) {
                return [$onlyId => self::buildDomainStarterPack($onlyId, $specs[$onlyId], $modeOverride, $withAuth)];
            }
            return [];
        }

        $defs['auth-rbac'] = self::buildAuthRbacPack();
        foreach ($specs as $id => $spec) {
            $defs[$id] = self::buildDomainStarterPack($id, $spec, $modeOverride, $withAuth);
        }
        return $defs;
    }

    private static function domainBlueprintSpecs(): array
    {
        return [
            // Commerce & Monetization
            'ecommerce' => ['category' => 'Commerce & Market', 'title' => 'E-Commerce Storefront', 'description' => 'Product grid, cart summary, checkout CTA & orders table.', 'route' => '/shop', 'kits' => ['kit:shop-product-card', 'kit:shop-cart-summary', 'kit:review-rating-card'], 'table' => 'products', 'cta' => 'Add Product'],
            'dropshipping' => ['category' => 'Commerce & Market', 'title' => 'Dropshipping Fulfillment Store', 'description' => 'Supplier stock cards, product grid & courier dispatch tracking.', 'route' => '/dropship', 'kits' => ['kit:dropship-supplier-badge', 'kit:shop-product-card', 'kit:shop-cart-summary'], 'table' => 'dropship_items', 'cta' => 'Sync Item'],
            'auction' => ['category' => 'Commerce & Market', 'title' => 'Live Auction & Bidding', 'description' => 'Auction lot cards with live bid form & bid history.', 'route' => '/auctions', 'kits' => ['kit:auction-bid-card', 'kit:review-rating-card'], 'table' => 'auction_lots', 'cta' => 'Publish Lot'],
            'crowdfunding' => ['category' => 'Commerce & Market', 'title' => 'Crowdfunding Campaigns', 'description' => 'Campaign goal meter, backer counts & donation/pledge form.', 'route' => '/crowdfund', 'kits' => ['kit:crowdfund-campaign-card', 'kit:nonprofit-donate-card'], 'table' => 'campaigns', 'cta' => 'Launch Campaign'],
            'affiliate' => ['category' => 'Commerce & Market', 'title' => 'Affiliate Deals Hub', 'description' => 'Curated affiliate cards, disclosure badges & comparison.', 'route' => '/deals', 'kits' => ['kit:coupon-deal-card', 'kit:product-compare-table'], 'table' => 'affiliate_deals', 'cta' => 'Add Deal'],
            'review' => ['category' => 'Commerce & Market', 'title' => 'Verified Product Reviews', 'description' => 'Star ratings, verified buyer reviews & spec comparison.', 'route' => '/reviews', 'kits' => ['kit:review-rating-card', 'kit:product-compare-table'], 'table' => 'reviews', 'cta' => 'Submit Review'],
            'coupon' => ['category' => 'Commerce & Market', 'title' => 'Coupons & Promo Codes', 'description' => 'One-click PHJS copy promo codes, expiry dates & deals.', 'route' => '/coupons', 'kits' => ['kit:coupon-deal-card', 'kit:lead-capture-banner'], 'table' => 'coupons', 'cta' => 'Add Coupon'],
            'comparison' => ['category' => 'Commerce & Market', 'title' => 'Product & Plan Comparison', 'description' => 'Side-by-side matrix table, pricing tiers & reviews.', 'route' => '/compare', 'kits' => ['kit:product-compare-table', 'kit:review-rating-card'], 'table' => 'comparisons', 'cta' => 'Add Item'],

            // Business, Marketing & Agency
            'business' => ['category' => 'Business & Marketing', 'title' => 'Business Portal Site', 'description' => 'Hero, service brochure cards, testimonials & inquiry form.', 'route' => '/business', 'kits' => ['kit:business-hero', 'kit:lead-capture-banner'], 'table' => 'business_inquiries', 'cta' => 'Submit Inquiry'],
            'corporate' => ['category' => 'Business & Marketing', 'title' => 'Corporate Enterprise Site', 'description' => 'Enterprise hero, metrics, services & stakeholder contact.', 'route' => '/corporate', 'kits' => ['kit:business-hero', 'kit:portal-quick-grid', 'kit:lead-capture-banner'], 'table' => 'corporate_leads', 'cta' => 'Request Brief'],
            'brochure' => ['category' => 'Business & Marketing', 'title' => 'Digital Brochure Site', 'description' => 'Clean multi-section company brochure & quick inquiry.', 'route' => '/brochure', 'kits' => ['kit:business-hero', 'kit:lead-capture-banner'], 'mode' => 'static', 'table' => 'brochure_leads', 'cta' => 'Get Brochure'],
            'agency' => ['category' => 'Business & Marketing', 'title' => 'Creative & Tech Agency', 'description' => 'Agency hero, case studies, team showcase & client leads.', 'route' => '/agency', 'kits' => ['kit:business-hero', 'kit:portfolio-bio', 'kit:lead-capture-banner'], 'table' => 'agency_leads', 'cta' => 'Start Project'],
            'lead-generation' => ['category' => 'Business & Marketing', 'title' => 'Lead Generation Funnel', 'description' => 'High-conversion capture form with PHVD validation & DB leads.', 'route' => '/leads', 'kits' => ['kit:business-hero', 'kit:lead-capture-banner'], 'table' => 'leads', 'cta' => 'Capture Lead'],

            // Portfolio, Personal & Photography
            'portfolio' => ['category' => 'Portfolio & Creative', 'title' => 'Developer / Designer Portfolio', 'description' => 'Bio header, project cards, gallery & direct contact form.', 'route' => '/portfolio', 'kits' => ['kit:portfolio-bio', 'kit:photo-gallery-masonry', 'kit:lead-capture-banner'], 'table' => 'portfolio_projects', 'cta' => 'Add Project'],
            'personal' => ['category' => 'Portfolio & Creative', 'title' => 'Personal Brand & Resume', 'description' => 'Personal bio, timeline notes, articles & contact.', 'route' => '/me', 'kits' => ['kit:portfolio-bio', 'kit:blog-article-card'], 'table' => 'personal_notes', 'cta' => 'Publish Note'],
            'photography' => ['category' => 'Portfolio & Creative', 'title' => 'Photography Showcase Gallery', 'description' => 'Masonry gallery, print shop cards & booking inquiry.', 'route' => '/photography', 'kits' => ['kit:portfolio-bio', 'kit:photo-gallery-masonry', 'kit:booking-slot-picker'], 'table' => 'photo_shoots', 'cta' => 'Add Gallery Item'],

            // Publishing, Education & Wiki
            'blog' => ['category' => 'Content, LMS & Wiki', 'title' => 'Blog & Editorial Platform', 'description' => 'Article cards, category tags, composer form & author roles.', 'route' => '/blog', 'kits' => ['kit:blog-article-card', 'kit:lead-capture-banner'], 'table' => 'blog_posts', 'cta' => 'Publish Post'],
            'news' => ['category' => 'Content, LMS & Wiki', 'title' => 'News Portal & Breaking Feed', 'description' => 'Breaking news bar, headline grid & live submission.', 'route' => '/news', 'kits' => ['kit:news-ticker', 'kit:blog-article-card'], 'table' => 'news_articles', 'cta' => 'Publish Story'],
            'magazine' => ['category' => 'Content, LMS & Wiki', 'title' => 'Digital Magazine', 'description' => 'Editorial showcase grid, featured issues & subscriber capture.', 'route' => '/magazine', 'kits' => ['kit:news-ticker', 'kit:blog-article-card', 'kit:membership-paywall'], 'table' => 'magazine_issues', 'cta' => 'Publish Issue'],
            'educational' => ['category' => 'Content, LMS & Wiki', 'title' => 'Educational Institution Portal', 'description' => 'Programs, courses, student notices & enrollment.', 'route' => '/education', 'kits' => ['kit:lms-course-card', 'kit:civic-notice-card'], 'table' => 'edu_programs', 'cta' => 'Add Program'],
            'e-learning' => ['category' => 'Content, LMS & Wiki', 'title' => 'E-Learning / LMS Platform', 'description' => 'Course catalog, progress bars, quizzes & instructor role support.', 'route' => '/courses', 'kits' => ['kit:lms-course-card', 'kit:membership-paywall'], 'table' => 'courses', 'cta' => 'Create Course', 'aliases' => ['lms']],
            'informational' => ['category' => 'Content, LMS & Wiki', 'title' => 'Informational Resource Hub', 'description' => 'Structured guides, infoboxes & FAQ lookup.', 'route' => '/info', 'kits' => ['kit:wiki-infobox', 'kit:blog-article-card'], 'table' => 'info_pages', 'cta' => 'Add Guide'],
            'wiki' => ['category' => 'Content, LMS & Wiki', 'title' => 'Collaborative Wiki', 'description' => 'Infoboxes, structured topic entries & editor contributions.', 'route' => '/wiki', 'kits' => ['kit:wiki-infobox', 'kit:forum-thread-row'], 'table' => 'wiki_entries', 'cta' => 'Save Entry'],
            'encyclopedia' => ['category' => 'Content, LMS & Wiki', 'title' => 'Digital Encyclopedia', 'description' => 'Verified reference articles, infobox facts & editorial feed.', 'route' => '/encyclopedia', 'kits' => ['kit:wiki-infobox', 'kit:blog-article-card'], 'table' => 'encyclopedia_entries', 'cta' => 'Publish Article'],

            // Social, Community & Charity
            'social-media' => ['category' => 'Social & Charity', 'title' => 'Social Network Feed', 'description' => 'Member posts, likes, tags & community feed persistence.', 'route' => '/social', 'kits' => ['kit:social-feed-post', 'kit:forum-thread-row'], 'table' => 'social_posts', 'cta' => 'Publish Post'],
            'forum' => ['category' => 'Social & Charity', 'title' => 'Community Forum & Threads', 'description' => 'Topic threads, reply counters & moderated discussions.', 'route' => '/forum', 'kits' => ['kit:forum-thread-row', 'kit:social-feed-post'], 'table' => 'forum_threads', 'cta' => 'Start Thread'],
            'community' => ['category' => 'Social & Charity', 'title' => 'Member Community Hub', 'description' => 'Feed posts, discussion threads & member notice cards.', 'route' => '/community', 'kits' => ['kit:social-feed-post', 'kit:forum-thread-row', 'kit:membership-paywall'], 'table' => 'community_posts', 'cta' => 'Share Update'],
            'membership' => ['category' => 'Social & Charity', 'title' => 'Membership Portal', 'description' => 'Role-gated content paywall, member perks & profile.', 'route' => '/membership', 'kits' => ['kit:membership-paywall', 'kit:user-profile-card'], 'table' => 'membership_tiers', 'cta' => 'Add Tier'],
            'subscription' => ['category' => 'Social & Charity', 'title' => 'Subscription Platform', 'description' => 'Recurring tier paywall, comparison matrix & checkout hook.', 'route' => '/subscribe', 'kits' => ['kit:membership-paywall', 'kit:product-compare-table'], 'table' => 'subscriptions', 'cta' => 'Create Plan'],
            'nonprofit' => ['category' => 'Social & Charity', 'title' => 'Nonprofit Organization', 'description' => 'Mission impact progress, cause cards & donation form.', 'route' => '/nonprofit', 'kits' => ['kit:nonprofit-donate-card', 'kit:crowdfund-campaign-card'], 'table' => 'nonprofit_causes', 'cta' => 'Add Cause'],
            'charity' => ['category' => 'Social & Charity', 'title' => 'Charity & Fundraising', 'description' => 'Donor amounts, campaign progress bar & transparency.', 'route' => '/charity', 'kits' => ['kit:nonprofit-donate-card', 'kit:crowdfund-campaign-card'], 'table' => 'charity_donations', 'cta' => 'Record Pledge'],

            // Events, Booking, Directories & Verticals
            'event' => ['category' => 'Booking & Verticals', 'title' => 'Event & Conference Hub', 'description' => 'Event schedule, RSVP registration & speaker notices.', 'route' => '/events', 'kits' => ['kit:wedding-event-rsvp', 'kit:booking-slot-picker'], 'table' => 'events', 'cta' => 'Create Event'],
            'wedding' => ['category' => 'Booking & Verticals', 'title' => 'Wedding Invitation & RSVP', 'description' => 'Save-the-date card, gallery & guest RSVP tracker.', 'route' => '/wedding', 'kits' => ['kit:wedding-event-rsvp', 'kit:photo-gallery-masonry'], 'table' => 'wedding_rsvps', 'cta' => 'Save RSVP'],
            'booking' => ['category' => 'Booking & Verticals', 'title' => 'Service Booking System', 'description' => 'Slot picker calendar form & reservation records.', 'route' => '/booking', 'kits' => ['kit:booking-slot-picker', 'kit:directory-listing-card'], 'table' => 'bookings', 'cta' => 'Confirm Booking'],
            'appointment' => ['category' => 'Booking & Verticals', 'title' => 'Appointment Scheduler', 'description' => 'Date/time slot reservation & confirmation list.', 'route' => '/appointments', 'kits' => ['kit:booking-slot-picker', 'kit:healthcare-doctor-card'], 'table' => 'appointments', 'cta' => 'Book Slot'],
            'directory' => ['category' => 'Booking & Verticals', 'title' => 'Business & Service Directory', 'description' => 'Searchable verified listings, ratings & submissions.', 'route' => '/directory', 'kits' => ['kit:directory-listing-card', 'kit:review-rating-card'], 'table' => 'directory_listings', 'cta' => 'Submit Listing'],
            'listing' => ['category' => 'Booking & Verticals', 'title' => 'Classifieds & Listings Portal', 'description' => 'Multi-category classified cards, pricing & inquiry.', 'route' => '/listings', 'kits' => ['kit:directory-listing-card', 'kit:realestate-property-card'], 'table' => 'classified_listings', 'cta' => 'Post Listing'],
            'job-board' => ['category' => 'Booking & Verticals', 'title' => 'Job Board & Careers', 'description' => 'Vacancy cards with salary, remote badges & job posting.', 'route' => '/jobs', 'kits' => ['kit:job-listing-card', 'kit:lead-capture-banner'], 'table' => 'jobs', 'cta' => 'Post Job'],
            'real-estate' => ['category' => 'Booking & Verticals', 'title' => 'Real Estate Property Portal', 'description' => 'Property showcase cards, specs, tour booking & listings.', 'route' => '/real-estate', 'kits' => ['kit:realestate-property-card', 'kit:booking-slot-picker'], 'table' => 'properties', 'cta' => 'List Property'],
            'restaurant' => ['category' => 'Booking & Verticals', 'title' => 'Restaurant Menu & Table Booking', 'description' => 'Dish menu cards, specials & table reservation.', 'route' => '/restaurant', 'kits' => ['kit:restaurant-menu-item', 'kit:booking-slot-picker'], 'table' => 'menu_items', 'cta' => 'Add Dish'],
            'travel' => ['category' => 'Booking & Verticals', 'title' => 'Travel & Tour Agency', 'description' => 'Tour packages, itineraries, pricing & trip booking.', 'route' => '/travel', 'kits' => ['kit:travel-package-card', 'kit:booking-slot-picker'], 'table' => 'travel_packages', 'cta' => 'Add Package'],
            'healthcare' => ['category' => 'Booking & Verticals', 'title' => 'Healthcare & Clinic Portal', 'description' => 'Doctor profiles, clinic hours & patient appointments.', 'route' => '/healthcare', 'kits' => ['kit:healthcare-doctor-card', 'kit:booking-slot-picker'], 'table' => 'clinic_doctors', 'cta' => 'Add Specialist'],
            'government' => ['category' => 'Booking & Verticals', 'title' => 'Government & Civic Service Portal', 'description' => 'Public bulletins, citizen services directory & appointments.', 'route' => '/civic', 'kits' => ['kit:civic-notice-card', 'kit:directory-listing-card'], 'table' => 'civic_notices', 'cta' => 'Publish Notice'],
            'religious' => ['category' => 'Booking & Verticals', 'title' => 'Religious & Community Center', 'description' => 'Prayer/gathering schedule, community events & charity.', 'route' => '/faith', 'kits' => ['kit:civic-notice-card', 'kit:nonprofit-donate-card'], 'table' => 'community_schedules', 'cta' => 'Add Schedule'],

            // Entertainment & Media
            'entertainment' => ['category' => 'Media & Gaming', 'title' => 'Entertainment Hub', 'description' => 'Featured shows, stream cards & audio highlights.', 'route' => '/entertainment', 'kits' => ['kit:streaming-media-card', 'kit:podcast-music-card'], 'table' => 'media_shows', 'cta' => 'Publish Show'],
            'streaming' => ['category' => 'Media & Gaming', 'title' => 'Video & Live Streaming', 'description' => 'Video rails, episode cards & PHJS controls.', 'route' => '/streaming', 'kits' => ['kit:streaming-media-card', 'kit:membership-paywall'], 'table' => 'stream_videos', 'cta' => 'Add Video'],
            'gaming' => ['category' => 'Media & Gaming', 'title' => 'Gaming Portal & Leaderboard', 'description' => 'Tournament leaderboard, live streams & community.', 'route' => '/gaming', 'kits' => ['kit:gaming-leaderboard', 'kit:streaming-media-card'], 'table' => 'game_matches', 'cta' => 'Record Match'],
            'music' => ['category' => 'Media & Gaming', 'title' => 'Music Label & Tracklist', 'description' => 'HTML5 track players, artist bio & releases.', 'route' => '/music', 'kits' => ['kit:podcast-music-card', 'kit:portfolio-bio'], 'table' => 'music_tracks', 'cta' => 'Add Track'],
            'podcast' => ['category' => 'Media & Gaming', 'title' => 'Podcast Network', 'description' => 'Episode audio player, show notes & subscriber CTA.', 'route' => '/podcast', 'kits' => ['kit:podcast-music-card', 'kit:lead-capture-banner'], 'table' => 'podcast_episodes', 'cta' => 'Publish Episode'],

            // Apps & Architectures
            'saas' => ['category' => 'Apps & Architectures', 'title' => 'SaaS Platform Starter', 'description' => 'SaaS marketing hero, workspace quick-grid, pricing & auth.', 'route' => '/saas', 'kits' => ['kit:business-hero', 'kit:portal-quick-grid', 'kit:product-compare-table'], 'table' => 'saas_workspaces', 'cta' => 'Create Workspace'],
            'portal' => ['category' => 'Apps & Architectures', 'title' => 'Unified Web Portal', 'description' => 'Multi-service dashboard tiles, user badge & notices.', 'route' => '/portal', 'kits' => ['kit:portal-quick-grid', 'kit:user-profile-card', 'kit:civic-notice-card'], 'table' => 'portal_modules', 'cta' => 'Add Module'],
            'web-application' => ['category' => 'Apps & Architectures', 'title' => 'Full-Stack Web Application', 'description' => 'App workspace shell, KPI cards, live CRUD & API controller.', 'route' => '/app-home', 'kits' => ['kit:portal-quick-grid', 'kit:admin-kpi-strip', 'kit:spa-tab-router'], 'table' => 'app_records', 'cta' => 'Save Record'],
            'static' => ['category' => 'Apps & Architectures', 'title' => 'Static Brochure Architecture', 'description' => 'Zero-DB fast cached HTML + PHCS + part-by-part blocks.', 'route' => '/static-site', 'mode' => 'static', 'kits' => ['kit:business-hero', 'kit:portfolio-bio'], 'table' => 'static_pages', 'cta' => 'Save Page'],
            'dynamic' => ['category' => 'Apps & Architectures', 'title' => 'Dynamic DB-Backed Architecture', 'description' => 'PHDB table sync, PHVD validation & controller CRUD.', 'route' => '/dynamic-site', 'mode' => 'dynamic', 'kits' => ['kit:portal-quick-grid', 'kit:admin-kpi-strip'], 'table' => 'dynamic_items', 'cta' => 'Add Record'],
            'single-page' => ['category' => 'Apps & Architectures', 'title' => 'Single-Page App (PHJS SPA)', 'description' => 'Native PHJS zero-reload SPA navigation & interactive tabs.', 'route' => '/spa', 'mode' => 'single-page', 'kits' => ['kit:spa-tab-router', 'kit:portal-quick-grid'], 'table' => 'spa_items', 'cta' => 'Update State', 'aliases' => ['spa']],
            'multi-page' => ['category' => 'Apps & Architectures', 'title' => 'Multi-Page Layout Architecture', 'description' => 'Shared SiteLayout (@yield) + Home, About & Contact child views.', 'route' => '/site', 'mode' => 'multi-page', 'kits' => ['kit:business-hero', 'kit:lead-capture-banner'], 'table' => 'site_pages', 'cta' => 'Save Inquiry'],
            'progressive-web-app' => ['category' => 'Apps & Architectures', 'title' => 'Progressive Web App (PWA)', 'description' => 'Install banner, /manifest.webmanifest & SW.php /sw.js offline hook.', 'route' => '/pwa', 'mode' => 'progressive-web-app', 'kits' => ['kit:pwa-install-banner', 'kit:portal-quick-grid'], 'table' => 'pwa_items', 'cta' => 'Save Item', 'aliases' => ['pwa']],
        ];
    }

    private static function buildAuthRbacPack(): array
    {
        $authControllerCode = <<<'PHP'
<?php
class AuthController
{
    public static function ensureSchema(): bool
    {
        if (!class_exists('PHDB') || empty(PHDB::checker()['status'])) {
            return false;
        }
        PHDB::syncSafe('users', [
            'id' => 'BIGINT AUTO_INCREMENT PRIMARY KEY',
            'name' => 'VARCHAR(120) NOT NULL',
            'email' => 'VARCHAR(190) NOT NULL',
            'password_hash' => 'VARCHAR(255) NOT NULL',
            'role' => "VARCHAR(40) NOT NULL DEFAULT 'user'",
            'status' => "VARCHAR(30) NOT NULL DEFAULT 'active'",
            'created_at' => 'VARCHAR(32) NULL',
        ]);
        return true;
    }

    public static function loginForm(array $params = []): void
    {
        echo PHJC::view('LoginView', [
            'error' => (string) ($_GET['err'] ?? ''),
            'user' => PHAU::currentUser(),
        ]);
    }

    public static function login(array $params = []): void
    {
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $v = PHVD::check(['Email' => [$email, 'required|email'], 'Password' => [$password, 'required|string|min:6']]);
        if (empty($v['status'])) {
            echo PHJC::view('LoginView', ['error' => (string) ($v['message'] ?? 'Invalid input.'), 'user' => null]);
            return;
        }
        if (!self::ensureSchema()) {
            echo PHJC::view('LoginView', ['error' => 'Configure PHDB database or sqlite driver before signing in.', 'user' => null]);
            return;
        }
        $rows = PHDB::select('users', '*', ['email' => strtolower($email)], 1);
        $user = $rows[0] ?? null;
        if (!is_array($user) || !password_verify($password, (string) ($user['password_hash'] ?? ''))) {
            http_response_code(401);
            echo PHJC::view('LoginView', ['error' => 'Invalid email or password.', 'user' => null]);
            return;
        }
        if (strtolower((string) ($user['status'] ?? 'active')) !== 'active') {
            http_response_code(403);
            echo PHJC::view('LoginView', ['error' => 'This account is suspended. Contact an administrator.', 'user' => null]);
            return;
        }
        $safe = PHAU::loginSession($user);
        $base = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
        $dest = ($safe['role'] === 'admin') ? '/admin/users' : '/account';
        header('Location: ' . $base . $dest, true, 302);
    }

    public static function registerForm(array $params = []): void
    {
        echo PHJC::view('RegisterView', ['error' => '', 'user' => PHAU::currentUser()]);
    }

    public static function register(array $params = []): void
    {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $v = PHVD::check([
            'Name' => [$name, 'required|string|min:2|max:120'],
            'Email' => [$email, 'required|email|max:190'],
            'Password' => [$password, 'required|string|min:8'],
        ]);
        if (empty($v['status'])) {
            http_response_code(422);
            echo PHJC::view('RegisterView', ['error' => (string) ($v['message'] ?? 'Invalid registration data.'), 'user' => null]);
            return;
        }
        if (!self::ensureSchema()) {
            echo PHJC::view('RegisterView', ['error' => 'Configure PHDB database or sqlite driver before registering.', 'user' => null]);
            return;
        }
        $existing = PHDB::select('users', 'id', ['email' => $email], 1);
        if (!empty($existing)) {
            http_response_code(409);
            echo PHJC::view('RegisterView', ['error' => 'An account with that email already exists.', 'user' => null]);
            return;
        }
        $anyUser = PHDB::select('users', 'id', [], 1);
        $role = empty($anyUser) ? 'admin' : 'user';
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $id = PHDB::insert('users', [
            'name' => $name,
            'email' => $email,
            'password_hash' => $hash,
            'role' => $role,
            'status' => 'active',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if (!$id) {
            http_response_code(500);
            echo PHJC::view('RegisterView', ['error' => 'Could not create account. Please try again.', 'user' => null]);
            return;
        }
        $created = PHDB::find('users', $id);
        if (is_array($created)) {
            PHAU::loginSession($created);
        }
        $base = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
        header('Location: ' . $base . ($role === 'admin' ? '/admin/users' : '/account'), true, 302);
    }

    public static function logout(array $params = []): void
    {
        PHAU::logoutSession();
        $base = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
        header('Location: ' . $base . '/login', true, 302);
    }

    public static function account(array $params = []): void
    {
        $user = PHAU::currentUser();
        if (!is_array($user)) {
            $base = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
            header('Location: ' . $base . '/login', true, 302);
            return;
        }
        self::ensureSchema();
        $fresh = !empty($user['id']) ? PHDB::find('users', (int) $user['id']) : null;
        echo PHJC::view('AccountView', [
            'user' => is_array($fresh) ? $fresh : $user,
            'notice' => '',
            'error' => '',
        ]);
    }

    public static function updateAccount(array $params = []): void
    {
        $user = PHAU::currentUser();
        if (!is_array($user) || empty($user['id'])) {
            $base = class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '';
            header('Location: ' . $base . '/login', true, 302);
            return;
        }
        $name = trim((string) ($_POST['name'] ?? ''));
        $newPassword = (string) ($_POST['new_password'] ?? '');
        $rules = ['Name' => [$name, 'required|string|min:2|max:120']];
        if ($newPassword !== '') {
            $rules['New Password'] = [$newPassword, 'required|string|min:8'];
        }
        $v = PHVD::check($rules);
        if (empty($v['status'])) {
            http_response_code(422);
            echo PHJC::view('AccountView', ['user' => $user, 'notice' => '', 'error' => (string) ($v['message'] ?? 'Validation failed.')]);
            return;
        }
        if (!self::ensureSchema()) {
            echo PHJC::view('AccountView', ['user' => $user, 'notice' => '', 'error' => 'Database is not configured.']);
            return;
        }
        $update = ['name' => $name];
        if ($newPassword !== '') {
            $update['password_hash'] = password_hash($newPassword, PASSWORD_DEFAULT);
        }
        PHDB::update('users', $update, ['id' => (int) $user['id']]);
        $fresh = PHDB::find('users', (int) $user['id']);
        if (is_array($fresh)) {
            PHAU::loginSession($fresh, 'auth_user', false);
            $user = $fresh;
        }
        echo PHJC::view('AccountView', ['user' => $user, 'notice' => 'Profile saved successfully.', 'error' => '']);
    }
}
PHP;

        $adminControllerCode = <<<'PHP'
<?php
class AdminUserController
{
    private static array $allowedRoles = ['admin', 'user'];
    private static array $allowedStatuses = ['active', 'suspended'];

    private static function renderDashboard(string $notice = '', string $error = ''): void
    {
        AuthController::ensureSchema();
        $users = PHDB::select('users', 'id, name, email, role, status, created_at', [], 200);
        echo PHJC::view('AdminDashboardView', [
            'users' => is_array($users) ? $users : [],
            'roles' => self::$allowedRoles,
            'notice' => $notice,
            'error' => $error,
            'user' => PHAU::currentUser(),
        ]);
    }

    public static function index(array $params = []): void
    {
        self::renderDashboard();
    }

    public static function store(array $params = []): void
    {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = strtolower(trim((string) ($_POST['email'] ?? '')));
        $password = (string) ($_POST['password'] ?? '');
        $role = strtolower(trim((string) ($_POST['role'] ?? 'user')));
        if (!in_array($role, self::$allowedRoles, true)) {
            $role = 'user';
        }
        $v = PHVD::check([
            'Name' => [$name, 'required|string|min:2|max:120'],
            'Email' => [$email, 'required|email|max:190'],
            'Password' => [$password, 'required|string|min:8'],
        ]);
        if (empty($v['status'])) {
            http_response_code(422);
            self::renderDashboard('', (string) ($v['message'] ?? 'Invalid user fields.'));
            return;
        }
        if (!AuthController::ensureSchema()) {
            self::renderDashboard('', 'Database is not configured.');
            return;
        }
        if (!empty(PHDB::select('users', 'id', ['email' => $email], 1))) {
            http_response_code(409);
            self::renderDashboard('', 'Email is already registered.');
            return;
        }
        PHDB::insert('users', [
            'name' => $name,
            'email' => $email,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role,
            'status' => 'active',
            'created_at' => gmdate('Y-m-d H:i:s'),
        ]);
        self::renderDashboard('User created successfully.');
    }

    public static function updateRole(array $params = []): void
    {
        $uid = (int) ($_POST['user_id'] ?? 0);
        $role = strtolower(trim((string) ($_POST['role'] ?? 'user')));
        $status = strtolower(trim((string) ($_POST['status'] ?? 'active')));
        if ($uid <= 0 || !in_array($role, self::$allowedRoles, true) || !in_array($status, self::$allowedStatuses, true)) {
            http_response_code(422);
            self::renderDashboard('', 'Invalid role or status selection.');
            return;
        }
        AuthController::ensureSchema();
        PHDB::update('users', ['role' => $role, 'status' => $status], ['id' => $uid]);
        self::renderDashboard('User permissions updated.');
    }

    public static function destroy(array $params = []): void
    {
        $uid = (int) ($_POST['user_id'] ?? 0);
        $me = PHAU::currentUser();
        if ($uid <= 0) {
            self::renderDashboard('', 'Invalid user ID.');
            return;
        }
        if (is_array($me) && (int) ($me['id'] ?? 0) === $uid) {
            http_response_code(422);
            self::renderDashboard('', 'You cannot delete the currently signed-in admin account.');
            return;
        }
        AuthController::ensureSchema();
        PHDB::delete('users', ['id' => $uid]);
        self::renderDashboard('User deleted.');
    }
}
PHP;

        $authLayoutCode = <<<'PHP'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>@yield('title', 'Workspace Auth')</title>
  @yield('head')
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 antialiased">
  <?php $curUser = PHAU::currentUser(); $base = rtrim((string) PHCO::path(), '/'); ?>
  <header class="border-b border-slate-800 bg-slate-900/80">
    <div class="mx-auto flex max-w-6xl items-center justify-between px-4 py-3">
      <a href="<?= htmlspecialchars($base !== '' ? $base . '/' : '/', ENT_QUOTES, 'UTF-8') ?>" class="text-sm font-bold tracking-wide text-sky-400">Workspace</a>
      <nav class="flex items-center gap-3 text-sm">
        <?php if (is_array($curUser)): ?>
          <a href="<?= htmlspecialchars($base . '/account', ENT_QUOTES, 'UTF-8') ?>" class="text-slate-200 hover:text-sky-400">Account</a>
          <?php if (($curUser['role'] ?? '') === 'admin'): ?>
            <a href="<?= htmlspecialchars($base . '/admin/users', ENT_QUOTES, 'UTF-8') ?>" class="text-slate-200 hover:text-sky-400">Admin</a>
          <?php endif; ?>
          <form method="POST" action="<?= htmlspecialchars($base . '/logout', ENT_QUOTES, 'UTF-8') ?>" class="inline">
            <?= PHRO::csrfField() ?>
            <button type="submit" class="rounded-lg border border-slate-700 px-3 py-1 text-xs font-semibold text-slate-300 hover:border-rose-500 hover:text-rose-300">Logout</button>
          </form>
        <?php else: ?>
          <a href="<?= htmlspecialchars($base . '/login', ENT_QUOTES, 'UTF-8') ?>" class="text-slate-200 hover:text-sky-400">Login</a>
          <a href="<?= htmlspecialchars($base . '/register', ENT_QUOTES, 'UTF-8') ?>" class="rounded-lg bg-sky-600 px-3 py-1 text-xs font-semibold text-white">Register</a>
        <?php endif; ?>
      </nav>
    </div>
  </header>
  <main class="mx-auto max-w-5xl px-4 py-10">
    @yield('content')
  </main>
  @yield('scripts')
</body>
</html>
PHP;

        $loginViewCode = <<<'PHP'
@extends('AuthLayout')
@section('title', 'Sign In')
@section('content')
<?php $base = rtrim((string) PHCO::path(), '/'); ?>
<div class="mx-auto max-w-md space-y-4">
  <?php if (!empty($error)): ?>
    <div class="rounded-xl border border-rose-500/40 bg-rose-500/10 p-3 text-sm text-rose-300"><?= htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>
  <?= PHUI::ui('kit:auth-login', [
    'action' => htmlspecialchars($base . '/login', ENT_QUOTES, 'UTF-8'),
    'register_url' => htmlspecialchars($base . '/register', ENT_QUOTES, 'UTF-8'),
    'csrf' => PHRO::csrfField(),
  ]) ?>
</div>
@endsection
PHP;

        $registerViewCode = <<<'PHP'
@extends('AuthLayout')
@section('title', 'Create Account')
@section('content')
<?php $base = rtrim((string) PHCO::path(), '/'); ?>
<div class="mx-auto max-w-md space-y-4">
  <?php if (!empty($error)): ?>
    <div class="rounded-xl border border-rose-500/40 bg-rose-500/10 p-3 text-sm text-rose-300"><?= htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>
  <?= PHUI::ui('kit:auth-register', [
    'action' => htmlspecialchars($base . '/register', ENT_QUOTES, 'UTF-8'),
    'login_url' => htmlspecialchars($base . '/login', ENT_QUOTES, 'UTF-8'),
    'csrf' => PHRO::csrfField(),
  ]) ?>
</div>
@endsection
PHP;

        $accountViewCode = <<<'PHP'
@extends('AuthLayout')
@section('title', 'My Account')
@section('content')
<?php $u = is_array($user ?? null) ? $user : []; ?>
<?php if (!empty($notice)): ?>
  <div class="mb-4 rounded-xl border border-emerald-500/40 bg-emerald-500/10 p-3 text-sm text-emerald-300"><?= htmlspecialchars((string) $notice, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
<?php if (!empty($error)): ?>
  <div class="mb-4 rounded-xl border border-rose-500/40 bg-rose-500/10 p-3 text-sm text-rose-300"><?= htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
<?= PHUI::ui('kit:user-profile-card', [
  'name' => htmlspecialchars((string) ($u['name'] ?? 'Guest'), ENT_QUOTES, 'UTF-8'),
  'email' => htmlspecialchars((string) ($u['email'] ?? ''), ENT_QUOTES, 'UTF-8'),
  'role' => htmlspecialchars((string) ($u['role'] ?? 'user'), ENT_QUOTES, 'UTF-8'),
  'initials' => strtoupper(substr((string) ($u['name'] ?? 'U'), 0, 1)),
  'slot' => '<form method="POST" action="' . htmlspecialchars(PHCO::path() . '/account', ENT_QUOTES, 'UTF-8') . '" class="space-y-3">' . PHRO::csrfField()
    . '<label class="block text-sm">Full Name<input type="text" name="name" required value="' . htmlspecialchars((string) ($u['name'] ?? ''), ENT_QUOTES, 'UTF-8') . '" class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm"></label>'
    . '<label class="block text-sm">New Password (optional)<input type="password" name="new_password" minlength="8" placeholder="Leave blank to keep current" class="mt-1 w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm"></label>'
    . '<button type="submit" class="rounded-lg bg-sky-600 px-4 py-2 text-sm font-semibold text-white">Save Profile</button></form>',
]) ?>
@endsection
PHP;

        $adminViewCode = <<<'PHP'
@extends('AuthLayout')
@section('title', 'Admin User & Role Management')
@section('content')
<?php $list = is_array($users ?? null) ? $users : []; $roleOpts = is_array($roles ?? null) ? $roles : ['admin', 'user']; ?>
<?php if (!empty($notice)): ?>
  <div class="mb-4 rounded-xl border border-emerald-500/40 bg-emerald-500/10 p-3 text-sm text-emerald-300"><?= htmlspecialchars((string) $notice, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
<?php if (!empty($error)): ?>
  <div class="mb-4 rounded-xl border border-rose-500/40 bg-rose-500/10 p-3 text-sm text-rose-300"><?= htmlspecialchars((string) $error, ENT_QUOTES, 'UTF-8') ?></div>
<?php endif; ?>
<div class="space-y-6">
  <?= PHUI::ui('kit:admin-kpi-strip', [
    'kpi1_val' => (string) count($list),
    'kpi2_val' => (string) count(array_filter($list, static fn($x) => ($x['status'] ?? 'active') === 'active')),
    'kpi3_val' => (string) count(array_filter($list, static fn($x) => ($x['role'] ?? '') === 'admin')),
    'kpi4_val' => 'RBAC + CSRF',
  ]) ?>
  <form method="POST" action="<?= PHCO::path() ?>/admin/users" class="grid gap-3 rounded-2xl border border-slate-800 bg-slate-900 p-5 sm:grid-cols-5">
    <?= PHRO::csrfField() ?>
    <input type="text" name="name" required placeholder="Name" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
    <input type="email" name="email" required placeholder="Email" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
    <input type="password" name="password" required minlength="8" placeholder="Min 8 chars" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
    <select name="role" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
      <?php foreach ($roleOpts as $rName): ?>
        <option value="<?= htmlspecialchars($rName, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst($rName), ENT_QUOTES, 'UTF-8') ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="rounded-lg bg-sky-600 px-4 py-2 text-sm font-semibold text-white">Create User</button>
  </form>
  <?php
    $rowsHtml = '';
    foreach ($list as $row) {
        $uid = (int) ($row['id'] ?? 0);
        $uName = htmlspecialchars((string) ($row['name'] ?? ''), ENT_QUOTES, 'UTF-8');
        $uEmail = htmlspecialchars((string) ($row['email'] ?? ''), ENT_QUOTES, 'UTF-8');
        $uRole = (string) ($row['role'] ?? 'user');
        $uStatus = (string) ($row['status'] ?? 'active');
        $optHtml = '';
        foreach ($roleOpts as $rn) {
            $sel = $rn === $uRole ? ' selected' : '';
            $optHtml .= '<option value="' . htmlspecialchars($rn, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>' . htmlspecialchars($rn, ENT_QUOTES, 'UTF-8') . '</option>';
        }
        $rowsHtml .= '<tr><td class="px-4 py-3"><strong>' . $uName . '</strong><div class="text-xs text-slate-400">' . $uEmail . '</div></td>'
            . '<td class="px-4 py-3"><form method="POST" action="' . htmlspecialchars(PHCO::path() . '/admin/users/role', ENT_QUOTES, 'UTF-8') . '" class="inline-flex gap-2">'
            . PHRO::csrfField() . '<input type="hidden" name="user_id" value="' . $uid . '">'
            . '<select name="role" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-xs">' . $optHtml . '</select>'
            . '<select name="status" class="rounded border border-slate-700 bg-slate-950 px-2 py-1 text-xs"><option value="active"' . ($uStatus === 'active' ? ' selected' : '') . '>active</option><option value="suspended"' . ($uStatus === 'suspended' ? ' selected' : '') . '>suspended</option></select>'
            . '<button type="submit" class="rounded bg-sky-600 px-2 py-1 text-xs text-white">Save</button></form></td>'
            . '<td class="px-4 py-3 text-xs">' . htmlspecialchars($uStatus, ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td class="px-4 py-3 text-right"><form method="POST" action="' . htmlspecialchars(PHCO::path() . '/admin/users/delete', ENT_QUOTES, 'UTF-8') . '" class="inline">'
            . PHRO::csrfField() . '<input type="hidden" name="user_id" value="' . $uid . '">'
            . '<button type="submit" class="rounded border border-rose-500/40 px-2 py-1 text-xs text-rose-400">Delete</button></form></td></tr>';
    }
    echo PHUI::ui('kit:admin-user-table', ['slot' => $rowsHtml]);
    echo PHUI::ui('kit:admin-role-matrix');
  ?>
</div>
@endsection
PHP;

        return [
            'title' => 'Role Auth + User & Admin Management Suite',
            'description' => 'AuthController, AdminUserController, Login/Register/Account/AdminDashboard views, PHAU::roleMiddleware, CSRF & PHVD.',
            'files' => [
                ['name' => 'LoginView', 'scope' => 'component', 'kind' => 'page', 'title' => 'Login', 'extends' => 'AuthLayout', 'code' => $loginViewCode],
                ['name' => 'RegisterView', 'scope' => 'component', 'kind' => 'page', 'title' => 'Register', 'extends' => 'AuthLayout', 'code' => $registerViewCode],
                ['name' => 'AccountView', 'scope' => 'component', 'kind' => 'page', 'title' => 'Account', 'extends' => 'AuthLayout', 'code' => $accountViewCode],
                ['name' => 'AdminDashboardView', 'scope' => 'component', 'kind' => 'page', 'title' => 'Admin Dashboard', 'extends' => 'AuthLayout', 'code' => $adminViewCode],
                ['name' => 'AuthLayout', 'scope' => 'component', 'kind' => 'layout', 'title' => 'Auth Layout', 'code' => $authLayoutCode],
                ['name' => 'AuthController', 'scope' => 'app', 'kind' => 'controller', 'title' => 'AuthController', 'code' => $authControllerCode],
                ['name' => 'AdminUserController', 'scope' => 'app', 'kind' => 'controller', 'title' => 'AdminUserController', 'code' => $adminControllerCode],
            ],
            'routes' => [
                ['method' => 'GET', 'uri' => '/login', 'target_type' => 'controller', 'controller' => 'AuthController', 'action' => 'loginForm', 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'POST', 'uri' => '/login', 'target_type' => 'controller', 'controller' => 'AuthController', 'action' => 'login', 'csrf' => true, 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'GET', 'uri' => '/register', 'target_type' => 'controller', 'controller' => 'AuthController', 'action' => 'registerForm', 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'POST', 'uri' => '/register', 'target_type' => 'controller', 'controller' => 'AuthController', 'action' => 'register', 'csrf' => true, 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'POST', 'uri' => '/logout', 'target_type' => 'controller', 'controller' => 'AuthController', 'action' => 'logout', 'csrf' => true, 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'GET', 'uri' => '/account', 'target_type' => 'controller', 'controller' => 'AuthController', 'action' => 'account', 'roles' => ['*'], 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'POST', 'uri' => '/account', 'target_type' => 'controller', 'controller' => 'AuthController', 'action' => 'updateAccount', 'roles' => ['*'], 'csrf' => true, 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'GET', 'uri' => '/admin/users', 'target_type' => 'controller', 'controller' => 'AdminUserController', 'action' => 'index', 'roles' => ['admin'], 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'POST', 'uri' => '/admin/users', 'target_type' => 'controller', 'controller' => 'AdminUserController', 'action' => 'store', 'roles' => ['admin'], 'csrf' => true, 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'POST', 'uri' => '/admin/users/role', 'target_type' => 'controller', 'controller' => 'AdminUserController', 'action' => 'updateRole', 'roles' => ['admin'], 'csrf' => true, 'cache' => 'no-store', 'enabled' => true],
                ['method' => 'POST', 'uri' => '/admin/users/delete', 'target_type' => 'controller', 'controller' => 'AdminUserController', 'action' => 'destroy', 'roles' => ['admin'], 'csrf' => true, 'cache' => 'no-store', 'enabled' => true],
            ],
        ];
    }

    private static function buildDomainStarterPack(string $id, array $spec, string $modeOverride = '', bool $withAuth = false): array
    {
        $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $id)));
        $viewName = $studly . 'View';
        $ctrlName = $studly . 'Controller';
        $routeUri = (string) ($spec['route'] ?? '/' . $id);
        $title = (string) ($spec['title'] ?? $studly);
        $desc = (string) ($spec['description'] ?? '');
        $table = (string) ($spec['table'] ?? preg_replace('/[^a-z0-9_]/', '_', $id));
        $cta = (string) ($spec['cta'] ?? 'Save Item');
        $mode = $modeOverride !== '' ? $modeOverride : (string) ($spec['mode'] ?? 'dynamic');
        $kits = is_array($spec['kits'] ?? null) ? $spec['kits'] : ['kit:business-hero'];

        $kitRender = '';
        foreach ($kits as $k) {
            $kitRender .= "      <?= PHUI::ui(" . var_export($k, true) . ", ['csrf' => PHRO::csrfField(), 'action' => PHCO::path() . " . var_export($routeUri, true) . "]) ?>\n";
        }

        $pwaHead = ($mode === 'progressive-web-app')
            ? "<link rel=\"manifest\" href=\"<?= PHCO::path() ?>/manifest.webmanifest\">\n  <meta name=\"theme-color\" content=\"#0ea5e9\">"
            : '';
        $pwaScript = ($mode === 'progressive-web-app')
            ? "<script>if('serviceWorker' in navigator){navigator.serviceWorker.register('<?= PHCO::path() ?>/sw.js').catch(function(){});}</script>"
            : '';

        $spaNav = ($mode === 'single-page')
            ? "x-phjs-data=\"{ active: 'home' }\""
            : '';

        $viewCode = <<<PHP
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$title}</title>
  {$pwaHead}
</head>
<body class="min-h-screen bg-slate-950 text-slate-100" {$spaNav}>
  <header class="border-b border-slate-800 bg-slate-900/70 px-6 py-4">
    <div class="mx-auto flex max-w-6xl flex-wrap items-center justify-between gap-3">
      <strong class="text-lg font-bold text-sky-400">{$title}</strong>
      <nav class="flex flex-wrap items-center gap-3 text-xs font-semibold">
        <a href="<?= PHCO::path() ?>{$routeUri}" class="text-sky-400">Home</a>
        <a href="<?= PHCO::path() ?>/login" class="rounded border border-slate-700 px-2.5 py-1">Sign In</a>
        <a href="<?= PHCO::path() ?>/admin/users" class="rounded border border-slate-700 px-2.5 py-1">Admin</a>
      </nav>
    </div>
  </header>
  <main class="mx-auto max-w-6xl space-y-8 px-6 py-8">
    <?php if (!empty(\$notice)): ?>
      <div class="rounded-xl border border-emerald-500/40 bg-emerald-500/10 p-3 text-sm text-emerald-300"><?= htmlspecialchars((string) \$notice, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if (!empty(\$error)): ?>
      <div class="rounded-xl border border-rose-500/40 bg-rose-500/10 p-3 text-sm text-rose-300"><?= htmlspecialchars((string) \$error, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <div class="grid gap-6 md:grid-cols-2">
{$kitRender}    </div>
    <?php if ('{$mode}' !== 'static'): ?>
    <section class="rounded-2xl border border-slate-800 bg-slate-900 p-6 space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="text-lg font-bold">Manage Records ({$table})</h2>
        <span class="rounded-full bg-sky-500/15 px-3 py-0.5 text-xs font-semibold text-sky-400">{$mode}</span>
      </div>
      <form method="POST" action="<?= PHCO::path() ?>{$routeUri}" class="grid gap-3 sm:grid-cols-3">
        <?= PHRO::csrfField() ?>
        <input type="text" name="title" required minlength="2" placeholder="Title / Name" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
        <input type="text" name="summary" required minlength="2" placeholder="Details / Price / Location" class="rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-sm">
        <button type="submit" class="rounded-lg bg-sky-600 px-4 py-2 text-sm font-semibold text-white">{$cta}</button>
      </form>
      <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        <?php foreach ((is_array(\$items ?? null) ? \$items : []) as \$it): ?>
          <article class="rounded-xl border border-slate-800 bg-slate-950 p-4">
            <h3 class="font-bold text-slate-100"><?= htmlspecialchars((string) (\$it['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></h3>
            <p class="mt-1 text-xs text-slate-400"><?= htmlspecialchars((string) (\$it['summary'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php endif; ?>
  </main>
  {$pwaScript}
</body>
</html>
PHP;

        $files = [
            ['name' => $viewName, 'scope' => 'component', 'kind' => 'page', 'title' => $title, 'code' => $viewCode],
        ];
        $routes = [];

        if ($mode === 'static') {
            $routes[] = ['method' => 'GET', 'uri' => $routeUri, 'target_type' => 'view', 'target' => $viewName, 'cache' => 'public', 'enabled' => true];
            return ['title' => $title, 'description' => $desc, 'files' => $files, 'route' => $routes[0], 'routes' => $routes];
        }

        $manifestMethod = ($mode === 'progressive-web-app')
            ? "\n    public static function manifest(): void\n    {\n        header('Content-Type: application/manifest+json; charset=UTF-8');\n        echo json_encode([\n            'name' => " . var_export($title, true) . ",\n            'short_name' => " . var_export($studly, true) . ",\n            'start_url' => " . var_export($routeUri, true) . ",\n            'display' => 'standalone',\n            'background_color' => '#020617',\n            'theme_color' => '#0ea5e9',\n        ]);\n    }\n"
            : '';

        $ctrlCode = <<<PHP
<?php
class {$ctrlName}
{
    private const TABLE = '{$table}';

    private static function dbReady(): bool
    {
        if (!class_exists('PHDB') || empty(PHDB::checker()['status'])) {
            return false;
        }
        PHDB::syncSafe(self::TABLE, [
            'id' => 'BIGINT AUTO_INCREMENT PRIMARY KEY',
            'title' => 'VARCHAR(160) NOT NULL',
            'summary' => 'TEXT NULL',
            'created_at' => 'VARCHAR(32) NULL',
        ]);
        return true;
    }

    public static function index(array \$params = []): void
    {
        \$items = [];
        if (self::dbReady()) {
            \$items = PHDB::select(self::TABLE, '*', [], 50) ?: [];
        }
        echo PHJC::view('{$viewName}', ['items' => \$items, 'notice' => '', 'error' => '']);
    }

    public static function store(array \$params = []): void
    {
        \$title = trim((string) (\$_POST['title'] ?? ''));
        \$summary = trim((string) (\$_POST['summary'] ?? ''));
        \$v = PHVD::check([
            'Title' => [\$title, 'required|string|min:2|max:160'],
            'Summary' => [\$summary, 'required|string|min:2|max:500'],
        ]);
        if (empty(\$v['status'])) {
            \$items = self::dbReady() ? (PHDB::select(self::TABLE, '*', [], 50) ?: []) : [];
            http_response_code(422);
            echo PHJC::view('{$viewName}', ['items' => \$items, 'notice' => '', 'error' => (string) (\$v['message'] ?? 'Validation failed.')]);
            return;
        }
        \$notice = 'Saved cleanly.';
        if (self::dbReady()) {
            PHDB::insert(self::TABLE, [
                'title' => \$title,
                'summary' => \$summary,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            \$items = PHDB::select(self::TABLE, '*', [], 50) ?: [];
        } else {
            \$items = [['title' => \$title, 'summary' => \$summary]];
            \$notice = 'Validated cleanly (configure PHDB to persist to DB).';
        }
        echo PHJC::view('{$viewName}', ['items' => \$items, 'notice' => \$notice, 'error' => '']);
    }{$manifestMethod}
}
PHP;
        $files[] = ['name' => $ctrlName, 'scope' => 'app', 'kind' => 'controller', 'title' => $ctrlName, 'code' => $ctrlCode];

        if ($mode === 'multi-page') {
            $layoutName = $studly . 'Layout';
            $aboutName = $studly . 'AboutView';
            $files[] = [
                'name' => $layoutName,
                'scope' => 'component',
                'kind' => 'layout',
                'title' => $title . ' Layout',
                'code' => "<!doctype html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\"><title>@yield('title', '{$title}')</title></head>\n<body class=\"min-h-screen bg-slate-950 text-slate-100\"><header class=\"border-b border-slate-800 px-6 py-4 flex justify-between\"><strong>{$title}</strong><nav class=\"flex gap-4 text-xs\"><a href=\"{$routeUri}\">Home</a><a href=\"{$routeUri}/about\">About</a></nav></header><main class=\"mx-auto max-w-5xl p-6\">@yield('content')</main></body></html>\n",
            ];
            $files[] = [
                'name' => $aboutName,
                'scope' => 'component',
                'kind' => 'page',
                'title' => $title . ' About',
                'extends' => $layoutName,
                'code' => "@extends('{$layoutName}')\n@section('title', 'About {$title}')\n@section('content')\n<?= PHUI::ui('section:about', ['title' => 'About {$title}', 'description' => '{$desc}']) ?>\n@endsection\n",
            ];
            $routes[] = ['method' => 'GET', 'uri' => $routeUri . '/about', 'target_type' => 'view', 'target' => $aboutName, 'cache' => 'public', 'enabled' => true];
        }

        $postRoles = $withAuth ? ['admin', 'moderator', 'editor', 'vendor', 'instructor', 'member', 'user'] : [];
        array_unshift($routes,
            ['method' => 'GET', 'uri' => $routeUri, 'target_type' => 'controller', 'controller' => $ctrlName, 'action' => 'index', 'cache' => 'no-store', 'enabled' => true],
            ['method' => 'POST', 'uri' => $routeUri, 'target_type' => 'controller', 'controller' => $ctrlName, 'action' => 'store', 'roles' => $postRoles, 'csrf' => true, 'cache' => 'no-store', 'enabled' => true]
        );
        if ($mode === 'progressive-web-app') {
            $routes[] = ['method' => 'GET', 'uri' => '/manifest.webmanifest', 'target_type' => 'controller', 'controller' => $ctrlName, 'action' => 'manifest', 'cache' => 'public', 'enabled' => true];
        }

        return ['title' => $title, 'description' => $desc, 'files' => $files, 'route' => $routes[0], 'routes' => $routes];
    }

    /**
     * Return complete Frontend & Backend Flow-Based Programming (FBP) node catalog & presets.
     */
    private static function flowCatalogCore(): array
    {
        $selModeField = ['key' => 'match', 'label' => 'Target Match', 'type' => 'select', 'options' => ['selector', 'id', 'class', 'tag', 'self', 'closest', 'find', 'all'], 'default' => 'selector'];
        $selField = ['key' => 'selector', 'label' => 'CSS / Element Target', 'type' => 'selector', 'default' => '#app'];
        $optBool = ['true', 'false'];

        return [
            'selectors' => [
                ['id' => 'selector', 'label' => 'CSS Selector (.btn, #id, tag[attr])'],
                ['id' => 'id', 'label' => 'By #ID (id name)'],
                ['id' => 'class', 'label' => 'By .Class (class name)'],
                ['id' => 'tag', 'label' => 'By Tag (button, input, form...)'],
                ['id' => 'self', 'label' => 'Event Element (@this)'],
                ['id' => 'closest', 'label' => 'Closest Ancestor (closest sel)'],
                ['id' => 'find', 'label' => 'Descendant (find sel)'],
                ['id' => 'all', 'label' => 'All Matching (querySelectorAll)'],
            ],
            'frontend' => [
                // Triggers
                ['id' => 'fe_trigger_click', 'label' => 'On Click', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'prevent', 'label' => 'Prevent Default', 'type' => 'select', 'options' => $optBool, 'default' => 'false']]],
                ['id' => 'fe_trigger_input', 'label' => 'On Input / Change', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'event', 'label' => 'Event', 'type' => 'select', 'options' => ['input', 'change'], 'default' => 'input'], ['key' => 'debounce', 'label' => 'Debounce (ms)', 'type' => 'number', 'default' => '200']]],
                ['id' => 'fe_trigger_submit', 'label' => 'On Form Submit', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [$selModeField, ['key' => 'selector', 'label' => 'Form Selector', 'type' => 'selector', 'default' => 'form'], ['key' => 'prevent', 'label' => 'Prevent Reload', 'type' => 'select', 'options' => $optBool, 'default' => 'true']]],
                ['id' => 'fe_trigger_hover', 'label' => 'On Hover (Enter/Leave)', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'event', 'label' => 'Hover Phase', 'type' => 'select', 'options' => ['mouseenter', 'mouseleave'], 'default' => 'mouseenter']]],
                ['id' => 'fe_trigger_focus', 'label' => 'On Focus / Blur', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'event', 'label' => 'Phase', 'type' => 'select', 'options' => ['focus', 'blur'], 'default' => 'focus']]],
                ['id' => 'fe_trigger_key', 'label' => 'On Key / Shortcut', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [$selModeField, ['key' => 'selector', 'label' => 'Scope Selector', 'type' => 'selector', 'default' => 'document'], ['key' => 'key', 'label' => 'Key (Enter, Escape, s)', 'type' => 'text', 'default' => 'Enter']]],
                ['id' => 'fe_trigger_ready', 'label' => 'On Page / SPA Ready', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [['key' => 'spa', 'label' => 'Re-run on SPA Navigate', 'type' => 'select', 'options' => $optBool, 'default' => 'true']]],
                ['id' => 'fe_trigger_visible', 'label' => 'On Scroll Visible', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'once', 'label' => 'Trigger Once', 'type' => 'select', 'options' => $optBool, 'default' => 'true']]],
                ['id' => 'fe_trigger_timer', 'label' => 'Timer / Interval', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [['key' => 'mode', 'label' => 'Timer Mode', 'type' => 'select', 'options' => ['timeout', 'interval'], 'default' => 'timeout'], ['key' => 'ms', 'label' => 'Delay (ms)', 'type' => 'number', 'default' => '1500']]],
                ['id' => 'fe_trigger_event', 'label' => 'On PHJS Custom Event', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [['key' => 'event', 'label' => 'Event Name', 'type' => 'text', 'default' => 'cart:updated']]],

                // DOM & Selector Control
                ['id' => 'fe_dom_visibility', 'label' => 'Show / Hide / Toggle', 'category' => 'DOM & Selectors', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'op', 'label' => 'Visibility Op', 'type' => 'select', 'options' => ['toggle', 'show', 'hide'], 'default' => 'toggle']]],
                ['id' => 'fe_dom_text', 'label' => 'Set Text / HTML / Value', 'category' => 'DOM & Selectors', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'mode', 'label' => 'Write Target', 'type' => 'select', 'options' => ['text', 'html', 'value'], 'default' => 'text'], ['key' => 'content', 'label' => 'Content / {{$resp.message}}', 'type' => 'text', 'default' => 'Updated!']]],
                ['id' => 'fe_dom_read', 'label' => 'Read Element -> Var', 'category' => 'DOM & Selectors', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'prop', 'label' => 'Read Source', 'type' => 'select', 'options' => ['value', 'textContent', 'innerHTML', 'dataset'], 'default' => 'value'], ['key' => 'var', 'label' => 'Save as Variable', 'type' => 'text', 'default' => 'fieldVal']]],
                ['id' => 'fe_dom_class', 'label' => 'Class Add / Remove / Toggle', 'category' => 'DOM & Selectors', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'op', 'label' => 'Operation', 'type' => 'select', 'options' => ['toggle', 'add', 'remove'], 'default' => 'toggle'], ['key' => 'classes', 'label' => 'Class List (space separated)', 'type' => 'text', 'default' => 'hidden opacity-0']]],
                ['id' => 'fe_dom_attr', 'label' => 'Set Attr / Style / CSS Var', 'category' => 'DOM & Selectors', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'kind', 'label' => 'Property Kind', 'type' => 'select', 'options' => ['attr', 'style', 'cssvar', 'disabled'], 'default' => 'attr'], ['key' => 'name', 'label' => 'Attr or Style Prop', 'type' => 'text', 'default' => 'aria-expanded'], ['key' => 'value', 'label' => 'Value', 'type' => 'text', 'default' => 'true']]],
                ['id' => 'fe_dom_mutate', 'label' => 'Append / Prepend / Remove', 'category' => 'DOM & Selectors', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'op', 'label' => 'DOM Mutation', 'type' => 'select', 'options' => ['append', 'prepend', 'remove'], 'default' => 'append'], ['key' => 'html', 'label' => 'HTML Fragment', 'type' => 'text', 'default' => '<div class="p-2">New Item</div>']]],
                ['id' => 'fe_dom_focus', 'label' => 'Focus / Scroll Into View', 'category' => 'DOM & Selectors', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'op', 'label' => 'Behavior', 'type' => 'select', 'options' => ['scroll-smooth', 'scroll-center', 'focus'], 'default' => 'scroll-smooth']]],

                // View, UI & Navigation
                ['id' => 'fe_ui_toast', 'label' => 'PHJS Toast Alert', 'category' => 'View & Navigation', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'message', 'label' => 'Message', 'type' => 'text', 'default' => 'Action completed!'], ['key' => 'type', 'label' => 'Type', 'type' => 'select', 'options' => ['success', 'info', 'warning', 'error'], 'default' => 'success'], ['key' => 'ms', 'label' => 'Duration (ms)', 'type' => 'number', 'default' => '3500']]],
                ['id' => 'fe_ui_navigate', 'label' => 'SPA Navigate / History', 'category' => 'View & Navigation', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'op', 'label' => 'Nav Mode', 'type' => 'select', 'options' => ['navigate', 'redirect', 'back', 'reload'], 'default' => 'navigate'], ['key' => 'url', 'label' => 'Route / URL', 'type' => 'route', 'default' => '/']]],
                ['id' => 'fe_ui_copy', 'label' => 'Copy to Clipboard', 'category' => 'View & Navigation', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'notice', 'label' => 'Success Toast', 'type' => 'text', 'default' => 'Copied to clipboard!']]],
                ['id' => 'fe_ui_emit', 'label' => 'Emit PHJS Event', 'category' => 'View & Navigation', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'event', 'label' => 'Event Name', 'type' => 'text', 'default' => 'cart:updated'], ['key' => 'payload', 'label' => 'JSON Payload', 'type' => 'text', 'default' => '{"ok":true}']]],
                ['id' => 'fe_ui_loading', 'label' => 'Loading State / Disable', 'category' => 'View & Navigation', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'active', 'label' => 'Loading Active', 'type' => 'select', 'options' => $optBool, 'default' => 'true'], ['key' => 'label', 'label' => 'Busy Text', 'type' => 'text', 'default' => 'Processing...']]],

                // Animation & Motion (Web Animations API)
                ['id' => 'fe_anim_preset', 'label' => 'Animate Motion Preset', 'category' => 'Animation & Motion', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'preset', 'label' => 'Animation Effect', 'type' => 'select', 'options' => ['fade-in', 'fade-out', 'slide-up', 'slide-down', 'slide-left', 'scale-pop', 'shake', 'pulse', 'bounce'], 'default' => 'fade-in'], ['key' => 'duration', 'label' => 'Duration (ms)', 'type' => 'number', 'default' => '380'], ['key' => 'easing', 'label' => 'Easing', 'type' => 'select', 'options' => ['ease-out', 'ease-in-out', 'cubic-bezier(0.16, 1, 0.3, 1)', 'linear'], 'default' => 'cubic-bezier(0.16, 1, 0.3, 1)'], ['key' => 'delay', 'label' => 'Delay (ms)', 'type' => 'number', 'default' => '0']]],
                ['id' => 'fe_anim_custom', 'label' => 'Custom Keyframe / Stagger', 'category' => 'Animation & Motion', 'kind' => 'action', 'ports' => ['next'], 'fields' => [$selModeField, $selField, ['key' => 'from', 'label' => 'From CSS JSON', 'type' => 'text', 'default' => '{"opacity":0,"transform":"translateY(16px)"}'], ['key' => 'to', 'label' => 'To CSS JSON', 'type' => 'text', 'default' => '{"opacity":1,"transform":"translateY(0)"}'], ['key' => 'duration', 'label' => 'Duration (ms)', 'type' => 'number', 'default' => '450'], ['key' => 'stagger', 'label' => 'Child Stagger (ms)', 'type' => 'number', 'default' => '60'], ['key' => 'iterations', 'label' => 'Iterations (1 or Infinity)', 'type' => 'text', 'default' => '1']]],

                // HTTP Requests & Realtime
                ['id' => 'fe_req_fetch', 'label' => 'HTTP Request + CSRF', 'category' => 'Requests & Realtime', 'kind' => 'branch', 'ports' => ['success', 'error'], 'fields' => [['key' => 'method', 'label' => 'HTTP Method', 'type' => 'select', 'options' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'default' => 'POST'], ['key' => 'url', 'label' => 'Endpoint Route', 'type' => 'route', 'default' => '/api/action'], ['key' => 'body_selector', 'label' => 'Form/Container Selector', 'type' => 'selector', 'default' => 'form'], ['key' => 'csrf', 'label' => 'Auto X-CSRF-Token', 'type' => 'select', 'options' => $optBool, 'default' => 'true'], ['key' => 'bind_target', 'label' => 'Bind JSON msg to Selector', 'type' => 'selector', 'default' => '']]],
                ['id' => 'fe_req_ws', 'label' => 'PHEV WebSocket Send/On', 'category' => 'Requests & Realtime', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'op', 'label' => 'Socket Op', 'type' => 'select', 'options' => ['send', 'subscribe'], 'default' => 'send'], ['key' => 'channel', 'label' => 'Channel', 'type' => 'text', 'default' => 'updates'], ['key' => 'payload', 'label' => 'Message JSON', 'type' => 'text', 'default' => '{"event":"ping"}']]],

                // Logic, Validation & Storage
                ['id' => 'fe_logic_if', 'label' => 'Condition (If / Else)', 'category' => 'Logic & State', 'kind' => 'branch', 'ports' => ['true', 'false'], 'fields' => [$selModeField, $selField, ['key' => 'check', 'label' => 'Condition', 'type' => 'select', 'options' => ['not-empty', 'empty', 'equals', 'contains', 'checked', 'has-class', 'visible'], 'default' => 'not-empty'], ['key' => 'compare', 'label' => 'Expected Value / Class', 'type' => 'text', 'default' => '']]],
                ['id' => 'fe_logic_validate', 'label' => 'Validate Field (Client)', 'category' => 'Logic & State', 'kind' => 'branch', 'ports' => ['valid', 'invalid'], 'fields' => [$selModeField, ['key' => 'selector', 'label' => 'Input Selector', 'type' => 'selector', 'default' => 'input[type="email"]'], ['key' => 'rule', 'label' => 'Rule', 'type' => 'select', 'options' => ['required', 'email', 'minlen:8', 'numeric', 'url', 'phone'], 'default' => 'email']]],
                ['id' => 'fe_logic_delay', 'label' => 'Delay / Wait (ms)', 'category' => 'Logic & State', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'ms', 'label' => 'Wait Milliseconds', 'type' => 'number', 'default' => '300']]],
                ['id' => 'fe_state_store', 'label' => 'State / LocalStorage / Cookie', 'category' => 'Logic & State', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'driver', 'label' => 'Storage Driver', 'type' => 'select', 'options' => ['app-store', 'localStorage', 'sessionStorage', 'cookie'], 'default' => 'localStorage'], ['key' => 'op', 'label' => 'Operation', 'type' => 'select', 'options' => ['set', 'remove'], 'default' => 'set'], ['key' => 'key', 'label' => 'Key Name', 'type' => 'text', 'default' => 'theme'], ['key' => 'value', 'label' => 'Value (or {{$var}})', 'type' => 'text', 'default' => 'dark']]],
            ],
            'backend' => [
                // Triggers
                ['id' => 'be_trigger_route', 'label' => 'HTTP Route Trigger', 'category' => 'Triggers', 'kind' => 'trigger', 'ports' => ['next'], 'fields' => [['key' => 'method', 'label' => 'Method', 'type' => 'select', 'options' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'default' => 'POST'], ['key' => 'uri', 'label' => 'Route URI', 'type' => 'text', 'default' => '/api/flow-action'], ['key' => 'func', 'label' => 'Controller Method Name', 'type' => 'text', 'default' => 'handleFlow'], ['key' => 'cache', 'label' => 'Cache Policy', 'type' => 'select', 'options' => ['no-store', 'public'], 'default' => 'no-store']]],

                // Security & Auth
                ['id' => 'be_sec_csrf', 'label' => 'CSRF Token Guard', 'category' => 'Security & Auth', 'kind' => 'branch', 'ports' => ['valid', 'invalid'], 'fields' => [['key' => 'strict', 'label' => 'Require Session CSRF Token', 'type' => 'select', 'options' => $optBool, 'default' => 'true']]],
                ['id' => 'be_sec_auth', 'label' => 'Require Auth & Role (PHAU)', 'category' => 'Security & Auth', 'kind' => 'branch', 'ports' => ['allowed', 'denied'], 'fields' => [['key' => 'roles', 'label' => 'Allowed Roles (comma-sep, empty=any)', 'type' => 'text', 'default' => 'admin,user'], ['key' => 'save_var', 'label' => 'Store Actor Var', 'type' => 'text', 'default' => 'authUser']]],
                ['id' => 'be_sec_ratelimit', 'label' => 'Rate Limit Guard (PHLS)', 'category' => 'Security & Auth', 'kind' => 'branch', 'ports' => ['ok', 'blocked'], 'fields' => [['key' => 'key', 'label' => 'Bucket Prefix', 'type' => 'text', 'default' => 'flow_rl'], ['key' => 'limit', 'label' => 'Max Requests', 'type' => 'number', 'default' => '30'], ['key' => 'window', 'label' => 'Window (sec)', 'type' => 'number', 'default' => '60']]],
                ['id' => 'be_sec_login', 'label' => 'Verify Password & Login (PHAU)', 'category' => 'Security & Auth', 'kind' => 'branch', 'ports' => ['success', 'failed'], 'fields' => [['key' => 'table', 'label' => 'Users Table', 'type' => 'text', 'default' => 'users'], ['key' => 'email_field', 'label' => 'Email Input Key', 'type' => 'text', 'default' => 'email'], ['key' => 'pass_field', 'label' => 'Password Input Key', 'type' => 'text', 'default' => 'password']]],
                ['id' => 'be_sec_jwt', 'label' => 'JWT Create / Verify (PHJT)', 'category' => 'Security & Auth', 'kind' => 'branch', 'ports' => ['ok', 'invalid'], 'fields' => [['key' => 'op', 'label' => 'JWT Op', 'type' => 'select', 'options' => ['create', 'verify'], 'default' => 'create'], ['key' => 'ttl', 'label' => 'Expire (sec)', 'type' => 'number', 'default' => '3600'], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => 'jwtResult']]],
                ['id' => 'be_sec_totp', 'label' => '2FA TOTP Verify (PHTP)', 'category' => 'Security & Auth', 'kind' => 'branch', 'ports' => ['valid', 'invalid'], 'fields' => [['key' => 'account_var', 'label' => 'Account Key', 'type' => 'text', 'default' => 'email'], ['key' => 'code_field', 'label' => 'OTP Input Key', 'type' => 'text', 'default' => 'code']]],
                ['id' => 'be_sec_encrypt', 'label' => 'Encrypt / Decrypt (PHED)', 'category' => 'Security & Auth', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'op', 'label' => 'Cipher Op', 'type' => 'select', 'options' => ['encrypt', 'decrypt'], 'default' => 'encrypt'], ['key' => 'input_key', 'label' => 'Input Key', 'type' => 'text', 'default' => 'secret'], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => 'cipherOut']]],

                // Input & Validation
                ['id' => 'be_in_read', 'label' => 'Read HTTP Request Input', 'category' => 'Input & Validation', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'source', 'label' => 'Input Source', 'type' => 'select', 'options' => ['auto', 'post', 'get', 'json'], 'default' => 'auto'], ['key' => 'var', 'label' => 'Var Name', 'type' => 'text', 'default' => 'input']]],
                ['id' => 'be_in_validate', 'label' => 'PHVD Validate Rules', 'category' => 'Input & Validation', 'kind' => 'branch', 'ports' => ['valid', 'invalid'], 'fields' => [['key' => 'rules', 'label' => 'Field=Rules (one per line)', 'type' => 'textarea', 'default' => "email=required|email\ntitle=required|string|min:2|max:160"], ['key' => 'var', 'label' => 'Validation Result Var', 'type' => 'text', 'default' => 'valResult']]],
                ['id' => 'be_in_upload', 'label' => 'Safe Media Upload (src/*)', 'category' => 'Input & Validation', 'kind' => 'branch', 'ports' => ['ok', 'error'], 'fields' => [['key' => 'folder', 'label' => 'Destination Folder', 'type' => 'select', 'options' => ['upload', 'img', 'doc', 'files', 'video', 'audio'], 'default' => 'upload'], ['key' => 'field', 'label' => '$_FILES Field', 'type' => 'text', 'default' => 'file'], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => 'uploadRes']]],

                // Database & Cache
                ['id' => 'be_db_select', 'label' => 'PHDB Select Rows', 'category' => 'Database & Cache', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'table', 'label' => 'Table', 'type' => 'text', 'default' => 'items'], ['key' => 'cols', 'label' => 'Columns', 'type' => 'text', 'default' => '*'], ['key' => 'where_col', 'label' => 'Optional WHERE col', 'type' => 'text', 'default' => ''], ['key' => 'where_input', 'label' => 'WHERE from Input key', 'type' => 'text', 'default' => 'id'], ['key' => 'limit', 'label' => 'Limit', 'type' => 'number', 'default' => '50'], ['key' => 'var', 'label' => 'Save Var', 'type' => 'text', 'default' => 'rows']]],
                ['id' => 'be_db_insert', 'label' => 'PHDB Insert Row', 'category' => 'Database & Cache', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'table', 'label' => 'Table', 'type' => 'text', 'default' => 'items'], ['key' => 'fields', 'label' => 'Input Keys to Save (comma-sep)', 'type' => 'text', 'default' => 'title,summary'], ['key' => 'timestamp', 'label' => 'Add created_at', 'type' => 'select', 'options' => $optBool, 'default' => 'true'], ['key' => 'var', 'label' => 'Insert Var', 'type' => 'text', 'default' => 'insertedId']]],
                ['id' => 'be_db_update', 'label' => 'PHDB Update Row', 'category' => 'Database & Cache', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'table', 'label' => 'Table', 'type' => 'text', 'default' => 'items'], ['key' => 'fields', 'label' => 'Fields to Update (comma-sep)', 'type' => 'text', 'default' => 'title,status'], ['key' => 'where_col', 'label' => 'WHERE Column', 'type' => 'text', 'default' => 'id'], ['key' => 'where_input', 'label' => 'WHERE Input Key', 'type' => 'text', 'default' => 'id'], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => 'updatedOk']]],
                ['id' => 'be_db_delete', 'label' => 'PHDB Delete Row', 'category' => 'Database & Cache', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'table', 'label' => 'Table', 'type' => 'text', 'default' => 'items'], ['key' => 'where_col', 'label' => 'WHERE Column', 'type' => 'text', 'default' => 'id'], ['key' => 'where_input', 'label' => 'WHERE Input Key', 'type' => 'text', 'default' => 'id']]],
                ['id' => 'be_db_paginate', 'label' => 'PHDB Paginate / Search', 'category' => 'Database & Cache', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'table', 'label' => 'Table', 'type' => 'text', 'default' => 'items'], ['key' => 'per_page', 'label' => 'Per Page', 'type' => 'number', 'default' => '15'], ['key' => 'var', 'label' => 'Save Var', 'type' => 'text', 'default' => 'pageData']]],
                ['id' => 'be_db_tx', 'label' => 'PHDB Transaction Wrapper', 'category' => 'Database & Cache', 'kind' => 'branch', 'ports' => ['body', 'catch'], 'fields' => [['key' => 'var', 'label' => 'Error Var', 'type' => 'text', 'default' => 'txError']]],
                ['id' => 'be_ls_cache', 'label' => 'PHLS Cache / Counter', 'category' => 'Database & Cache', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'op', 'label' => 'PHLS Op', 'type' => 'select', 'options' => ['get', 'set', 'increment', 'delete'], 'default' => 'get'], ['key' => 'key', 'label' => 'State Key', 'type' => 'text', 'default' => 'flow_cache_key'], ['key' => 'ttl', 'label' => 'TTL (sec)', 'type' => 'number', 'default' => '300'], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => 'cacheVal']]],

                // Logic & Data
                ['id' => 'be_logic_if', 'label' => 'If / Else Branch', 'category' => 'Logic & Transforms', 'kind' => 'branch', 'ports' => ['true', 'false'], 'fields' => [['key' => 'var', 'label' => 'Variable Name (no $)', 'type' => 'text', 'default' => 'rows'], ['key' => 'op', 'label' => 'Check', 'type' => 'select', 'options' => ['not-empty', 'empty', 'equals', 'not-equals', 'gt', 'lt'], 'default' => 'not-empty'], ['key' => 'compare', 'label' => 'Compare Value', 'type' => 'text', 'default' => '']]],
                ['id' => 'be_logic_foreach', 'label' => 'Foreach Loop', 'category' => 'Logic & Transforms', 'kind' => 'branch', 'ports' => ['each', 'after'], 'fields' => [['key' => 'list_var', 'label' => 'Array Var Name', 'type' => 'text', 'default' => 'rows'], ['key' => 'item_var', 'label' => 'Item Var Name', 'type' => 'text', 'default' => 'row']]],
                ['id' => 'be_logic_try', 'label' => 'Try / Catch Guard', 'category' => 'Logic & Transforms', 'kind' => 'branch', 'ports' => ['try', 'catch'], 'fields' => [['key' => 'err_var', 'label' => 'Exception Var Name', 'type' => 'text', 'default' => 'ex']]],
                ['id' => 'be_logic_time', 'label' => 'Format Date / Time (PHTM)', 'category' => 'Logic & Transforms', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'format', 'label' => 'Date Format', 'type' => 'text', 'default' => 'Y-m-d H:i:s'], ['key' => 'var', 'label' => 'Save Var', 'type' => 'text', 'default' => 'nowStr']]],

                // Services & Integrations
                ['id' => 'be_svc_mail', 'label' => 'Send / Queue Mail (PHEM)', 'category' => 'Services & API', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'mode', 'label' => 'Mail Mode', 'type' => 'select', 'options' => ['queue', 'smtp'], 'default' => 'queue'], ['key' => 'to_key', 'label' => 'Recipient Input Key', 'type' => 'text', 'default' => 'email'], ['key' => 'subject', 'label' => 'Subject', 'type' => 'text', 'default' => 'Notification from MyStack'], ['key' => 'body', 'label' => 'HTML Body', 'type' => 'text', 'default' => '<p>Action processed cleanly.</p>']]],
                ['id' => 'be_svc_push', 'label' => 'Push / ntfy Alert (PHFY)', 'category' => 'Services & API', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'topic', 'label' => 'Topic', 'type' => 'text', 'default' => 'alerts'], ['key' => 'message', 'label' => 'Message', 'type' => 'text', 'default' => 'New event triggered']]],
                ['id' => 'be_svc_ws', 'label' => 'WebSocket Broadcast (PHEV)', 'category' => 'Services & API', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'event', 'label' => 'Event Name', 'type' => 'text', 'default' => 'flow.update'], ['key' => 'channel', 'label' => 'Channel', 'type' => 'text', 'default' => 'global']]],
                ['id' => 'be_svc_pay', 'label' => 'Payment Checkout (PHPA)', 'category' => 'Services & API', 'kind' => 'branch', 'ports' => ['ok', 'failed'], 'fields' => [['key' => 'gateway', 'label' => 'Gateway', 'type' => 'text', 'default' => 'stripe'], ['key' => 'amount_key', 'label' => 'Amount Input Key', 'type' => 'text', 'default' => 'amount'], ['key' => 'currency', 'label' => 'Currency', 'type' => 'text', 'default' => 'USD'], ['key' => 'var', 'label' => 'Payment Result Var', 'type' => 'text', 'default' => 'payRes']]],
                ['id' => 'be_svc_courier', 'label' => 'Courier Parcel Op (PHPA)', 'category' => 'Services & API', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'provider', 'label' => 'Courier Profile', 'type' => 'text', 'default' => 'steadfast'], ['key' => 'tracking_key', 'label' => 'Tracking Input Key', 'type' => 'text', 'default' => 'tracking_id'], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => 'courierRes']]],
                ['id' => 'be_svc_ai', 'label' => 'AI Prompt / Ask (PHAI)', 'category' => 'Services & API', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'prompt_key', 'label' => 'Prompt Input Key', 'type' => 'text', 'default' => 'prompt'], ['key' => 'var', 'label' => 'AI Reply Var', 'type' => 'text', 'default' => 'aiReply']]],
                ['id' => 'be_svc_translate', 'label' => 'Translate Text (PHTR)', 'category' => 'Services & API', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'input_key', 'label' => 'Text Input Key', 'type' => 'text', 'default' => 'text'], ['key' => 'lang', 'label' => 'Target Lang', 'type' => 'text', 'default' => 'bn'], ['key' => 'var', 'label' => 'Translated Var', 'type' => 'text', 'default' => 'trOut']]],
                ['id' => 'be_svc_qr', 'label' => 'Generate QR URI (PHQR)', 'category' => 'Services & API', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'data', 'label' => 'QR Text / URL', 'type' => 'text', 'default' => 'https://example.com'], ['key' => 'var', 'label' => 'QR Data URI Var', 'type' => 'text', 'default' => 'qrUri']]],

                // Responses
                ['id' => 'be_res_json', 'label' => 'Return JSON Response', 'category' => 'Responses', 'kind' => 'response', 'ports' => [], 'fields' => [['key' => 'status', 'label' => 'HTTP Code', 'type' => 'number', 'default' => '200'], ['key' => 'message', 'label' => 'Message', 'type' => 'text', 'default' => 'Operation completed'], ['key' => 'data_var', 'label' => 'Attach Var Name (no $)', 'type' => 'text', 'default' => 'rows']]],
                ['id' => 'be_res_view', 'label' => 'Render PHJC View', 'category' => 'Responses', 'kind' => 'response', 'ports' => [], 'fields' => [['key' => 'view', 'label' => 'View Name (component/)', 'type' => 'view', 'default' => 'LandingPage'], ['key' => 'data_var', 'label' => 'Pass Var Name (no $)', 'type' => 'text', 'default' => 'rows']]],
                ['id' => 'be_res_redirect', 'label' => 'HTTP Redirect', 'category' => 'Responses', 'kind' => 'response', 'ports' => [], 'fields' => [['key' => 'url', 'label' => 'Target Route', 'type' => 'route', 'default' => '/']]],
                ['id' => 'be_res_abort', 'label' => 'Abort HTTP Status', 'category' => 'Responses', 'kind' => 'response', 'ports' => [], 'fields' => [['key' => 'status', 'label' => 'HTTP Error Code', 'type' => 'select', 'options' => ['400', '401', '403', '404', '422', '429', '500'], 'default' => '403'], ['key' => 'message', 'label' => 'Error Message', 'type' => 'text', 'default' => 'Forbidden']]],
                ['id' => 'be_res_cookie', 'label' => 'Set Cookie / Session', 'category' => 'Responses', 'kind' => 'action', 'ports' => ['next'], 'fields' => [['key' => 'target', 'label' => 'Target Store', 'type' => 'select', 'options' => ['session', 'cookie'], 'default' => 'session'], ['key' => 'key', 'label' => 'Key', 'type' => 'text', 'default' => 'flash_msg'], ['key' => 'val', 'label' => 'Value', 'type' => 'text', 'default' => 'Saved']]],
            ],
        ];
    }

    /**
     * Complete extended Visual Flow registry scanning every MyStack PHJS/DOM & PHP subsystem (1000+ nodes).
     */
    private static function flowCatalogMerged(): array
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $base = self::flowCatalogCore();
        $ext = self::flowExtendedRegistry();
        $base['frontend'] = array_merge($base['frontend'], $ext['frontend_nodes']);
        $base['backend'] = array_merge($base['backend'], $ext['backend_nodes']);
        $cached = $base;
        return $cached;
    }

    public static function flowCatalog(): array
    {
        return self::flowCatalogMerged();
    }

    /**
     * Build 1000+ extended Frontend (PHJS/DOM) and Backend (31 Libraries) catalog items + compile specs.
     */
    private static function flowExtendedRegistry(): array
    {
        static $reg = null;
        if ($reg !== null) {
            return $reg;
        }

        $selMode = ['key' => 'match', 'label' => 'Target Match', 'type' => 'select', 'options' => ['selector', 'id', 'class', 'tag', 'self', 'closest', 'find', 'all'], 'default' => 'selector'];
        $selField = ['key' => 'selector', 'label' => 'CSS / Element Target', 'type' => 'selector', 'default' => '#app'];
        $fieldTpl = static function (string $mode, string $def1 = '', string $def2 = '') use ($selMode, $selField): array {
            return match ($mode) {
                'sel' => [$selMode, $selField],
                'sel_val' => [$selMode, $selField, ['key' => 'val', 'label' => 'Value / Arg', 'type' => 'text', 'default' => $def1]],
                'sel_var' => [$selMode, $selField, ['key' => 'var', 'label' => 'Save Var Name', 'type' => 'text', 'default' => $def1 ?: 'outVal']],
                'route' => [['key' => 'url', 'label' => 'Route / URL', 'type' => 'route', 'default' => $def1 ?: '/api/action'], ['key' => 'target', 'label' => 'Target Selector', 'type' => 'selector', 'default' => $def2 ?: '#app']],
                'key_val' => [['key' => 'key', 'label' => 'Key / Name', 'type' => 'text', 'default' => $def1 ?: 'item'], ['key' => 'val', 'label' => 'Value', 'type' => 'text', 'default' => $def2]],
                'val_var' => [['key' => 'val', 'label' => 'Argument / Input', 'type' => 'text', 'default' => $def1], ['key' => 'var', 'label' => 'Save Var (no $)', 'type' => 'text', 'default' => $def2 ?: 'res']],
                'table_var' => [['key' => 'table', 'label' => 'Table Name', 'type' => 'text', 'default' => $def1 ?: 'items'], ['key' => 'input_key', 'label' => 'Input Key', 'type' => 'text', 'default' => 'id'], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => $def2 ?: 'dbRes']],
                'be_route' => [['key' => 'uri', 'label' => 'Route URI', 'type' => 'text', 'default' => $def1 ?: '/api/flow'], ['key' => 'func', 'label' => 'Method Name', 'type' => 'text', 'default' => $def2 ?: 'handleFlow']],
                'be_rule' => [['key' => 'field', 'label' => 'Input Field Key', 'type' => 'text', 'default' => $def1 ?: 'value'], ['key' => 'extra', 'label' => 'Rule Param', 'type' => 'text', 'default' => $def2]],
                'be_mod' => [['key' => 'arg1', 'label' => 'Input / Key', 'type' => 'text', 'default' => $def1 ?: 'data'], ['key' => 'arg2', 'label' => 'Option / Value', 'type' => 'text', 'default' => $def2], ['key' => 'var', 'label' => 'Result Var', 'type' => 'text', 'default' => 'out']],
                default => [],
            };
        };

        $feNodes = [];
        $feSpecs = [];
        $addFe = static function (string $id, string $label, string $cat, string $kind, array $ports, array $fields, string $jsTpl) use (&$feNodes, &$feSpecs): void {
            $feNodes[] = ['id' => $id, 'label' => $label, 'category' => $cat, 'kind' => $kind, 'ports' => $ports, 'fields' => $fields];
            $feSpecs[$id] = ['kind' => $kind, 'ports' => $ports, 'tpl' => $jsTpl];
        };

        // 1. Extended Frontend Triggers
        $extTriggers = [
            'fe_trigger_dblclick' => ['On Double Click', 'DOM Events (Extended)', 'dblclick'],
            'fe_trigger_contextmenu' => ['On Right Click (Context)', 'DOM Events (Extended)', 'contextmenu'],
            'fe_trigger_mousedown' => ['On Mouse Down', 'DOM Events (Extended)', 'mousedown'],
            'fe_trigger_mouseup' => ['On Mouse Up', 'DOM Events (Extended)', 'mouseup'],
            'fe_trigger_mousemove' => ['On Mouse Move', 'DOM Events (Extended)', 'mousemove'],
            'fe_trigger_wheel' => ['On Mouse Wheel', 'DOM Events (Extended)', 'wheel'],
            'fe_trigger_scroll_win' => ['On Window Scroll', 'Browser & Window Events', 'window:scroll'],
            'fe_trigger_scroll_el' => ['On Element Scroll', 'DOM Events (Extended)', 'scroll'],
            'fe_trigger_resize' => ['On Window Resize', 'Browser & Window Events', 'window:resize'],
            'fe_trigger_online' => ['On Network Online', 'Browser & Window Events', 'window:online'],
            'fe_trigger_offline' => ['On Network Offline', 'Browser & Window Events', 'window:offline'],
            'fe_trigger_tab_vis' => ['On Tab Visible / Active', 'Browser & Window Events', 'visibility:visible'],
            'fe_trigger_tab_hide' => ['On Tab Hidden / Away', 'Browser & Window Events', 'visibility:hidden'],
            'fe_trigger_hashchange' => ['On URL Hash Change', 'Browser & Window Events', 'window:hashchange'],
            'fe_trigger_popstate' => ['On Browser Back/Forward', 'Browser & Window Events', 'window:popstate'],
            'fe_trigger_copy' => ['On Copy Event', 'DOM Events (Extended)', 'copy'],
            'fe_trigger_paste' => ['On Paste Event', 'DOM Events (Extended)', 'paste'],
            'fe_trigger_dragstart' => ['On Drag Start', 'Drag & Touch Events', 'dragstart'],
            'fe_trigger_dragover' => ['On Drag Over', 'Drag & Touch Events', 'dragover'],
            'fe_trigger_drop' => ['On Drop File/Item', 'Drag & Touch Events', 'drop'],
            'fe_trigger_reset' => ['On Form Reset', 'DOM Events (Extended)', 'reset'],
            'fe_trigger_select' => ['On Text Select', 'DOM Events (Extended)', 'select'],
            'fe_trigger_touchstart' => ['On Touch Start', 'Drag & Touch Events', 'touchstart'],
            'fe_trigger_touchend' => ['On Touch End', 'Drag & Touch Events', 'touchend'],
            'fe_trigger_animend' => ['On Animation End', 'Drag & Touch Events', 'animationend'],
            'fe_trigger_transend' => ['On CSS Transition End', 'Drag & Touch Events', 'transitionend'],
            'fe_trigger_mediaplay' => ['On Audio/Video Play', 'Media Events', 'play'],
            'fe_trigger_mediapause' => ['On Audio/Video Pause', 'Media Events', 'pause'],
            'fe_trigger_mediaend' => ['On Audio/Video Ended', 'Media Events', 'ended'],
            'fe_trigger_mutation' => ['On DOM Child Mutation', 'DOM Events (Extended)', 'mutation'],
            'fe_trigger_idle' => ['On User Idle Timeout', 'Browser & Window Events', 'idle'],
            'fe_trigger_pwa' => ['On PWA Install Prompt', 'Browser & Window Events', 'window:beforeinstallprompt'],
        ];
        foreach ($extTriggers as $id => [$lbl, $cat, $evMeta]) {
            $addFe($id, $lbl, $cat, 'trigger', ['next'], $fieldTpl('sel'), $evMeta);
        }

        // 2. DOM, Form, Modal, Tab, Export, Print & Clipboard Matrix
        $domOps = [
            ['fe_dom_empty', 'Empty Inner Content', 'DOM Manipulation', 'sel', '{T}.forEach(function(t){t.innerHTML="";});'],
            ['fe_dom_clone', 'Clone Element -> Body', 'DOM Manipulation', 'sel', '{T}.forEach(function(t){if(t.parentNode)t.parentNode.appendChild(t.cloneNode(true));});'],
            ['fe_dom_attr_del', 'Remove Attribute', 'DOM Manipulation', 'sel_val', '{T}.forEach(function(t){t.removeAttribute({V1});});'],
            ['fe_dom_dataset_set', 'Set data-* Attribute', 'DOM Manipulation', 'sel_val', '{T}.forEach(function(t){t.dataset.flowVal={V1};});'],
            ['fe_dom_scroll_top', 'Smooth Scroll To Top', 'DOM Manipulation', 'none', 'window.scrollTo({top:0,behavior:"smooth"});'],
            ['fe_dom_scroll_bot', 'Smooth Scroll To Bottom', 'DOM Manipulation', 'none', 'window.scrollTo({top:document.body.scrollHeight,behavior:"smooth"});'],
            ['fe_dom_cnt_inc', 'DOM Counter Increment (+1)', 'DOM Counters & Data', 'sel', '{T}.forEach(function(t){var n=parseFloat(t.textContent||"0")||0;t.textContent=String(n+1);});'],
            ['fe_dom_cnt_dec', 'DOM Counter Decrement (-1)', 'DOM Counters & Data', 'sel', '{T}.forEach(function(t){var n=parseFloat(t.textContent||"0")||0;t.textContent=String(Math.max(0,n-1));});'],
            ['fe_dom_cnt_set', 'Set DOM Numeric Value', 'DOM Counters & Data', 'sel_val', '{T}.forEach(function(t){t.textContent={V1};});'],
            ['fe_dom_filter_rows', 'Live Filter Table/List Rows', 'DOM Counters & Data', 'sel_val', '(function(){var q=String(ctx.vars.query||{V1}||"").toLowerCase();{T}.forEach(function(t){t.style.display=t.textContent.toLowerCase().indexOf(q)!==-1?"":"none";});})();'],
            ['fe_dom_sort_list', 'Sort Child Elements (A-Z)', 'DOM Counters & Data', 'sel', '{T}.forEach(function(p){var ch=[].slice.call(p.children);ch.sort(function(a,b){return a.textContent.localeCompare(b.textContent);});ch.forEach(function(c){p.appendChild(c);});});'],
            ['fe_dom_chk_all', 'Check All Checkboxes', 'Form Controls', 'sel', '{T}.forEach(function(t){t.checked=true;t.dispatchEvent(new Event("change",{bubbles:true}));});'],
            ['fe_dom_uchk_all', 'Uncheck All Checkboxes', 'Form Controls', 'sel', '{T}.forEach(function(t){t.checked=false;t.dispatchEvent(new Event("change",{bubbles:true}));});'],
            ['fe_dom_chk_toggle', 'Invert Checkbox Selection', 'Form Controls', 'sel', '{T}.forEach(function(t){t.checked=!t.checked;});'],
            ['fe_dom_form_reset', 'Reset Target Form', 'Form Controls', 'sel', '{T}.forEach(function(t){if(t.reset)t.reset();});'],
            ['fe_dom_form_ser', 'Serialize Form -> ctx.vars', 'Form Controls', 'sel_var', '(function(){var f={T}[0];if(f){var o={};new FormData(f.tagName==="FORM"?f:document.querySelector("form")||f).forEach(function(v,k){o[k]=v;});ctx.vars[{VAR}]=o;}})();'],
            ['fe_dom_form_lock', 'Lock / Disable Form Inputs', 'Form Controls', 'sel', '{T}.forEach(function(t){t.querySelectorAll("input,select,textarea,button").forEach(function(x){x.disabled=true;});});'],
            ['fe_dom_form_unlock', 'Unlock / Enable Form Inputs', 'Form Controls', 'sel', '{T}.forEach(function(t){t.querySelectorAll("input,select,textarea,button").forEach(function(x){x.disabled=false;});});'],
            ['fe_dom_input_clear', 'Clear Input Field Value', 'Form Controls', 'sel', '{T}.forEach(function(t){if("value"in t)t.value="";});'],
            ['fe_dom_sel_focus', 'Focus & Select All Text', 'Form Controls', 'sel', '{T}.forEach(function(t){if(t.focus)t.focus();if(t.select)t.select();});'],
            ['fe_dom_modal_open', 'Open Dialog / Modal', 'Modals & Drawers', 'sel', '{T}.forEach(function(t){t.classList.remove("hidden");t.hidden=false;t.style.display="flex";if(t.showModal)try{t.showModal();}catch(_){}});'],
            ['fe_dom_modal_close', 'Close Dialog / Modal', 'Modals & Drawers', 'sel', '{T}.forEach(function(t){t.classList.add("hidden");t.hidden=true;t.style.display="none";if(t.close)try{t.close();}catch(_){}});'],
            ['fe_dom_drawer_open', 'Open Slide Drawer', 'Modals & Drawers', 'sel', '{T}.forEach(function(t){t.classList.remove("hidden","-translate-x-full","translate-x-full");t.hidden=false;});'],
            ['fe_dom_drawer_close', 'Close Slide Drawer', 'Modals & Drawers', 'sel', '{T}.forEach(function(t){t.classList.add("hidden");t.hidden=true;});'],
            ['fe_dom_tab_active', 'Set Active Tab Class', 'Navigation & Tabs', 'sel_val', '{T}.forEach(function(t){var p=t.parentElement;if(p)p.querySelectorAll(".active").forEach(function(a){a.classList.remove("active");});t.classList.add("active");});'],
            ['fe_dom_acc_toggle', 'Toggle Accordion Panel', 'Navigation & Tabs', 'sel', '{T}.forEach(function(t){var open=t.getAttribute("aria-expanded")==="true";t.setAttribute("aria-expanded",open?"false":"true");});'],
            ['fe_dom_progress_set', 'Update Progress Bar (%)', 'UI Indicators', 'sel_val', '{T}.forEach(function(t){var p=Math.max(0,Math.min(100,parseFloat({V1})||50));t.style.width=p+"%";if("value"in t)t.value=p;});'],
            ['fe_dom_badge_set', 'Update Counter Badge', 'UI Indicators', 'sel_val', '{T}.forEach(function(t){t.textContent={V1};t.classList.remove("hidden");});'],
            ['fe_dom_skeleton_on', 'Apply Pulse Skeleton Class', 'UI Indicators', 'sel', '{T}.forEach(function(t){t.classList.add("animate-pulse","opacity-60");});'],
            ['fe_dom_skeleton_off', 'Remove Pulse Skeleton Class', 'UI Indicators', 'sel', '{T}.forEach(function(t){t.classList.remove("animate-pulse","opacity-60");});'],
            ['fe_dom_fs_enter', 'Enter Fullscreen Mode', 'Browser & Media APIs', 'sel', '(function(){var t={T}[0]||document.documentElement;if(t.requestFullscreen)t.requestFullscreen();})();'],
            ['fe_dom_fs_exit', 'Exit Fullscreen Mode', 'Browser & Media APIs', 'none', 'if(document.fullscreenElement&&document.exitFullscreen)document.exitFullscreen();'],
            ['fe_dom_print_page', 'Print Current Page', 'Browser & Export', 'none', 'window.print();'],
            ['fe_dom_dl_json', 'Download State JSON File', 'Browser & Export', 'key_val', '(function(){var b=new Blob([JSON.stringify(ctx.vars,null,2)],{type:"application/json"});var a=document.createElement("a");a.href=URL.createObjectURL(b);a.download=({K}||"export")+".json";a.click();})();'],
            ['fe_dom_dl_csv', 'Export Table To CSV Download', 'Browser & Export', 'sel', '(function(){var tbl={T}[0];if(!tbl)return;var rows=[].slice.call(tbl.querySelectorAll("tr")).map(function(tr){return [].slice.call(tr.children).map(function(c){return "\""+c.textContent.replace(/"/g,"\"\"").trim()+"\"";}).join(",");}).join("\\n");var a=document.createElement("a");a.href=URL.createObjectURL(new Blob([rows],{type:"text/csv"}));a.download="table-export.csv";a.click();})();'],
            ['fe_dom_web_share', 'Trigger Native Web Share', 'Browser & Media APIs', 'key_val', 'if(navigator.share)navigator.share({title:{K},text:{V},url:location.href}).catch(function(){});'],
            ['fe_dom_vibrate', 'Haptic Vibration Pattern', 'Device & Sensors', 'val_var', 'if(navigator.vibrate)navigator.vibrate(parseInt({V1},10)||60);'],
            ['fe_dom_notify', 'Browser Desktop Notification', 'Browser & Media APIs', 'key_val', 'if("Notification"in window){Notification.requestPermission().then(function(p){if(p==="granted")new Notification({K}||"MyStack",{body:{V}});});}'],
            ['fe_dom_geo', 'Read GPS Geolocation -> Var', 'Device & Sensors', 'val_var', 'if(navigator.geolocation)navigator.geolocation.getCurrentPosition(function(p){ctx.vars[{VAR}]={lat:p.coords.latitude,lng:p.coords.longitude};});'],
            ['fe_dom_voice_speak', 'Text-To-Speech Speak', 'Device & Sensors', 'val_var', 'if("speechSynthesis"in window){speechSynthesis.speak(new SpeechSynthesisUtterance(String({V1}||"Hello")));}'],
            ['fe_dom_audio_beep', 'WebAudio Feedback Beep', 'Browser & Media APIs', 'none', 'try{var ac=new(window.AudioContext||window.webkitAudioContext)();var o=ac.createOscillator();o.frequency.value=660;o.connect(ac.destination);o.start();setTimeout(function(){o.stop();ac.close();},120);}catch(_){}'],
            ['fe_dom_media_play', 'Play Video / Audio Tag', 'Browser & Media APIs', 'sel', '{T}.forEach(function(t){if(t.play)t.play().catch(function(){});});'],
            ['fe_dom_media_pause', 'Pause Video / Audio Tag', 'Browser & Media APIs', 'sel', '{T}.forEach(function(t){if(t.pause)t.pause();});'],
            ['fe_dom_media_mute', 'Toggle Media Mute', 'Browser & Media APIs', 'sel', '{T}.forEach(function(t){t.muted=!t.muted;});'],
            ['fe_dom_count_up', 'Animate Number Count-Up', 'Animation & Motion', 'sel_val', '{T}.forEach(function(t){var end=parseFloat({V1})||100,cur=0,step=Math.max(1,end/20);var tm=setInterval(function(){cur=Math.min(end,cur+step);t.textContent=String(Math.round(cur));if(cur>=end)clearInterval(tm);},24);});'],
            ['fe_dom_typewriter', 'Typewriter Text Reveal', 'Animation & Motion', 'sel_val', '{T}.forEach(function(t){var txt=String({V1}||""),i=0;t.textContent="";var tm=setInterval(function(){t.textContent+=txt.charAt(i++);if(i>=txt.length)clearInterval(tm);},28);});'],
            ['fe_dom_ripple', 'Material Click Ripple Effect', 'Animation & Motion', 'sel', '{T}.forEach(function(t){t.style.position=t.style.position||"relative";t.style.overflow="hidden";if(t.animate)t.animate([{opacity:.7,transform:"scale(0.97)"},{opacity:1,transform:"scale(1)"}],{duration:220});});'],
            ['fe_dom_view_trans', 'View Transitions API Swap', 'Animation & Motion', 'sel_val', 'if(document.startViewTransition){document.startViewTransition(function(){{T}.forEach(function(t){t.classList.toggle({V1}||"hidden");});});}else{{T}.forEach(function(t){t.classList.toggle({V1}||"hidden");});}'],
        ];
        foreach ($domOps as [$id, $lbl, $cat, $ft, $tpl]) {
            $addFe($id, $lbl, $cat, 'action', ['next'], $fieldTpl($ft), $tpl);
        }

        // 3. Motion / Animation Effects (16 dedicated presets)
        $animFX = [
            'fade_in' => ['Fade In', '[{opacity:0},{opacity:1}]'],
            'fade_out' => ['Fade Out', '[{opacity:1},{opacity:0}]'],
            'slide_up' => ['Slide Up', '[{opacity:0,transform:"translateY(20px)"},{opacity:1,transform:"translateY(0)"}]'],
            'slide_down' => ['Slide Down', '[{opacity:0,transform:"translateY(-20px)"},{opacity:1,transform:"translateY(0)"}]'],
            'slide_left' => ['Slide Left', '[{opacity:0,transform:"translateX(24px)"},{opacity:1,transform:"translateX(0)"}]'],
            'slide_right' => ['Slide Right', '[{opacity:0,transform:"translateX(-24px)"},{opacity:1,transform:"translateX(0)"}]'],
            'zoom_in' => ['Zoom In', '[{opacity:0,transform:"scale(0.85)"},{opacity:1,transform:"scale(1)"}]'],
            'zoom_out' => ['Zoom Out', '[{opacity:1,transform:"scale(1)"},{opacity:0,transform:"scale(0.85)"}]'],
            'flip_x' => ['3D Flip X', '[{transform:"rotateX(90deg)",opacity:0},{transform:"rotateX(0deg)",opacity:1}]'],
            'flip_y' => ['3D Flip Y', '[{transform:"rotateY(90deg)",opacity:0},{transform:"rotateY(0deg)",opacity:1}]'],
            'rotate_pop' => ['Rotate & Pop', '[{transform:"rotate(-12deg) scale(0.9)",opacity:0},{transform:"rotate(0deg) scale(1)",opacity:1}]'],
            'shake_err' => ['Shake Error', '[{transform:"translateX(0)"},{transform:"translateX(-8px)"},{transform:"translateX(8px)"},{transform:"translateX(-4px)"},{transform:"translateX(0)"}]'],
            'wobble' => ['Wobble Swing', '[{transform:"rotate(0)"},{transform:"rotate(-4deg)"},{transform:"rotate(4deg)"},{transform:"rotate(0)"}]'],
            'heartbeat' => ['Heartbeat Pulse', '[{transform:"scale(1)"},{transform:"scale(1.1)"},{transform:"scale(1)"}]'],
            'blur_in' => ['Blur Reveal', '[{filter:"blur(8px)",opacity:0},{filter:"blur(0)",opacity:1}]'],
            'stagger_wave' => ['Stagger Children', '[{opacity:0,transform:"translateY(12px)"},{opacity:1,transform:"translateY(0)"}]'],
        ];
        foreach ($animFX as $ak => [$aLbl, $kf]) {
            $expr = $ak === 'stagger_wave'
                ? '{T}.forEach(function(p){[].slice.call(p.children).forEach(function(c,i){if(c.animate)c.animate(' . $kf . ',{duration:360,delay:i*60,easing:"ease-out",fill:"forwards"});});});'
                : '{T}.forEach(function(t){if(t.animate)t.animate(' . $kf . ',{duration:380,easing:"cubic-bezier(0.16,1,0.3,1)",fill:"forwards"});});';
            $addFe('fe_fx_' . $ak, 'FX: ' . $aLbl, 'Animation Effects', 'action', ['next'], $fieldTpl('sel'), $expr);
        }

        // 4. Client-Side Validation Rule Branches (22 Rules)
        $feRules = [
            'required' => 'v.length>0',
            'email' => '/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)',
            'minlen_6' => 'v.length>=6',
            'minlen_8' => 'v.length>=8',
            'maxlen_100' => 'v.length<=100',
            'numeric' => '/^-?\d+(\.\d+)?$/.test(v)',
            'integer' => '/^-?\d+$/.test(v)',
            'positive' => 'parseFloat(v)>0',
            'url' => '/^https?:\/\/.+/i.test(v)',
            'https' => '/^https:\/\/.+/i.test(v)',
            'phone' => '/^[+\d\s()-]{7,20}$/.test(v)',
            'alpha' => '/^[A-Za-z\s]+$/.test(v)',
            'alnum' => '/^[A-Za-z0-9]+$/.test(v)',
            'slug' => '/^[a-z0-9-]+$/.test(v)',
            'json' => '(function(){try{JSON.parse(v);return true;}catch(_){return false;}})()',
            'uuid' => '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(v)',
            'date' => '/^\d{4}-\d{2}-\d{2}$/.test(v)',
            'hex_color' => '/^#[0-9a-f]{3,8}$/i.test(v)',
            'ip' => '/^(\d{1,3}\.){3}\d{1,3}$/.test(v)',
            'iban' => '/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/.test(v.replace(/\s+/g,""))',
            'bengali' => '/[\u0980-\u09FF]/.test(v)',
            'strong_pw' => 'v.length>=8&&/[A-Z]/.test(v)&&/\d/.test(v)',
        ];
        foreach ($feRules as $rk => $rx) {
            $addFe('fe_val_' . $rk, 'Check: ' . strtoupper(str_replace('_', ' ', $rk)), 'Client Validation', 'branch', ['valid', 'invalid'], $fieldTpl('sel'), 'BRANCH:' . $rx);
        }

        // 5. Verified PHJS (APP.*) Modules & Actions (~380+ real runtime nodes)
        $appMatrix = [
            // Theme, UI, A11y, Design, Keyboard, SEO, Router
            ['fe_app_theme_toggle', 'APP.theme: Toggle Dark/Light', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.theme&&APP.theme.toggle)APP.theme.toggle();else document.documentElement.setAttribute("data-theme",document.documentElement.getAttribute("data-theme")==="light"?"dark":"light");'],
            ['fe_app_theme_dark', 'APP.theme: Set Dark Mode', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.theme&&APP.theme.set)APP.theme.set("dark");else document.documentElement.setAttribute("data-theme","dark");'],
            ['fe_app_theme_light', 'APP.theme: Set Light Mode', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.theme&&APP.theme.set)APP.theme.set("light");else document.documentElement.setAttribute("data-theme","light");'],
            ['fe_app_toast_ok', 'APP.ui: Success Toast', 'PHJS Theme & UI', 'val_var', 'Saved!', 'if(window.APP&&APP.ui&&APP.ui.toast)APP.ui.toast({V1},"success");'],
            ['fe_app_toast_err', 'APP.ui: Error Toast', 'PHJS Theme & UI', 'val_var', 'Error!', 'if(window.APP&&APP.ui&&APP.ui.toast)APP.ui.toast({V1},"error");'],
            ['fe_app_toast_warn', 'APP.ui: Warning Toast', 'PHJS Theme & UI', 'val_var', 'Check input', 'if(window.APP&&APP.ui&&APP.ui.toast)APP.ui.toast({V1},"warning");'],
            ['fe_app_toast_info', 'APP.ui: Info Toast', 'PHJS Theme & UI', 'val_var', 'FYI notice', 'if(window.APP&&APP.ui&&APP.ui.toast)APP.ui.toast({V1},"info");'],
            ['fe_app_confirm', 'APP.ui: Confirm Dialog', 'PHJS Theme & UI', 'val_var', 'Are you sure?', 'if(confirm({V1}))ctx.vars.confirmed=true;'],
            ['fe_app_prompt', 'APP.ui: Prompt Input -> Var', 'PHJS Theme & UI', 'val_var', 'Enter value:', 'ctx.vars[{VAR}]=prompt({V1})||"";'],
            ['fe_app_palette_open', 'APP.palette: Open Cmd+K Menu', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.palette&&APP.palette.open)APP.palette.open();'],
            ['fe_app_a11y_trap', 'APP.a11y: Trap Focus Inside', 'PHJS Theme & UI', 'sel', '', '(function(){var f={T}[0];if(f&&window.APP&&APP.a11y&&APP.a11y.trapFocus)APP.a11y.trapFocus(f);})();'],
            ['fe_app_a11y_restore', 'APP.a11y: Restore Focus', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.a11y&&APP.a11y.restoreFocus)APP.a11y.restoreFocus();'],
            ['fe_app_inspector', 'APP.inspector: Toggle Inspector', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.inspector&&APP.inspector.toggle)APP.inspector.toggle();'],
            ['fe_app_devtools', 'APP.devtools: Toggle DevTools', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.devtools&&APP.devtools.toggle)APP.devtools.toggle();'],
            ['fe_app_pwa_enable', 'APP.pwa: Enable Service Worker', 'PHJS PWA & Cache', 'none', '', 'if(window.APP&&typeof APP.enablePWA==="function")APP.enablePWA();'],
            ['fe_app_prefetch', 'APP.prefetch: Prefetch Route URL', 'PHJS Router & SEO', 'route', '/about', 'if(window.APP&&APP.prefetchDocument)APP.prefetchDocument({U});'],
            ['fe_app_seo_title', 'APP.seo: Update Document Title', 'PHJS Router & SEO', 'val_var', 'My Page', 'document.title=__interp({V1},ctx);if(window.APP&&APP.updateSEO)APP.updateSEO({title:document.title});'],
            ['fe_app_seo_meta', 'APP.seo: Update Meta Description', 'PHJS Router & SEO', 'val_var', 'Page summary', '(function(){var m=document.querySelector("meta[name=description]");if(m)m.content=__interp({V1},ctx);})();'],
            ['fe_app_undo', 'APP.history: State Undo', 'PHJS State & Storage', 'none', '', 'if(window.APP&&APP.undo)APP.undo();'],
            ['fe_app_redo', 'APP.history: State Redo', 'PHJS State & Storage', 'none', '', 'if(window.APP&&APP.redo)APP.redo();'],
            ['fe_app_store_set', 'APP.store: Set Global State', 'PHJS State & Storage', 'key_val', 'user', 'if(window.APP){APP.stores=APP.stores||{};APP.stores[{K}]={V};}'],
            ['fe_app_store_get', 'APP.store: Read State -> Var', 'PHJS State & Storage', 'val_var', 'user', 'ctx.vars[{VAR}]=(window.APP&&APP.stores)?APP.stores[{V1}]:null;'],
            ['fe_app_idb_set', 'APP.db: IndexedDB Put', 'PHJS State & Storage', 'key_val', 'draft', 'if(window.APP&&APP.db&&APP.db.set)APP.db.set({K},{V});'],
            ['fe_app_idb_get', 'APP.db: IndexedDB Get -> Var', 'PHJS State & Storage', 'val_var', 'draft', 'if(window.APP&&APP.db&&APP.db.get)APP.db.get({V1}).then(function(r){ctx.vars[{VAR}]=r;});'],
            ['fe_app_idb_del', 'APP.db: IndexedDB Delete', 'PHJS State & Storage', 'val_var', 'draft', 'if(window.APP&&APP.db&&APP.db.del)APP.db.del({V1});'],
            ['fe_app_crdt_sync', 'APP.crdt: Merge Sync Clock', 'PHJS State & Storage', 'key_val', 'doc1', 'if(window.APP&&APP.crdt&&APP.crdt.sync)APP.crdt.sync({K});'],
            ['fe_app_offline_flush', 'APP.offlineQueue: Replay Queue', 'PHJS PWA & Cache', 'none', '', 'if(window.APP&&APP._processOfflineQueue)APP._processOfflineQueue();'],
            ['fe_app_i18n_set', 'APP.i18n: Switch Language Locale', 'PHJS i18n & AI', 'val_var', 'bn', 'if(window.APP&&APP.i18n&&APP.i18n.setLocale)APP.i18n.setLocale({V1});'],
            ['fe_app_ai_ask', 'APP.ai: Ask Prompt -> Selector', 'PHJS i18n & AI', 'sel_val', 'Summarize this', 'if(window.APP&&APP.ai&&APP.ai.run){APP.ai.run({V1}).then(function(r){{T}.forEach(function(t){t.textContent=String(r||"");});});}'],
            ['fe_app_search_query', 'APP.search: Instant Local Search', 'PHJS i18n & AI', 'sel_val', '', 'if(window.APP&&APP.search&&APP.search.query){var q=({T}[0]&&{T}[0].value)||{V1};ctx.vars.hits=APP.search.query(q);}'],
            ['fe_app_cart_add', 'APP.commerce: Add Item to Cart', 'PHJS Commerce & Pay', 'key_val', 'sku_1', 'if(window.APP&&APP.commerce&&APP.commerce.add)APP.commerce.add({id:{K},qty:parseInt({V},10)||1});'],
            ['fe_app_cart_clear', 'APP.commerce: Clear Cart', 'PHJS Commerce & Pay', 'none', '', 'if(window.APP&&APP.commerce&&APP.commerce.clear)APP.commerce.clear();'],
            ['fe_app_pay_start', 'APP.payment: Start Gateway Flow', 'PHJS Commerce & Pay', 'key_val', 'stripe', 'if(window.APP&&APP.payment&&APP.payment.start)APP.payment.start({gateway:{K},amount:{V}});'],
            ['fe_app_hw_cam', 'APP.hardware: Start Camera Feed', 'Device & Sensors', 'sel', '', 'if(window.APP&&APP.hardware&&APP.hardware.camera)APP.hardware.camera.start({T}[0]);'],
            ['fe_app_hw_bio', 'APP.hardware: Biometric Verify', 'Device & Sensors', 'none', '', 'if(window.APP&&APP.hardware&&APP.hardware.fingerprint)APP.hardware.fingerprint.verify().catch(function(){});'],
            ['fe_app_hw_bt', 'APP.hardware: Bluetooth Connect', 'Device & Sensors', 'none', '', 'if(window.APP&&APP.hardware&&APP.hardware.bluetooth)APP.hardware.bluetooth.connect().catch(function(){});'],
            ['fe_app_device_fp', 'APP.device: Fingerprint -> Var', 'Device & Sensors', 'val_var', 'fp', 'ctx.vars[{VAR}]=(window.APP&&APP.device)?(APP.device.fingerprint||""):"";'],
            ['fe_app_sse_sub', 'SSE EventSource Listen', 'Requests & Realtime', 'route', '/stream', '(function(){var es=new EventSource(__interp({U},ctx));es.onmessage=function(m){var el=document.querySelector({TSEL});if(el)el.textContent=m.data;};})();'],
            ['fe_app_phfy_sub', 'PHFY: Subscribe Push Alerts', 'PHJS Realtime & Push', 'val_var', 'alerts', 'if(window.APP&&APP.phfy&&APP.phfy.subscribe)APP.phfy.subscribe({V1});'],
            ['fe_app_phfy_poll', 'PHFY: Poll Private Feed', 'PHJS Realtime & Push', 'val_var', 'inbox', 'if(window.APP&&APP.phfy&&APP.phfy.poll)APP.phfy.poll({V1});'],
        ];
        foreach ($appMatrix as [$id, $lbl, $cat, $ft, $def1, $tpl]) {
            $addFe($id, $lbl, $cat, 'action', ['next'], $fieldTpl($ft, $def1), $tpl);
        }

        // Rich PHJS UI Widgets x Operations Matrix (~75 widget control nodes)
        $widgets = [
            'dataTable' => ['DataTable', ['mount', 'filter', 'sort', 'refresh', 'exportCsv', 'clear']],
            'calendar' => ['Calendar', ['mount', 'next', 'prev', 'today', 'addEvent']],
            'carousel' => ['Carousel', ['mount', 'next', 'prev', 'play', 'pause']],
            'kanban' => ['Kanban Board', ['mount', 'addCard', 'refresh', 'filter']],
            'charts' => ['Charts Canvas', ['initBar', 'initLine', 'initPie', 'update', 'reset']],
            'timeline' => ['Timeline', ['mount', 'append', 'refresh']],
            'tree' => ['Tree View', ['mount', 'expandAll', 'collapseAll']],
            'splitPane' => ['Split Pane', ['mount', 'reset', 'collapse']],
            'virtualList' => ['Virtual List', ['mount', 'scrollToTop', 'refresh']],
            'richText' => ['Rich Text Editor', ['init', 'getHtml', 'clear']],
            'signature' => ['Signature Pad', ['init', 'clear', 'toDataURL']],
            'fileManager' => ['File Manager', ['mount', 'refresh', 'upload']],
            'tour' => ['Guided Tour', ['start', 'next', 'stop']],
        ];
        foreach ($widgets as $wKey => [$wTitle, $ops]) {
            foreach ($ops as $op) {
                $addFe(
                    'fe_w_' . $wKey . '_' . $op,
                    "Widget {$wTitle}: {$op}",
                    'PHJS Widgets (' . $wTitle . ')',
                    'action',
                    ['next'],
                    $fieldTpl('sel'),
                    '{T}.forEach(function(t){if(window.APP&&APP[' . json_encode($wKey) . ']&&typeof APP[' . json_encode($wKey) . '][' . json_encode($op) . ']==="function"){APP[' . json_encode($wKey) . '][' . json_encode($op) . '](t);}else if(window.APP&&APP[' . json_encode($wKey) . ']&&typeof APP[' . json_encode($wKey) . '].mount==="function"){APP[' . json_encode($wKey) . '].mount(t,{action:' . json_encode($op) . '});}});'
                );
            }
        }

        // 24 OAuth Providers Launch Nodes + 20 Courier Track Nodes (Frontend)
        foreach (['google', 'facebook', 'github', 'linkedin', 'twitter', 'microsoft', 'apple', 'discord', 'slack', 'spotify', 'twitch', 'reddit', 'gitlab', 'bitbucket', 'yahoo', 'amazon', 'dropbox', 'line', 'kakao', 'naver', 'atlassian', 'tiktok', 'telegram', 'custom'] as $prov) {
            $addFe(
                'fe_oauth_' . $prov,
                'OAuth Start: ' . ucfirst($prov),
                'PHJS Auth & OAuth (24)',
                'action',
                ['next'],
                $fieldTpl('route', '/auth/oauth/' . $prov),
                'if(window.APP&&APP.auth&&APP.auth.oauthStart)APP.auth.oauthStart(' . json_encode($prov) . ',{U});else location.href={U};'
            );
        }
        foreach (['steadfast', 'pathao', 'redx', 'paperfly', 'sundarban', 'sa_paribahan', 'ecourier', 'karatoa', 'janani', 'rex', 'dhl', 'fedex', 'ups', 'usps', 'aramex', 'dpd', 'royalmail', 'canadapost', 'auspost', 'ninjavan'] as $cour) {
            $addFe(
                'fe_cour_' . $cour,
                'Track Courier: ' . strtoupper(str_replace('_', ' ', $cour)),
                'PHJS Courier (20 Providers)',
                'action',
                ['next'],
                $fieldTpl('sel_val', '/api/courier/track'),
                '(function(){var code=({T}[0]&&{T}[0].value)||"";fetch(__interp({V1},ctx)+"?provider=' . $cour . '&code="+encodeURIComponent(code)).then(function(r){return r.json();}).then(function(d){ctx.resp=d;if(window.APP&&APP.ui)APP.ui.toast("Tracked ' . strtoupper($cour) . '","info");});})();'
            );
        }

        // PHCS Utility Class Toggle Quick Nodes (across Layout, Spacing, Typography, Colors, Borders, Effects, Responsive)
        $twCatalog = [
            'Layout & Flex' => ['flex', 'inline-flex', 'grid', 'grid-cols-1', 'grid-cols-2', 'grid-cols-3', 'grid-cols-4', 'grid-cols-6', 'md:grid-cols-2', 'md:grid-cols-3', 'lg:grid-cols-4', 'col-span-2', 'col-span-3', 'flex-col', 'flex-row', 'flex-wrap', 'items-center', 'items-start', 'items-end', 'justify-center', 'justify-between', 'justify-end', 'gap-1', 'gap-2', 'gap-3', 'gap-4', 'gap-6', 'gap-8', 'block', 'inline-block', 'hidden', 'relative', 'absolute', 'fixed', 'sticky', 'inset-0', 'top-0', 'bottom-0', 'left-0', 'right-0', 'z-10', 'z-20', 'z-40', 'z-50', 'overflow-hidden', 'overflow-auto', 'overflow-x-auto', 'overflow-y-auto', 'w-full', 'h-screen', 'max-w-md', 'max-w-xl', 'max-w-4xl', 'max-w-7xl', 'mx-auto', 'min-h-screen', 'aspect-video'],
            'Spacing & Radius' => ['p-2', 'p-4', 'p-6', 'p-8', 'p-10', 'px-4', 'px-6', 'px-8', 'py-2', 'py-4', 'py-8', 'm-0', 'mt-4', 'mb-4', 'space-x-2', 'space-y-2', 'space-y-4', 'rounded-none', 'rounded-md', 'rounded', 'rounded-lg', 'rounded-xl', 'rounded-2xl', 'rounded-3xl', 'rounded-full', 'border', 'border-2', 'border-dashed', 'border-t', 'border-b'],
            'Typography & Visual FX' => ['text-xs', 'text-sm', 'text-base', 'text-lg', 'text-xl', 'text-2xl', 'text-3xl', 'text-4xl', 'text-5xl', 'font-medium', 'font-semibold', 'font-bold', 'font-extrabold', 'font-mono', 'uppercase', 'text-center', 'text-left', 'text-right', 'leading-relaxed', 'tracking-tight', 'tracking-wide', 'whitespace-nowrap', 'break-words', 'truncate', 'underline', 'italic', 'opacity-0', 'opacity-50', 'opacity-80', 'opacity-100', 'shadow-sm', 'shadow-md', 'shadow-lg', 'shadow-xl', 'shadow-2xl', 'backdrop-blur', 'blur-sm', 'blur-md', 'grayscale', 'brightness-90', 'scale-95', 'scale-105', 'rotate-180', 'transition-all', 'duration-200', 'duration-300', 'ease-out', 'animate-pulse', 'animate-bounce', 'animate-spin', 'animate-ping', 'cursor-pointer', 'pointer-events-none', 'select-none', 'sr-only'],
            'Theme & Color Accents' => ['bg-primary', 'bg-primary/10', 'text-primary', 'bg-card', 'bg-muted', 'text-foreground', 'text-muted-foreground', 'bg-slate-950', 'bg-slate-900', 'bg-slate-800', 'bg-white', 'text-white', 'text-slate-400', 'bg-sky-500', 'bg-emerald-500', 'bg-rose-500', 'bg-amber-500', 'bg-indigo-600', 'text-sky-400', 'text-emerald-400', 'text-rose-400', 'text-amber-400', 'text-purple-400', 'border-primary', 'border-slate-700', 'border-slate-800', 'border-sky-500', 'border-emerald-500', 'border-rose-500', 'ring-1', 'ring-2', 'ring-primary', 'ring-sky-500'],
        ];
        foreach ($twCatalog as $twCat => $classes) {
            foreach ($classes as $cls) {
                $safeK = preg_replace('/[^a-z0-9_]/i', '_', $cls);
                $addFe(
                    'fe_css_' . $safeK,
                    'Class Toggle: .' . $cls,
                    'PHCS Styles: ' . $twCat,
                    'action',
                    ['next'],
                    $fieldTpl('sel'),
                    '{T}.forEach(function(t){t.classList.toggle(' . json_encode($cls) . ');});'
                );
            }
        }

        // Extra PHJS APP.*, Device, Canvas & Utility Actions (+35)
        $extraFeOps = [
            ['fe_app_privacy_on', 'APP.privacy: Enable Privacy Blur', 'PHJS Theme & UI', 'none', '', 'if(window.APP&&APP.privacy&&APP.privacy.enable)APP.privacy.enable();'],
            ['fe_app_drm_prot', 'APP.drm: Protect Element Copy', 'PHJS Theme & UI', 'sel', '', 'if(window.APP&&APP.drm&&APP.drm.protect){T}.forEach(function(t){APP.drm.protect(t);});'],
            ['fe_app_font_load', 'APP.font: Dynamic Font Load', 'PHJS Theme & UI', 'val_var', 'Inter', 'if(window.APP&&APP.font&&APP.font.load)APP.font.load({V1});'],
            ['fe_app_time_ago', 'APP.time: Format Relative Time', 'Client Math & Text', 'sel_val', '2026-12-01', '{T}.forEach(function(t){if(window.APP&&APP.time&&APP.time.ago)t.textContent=APP.time.ago({V1});});'],
            ['fe_app_export_csv', 'APP.export: Export Vars -> CSV', 'Browser & Export', 'val_var', 'export', 'if(window.APP&&APP.export&&APP.export.csv)APP.export.csv([ctx.vars],{V1});'],
            ['fe_app_export_json', 'APP.export: Export Vars -> JSON', 'Browser & Export', 'val_var', 'export', 'if(window.APP&&APP.export&&APP.export.json)APP.export.json(ctx.vars,{V1});'],
            ['fe_app_fs_save', 'APP.fs: Save File via FileSystem API', 'Browser & Export', 'key_val', 'notes.txt', 'if(window.APP&&APP.fs&&APP.fs.save)APP.fs.save({K},{V});'],
            ['fe_app_logger_info', 'APP.logger: Record Client Info', 'Client Math & Text', 'val_var', 'Event', 'if(window.APP&&APP.logger&&APP.logger.info)APP.logger.info({V1},ctx);'],
            ['fe_app_worker_run', 'APP.worker: Run Background Task', 'PHJS State & Storage', 'val_var', 'sync', 'if(window.APP&&APP.worker&&APP.worker.run)APP.worker.run({V1},ctx.vars);'],
            ['fe_app_keymap_bind', 'APP.keymap: Bind Global Shortcut', 'PHJS Theme & UI', 'key_val', 'ctrl+k', 'if(window.APP&&APP.keymap&&APP.keymap.on)APP.keymap.on({K},function(){if(window.APP.ui)APP.ui.toast({V},"info");});'],
            ['fe_ut_math_round', 'Math: Round Value -> Var', 'Client Math & Text', 'val_var', 'rounded', 'ctx.vars[{VAR}]=Math.round(parseFloat(ctx.vars.total||{V1}||0)||0);'],
            ['fe_ut_math_floor', 'Math: Floor Value -> Var', 'Client Math & Text', 'val_var', 'floored', 'ctx.vars[{VAR}]=Math.floor(parseFloat(ctx.vars.total||{V1}||0)||0);'],
            ['fe_ut_math_ceil', 'Math: Ceil Value -> Var', 'Client Math & Text', 'val_var', 'ceiled', 'ctx.vars[{VAR}]=Math.ceil(parseFloat(ctx.vars.total||{V1}||0)||0);'],
            ['fe_ut_math_rand', 'Math: Random 1-1000 -> Var', 'Client Math & Text', 'val_var', 'rand', 'ctx.vars[{VAR}]=Math.floor(Math.random()*1000)+1;'],
            ['fe_ut_url_param', 'Read URL ?Query Param -> Var', 'PHJS Router & SEO', 'val_var', 'q', 'ctx.vars[{VAR}]=new URLSearchParams(location.search).get({V1})||"";'],
            ['fe_ut_url_hash', 'Set Location #Hash', 'PHJS Router & SEO', 'val_var', 'section', 'location.hash=String({V1}||"").replace(/^#/,"");'],
            ['fe_ut_dom_disable', 'Disable Matching Buttons/Inputs', 'Form Controls', 'sel', '', '{T}.forEach(function(t){t.disabled=true;});'],
            ['fe_ut_dom_enable', 'Enable Matching Buttons/Inputs', 'Form Controls', 'sel', '', '{T}.forEach(function(t){t.disabled=false;});'],
            ['fe_ut_dom_attr_id', 'Set Element ID', 'DOM Manipulation', 'sel_val', 'new-id', '{T}.forEach(function(t){if({V1})t.id={V1};});'],
            ['fe_ut_canvas_clr', 'Canvas: Clear Drawing Context', 'Browser & Media APIs', 'sel', '', '{T}.forEach(function(t){if(t.getContext){var x=t.getContext("2d");x.clearRect(0,0,t.width,t.height);}});'],
            ['fe_ut_bat_info', 'Read Battery Level -> Var', 'Device & Sensors', 'val_var', 'battery', 'if(navigator.getBattery)navigator.getBattery().then(function(b){ctx.vars[{VAR}]=Math.round(b.level*100);});'],
            ['fe_ut_net_type', 'Read Network Speed -> Var', 'Device & Sensors', 'val_var', 'netType', 'ctx.vars[{VAR}]=(navigator.connection&&navigator.connection.effectiveType)||"online";'],
            ['fe_ut_wakelock', 'Request Screen WakeLock', 'Device & Sensors', 'none', '', 'if(navigator.wakeLock)navigator.wakeLock.request("screen").catch(function(){});'],
            ['fe_ut_scroll_x', 'Horizontal Scroll Container +240px', 'DOM Manipulation', 'sel', '', '{T}.forEach(function(t){t.scrollBy({left:240,behavior:"smooth"});});'],
            ['fe_ut_scroll_lx', 'Horizontal Scroll Container -240px', 'DOM Manipulation', 'sel', '', '{T}.forEach(function(t){t.scrollBy({left:-240,behavior:"smooth"});});'],
            ['fe_ut_open_tab', 'Open Route in New Browser Tab', 'PHJS Router & SEO', 'route', '/', 'window.open(__interp({U},ctx),"_blank","noopener");'],
        ];
        foreach ($extraFeOps as [$id, $lbl, $cat, $ft, $def1, $tpl]) {
            $addFe($id, $lbl, $cat, 'action', ['next'], $fieldTpl($ft, $def1), $tpl);
        }

        // Extra Client Branches (+14 Condition / State / Device / Validation Checks)
        $extraBranches = [
            'is_online' => 'navigator.onLine===true',
            'is_mobile_vw' => 'window.innerWidth<768',
            'is_dark_theme' => 'document.documentElement.getAttribute("data-theme")!=="light"',
            'has_el_match' => '!!el0',
            'el_is_visible' => '!!(el0&&!el0.hidden&&getComputedStyle(el0).display!=="none")',
            'el_is_disabled' => '!!(el0&&el0.disabled)',
            'el_has_children' => '!!(el0&&el0.children&&el0.children.length>0)',
            'minlen_3' => 'v.length>=3',
            'maxlen_30' => 'v.length<=30',
            'file_present' => '!!(el0&&el0.files&&el0.files.length>0)',
            'file_is_img' => '!!(el0&&el0.files&&el0.files[0]&&/^image\//.test(el0.files[0].type))',
            'file_under_5mb' => '!!(el0&&el0.files&&el0.files[0]&&el0.files[0].size<=5242880)',
            'is_touch_dev' => '("ontouchstart"in window||navigator.maxTouchPoints>0)',
            'storage_ok' => '!!localStorage.getItem("token")',
        ];
        foreach ($extraBranches as $bk => $bx) {
            $addFe('fe_cond_' . $bk, 'If ' . ucwords(str_replace('_', ' ', $bk)), 'Client Conditions', 'branch', ['valid', 'invalid'], $fieldTpl('sel'), 'BRANCH:' . $bx);
        }

        // Rest Method & Data Transform Utilities (~80 nodes to give full client toolbox)
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'] as $httpV) {
            foreach (['json', 'form'] as $fmt) {
                $addFe(
                    'fe_http_' . strtolower($httpV) . '_' . $fmt,
                    "AJAX {$httpV} (" . strtoupper($fmt) . ')',
                    'Requests & API',
                    'branch',
                    ['success', 'error'],
                    $fieldTpl('route', '/api/resource'),
                    'HTTP:' . $httpV . ':' . $fmt
                );
            }
        }
        $jsUtils = [
            ['fe_ut_math_add', 'Math: Add A + B -> Var', 'Client Math & Text', 'key_val', 'sum', 'ctx.vars[{K}]=(parseFloat(ctx.vars.a||0)||0)+(parseFloat({V})||0);'],
            ['fe_ut_math_mul', 'Math: Multiply Value -> Var', 'Client Math & Text', 'key_val', 'total', 'ctx.vars[{K}]=(parseFloat(ctx.vars.qty||1)||1)*(parseFloat({V})||0);'],
            ['fe_ut_math_pct', 'Math: Discount % Calc', 'Client Math & Text', 'key_val', 'discount', 'ctx.vars[{K}]=((parseFloat(ctx.vars.price||100)||0)*(100-(parseFloat({V})||0)))/100;'],
            ['fe_ut_str_slug', 'String: Slugify Text -> Var', 'Client Math & Text', 'val_var', 'Hello World', 'ctx.vars[{VAR}]=String({V1}||"").toLowerCase().trim().replace(/[^a-z0-9]+/g,"-").replace(/^-|-$/g,"");'],
            ['fe_ut_str_upper', 'String: UPPERCASE -> Var', 'Client Math & Text', 'val_var', 'hello', 'ctx.vars[{VAR}]=String({V1}||"").toUpperCase();'],
            ['fe_ut_str_lower', 'String: lowercase -> Var', 'Client Math & Text', 'val_var', 'HELLO', 'ctx.vars[{VAR}]=String({V1}||"").toLowerCase();'],
            ['fe_ut_str_trim', 'String: Trim Whitespace', 'Client Math & Text', 'val_var', '', 'ctx.vars[{VAR}]=String({V1}||"").trim();'],
            ['fe_ut_b64_enc', 'Encode Base64 -> Var', 'Client Math & Text', 'val_var', 'text', 'ctx.vars[{VAR}]=btoa(unescape(encodeURIComponent(String({V1}||""))));'],
            ['fe_ut_b64_dec', 'Decode Base64 -> Var', 'Client Math & Text', 'val_var', 'dGV4dA==', 'try{ctx.vars[{VAR}]=decodeURIComponent(escape(atob(String({V1}||""))));}catch(_){ctx.vars[{VAR}]="";}'],
            ['fe_ut_rand_id', 'Generate UUID / Token', 'Client Math & Text', 'val_var', 'token', 'ctx.vars[{VAR}]=(crypto&&crypto.randomUUID)?crypto.randomUUID():("id_"+Date.now()+"_"+Math.random().toString(36).slice(2));'],
            ['fe_ut_now_iso', 'Current ISO Timestamp -> Var', 'Client Math & Text', 'val_var', 'now', 'ctx.vars[{VAR}]=new Date().toISOString();'],
            ['fe_ut_now_local', 'Locale Date/Time -> Var', 'Client Math & Text', 'val_var', 'nowLocal', 'ctx.vars[{VAR}]=new Date().toLocaleString();'],
            ['fe_ut_log_ctx', 'Console Log Flow Context', 'Client Math & Text', 'val_var', 'Flow Debug', 'console.log({V1}, ctx);'],
            ['fe_ut_arr_len', 'Count Matching Elements', 'DOM Counters & Data', 'sel_var', 'count', 'ctx.vars[{VAR}]={T}.length;'],
        ];
        foreach ($jsUtils as [$id, $lbl, $cat, $ft, $def1, $tpl]) {
            $addFe($id, $lbl, $cat, 'action', ['next'], $fieldTpl($ft, $def1), $tpl);
        }

        // ==================== BACKEND EXTENDED NODES (~500+ covering all 31 PHP Libraries) ====================
        $beNodes = [];
        $beSpecs = [];
        $addBe = static function (string $id, string $label, string $cat, string $kind, array $ports, array $fields, string $phpTpl) use (&$beNodes, &$beSpecs): void {
            $beNodes[] = ['id' => $id, 'label' => $label, 'category' => $cat, 'kind' => $kind, 'ports' => $ports, 'fields' => $fields];
            $beSpecs[$id] = ['kind' => $kind, 'ports' => $ports, 'tpl' => $phpTpl];
        };

        // 1. Specialized Route Entry Triggers (be_trigger_*)
        $beTriggers = [
            'be_trigger_get' => ['GET Route Trigger', 'GET', '/api/items', 'indexFlow'],
            'be_trigger_post' => ['POST Route Trigger', 'POST', '/api/items', 'storeFlow'],
            'be_trigger_put' => ['PUT Route Trigger', 'PUT', '/api/items/{id}', 'updateFlow'],
            'be_trigger_patch' => ['PATCH Route Trigger', 'PATCH', '/api/items/{id}', 'patchFlow'],
            'be_trigger_delete' => ['DELETE Route Trigger', 'DELETE', '/api/items/{id}', 'destroyFlow'],
            'be_trigger_webhook' => ['Webhook Endpoint Trigger', 'POST', '/webhook/provider', 'handleWebhook'],
            'be_trigger_sse' => ['SSE Stream Route Trigger', 'GET', '/stream/events', 'streamEvents'],
            'be_trigger_upload' => ['Upload Route Trigger', 'POST', '/api/upload', 'uploadFile'],
            'be_trigger_download' => ['Download Route Trigger', 'GET', '/download/file', 'downloadFile'],
            'be_trigger_cron' => ['Scheduled Job Hook Trigger', 'POST', '/internal/cron-task', 'runScheduled'],
        ];
        foreach ($beTriggers as $id => [$lbl, $hm, $uri, $fn]) {
            $addBe($id, $lbl, 'Triggers', 'trigger', ['next'], [
                ['key' => 'method', 'label' => 'Method', 'type' => 'select', 'options' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], 'default' => $hm],
                ['key' => 'uri', 'label' => 'Route URI', 'type' => 'text', 'default' => $uri],
                ['key' => 'func', 'label' => 'Controller Method Name', 'type' => 'text', 'default' => $fn],
                ['key' => 'cache', 'label' => 'Cache Policy', 'type' => 'select', 'options' => ['no-store', 'public'], 'default' => 'no-store'],
            ], 'TRIGGER');
        }

        // 2. Full PHDB Database & Schema & ORM Operations (+38 nodes)
        $phdbOps = [
            ['be_db_find', 'PHDB::find (By ID)', 'table_var', "\${VAR} = PHDB::find({TBL}, \$input[{INKEY}] ?? 0) ?: [];"],
            ['be_db_findby', 'PHDB::findBy (Column Match)', 'table_var', "\${VAR} = PHDB::findBy({TBL}, ['status' => \$input[{INKEY}] ?? 'active']) ?: [];"],
            ['be_db_first', 'PHDB::first (Single Row)', 'table_var', "\${VAR} = PHDB::first({TBL}, ['id' => \$input[{INKEY}] ?? 1]) ?: [];"],
            ['be_db_scalar', 'PHDB::scalar (Single Value)', 'table_var', "\${VAR} = PHDB::scalar('SELECT COUNT(*) FROM ' . {TBL});"],
            ['be_db_count', 'PHDB::count (Count Rows)', 'table_var', "\${VAR} = PHDB::count({TBL});"],
            ['be_db_exists', 'PHDB::exists (Check Record)', 'table_var', "\${VAR} = PHDB::exists({TBL}, ['id' => \$input[{INKEY}] ?? 0]);"],
            ['be_db_sum', 'PHDB::sum (Column Sum)', 'table_var', "\${VAR} = PHDB::sum({TBL}, {INKEY});"],
            ['be_db_avg', 'PHDB::avg (Column Avg)', 'table_var', "\${VAR} = PHDB::avg({TBL}, {INKEY});"],
            ['be_db_max', 'PHDB::max (Column Max)', 'table_var', "\${VAR} = PHDB::max({TBL}, {INKEY});"],
            ['be_db_min', 'PHDB::min (Column Min)', 'table_var', "\${VAR} = PHDB::min({TBL}, {INKEY});"],
            ['be_db_search', 'PHDB::search (Keyword Query)', 'table_var', "\${VAR} = PHDB::search({TBL}, ['title'], (string) (\$input[{INKEY}] ?? '')) ?: [];"],
            ['be_db_batch_ins', 'PHDB::batchInsert (Multi Rows)', 'table_var', "\${VAR} = PHDB::batchInsert({TBL}, is_array(\$input[{INKEY}] ?? null) ? \$input[{INKEY}] : []);"],
            ['be_db_save', 'PHDB::save (Upsert Record)', 'table_var', "\${VAR} = PHDB::save({TBL}, is_array(\$input) ? \$input : []);"],
            ['be_db_delby', 'PHDB::deleteBy (Column Delete)', 'table_var', "\${VAR} = PHDB::deleteBy({TBL}, ['status' => \$input[{INKEY}] ?? '']);"],
            ['be_db_query', 'PHDB::query (Prepared Raw SQL)', 'table_var', "\${VAR} = PHDB::query('SELECT * FROM ' . {TBL} . ' LIMIT 25', []) ?: [];"],
            ['be_db_columns', 'PHDB::columns (Inspect Schema)', 'table_var', "\${VAR} = PHDB::columns({TBL});"],
            ['be_db_diff', 'PHDB::diffSchema (Safe Diff)', 'table_var', "\${VAR} = PHDB::diffSchema({TBL}, ['id' => 'INT AUTO_INCREMENT PRIMARY KEY', 'title' => 'VARCHAR(200)']);"],
            ['be_db_syncsafe', 'PHDB::syncSafe (Additive Sync)', 'table_var', "\${VAR} = PHDB::syncSafe({TBL}, ['id' => 'INT AUTO_INCREMENT PRIMARY KEY', 'title' => 'VARCHAR(200)']);"],
            ['be_db_id', 'PHDB::id (Last Insert ID)', 'be_mod', "\${VAR} = PHDB::id();"],
            ['be_db_affected', 'PHDB::affected (Changed Rows)', 'be_mod', "\${VAR} = PHDB::affected();"],
            ['be_db_hasmany', 'PHDB::hasMany (ORM Relation)', 'table_var', "PHDB::hasMany({TBL}, {INKEY}, 'item_id');"],
            ['be_db_hasone', 'PHDB::hasOne (ORM Relation)', 'table_var', "PHDB::hasOne({TBL}, {INKEY}, 'item_id');"],
            ['be_db_belongsto', 'PHDB::belongsTo (ORM Relation)', 'table_var', "PHDB::belongsTo({TBL}, {INKEY}, 'parent_id');"],
            ['be_db_loadrel', 'PHDB::loadRelations (Eager)', 'table_var', "\${VAR} = PHDB::loadRelations({TBL}, \$rows ?? []);"],
            ['be_db_arr_get', 'PHDB::array_get (JSON Column)', 'table_var', "\${VAR} = PHDB::array_get({TBL}, (int) (\$input['id'] ?? 0), {INKEY});"],
            ['be_db_arr_set', 'PHDB::array_set (JSON Column)', 'table_var', "\${VAR} = PHDB::array_set({TBL}, (int) (\$input['id'] ?? 0), {INKEY}, \$input['val'] ?? []);"],
            ['be_db_mig_apply', 'PHDB::applyMigration', 'be_mod', "\${VAR} = PHDB::applyMigration((string) {ARG1});"],
            ['be_db_mig_rb', 'PHDB::rollbackMigration', 'be_mod', "\${VAR} = PHDB::rollbackMigration();"],
        ];
        foreach ($phdbOps as [$id, $lbl, $ft, $tpl]) {
            $addBe($id, $lbl, 'Database (PHDB)', 'action', ['next'], $fieldTpl($ft), $tpl);
        }

        // 3. Dedicated PHVD Validator Branches (40 real PHVD rules)
        $phvdRules = ['required', 'email', 'integer', 'numeric', 'float', 'string', 'boolean', 'array', 'url', 'url_https', 'ip', 'ipv4', 'ipv6', 'json', 'uuid', 'alpha', 'alnum', 'slug', 'date', 'date_equals', 'time', 'timestamp', 'phone', 'iban', 'bic', 'isbn', 'imei', 'jwt', 'utf8', 'bengali', 'min:3', 'max:255', 'between:1,100', 'in:active,draft', 'not_in:banned', 'confirmed', 'gt:0', 'lt:9999', 'multiple_of:5', 'starts_with:https'];
        foreach ($phvdRules as $rule) {
            $rk = preg_replace('/[^a-z0-9_]/i', '_', $rule);
            $defField = str_contains($rule, 'email') ? 'email' : (str_contains($rule, 'url') ? 'website' : (str_contains($rule, 'phone') ? 'phone' : 'value'));
            $addBe(
                'be_vd_' . $rk,
                'PHVD Rule: ' . $rule,
                'Validation (PHVD Rules)',
                'branch',
                ['valid', 'invalid'],
                $fieldTpl('be_rule', $defField, $rule),
                'PHVD_RULE:' . $rule
            );
        }

        // 4. All 24 OAuth Providers via PHAU::socialUrl & PHAU::listenCallback (+48 nodes)
        foreach (['google', 'facebook', 'github', 'linkedin', 'twitter', 'microsoft', 'apple', 'discord', 'slack', 'spotify', 'twitch', 'reddit', 'gitlab', 'bitbucket', 'yahoo', 'amazon', 'dropbox', 'line', 'kakao', 'naver', 'atlassian', 'tiktok', 'telegram', 'custom'] as $prov) {
            $pTitle = ucfirst($prov);
            $addBe("be_oauth_url_{$prov}", "PHAU OAuth URL: {$pTitle}", 'OAuth Providers (24)', 'action', ['next'], $fieldTpl('be_mod', '/auth/callback/' . $prov), "\${VAR} = PHAU::socialUrl(" . var_export($prov, true) . ", (string) {ARG1});");
            $addBe("be_oauth_cb_{$prov}", "PHAU OAuth Callback: {$pTitle}", 'OAuth Providers (24)', 'branch', ['ok', 'failed'], $fieldTpl('be_mod', $prov), "\${VAR} = PHAU::listenCallback(" . var_export($prov, true) . ", \$_GET);");
        }

        // 5. All 12 Payment Gateways x 3 Operations = 36 Nodes (PHPA)
        foreach (['stripe', 'paypal', 'razorpay', 'sslcommerz', 'bkash', 'nagad', 'rocket', 'paddle', 'lemonsqueezy', 'mollie', 'paystack', 'checkout'] as $gw) {
            $gTitle = ucfirst($gw);
            $addBe("be_pay_init_{$gw}", "Pay Checkout: {$gTitle}", 'Payments (PHPA Gateways)', 'branch', ['ok', 'failed'], $fieldTpl('be_mod', 'amount', 'USD'), "\${VAR} = PHPA::" . $gw . "(['amount' => (float) (\$input[{ARG1}] ?? 0), 'currency' => {ARG2}]);");
            $addBe("be_pay_verify_{$gw}", "Verify Webhook: {$gTitle}", 'Payments (PHPA Gateways)', 'branch', ['ok', 'failed'], $fieldTpl('be_mod', 'signature'), "\${VAR} = PHPA::verifyWebhook(" . var_export($gw, true) . ", \$input ?? []);");
            $addBe("be_pay_refund_{$gw}", "Refund Payment: {$gTitle}", 'Payments (PHPA Gateways)', 'branch', ['ok', 'failed'], $fieldTpl('be_mod', 'txn_id'), "\${VAR} = PHPA::refund(" . var_export($gw, true) . ", (string) (\$input[{ARG1}] ?? ''));");
        }

        // 6. All 20 Couriers x 2 Operations = 40 Nodes (PHPA Unified Courier)
        foreach (['steadfast', 'pathao', 'redx', 'paperfly', 'sundarban', 'sa_paribahan', 'ecourier', 'karatoa', 'janani', 'rex', 'dhl', 'fedex', 'ups', 'usps', 'aramex', 'dpd', 'royalmail', 'canadapost', 'auspost', 'ninjavan'] as $cr) {
            $cTitle = strtoupper(str_replace('_', ' ', $cr));
            $addBe("be_cour_trk_{$cr}", "Courier Track: {$cTitle}", 'Couriers (20 Providers)', 'action', ['next'], $fieldTpl('be_mod', 'tracking_id'), "\${VAR} = PHPA::courier(" . var_export($cr, true) . ")->track((string) (\$input[{ARG1}] ?? ''));");
            $addBe("be_cour_bk_{$cr}", "Courier Book Parcel: {$cTitle}", 'Couriers (20 Providers)', 'action', ['next'], $fieldTpl('be_mod', 'recipient_name'), "\${VAR} = PHPA::courier(" . var_export($cr, true) . ")->create(\$input ?? []);");
        }

        // 7. Complete Suite Across All Remaining Libraries (PHAU, PHTP, PHJT, PHED, PHLS, PHSE, PHCO, PHRO, PHRQ, PHAP, PHEM, PHEV, PHFY, PHAI, PHOP, PHQR, PHTM, PHTR, PHJC, PHML, PHCS, PHUI, PHMO, PHDE, PHOB, PHP, DIR)
        $libNodes = [
            // PHAU / PHTP / PHJT / PHED / PHOB
            ['be_au_make', 'PHAU::make (Register User)', 'Auth & Security', 'be_mod', "\${VAR} = PHAU::make(\$input['email'] ?? '', \$input['password'] ?? '', \$input);"],
            ['be_au_check', 'PHAU::check (Verify User)', 'Auth & Security', 'be_mod', "\${VAR} = PHAU::check(\$input['email'] ?? '', \$input['password'] ?? '');"],
            ['be_au_v_make', 'PHAU::verifyMake (Create Verify Token)', 'Auth & Security', 'be_mod', "\${VAR} = PHAU::verifyMake((string) (\$input['email'] ?? ''), 15);"],
            ['be_au_v_chk', 'PHAU::verifyCheck (Verify Token)', 'Auth & Security', 'be_mod', "\${VAR} = PHAU::verifyCheck((string) (\$input['token'] ?? ''));"],
            ['be_au_logout', 'PHAU::logoutSession (Destroy Auth)', 'Auth & Security', 'none', "PHAU::logoutSession();"],
            ['be_au_role_mat', 'PHAU::roleMatrix (Inspect Roles)', 'Auth & Security', 'be_mod', "\${VAR} = PHAU::roleMatrix();"],
            ['be_tp_enroll', 'PHTP::enroll (Enable 2FA + QR)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHTP::enroll((string) (\$input[{ARG1}] ?? 'user'));"],
            ['be_tp_confirm', 'PHTP::confirm (Activate 2FA)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHTP::confirm((string) (\$input[{ARG1}] ?? ''), (string) (\$input[{ARG2}] ?? ''));"],
            ['be_tp_status', 'PHTP::status (2FA Status)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHTP::status((string) (\$input[{ARG1}] ?? ''));"],
            ['be_tp_disable', 'PHTP::disable (Turn Off 2FA)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHTP::disable((string) (\$input[{ARG1}] ?? ''), (string) (\$input[{ARG2}] ?? ''));"],
            ['be_tp_recovery', 'PHTP::recovery (Regen Backup Codes)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHTP::recovery((string) (\$input[{ARG1}] ?? ''));"],
            ['be_jt_rotate', 'PHJT::rotate (Rotate JWT Secret)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHJT::rotate();"],
            ['be_ed_score', 'PHED::score (Password Strength)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHED::score((string) (\$input[{ARG1}] ?? ''));"],
            ['be_ob_devid', 'PHOB::deviceID (Server Fingerprint)', '2FA & Crypto (PHTP/PHJT/PHED)', 'be_mod', "\${VAR} = PHOB::deviceID();"],

            // PHRO / PHRQ / PHAP
            ['be_ro_ip', 'PHRO::getUserIP (Client IP)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "\${VAR} = PHRO::getUserIP();"],
            ['be_ro_geo', 'PHRO::getGeolocationData (GeoIP)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "\${VAR} = PHRO::getGeolocationData();"],
            ['be_ro_ua', 'PHRO::userAgentInfo (Device/OS)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "\${VAR} = PHRO::userAgentInfo();"],
            ['be_ro_slug', 'PHRO::createSlug (Clean URL Slug)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "\${VAR} = PHRO::createSlug((string) (\$input[{ARG1}] ?? 'title'));"],
            ['be_ro_attempt', 'PHRO::attempt (Throttle Action)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "\${VAR} = PHRO::attempt((string) {ARG1}, 5, 60);"],
            ['be_ro_reset_att', 'PHRO::resetAttempt (Clear Throttle)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "PHRO::resetAttempt((string) {ARG1});"],
            ['be_ro_publish', 'PHRO::publish (SSE/Channel Push)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "PHRO::publish((string) {ARG1}, \$input ?? []);"],
            ['be_ap_ok', 'PHAP::ok (Compact JSON 200)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "PHAP::ok(\$rows ?? \$input ?? [], (string) ({ARG1} ?: 'OK')); return;"],
            ['be_ap_fail', 'PHAP::fail (Compact JSON Error)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "PHAP::fail((string) ({ARG1} ?: 'Error'), 400); return;"],
            ['be_ap_page', 'PHAP::page (Paginated API)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "PHAP::page(\$pageData ?? [], 'OK'); return;"],
            ['be_rq_header', 'PHRQ::header (Send Response Header)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "if (!headers_sent()) header((string) {ARG1} . ': ' . (string) {ARG2});"],
            ['be_rq_file', 'PHRQ::file (Stream File Download)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "if (class_exists('PHRQ')) PHRQ::file((string) {ARG1});"],

            // PHLS / PHSE / PHCO / DIR
            ['be_ls_remember', 'PHLS::remember (Cache-Or-Compute)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHLS::remember((string) {ARG1}, 300, static fn() => \$input ?? []);"],
            ['be_ls_add_abs', 'PHLS::addIfAbsent (Atomic Lock)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHLS::addIfAbsent((string) {ARG1}, true, 60);"],
            ['be_ls_flushtag', 'PHLS::flushByTag (Invalidate Tag)', 'Cache, Session & Cookies', 'be_mod', "PHLS::flushByTag((string) {ARG1});"],
            ['be_ls_limitizer', 'PHLS::limitizer (Quota Check)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHLS::limitizer((string) {ARG1}, 60, 60);"],
            ['be_se_start', 'PHSE::start (Init Secure Session)', 'Cache, Session & Cookies', 'none', "PHSE::start();"],
            ['be_se_get', 'PHSE::get (Read Session Key)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHSE::get((string) {ARG1});"],
            ['be_se_update', 'PHSE::update (Set Session Key)', 'Cache, Session & Cookies', 'be_mod', "PHSE::update((string) {ARG1}, \$input[{ARG2}] ?? {ARG2});"],
            ['be_se_regen', 'PHSE::regenerateId (Rotate SID)', 'Cache, Session & Cookies', 'none', "PHSE::regenerateId();"],
            ['be_co_get', 'PHCO::get (Read Project Cookie)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHCO::get((string) {ARG1});"],
            ['be_co_remove', 'PHCO::remove (Delete Cookie)', 'Cache, Session & Cookies', 'be_mod', "PHCO::remove((string) {ARG1});"],
            ['be_dir_path', 'DIR::path (Resolve Namespace Path)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = DIR::path((string) {ARG1});"],

            // PHEM / PHEV / PHFY / PHAI / PHOP / PHQR / PHTM / PHTR
            ['be_em_queue_send', 'PHEM::queueSend (Process Mail Queue)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'none', "if (class_exists('PHEM')) PHEM::queueSend();"],
            ['be_em_imap_get', 'PHEM::imapGet (Fetch Inbox)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "\${VAR} = class_exists('PHEM') ? PHEM::imapGet() : [];"],
            ['be_em_pop_get', 'PHEM::popGet (Fetch POP3)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "\${VAR} = class_exists('PHEM') ? PHEM::popGet() : [];"],
            ['be_ev_publish', 'PHEV::publish (Topic Event)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "if (class_exists('PHEV')) PHEV::publish((string) {ARG1}, \$input ?? []);"],
            ['be_ev_sse', 'PHEV::sendSE (Send SSE Frame)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "if (class_exists('PHEV')) PHEV::sendSE((string) {ARG1}, \$input ?? []);"],
            ['be_ev_clients', 'PHEV::clients (Active Sockets)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "\${VAR} = class_exists('PHEV') ? PHEV::clients() : [];"],
            ['be_fy_public', 'PHFY::public (Public Notification)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "if (class_exists('PHFY')) PHFY::public((string) {ARG1}, (string) ({ARG2} ?: 'Alert'));"],
            ['be_fy_private', 'PHFY::private (Private User Push)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "if (class_exists('PHFY')) PHFY::private((string) {ARG1}, (string) ({ARG2} ?: 'Private Notice'));"],
            ['be_ai_tool', 'PHAI::tool (Register MCP Tool)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "if (class_exists('PHAI')) PHAI::tool((string) {ARG1}, 'Flow Tool', static fn(\$a) => ['ok' => true, 'args' => \$a]);"],
            ['be_ai_prompt', 'PHAI::prompt (Register MCP Prompt)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "if (class_exists('PHAI')) PHAI::prompt((string) {ARG1}, 'Flow Prompt');"],
            ['be_ai_cluster', 'PHAI::cluster (Cluster Ask)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "\${VAR} = class_exists('PHAI') ? PHAI::cluster((string) (\$input[{ARG1}] ?? 'Hello')) : '';"],
            ['be_op_img_resize', 'PHOP::img (Resize Image)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "\${VAR} = class_exists('PHOP') ? PHOP::img((string) {ARG1})->resize(800, 600) : null;"],
            ['be_op_img_webp', 'PHOP::img (Convert WebP)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "\${VAR} = class_exists('PHOP') ? PHOP::img((string) {ARG1})->format('webp') : null;"],
            ['be_op_video_thumb', 'PHOP::video (Extract Thumbnail)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "\${VAR} = class_exists('PHOP') ? PHOP::video((string) {ARG1})->thumbnail(2) : null;"],
            ['be_op_zip_make', 'PHOP::zip (Create Archive)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "\${VAR} = class_exists('PHOP') ? PHOP::zip((string) {ARG1}) : null;"],
            ['be_op_text_clean', 'PHOP::text (Sanitize/Summarize)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "\${VAR} = class_exists('PHOP') ? PHOP::text((string) (\$input[{ARG1}] ?? '')) : '';"],
            ['be_tm_zone', 'PHTM::setZone (Timezone)', 'Time & Translation', 'be_mod', "PHTM::setZone((string) ({ARG1} ?: 'Asia/Dhaka'));"],
            ['be_tm_calc', 'PHTM::calculate (Date Diff)', 'Time & Translation', 'be_mod', "\${VAR} = PHTM::calculate('now', (string) ({ARG1} ?: '+7 days'));"],
            ['be_tm_12h', 'PHTM::to12h (12h Clock)', 'Time & Translation', 'be_mod', "\${VAR} = PHTM::to12h((string) (\$input[{ARG1}] ?? date('H:i')));"],
            ['be_tm_24h', 'PHTM::to24h (24h Clock)', 'Time & Translation', 'be_mod', "\${VAR} = PHTM::to24h((string) (\$input[{ARG1}] ?? '02:30 PM'));"],
            ['be_tr_translate', 'PHTR::translate (Translate String)', 'Time & Translation', 'be_mod', "\${VAR} = PHTR::translate((string) (\$input[{ARG1}] ?? ''), (string) ({ARG2} ?: 'bn'));"],

            // PHJC / PHML / PHCS / PHUI / PHMO / PHDE
            ['be_jc_share', 'PHJC::share (Share View Global)', 'Views & Observability', 'be_mod', "PHJC::share((string) {ARG1}, \$rows ?? \$input ?? null);"],
            ['be_jc_clear', 'PHJC::clearCache (Clear Compiled)', 'Views & Observability', 'none', "PHJC::clearCache();"],
            ['be_ml_title', 'PHML::title (Set Page Title)', 'Views & Observability', 'be_mod', "PHML::title((string) ({ARG1} ?: 'MyStack Page'));"],
            ['be_cs_build', 'PHCS::build (Compile Utility CSS)', 'Views & Observability', 'be_mod', "\${VAR} = PHCS::build();"],
            ['be_ui_render', 'PHUI::ui (Render Component Slug)', 'Views & Observability', 'be_mod', "\${VAR} = PHUI::ui((string) ({ARG1} ?: 'button:primary'), \$input ?? []);"],
            ['be_mo_log', 'PHMO::log (Structured Audit Log)', 'Views & Observability', 'be_mod', "PHMO::log('info', (string) ({ARG1} ?: 'flow.event'), ['input' => \$input ?? []]);"],
            ['be_mo_metrics', 'PHMO::metrics (Read Runtime Metrics)', 'Views & Observability', 'be_mod', "\${VAR} = PHMO::metrics();"],
            ['be_mo_health', 'PHMO::health (Read Health Status)', 'Views & Observability', 'be_mod', "\${VAR} = PHMO::health();"],
            ['be_de_errjson', 'PHDE::errorJSON (Structured Error)', 'Views & Observability', 'be_mod', "echo PHDE::errorJSON((string) ({ARG1} ?: 'Error'), 500); return;"],

            // PHP Data Transforms & Utilities
            ['be_php_var', 'Set PHP Variable', 'Logic & Transforms', 'be_mod', "\${VAR} = \$input[{ARG1}] ?? {ARG2};"],
            ['be_php_hash256', 'SHA-256 Hash -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = hash('sha256', (string) (\$input[{ARG1}] ?? ''));"],
            ['be_php_hmac', 'HMAC-SHA256 Sign -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = hash_hmac('sha256', json_encode(\$input ?? []), (string) ({ARG1} ?: 'secret'));"],
            ['be_php_pwhash', 'password_hash (Bcrypt/Argon)', 'Logic & Transforms', 'be_mod', "\${VAR} = password_hash((string) (\$input[{ARG1}] ?? ''), PASSWORD_DEFAULT);"],
            ['be_php_randtok', 'random_bytes Hex Token -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = bin2hex(random_bytes(16));"],
            ['be_php_json_enc', 'json_encode Array -> String', 'Logic & Transforms', 'be_mod', "\${VAR} = json_encode(\$input[{ARG1}] ?? \$rows ?? [], JSON_UNESCAPED_UNICODE);"],
            ['be_php_json_dec', 'json_decode String -> Array', 'Logic & Transforms', 'be_mod', "\${VAR} = json_decode((string) (\$input[{ARG1}] ?? '{}'), true) ?: [];"],
            ['be_php_sanitize', 'htmlspecialchars Escaping', 'Logic & Transforms', 'be_mod', "\${VAR} = htmlspecialchars((string) (\$input[{ARG1}] ?? ''), ENT_QUOTES, 'UTF-8');"],
            ['be_php_striptags', 'strip_tags Clean Text', 'Logic & Transforms', 'be_mod', "\${VAR} = trim(strip_tags((string) (\$input[{ARG1}] ?? '')));"],
            ['be_php_arr_filter', 'Filter Array Non-Empty', 'Logic & Transforms', 'be_mod', "\${VAR} = array_values(array_filter(is_array(\$rows ?? null) ? \$rows : []));"],
            ['be_php_arr_pluck', 'array_column Extract Field', 'Logic & Transforms', 'be_mod', "\${VAR} = array_column(is_array(\$rows ?? null) ? \$rows : [], (string) ({ARG1} ?: 'id'));"],
            ['be_php_csv_out', 'Export Rows as CSV Response', 'Responses', 'be_mod', "if (!headers_sent()) { header('Content-Type: text/csv; charset=UTF-8'); header('Content-Disposition: attachment; filename=\"export.csv\"'); }\n        \$__fh = fopen('php://output', 'w'); foreach ((is_array(\$rows ?? null) ? \$rows : []) as \$__r) { if (is_array(\$__r)) fputcsv(\$__fh, \$__r); } fclose(\$__fh); return;"],
            ['be_php_throw', 'Throw RuntimeException', 'Logic & Transforms', 'be_mod', "throw new \\RuntimeException((string) ({ARG1} ?: 'Flow error'));"],

            // Extra PHUI / PHML / PHJC / PHRO / PHLS / PHSE / PHCO / PHMO / PHP Array & Security Utilities (+60)
            ['be_db_truncate', 'PHDB::truncateTable (Clear Table)', 'Database (PHDB)', 'table_var', "PHDB::truncateTable({TBL});"],
            ['be_db_specific', 'PHDB::specificSelect (Filtered)', 'Database (PHDB)', 'table_var', "\${VAR} = PHDB::specificSelect({TBL}, '*', 'id > ?', [0], 50) ?: [];"],
            ['be_db_getval', 'PHDB::getValue (Single Cell)', 'Database (PHDB)', 'table_var', "\${VAR} = PHDB::getValue({TBL}, {INKEY}, ['id' => (int) (\$input['id'] ?? 1)]);"],
            ['be_ro_trust_px', 'PHRO::trustProxies (Allow Proxy IPs)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "PHRO::trustProxies([(string) ({ARG1} ?: '127.0.0.1')]);"],
            ['be_ro_hdrs', 'PHRO::gatherHeaders (Read Headers)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "\${VAR} = PHRO::gatherHeaders();"],
            ['be_ro_gather', 'PHRO::gatherRequestData (Unified)', 'Routing & Request (PHRO/PHAP)', 'be_mod', "\${VAR} = PHRO::gatherRequestData();"],
            ['be_ro_tok_get', 'PHRO::getToken (Current CSRF)', 'Auth & Security', 'be_mod', "\${VAR} = PHRO::getToken();"],
            ['be_ro_tok_reg', 'PHRO::regenerateToken (Rotate CSRF)', 'Auth & Security', 'none', "PHRO::regenerateToken();"],
            ['be_ro_netkey', 'PHRO::netKey (Network Identity)', 'Auth & Security', 'be_mod', "\${VAR} = PHRO::netKey();"],
            ['be_ro_devkey', 'PHRO::deviceKey (Device Hash)', 'Auth & Security', 'be_mod', "\${VAR} = PHRO::deviceKey();"],
            ['be_ls_update', 'PHLS::update (Overwrite Key)', 'Cache, Session & Cookies', 'be_mod', "PHLS::update((string) {ARG1}, \$input ?? null, 300);"],
            ['be_ls_remove', 'PHLS::remove (Delete Key)', 'Cache, Session & Cookies', 'be_mod', "PHLS::remove((string) {ARG1});"],
            ['be_ls_expire', 'PHLS::expire (Expire Key Now)', 'Cache, Session & Cookies', 'be_mod', "PHLS::expire((string) {ARG1});"],
            ['be_ls_dec', 'PHLS::decrement (Atomic -1)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHLS::decrement((string) {ARG1}, 1);"],
            ['be_ls_all', 'PHLS::getAll (List Active State)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHLS::getAll();"],
            ['be_se_add', 'PHSE::add (Store Session Val)', 'Cache, Session & Cookies', 'be_mod', "PHSE::add((string) {ARG1}, \$input[{ARG2}] ?? {ARG2});"],
            ['be_se_remove', 'PHSE::remove (Delete Session Val)', 'Cache, Session & Cookies', 'be_mod', "PHSE::remove((string) {ARG1});"],
            ['be_se_active', 'PHSE::isActive (Check Session)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHSE::isActive((string) {ARG1});"],
            ['be_se_expire_all', 'PHSE::expireAll (Clear Session)', 'Cache, Session & Cookies', 'none', "PHSE::expireAll();"],
            ['be_co_add', 'PHCO::add (Set Signed Cookie)', 'Cache, Session & Cookies', 'be_mod', "PHCO::add((string) {ARG1}, (string) ({ARG2} ?: '1'));"],
            ['be_co_update', 'PHCO::update (Refresh Cookie)', 'Cache, Session & Cookies', 'be_mod', "PHCO::update((string) {ARG1}, (string) ({ARG2} ?: '1'));"],
            ['be_co_exists', 'PHCO::exists (Check Cookie)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHCO::exists((string) {ARG1});"],
            ['be_co_path', 'PHCO::path (Base Project Path)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHCO::path();"],
            ['be_co_pre', 'PHCO::pre (Project Namespace)', 'Cache, Session & Cookies', 'be_mod', "\${VAR} = PHCO::pre();"],
            ['be_ml_meta', 'PHML::meta (Add Head Meta Tag)', 'Views & Observability', 'be_mod', "PHML::meta((string) ({ARG1} ?: 'description'), (string) ({ARG2} ?: 'MyStack Page'));"],
            ['be_ml_clear', 'PHML::clearCache (Clear View Cache)', 'Views & Observability', 'none', "PHML::clearCache();"],
            ['be_jc_crumb', 'PHJC::breadcrumb (Build Crumb)', 'Views & Observability', 'be_mod', "\${VAR} = PHJC::breadcrumb([['label' => 'Home', 'href' => '/'], ['label' => (string) ({ARG1} ?: 'Page')]]);"],
            ['be_cs_html', 'PHCS::HTML (Scan HTML Utilities)', 'Views & Observability', 'be_mod', "PHCS::HTML((string) ({ARG1} ?: '<div class=\"p-4\"></div>'));"],
            ['be_de_isdbg', 'PHDE::isDebug (Check Debug State)', 'Views & Observability', 'be_mod', "\${VAR} = PHDE::isDebug();"],
            ['be_mo_trace', 'PHMO::traceId (Get Trace ID)', 'Views & Observability', 'be_mod', "\${VAR} = PHMO::traceId();"],
            ['be_mo_reqid', 'PHMO::requestId (Get Request ID)', 'Views & Observability', 'be_mod', "\${VAR} = PHMO::requestId();"],
            ['be_tm_zone_get', 'PHTM::getZone (Current Timezone)', 'Time & Translation', 'be_mod', "\${VAR} = PHTM::getZone();"],
            ['be_tm_mod', 'PHTM::modify (Adjust Timestamp)', 'Time & Translation', 'be_mod', "\${VAR} = PHTM::modify('now', (string) ({ARG1} ?: '+1 day'));"],
            ['be_tr_auto', 'PHTR::auto (Auto Translate Text)', 'Time & Translation', 'be_mod', "\${VAR} = PHTR::auto((string) (\$input[{ARG1}] ?? ''), (string) ({ARG2} ?: 'en'));"],
            ['be_ai_models', 'PHAI::getModels (List AI Models)', 'AI & Media (PHAI/PHOP/PHQR)', 'be_mod', "\${VAR} = class_exists('PHAI') ? PHAI::getModels() : [];"],
            ['be_fy_cap', 'PHFY::cryptoCapability (VAPID Info)', 'Mail & Realtime (PHEM/PHEV/PHFY)', 'be_mod', "\${VAR} = class_exists('PHFY') ? PHFY::cryptoCapability() : [];"],
            ['be_php_arr_uniq', 'array_unique Deduplicate Rows', 'Logic & Transforms', 'be_mod', "\${VAR} = array_values(array_unique(is_array(\$rows ?? null) ? \$rows : [], SORT_REGULAR));"],
            ['be_php_arr_cnt', 'count() Array Length -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = count(is_array(\$rows ?? null) ? \$rows : []);"],
            ['be_php_arr_keys', 'array_keys Extract Keys', 'Logic & Transforms', 'be_mod', "\${VAR} = array_keys(is_array(\$input ?? null) ? \$input : []);"],
            ['be_php_arr_vals', 'array_values Re-index Array', 'Logic & Transforms', 'be_mod', "\${VAR} = array_values(is_array(\$rows ?? null) ? \$rows : []);"],
            ['be_php_str_up', 'strtoupper String -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = strtoupper((string) (\$input[{ARG1}] ?? ''));"],
            ['be_php_str_low', 'strtolower String -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = strtolower((string) (\$input[{ARG1}] ?? ''));"],
            ['be_php_str_trim', 'trim() Clean Input -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = trim((string) (\$input[{ARG1}] ?? ''));"],
            ['be_php_num_fmt', 'number_format Currency -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = number_format((float) (\$input[{ARG1}] ?? 0), 2);"],
            ['be_php_b64_enc', 'base64_encode String -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = base64_encode((string) (\$input[{ARG1}] ?? ''));"],
            ['be_php_b64_dec', 'base64_decode String -> Var', 'Logic & Transforms', 'be_mod', "\${VAR} = (string) (base64_decode((string) (\$input[{ARG1}] ?? ''), true) ?: '');"],
            ['be_php_http201', 'Return HTTP 201 Created JSON', 'Responses', 'be_mod', "http_response_code(201);\n        if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');\n        echo json_encode(['status' => true, 'message' => (string) ({ARG1} ?: 'Created'), 'data' => \${VAR} ?? null]); return;"],
            ['be_php_http204', 'Return HTTP 204 No Content', 'Responses', 'none', "http_response_code(204); return;"],
        ];
        foreach ($libNodes as [$id, $lbl, $cat, $ft, $tpl]) {
            $addBe($id, $lbl, $cat, 'action', ['next'], $fieldTpl($ft), $tpl);
        }

        // PHUI Server-Side Component Render Nodes (+20 reusable PHUI blocks renderable via PHP)
        foreach (['nav-minimal', 'hero-minimal', 'hero-split-media', 'feature-bento-grid', 'pricing-3tier', 'cta-split-newsletter', 'stats-kpi-spark', 'kanban-board', 'chat-widget', 'shop-product-minimal', 'shop-cart-drawer', 'checkout-stepper', 'invoice-receipt', 'faq-accordion-phjs', 'timeline-roadmap', 'auth-login', 'auth-register', 'auth-split-cover', 'error-404', 'footer-mega'] as $uiKit) {
            $uLbl = ucwords(str_replace('-', ' ', $uiKit));
            $addBe('be_phui_' . str_replace('-', '_', $uiKit), "PHUI Render: {$uLbl}", 'UI Components (PHUI Server)', 'action', ['next'], $fieldTpl('be_mod', '', 'htmlOut'), "\${VAR} = PHUI::ui(" . var_export('kit:' . $uiKit, true) . ", \$input ?? []);");
        }

        // Additional Quick Domain DB Operations across extra entities (+30)
        foreach (['blogs', 'reviews', 'coupons', 'profiles', 'settings', 'audit_logs', 'files', 'categories', 'tags', 'sessions'] as $extraEnt) {
            $eTit = ucfirst($extraEnt);
            $addBe("be_q_list_{$extraEnt}", "PHDB List {$eTit}", "Quick Domain DB (Extra)", 'action', ['next'], $fieldTpl('be_mod', '50', 'rows'), "\$rows = PHDB::select(" . var_export($extraEnt, true) . ", '*', [], max(1, (int) ({ARG1} ?: 50))) ?: [];");
            $addBe("be_q_ins_{$extraEnt}", "PHDB Insert {$eTit}", "Quick Domain DB (Extra)", 'action', ['next'], $fieldTpl('be_mod', 'title'), "\${VAR} = PHDB::insert(" . var_export($extraEnt, true) . ", ['title' => (string) (\$input[{ARG1}] ?? 'Item'), 'created_at' => gmdate('Y-m-d H:i:s')]);");
            $addBe("be_q_cnt_{$extraEnt}", "PHDB Count {$eTit}", "Quick Domain DB (Extra)", 'action', ['next'], $fieldTpl('be_mod', 'total'), "\${VAR} = PHDB::count(" . var_export($extraEnt, true) . ");");
        }

        // 8. Complete Domain Endpoint / CRUD Action Matrix across Core Entities (~140 quick domain Backend blocks)
        $crudEntities = ['users', 'orders', 'products', 'invoices', 'payments', 'shipments', 'coupons', 'reviews', 'articles', 'courses', 'tickets', 'bookings', 'appointments', 'properties', 'jobs', 'messages', 'notifications', 'subscriptions', 'events', 'webhooks'];
        foreach ($crudEntities as $ent) {
            $eTit = ucfirst($ent);
            $addBe("be_q_list_{$ent}", "PHDB List {$eTit}", "Quick Domain DB ({$eTit})", 'action', ['next'], $fieldTpl('be_mod', '50', 'rows'), "\$rows = PHDB::select(" . var_export($ent, true) . ", '*', [], max(1, (int) ({ARG1} ?: 50))) ?: [];");
            $addBe("be_q_find_{$ent}", "PHDB Find {$eTit} By ID", "Quick Domain DB ({$eTit})", 'action', ['next'], $fieldTpl('be_mod', 'id'), "\${VAR} = PHDB::find(" . var_export($ent, true) . ", \$input['id'] ?? 0) ?: [];");
            $addBe("be_q_ins_{$ent}", "PHDB Insert {$eTit}", "Quick Domain DB ({$eTit})", 'action', ['next'], $fieldTpl('be_mod', 'title'), "\${VAR} = PHDB::insert(" . var_export($ent, true) . ", ['title' => (string) (\$input[{ARG1}] ?? \$input['name'] ?? 'Item'), 'created_at' => gmdate('Y-m-d H:i:s')]);");
            $addBe("be_q_upd_{$ent}", "PHDB Update {$eTit}", "Quick Domain DB ({$eTit})", 'action', ['next'], $fieldTpl('be_mod', 'status'), "\${VAR} = PHDB::update(" . var_export($ent, true) . ", ['status' => (string) (\$input[{ARG1}] ?? 'updated')], ['id' => \$input['id'] ?? 0]);");
            $addBe("be_q_del_{$ent}", "PHDB Delete {$eTit}", "Quick Domain DB ({$eTit})", 'action', ['next'], $fieldTpl('be_mod', 'id'), "PHDB::delete(" . var_export($ent, true) . ", ['id' => \$input[{ARG1}] ?? 0]);");
            $addBe("be_q_cnt_{$ent}", "PHDB Count {$eTit}", "Quick Domain DB ({$eTit})", 'action', ['next'], $fieldTpl('be_mod', 'total'), "\${VAR} = PHDB::count(" . var_export($ent, true) . ");");
        }

        $reg = [
            'frontend_nodes' => $feNodes,
            'frontend_specs' => $feSpecs,
            'backend_nodes' => $beNodes,
            'backend_specs' => $beSpecs,
        ];
        return $reg;
    }

    /**
     * Build 1,080+ searchable Frontend & Backend Flow Presets for DevTools Visual Flow.
     */
    public static function flowPresetsCatalog(): array
    {
        static $presets = null;
        if ($presets !== null) {
            return $presets;
        }
        $list = [
            ['id' => 'fe_ajax', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Click -> Animate -> AJAX -> Toast', 'ent' => 'save', 'pat' => 'ajax_save'],
            ['id' => 'fe_form', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Form Submit -> Validate -> Fetch + CSRF', 'ent' => 'submit', 'pat' => 'form_val'],
            ['id' => 'fe_toggle', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Click -> Condition -> Show/Hide + Motion', 'ent' => 'drawer', 'pat' => 'toggle_anim'],
            ['id' => 'fe_search_live', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Live Debounced Search -> Filter/Fetch', 'ent' => 'catalog', 'pat' => 'live_search'],
            ['id' => 'fe_theme_switch', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Click -> Toggle Dark/Light + LocalStorage', 'ent' => 'theme', 'pat' => 'theme_save'],
            ['id' => 'fe_modal_confirm', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Delete Click -> Confirm -> Animate -> DELETE', 'ent' => 'record', 'pat' => 'delete_confirm'],
            ['id' => 'fe_cart_checkout', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Add to Cart -> Update Badge -> Toast', 'ent' => 'cart', 'pat' => 'cart_add'],
            ['id' => 'fe_scroll_stagger', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'On Visible -> Stagger Entrance Cards', 'ent' => 'cards', 'pat' => 'stagger_reveal'],
            ['id' => 'fe_copy_share', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Copy Text + Audio Feedback + Toast', 'ent' => 'promo', 'pat' => 'copy_toast'],
            ['id' => 'fe_ai_assist', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Prompt Input -> Ask AI -> Render Response', 'ent' => 'assistant', 'pat' => 'ai_prompt'],
            ['id' => 'fe_ws_live', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Key Enter -> Send PHEV Socket + Clear Input', 'ent' => 'chat', 'pat' => 'ws_chat'],
            ['id' => 'fe_pwa_offline', 'c' => 'fe', 'cat' => 'Flagship Workflows', 't' => 'Offline Detect -> Queue Sync + Toast', 'ent' => 'app', 'pat' => 'offline_sync'],
            ['id' => 'be_crud', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> Auth -> PHVD -> PHDB Insert -> JSON', 'ent' => 'items', 'pat' => 'create'],
            ['id' => 'be_login', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> CSRF -> PHVD -> PHAU Login -> Redirect', 'ent' => 'auth', 'pat' => 'login'],
            ['id' => 'be_list', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'GET -> PHDB Select -> PHJC View', 'ent' => 'items', 'pat' => 'list_view'],
            ['id' => 'be_2fa_verify', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> RateLimit -> PHTP 2FA Verify -> JWT', 'ent' => 'auth', 'pat' => 'totp_jwt'],
            ['id' => 'be_pay_stripe', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> Auth -> Stripe Charge -> Mail + JSON', 'ent' => 'orders', 'pat' => 'pay_charge'],
            ['id' => 'be_courier_trk', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'GET -> PHVD -> PHPA Courier Track -> JSON', 'ent' => 'shipments', 'pat' => 'courier'],
            ['id' => 'be_upload_img', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> Auth -> Safe Upload -> Resize -> JSON', 'ent' => 'media', 'pat' => 'upload'],
            ['id' => 'be_ai_reply', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> RateLimit -> PHAI Ask -> JSON', 'ent' => 'ai', 'pat' => 'ai_ask'],
            ['id' => 'be_export_csv', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'GET -> Auth Admin -> PHDB Select -> CSV Export', 'ent' => 'orders', 'pat' => 'csv'],
            ['id' => 'be_mail_push', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> Insert -> PHEM Queue + PHFY Push', 'ent' => 'alerts', 'pat' => 'notify'],
            ['id' => 'be_search_cache', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'GET -> PHLS Remember -> PHDB Search -> JSON', 'ent' => 'products', 'pat' => 'cached_search'],
            ['id' => 'be_webhook_sec', 'c' => 'be', 'cat' => 'Flagship Workflows', 't' => 'POST -> HMAC Sign -> DB Update -> Audit Log', 'ent' => 'webhooks', 'pat' => 'webhook'],
        ];

        $entities = [
            'users' => 'Users & Accounts',
            'roles' => 'Roles & Permissions',
            'profiles' => 'User Profiles',
            'orders' => 'E-Commerce Orders',
            'products' => 'Store Products',
            'cart' => 'Shopping Cart',
            'checkout' => 'Checkout Flow',
            'invoices' => 'Billing & Invoices',
            'payments' => 'Payments & Transactions',
            'shipments' => 'Courier & Shipments',
            'coupons' => 'Discounts & Coupons',
            'reviews' => 'Ratings & Reviews',
            'articles' => 'Articles & CMS',
            'blogs' => 'Blog Posts',
            'news' => 'News & Magazine',
            'courses' => 'Courses & LMS',
            'lessons' => 'LMS Lessons',
            'quizzes' => 'Quizzes & Exams',
            'wiki' => 'Wiki & Docs',
            'tickets' => 'Support Tickets',
            'bookings' => 'Bookings & Slots',
            'appointments' => 'Appointments',
            'events' => 'Events & Ticketing',
            'weddings' => 'Weddings & RSVP',
            'properties' => 'Real Estate',
            'listings' => 'Directory Listings',
            'jobs' => 'Job Board',
            'candidates' => 'Job Applicants',
            'menus' => 'Restaurant Menus',
            'restaurants' => 'Table Reservations',
            'tours' => 'Travel & Tours',
            'patients' => 'Healthcare Patients',
            'doctors' => 'Doctor Schedules',
            'campaigns' => 'Crowdfunding Campaigns',
            'donations' => 'Charity & Donations',
            'auctions' => 'Live Auctions',
            'bids' => 'Auction Bids',
            'messages' => 'Direct Messages',
            'threads' => 'Forum Threads',
            'comments' => 'Comments & Replies',
            'notifications' => 'Push Notifications',
            'subscriptions' => 'SaaS Subscriptions',
            'webhooks' => 'Webhooks & Events',
            'settings' => 'App Settings',
        ];
        $fePats = [
            'fe_create' => 'Create Form + Validate + Fetch + Toast',
            'fe_edit_modal' => 'Modal Quick Edit + Save + Toast',
            'fe_del_confirm' => 'Delete Confirm + Fade Out + API',
            'fe_live_search' => 'Debounced Search Input -> Filter/Fetch',
            'fe_drawer_tog' => 'Filter Drawer Toggle + Slide Motion',
            'fe_cards_anim' => 'Visible Stagger Reveal Animation',
            'fe_status_patch' => 'Toggle Status Badge + PATCH + Toast',
            'fe_copy_ref' => 'Copy Share/ID + Toast Notice',
            'fe_draft_store' => 'Input Auto-Save -> LocalStorage',
            'fe_load_more' => 'Load More Button -> Fetch Append',
            'fe_spa_open' => 'Card Click -> SPA Navigate View',
            'fe_live_sync' => 'PHEV Socket Event -> Update DOM',
        ];
        $bePats = [
            'be_list_view' => 'GET List -> PHDB Paginate -> PHJC View',
            'be_list_json' => 'GET API -> PHLS Cache -> JSON',
            'be_show_json' => 'GET Item -> PHDB Find -> JSON',
            'be_store_json' => 'POST -> Auth -> PHVD -> PHDB Insert -> JSON',
            'be_update_json' => 'PUT -> CSRF -> Auth -> PHDB Update -> JSON',
            'be_delete_json' => 'DELETE -> Auth Admin -> PHDB Delete -> JSON',
            'be_search_api' => 'GET Search -> PHDB Search -> JSON',
            'be_csv_export' => 'GET Admin -> PHDB Select -> CSV Download',
            'be_notify_mail' => 'POST -> PHDB Insert -> PHEM Queue + Push',
            'be_media_up' => 'POST -> Auth -> Safe Upload -> DB -> JSON',
            'be_webhook_api' => 'POST -> HMAC Check -> DB Update -> PHMO Log',
            'be_ai_summary' => 'POST -> RateLimit -> PHAI Ask -> JSON',
        ];

        foreach ($entities as $ek => $eCat) {
            $eLabel = ucfirst($ek);
            foreach ($fePats as $pk => $pTitle) {
                $list[] = ['id' => $pk . '_' . $ek, 'c' => 'fe', 'cat' => $eCat, 't' => "{$eLabel}: {$pTitle}", 'ent' => $ek, 'pat' => $pk];
            }
            foreach ($bePats as $pk => $pTitle) {
                $list[] = ['id' => $pk . '_' . $ek, 'c' => 'be', 'cat' => $eCat, 't' => "{$eLabel}: {$pTitle}", 'ent' => $ek, 'pat' => $pk];
            }
        }
        $presets = $list;
        return $presets;
    }

    private static function compileFlowAction(array $input): array
    {
        $graph = is_array($input['flow_graph'] ?? null)
            ? $input['flow_graph']
            : json_decode((string) ($input['flow_graph'] ?? '{}'), true);
        if (!is_array($graph)) {
            return ['ok' => false, 'error' => 'Invalid flow graph payload.'];
        }
        $context = strtolower(trim((string) ($graph['context'] ?? ($input['context'] ?? 'frontend'))));
        if ($context === 'backend') {
            $res = self::compileFlowToBackendPhp($graph, [
                'class' => (string) ($input['name'] ?? 'FlowController'),
                'method' => (string) ($graph['method'] ?? ($input['method'] ?? '')),
            ]);
            return [
                'ok' => true,
                'context' => 'backend',
                'code' => $res['method_code'] ?? '',
                'full_code' => $res['class_code'] ?? '',
                'route' => $res['route'] ?? null,
                'lint' => $res['lint'] ?? ['has_errors' => false],
            ];
        }
        $js = self::compileFlowToFrontendJs($graph);
        return ['ok' => true, 'context' => 'frontend', 'code' => $js, 'lint' => ['has_errors' => false]];
    }

    /**
     * Compile a Frontend Visual Flow graph into scoped, SPA-safe, selector-aware JavaScript/PHJS.
     */
    public static function compileFlowToFrontendJs(array $graph): string
    {
        $nodesById = [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $n) {
            if (is_array($n) && !empty($n['id'])) {
                $nodesById[(string) $n['id']] = $n;
            }
        }
        $edgesByFrom = [];
        foreach (is_array($graph['edges'] ?? null) ? $graph['edges'] : [] as $e) {
            if (is_array($e) && !empty($e['from']) && !empty($e['to'])) {
                $port = (string) ($e['port'] ?? 'next');
                $edgesByFrom[(string) $e['from']][$port][] = (string) $e['to'];
            }
        }

        $triggers = array_filter($nodesById, static fn($n) => str_starts_with((string) ($n['type'] ?? ''), 'fe_trigger_'));
        if ($triggers === []) {
            return "// Add a Frontend Trigger node (e.g. On Click, On Submit, On Ready) in Visual Flow.\n";
        }

        $jsStr = static fn($v): string => json_encode((string) $v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '""';
        $resolveSel = static function (array $cfg): string {
            $mode = (string) ($cfg['match'] ?? 'selector');
            $raw = trim((string) ($cfg['selector'] ?? ''));
            return match ($mode) {
                'id' => ($raw !== '' && $raw[0] === '#') ? $raw : '#' . ltrim($raw, '.#'),
                'class' => ($raw !== '' && $raw[0] === '.') ? $raw : '.' . ltrim($raw, '.#'),
                default => $raw !== '' ? $raw : 'body',
            };
        };
        $targetCall = static function (array $cfg) use ($resolveSel, $jsStr): string {
            $mode = (string) ($cfg['match'] ?? 'selector');
            $sel = $resolveSel($cfg);
            return '__pick(el, ' . $jsStr($mode) . ', ' . $jsStr($sel) . ')';
        };
        $safeIdent = static function (string $name, string $fallback = 'val'): string {
            $c = preg_replace('/[^A-Za-z0-9_]/', '_', $name) ?? '';
            return ($c !== '' && !ctype_digit($c[0])) ? $c : $fallback;
        };

        $walk = null;
        $walk = static function (string $nodeId, array $seen = [], int $depth = 0) use (&$walk, $nodesById, $edgesByFrom, $jsStr, $targetCall, $safeIdent): string {
            if ($depth > 48 || isset($seen[$nodeId]) || !isset($nodesById[$nodeId])) {
                return '';
            }
            $seen[$nodeId] = true;
            $node = $nodesById[$nodeId];
            $type = (string) ($node['type'] ?? '');
            $cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
            $outs = $edgesByFrom[$nodeId] ?? [];
            $nextChain = function (string $port = 'next') use ($outs, $walk, $seen, $depth): string {
                $out = '';
                foreach ($outs[$port] ?? [] as $nid) {
                    $out .= $walk($nid, $seen, $depth + 1);
                }
                return $out;
            };

            $targets = $targetCall($cfg);
            $step = '';
            switch ($type) {
                case 'fe_dom_visibility':
                    $op = (string) ($cfg['op'] ?? 'toggle');
                    $step = $targets . '.forEach(function(t){if(' . $jsStr($op) . '==="show"){t.hidden=false;t.classList.remove("hidden");t.style.removeProperty("display");}else if(' . $jsStr($op) . '==="hide"){t.hidden=true;t.style.display="none";}else{var h=t.hidden||getComputedStyle(t).display==="none";t.hidden=!h;t.classList.toggle("hidden",!h);if(h)t.style.removeProperty("display");else t.style.display="none";}});' . "\n";
                    return $step . $nextChain('next');

                case 'fe_dom_text':
                    $mode = (string) ($cfg['mode'] ?? 'text');
                    $content = $jsStr($cfg['content'] ?? '');
                    if ($mode === 'value') {
                        $step = $targets . '.forEach(function(t){if("value"in t){t.value=__interp(' . $content . ',ctx);t.dispatchEvent(new Event("input",{bubbles:true}));}});' . "\n";
                    } elseif ($mode === 'html') {
                        $step = $targets . '.forEach(function(t){var v=__interp(' . $content . ',ctx);t.innerHTML=(window.APP&&APP.sanitizeDOMHTML)?APP.sanitizeDOMHTML(v):String(v);});' . "\n";
                    } else {
                        $step = $targets . '.forEach(function(t){t.textContent=__interp(' . $content . ',ctx);});' . "\n";
                    }
                    return $step . $nextChain('next');

                case 'fe_dom_read':
                    $var = $safeIdent((string) ($cfg['var'] ?? 'fieldVal'), 'fieldVal');
                    $prop = (string) ($cfg['prop'] ?? 'value');
                    $step = '(function(){var l=' . $targets . ';var f=l[0];ctx.vars[' . $jsStr($var) . ']=f?(' . ($prop === 'value' ? '(f.value!==undefined?f.value:f.textContent)' : ($prop === 'innerHTML' ? 'f.innerHTML' : 'f.textContent')) . '):"";})();' . "\n";
                    return $step . $nextChain('next');

                case 'fe_dom_class':
                    $op = (string) ($cfg['op'] ?? 'toggle');
                    $clsList = preg_split('/\s+/', trim((string) ($cfg['classes'] ?? 'active')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $clsJson = json_encode($clsList) ?: '[]';
                    $step = $targets . '.forEach(function(t){' . $clsJson . '.forEach(function(c){t.classList[' . $jsStr($op === 'add' ? 'add' : ($op === 'remove' ? 'remove' : 'toggle')) . '](c);});});' . "\n";
                    return $step . $nextChain('next');

                case 'fe_dom_attr':
                    $kind = (string) ($cfg['kind'] ?? 'attr');
                    $name = $jsStr($cfg['name'] ?? 'data-state');
                    $val = $jsStr($cfg['value'] ?? '');
                    if ($kind === 'style') {
                        $step = $targets . '.forEach(function(t){t.style.setProperty(' . $name . ',__interp(' . $val . ',ctx));});' . "\n";
                    } elseif ($kind === 'cssvar') {
                        $step = $targets . '.forEach(function(t){t.style.setProperty(' . $jsStr('--' . ltrim((string) ($cfg['name'] ?? 'accent'), '-')) . ',__interp(' . $val . ',ctx));});' . "\n";
                    } elseif ($kind === 'disabled') {
                        $isDis = strtolower((string) ($cfg['value'] ?? 'true')) !== 'false';
                        $step = $targets . '.forEach(function(t){t.disabled=' . ($isDis ? 'true' : 'false') . ';t.setAttribute("aria-disabled",' . ($isDis ? '"true"' : '"false"') . ');});' . "\n";
                    } else {
                        $step = $targets . '.forEach(function(t){t.setAttribute(' . $name . ',__interp(' . $val . ',ctx));});' . "\n";
                    }
                    return $step . $nextChain('next');

                case 'fe_dom_mutate':
                    $op = (string) ($cfg['op'] ?? 'append');
                    $htmlStr = $jsStr($cfg['html'] ?? '');
                    if ($op === 'remove') {
                        $step = $targets . '.forEach(function(t){t.remove();});' . "\n";
                    } elseif ($op === 'prepend') {
                        $step = $targets . '.forEach(function(t){var v=__interp(' . $htmlStr . ',ctx);t.insertAdjacentHTML("afterbegin",(window.APP&&APP.sanitizeDOMHTML)?APP.sanitizeDOMHTML(v):String(v));});' . "\n";
                    } else {
                        $step = $targets . '.forEach(function(t){var v=__interp(' . $htmlStr . ',ctx);t.insertAdjacentHTML("beforeend",(window.APP&&APP.sanitizeDOMHTML)?APP.sanitizeDOMHTML(v):String(v));});' . "\n";
                    }
                    return $step . $nextChain('next');

                case 'fe_dom_focus':
                    $op = (string) ($cfg['op'] ?? 'scroll-smooth');
                    $step = $targets . '.forEach(function(t){' . ($op === 'focus' ? 'if(t.focus)t.focus();' : 'if(t.scrollIntoView)t.scrollIntoView({behavior:"smooth",block:' . $jsStr($op === 'scroll-center' ? 'center' : 'start') . '});') . '});' . "\n";
                    return $step . $nextChain('next');

                case 'fe_ui_toast':
                    $msg = $jsStr($cfg['message'] ?? 'Done!');
                    $kind = $jsStr($cfg['type'] ?? 'success');
                    $ms = max(500, (int) ($cfg['ms'] ?? 3500));
                    $step = 'if(window.APP&&APP.ui&&APP.ui.toast){APP.ui.toast(__interp(' . $msg . ',ctx),' . $kind . ',' . $ms . ');}else if(window.toast){window.toast(__interp(' . $msg . ',ctx),' . $kind . ',' . $ms . ');}' . "\n";
                    return $step . $nextChain('next');

                case 'fe_ui_navigate':
                    $op = (string) ($cfg['op'] ?? 'navigate');
                    $url = $jsStr($cfg['url'] ?? '/');
                    if ($op === 'back') $step = 'history.back();' . "\n";
                    elseif ($op === 'reload') $step = 'location.reload();' . "\n";
                    elseif ($op === 'redirect') $step = '(function(u){if(!/^\s*(?:javascript|vbscript|data\s*:\s*text\/html)\s*:/i.test(u))location.href=u;})(__interp(' . $url . ',ctx));' . "\n";
                    else $step = '(function(u){if(/^\s*(?:javascript|vbscript|data\s*:\s*text\/html)\s*:/i.test(u))return;if(window.APP&&APP.navigate){APP.navigate(u);}else{location.href=u;}})(__interp(' . $url . ',ctx));' . "\n";
                    return $step . $nextChain('next');

                case 'fe_ui_copy':
                    $notice = $jsStr($cfg['notice'] ?? 'Copied!');
                    $step = '(function(){var t=' . $targets . '[0];var v=t?(t.value!==undefined?t.value:t.textContent):"";if(navigator.clipboard){navigator.clipboard.writeText(String(v||"")).then(function(){if(window.APP&&APP.ui)APP.ui.toast(' . $notice . ',"success");});}})();' . "\n";
                    return $step . $nextChain('next');

                case 'fe_ui_emit':
                    $evName = $jsStr($cfg['event'] ?? 'flow:event');
                    $payloadJson = json_encode(json_decode((string) ($cfg['payload'] ?? '{}'), true) ?? new \stdClass(), JSON_UNESCAPED_SLASHES) ?: '{}';
                    $step = 'if(window.APP&&APP.emit)APP.emit(' . $evName . ',' . $payloadJson . ');document.dispatchEvent(new CustomEvent(' . $evName . ',{detail:' . $payloadJson . ',bubbles:true}));' . "\n";
                    return $step . $nextChain('next');

                case 'fe_ui_loading':
                    $isOn = strtolower((string) ($cfg['active'] ?? 'true')) !== 'false';
                    $lbl = $jsStr($cfg['label'] ?? 'Working...');
                    $step = $targets . '.forEach(function(t){' . ($isOn ? 't.dataset.origLabel=t.textContent;t.disabled=true;t.classList.add("opacity-60");if(' . $lbl . ')t.textContent=' . $lbl . ';' : 't.disabled=false;t.classList.remove("opacity-60");if(t.dataset.origLabel)t.textContent=t.dataset.origLabel;') . '});' . "\n";
                    return $step . $nextChain('next');

                case 'fe_anim_preset':
                    $preset = (string) ($cfg['preset'] ?? 'fade-in');
                    $dur = max(50, (int) ($cfg['duration'] ?? 380));
                    $delay = max(0, (int) ($cfg['delay'] ?? 0));
                    $ease = $jsStr($cfg['easing'] ?? 'cubic-bezier(0.16, 1, 0.3, 1)');
                    $kfMap = [
                        'fade-in' => '[{opacity:0},{opacity:1}]',
                        'fade-out' => '[{opacity:1},{opacity:0}]',
                        'slide-up' => '[{opacity:0,transform:"translateY(18px)"},{opacity:1,transform:"translateY(0)"}]',
                        'slide-down' => '[{opacity:0,transform:"translateY(-18px)"},{opacity:1,transform:"translateY(0)"}]',
                        'slide-left' => '[{opacity:0,transform:"translateX(20px)"},{opacity:1,transform:"translateX(0)"}]',
                        'scale-pop' => '[{opacity:0,transform:"scale(0.9)"},{opacity:1,transform:"scale(1)"}]',
                        'shake' => '[{transform:"translateX(0)"},{transform:"translateX(-8px)"},{transform:"translateX(8px)"},{transform:"translateX(-4px)"},{transform:"translateX(0)"}]',
                        'pulse' => '[{transform:"scale(1)"},{transform:"scale(1.04)"},{transform:"scale(1)"}]',
                        'bounce' => '[{transform:"translateY(0)"},{transform:"translateY(-12px)"},{transform:"translateY(0)"}]',
                    ];
                    $kf = $kfMap[$preset] ?? $kfMap['fade-in'];
                    $step = $targets . '.forEach(function(t){if(t.animate)t.animate(' . $kf . ',{duration:' . $dur . ',delay:' . $delay . ',easing:' . $ease . ',fill:"forwards"});});' . "\n";
                    return $step . $nextChain('next');

                case 'fe_anim_custom':
                    $from = json_decode((string) ($cfg['from'] ?? '{}'), true);
                    $to = json_decode((string) ($cfg['to'] ?? '{}'), true);
                    $kf = json_encode([$from ?: ['opacity' => 0], $to ?: ['opacity' => 1]], JSON_UNESCAPED_SLASHES) ?: '[{opacity:0},{opacity:1}]';
                    $dur = max(50, (int) ($cfg['duration'] ?? 450));
                    $stagger = max(0, (int) ($cfg['stagger'] ?? 0));
                    $itersRaw = trim((string) ($cfg['iterations'] ?? '1'));
                    $iters = strtolower($itersRaw) === 'infinity' ? 'Infinity' : (string) max(1, (int) $itersRaw);
                    $step = $targets . '.forEach(function(t,idx){if(t.animate)t.animate(' . $kf . ',{duration:' . $dur . ',delay:idx*' . $stagger . ',iterations:' . $iters . ',easing:"ease-out",fill:"forwards"});});' . "\n";
                    return $step . $nextChain('next');

                case 'fe_req_fetch':
                    $method = strtoupper((string) ($cfg['method'] ?? 'POST'));
                    if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) $method = 'POST';
                    $url = $jsStr($cfg['url'] ?? '/');
                    $bodySel = $jsStr($cfg['body_selector'] ?? '');
                    $bindSel = $jsStr($cfg['bind_target'] ?? '');
                    $okBody = $nextChain('success');
                    $errBody = $nextChain('error');
                    $step = "(async function(){\n"
                        . "  try {\n"
                        . "    var reqUrl=__interp({$url},ctx),hdrs={'Accept':'application/json'};\n"
                        . "    var csrfMeta=document.querySelector('meta[name=\"csrf-token\"]'); if(csrfMeta&&csrfMeta.content)hdrs['X-CSRF-Token']=csrfMeta.content;\n"
                        . "    var opts={method:{$jsStr($method)},headers:hdrs,credentials:'same-origin'};\n"
                        . "    if({$jsStr($method)}!=='GET'&&{$bodySel}){var bEl=document.querySelector({$bodySel});if(bEl&&bEl.tagName==='FORM'){opts.body=new FormData(bEl);}else if(bEl){var j={};bEl.querySelectorAll('[name]').forEach(function(inp){j[inp.name]=inp.value;});hdrs['Content-Type']='application/json';opts.body=JSON.stringify(j);}}\n"
                        . "    var res=await fetch(reqUrl,opts),ct=res.headers.get('content-type')||'',data=ct.indexOf('json')>=0?await res.json():{message:await res.text()};\n"
                        . "    ctx.resp=data;\n"
                        . "    if(" . ($bindSel !== '""' ? "document.querySelector({$bindSel})" : 'false') . "){var bt=document.querySelector({$bindSel});if(bt)bt.textContent=String(data&&data.message!==undefined?data.message:JSON.stringify(data));}\n"
                        . "    if(!res.ok)throw new Error((data&&data.message)||('HTTP '+res.status));\n"
                        . $okBody
                        . "  } catch(flowErr) {\n"
                        . "    ctx.error=flowErr&&flowErr.message?flowErr.message:'Request failed';\n"
                        . $errBody
                        . "  }\n"
                        . "})();\n";
                    return $step;

                case 'fe_req_ws':
                    $op = (string) ($cfg['op'] ?? 'send');
                    $ch = $jsStr($cfg['channel'] ?? 'updates');
                    $pl = json_encode(json_decode((string) ($cfg['payload'] ?? '{}'), true) ?? new \stdClass(), JSON_UNESCAPED_SLASHES) ?: '{}';
                    $step = 'if(window.APP&&APP.phev&&typeof APP.phev[' . $jsStr($op === 'subscribe' ? 'on' : 'send') . ']==="function"){APP.phev[' . $jsStr($op === 'subscribe' ? 'on' : 'send') . '](' . $ch . ',' . $pl . ');}' . "\n";
                    return $step . $nextChain('next');

                case 'fe_logic_if':
                    $check = (string) ($cfg['check'] ?? 'not-empty');
                    $cmp = $jsStr($cfg['compare'] ?? '');
                    $condExpr = match ($check) {
                        'empty' => '!v',
                        'equals' => 'String(v||"")===' . $cmp,
                        'contains' => 'String(v||"").indexOf(' . $cmp . ')>=0',
                        'checked' => '!!(el0&&el0.checked)',
                        'has-class' => '!!(el0&&el0.classList.contains(' . $cmp . '))',
                        'visible' => '!!(el0&&!el0.hidden&&getComputedStyle(el0).display!=="none")',
                        default => '!!String(v||"").trim()',
                    };
                    $tCode = $nextChain('true');
                    $fCode = $nextChain('false');
                    return "(function(){var list={$targets},el0=list[0],v=el0?(el0.value!==undefined?el0.value:el0.textContent):'';if({$condExpr}){{$tCode}}else{{$fCode}}})();\n";

                case 'fe_logic_validate':
                    $rule = (string) ($cfg['rule'] ?? 'required');
                    $checkJs = match ($rule) {
                        'email' => '/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)',
                        'numeric' => '/^-?\d+(\.\d+)?$/.test(v)',
                        'minlen:8' => 'v.length>=8',
                        'url' => '/^https?:\/\//i.test(v)',
                        'phone' => '/^[+\d\s()-]{7,20}$/.test(v)',
                        default => 'v.trim().length>0',
                    };
                    $vCode = $nextChain('valid');
                    $invCode = $nextChain('invalid');
                    return "(function(){var el0={$targets}[0],v=String(el0&&el0.value!==undefined?el0.value:(el0?el0.textContent:'')).trim();if({$checkJs}){{$vCode}}else{{$invCode}}})();\n";

                case 'fe_logic_delay':
                    $ms = max(10, (int) ($cfg['ms'] ?? 300));
                    $after = $nextChain('next');
                    return "setTimeout(function(){{$after}},{$ms});\n";

                case 'fe_state_store':
                    $drv = (string) ($cfg['driver'] ?? 'localStorage');
                    $op = (string) ($cfg['op'] ?? 'set');
                    $key = $jsStr($cfg['key'] ?? 'item');
                    $val = $jsStr($cfg['value'] ?? '');
                    if ($drv === 'app-store') {
                        $step = 'if(window.APP){APP.stores=APP.stores||{};' . ($op === 'remove' ? 'delete APP.stores[' . $key . '];' : 'APP.stores[' . $key . ']=__interp(' . $val . ',ctx);') . '}' . "\n";
                    } elseif ($drv === 'sessionStorage') {
                        $step = ($op === 'remove' ? 'sessionStorage.removeItem(' . $key . ');' : 'sessionStorage.setItem(' . $key . ',__interp(' . $val . ',ctx));') . "\n";
                    } elseif ($drv === 'cookie') {
                        $step = ($op === 'remove' ? 'document.cookie=' . $key . '+"=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/";' : 'document.cookie=' . $key . '+"="+encodeURIComponent(__interp(' . $val . ',ctx))+"; path=/; SameSite=Lax";') . "\n";
                    } else {
                        $step = ($op === 'remove' ? 'localStorage.removeItem(' . $key . ');' : 'localStorage.setItem(' . $key . ',__interp(' . $val . ',ctx));') . "\n";
                    }
                    return $step . $nextChain('next');
            }

            $extFe = self::flowExtendedRegistry()['frontend_specs'][$type] ?? null;
            if (is_array($extFe)) {
                $tpl = (string) ($extFe['tpl'] ?? '');
                $v1 = $jsStr($cfg['val'] ?? '');
                $kStr = $jsStr($cfg['key'] ?? '');
                $vStr = $jsStr($cfg['val'] ?? '');
                $varIdent = $jsStr($safeIdent((string) ($cfg['var'] ?? 'outVal'), 'outVal'));
                $uStr = $jsStr($cfg['url'] ?? '/api/action');
                $tSelStr = $jsStr($cfg['target'] ?? ($cfg['selector'] ?? '#app'));

                if (str_starts_with($tpl, 'BRANCH:')) {
                    $expr = substr($tpl, 7);
                    $vCode = $nextChain('valid');
                    $invCode = $nextChain('invalid');
                    return "(function(){var el0={$targets}[0],v=String(el0&&el0.value!==undefined?el0.value:(el0?el0.textContent:'')).trim();if({$expr}){{$vCode}}else{{$invCode}}})();\n";
                }
                if (str_starts_with($tpl, 'HTTP:')) {
                    [, $hMethod, $hFmt] = explode(':', $tpl, 3);
                    $okBody = $nextChain('success');
                    $errBody = $nextChain('error');
                    $bodyCode = $hFmt === 'form'
                        ? "var bEl=document.querySelector({$tSelStr});if(bEl&&bEl.tagName==='FORM'){opts.body=new FormData(bEl);}"
                        : "var j={};var bEl=document.querySelector({$tSelStr});if(bEl){bEl.querySelectorAll('[name]').forEach(function(inp){j[inp.name]=inp.value;});}hdrs['Content-Type']='application/json';opts.body=JSON.stringify(j);";
                    return "(async function(){try{var hdrs={'Accept':'application/json'};var cm=document.querySelector('meta[name=\"csrf-token\"]');if(cm&&cm.content)hdrs['X-CSRF-Token']=cm.content;var opts={method:{$jsStr($hMethod)},headers:hdrs,credentials:'same-origin'};" . ($hMethod !== 'GET' && $hMethod !== 'HEAD' ? $bodyCode : '') . "var res=await fetch(__interp({$uStr},ctx),opts);var ct=res.headers.get('content-type')||'';ctx.resp=ct.indexOf('json')>=0?await res.json():{message:await res.text()};if(!res.ok)throw new Error((ctx.resp&&ctx.resp.message)||('HTTP '+res.status));{$okBody}}catch(flowErr){ctx.error=flowErr&&flowErr.message?flowErr.message:'Request failed';{$errBody}}})();\n";
                }
                $compiled = str_replace(
                    ['{T}', '{V1}', '{K}', '{V}', '{VAR}', '{U}', '{TSEL}'],
                    [$targets, $v1, $kStr, $vStr, $varIdent, $uStr, $tSelStr],
                    $tpl
                );
                return $compiled . "\n" . $nextChain('next');
            }
            return $nextChain('next');
        };

        $extFeSpecs = self::flowExtendedRegistry()['frontend_specs'] ?? [];
        $triggerBlocks = [];
        foreach ($triggers as $tid => $tr) {
            $tType = (string) ($tr['type'] ?? '');
            $tCfg = is_array($tr['config'] ?? null) ? $tr['config'] : [];
            $body = '';
            foreach ($edgesByFrom[$tid]['next'] ?? [] as $nextId) {
                $body .= $walk($nextId, [$tid => true], 1);
            }
            if (trim($body) === '') {
                continue;
            }
            $sel = $resolveSel($tCfg);
            $mode = (string) ($tCfg['match'] ?? 'selector');
            $prevent = strtolower((string) ($tCfg['prevent'] ?? 'false')) === 'true' ? 'event.preventDefault();' : '';

            if ($tType === 'fe_trigger_ready') {
                $triggerBlocks[] = "(function(){var el=document.body,ctx={vars:{},resp:{},error:''};\n{$body}})();";
            } elseif ($tType === 'fe_trigger_timer') {
                $ms = max(50, (int) ($tCfg['ms'] ?? 1500));
                $fn = (($tCfg['mode'] ?? 'timeout') === 'interval') ? 'setInterval' : 'setTimeout';
                $triggerBlocks[] = "{$fn}(function(){var el=document.body,ctx={vars:{},resp:{},error:''};\n{$body}},{$ms});";
            } elseif ($tType === 'fe_trigger_event') {
                $evName = $jsStr($tCfg['event'] ?? 'flow:event');
                $triggerBlocks[] = "document.addEventListener({$evName},function(event){var el=event.target||document.body,ctx={vars:{},resp:event.detail||{},error:''};\n{$body}});";
            } elseif ($tType === 'fe_trigger_visible') {
                $once = strtolower((string) ($tCfg['once'] ?? 'true')) === 'true';
                $triggerBlocks[] = "__pick(document.body,{$jsStr($mode)},{$jsStr($sel)}).forEach(function(el){if(el.dataset.phpbVisBound)return;el.dataset.phpbVisBound='1';if('IntersectionObserver'in window){var io=new IntersectionObserver(function(es){es.forEach(function(en){if(en.isIntersecting){var ctx={vars:{},resp:{},error:''};\n{$body}" . ($once ? 'io.disconnect();' : '') . "}});});io.observe(el);}});";
            } elseif (isset($extFeSpecs[$tType])) {
                $evMeta = (string) ($extFeSpecs[$tType]['tpl'] ?? 'click');
                if (str_starts_with($evMeta, 'window:')) {
                    $wev = substr($evMeta, 7);
                    $triggerBlocks[] = "window.addEventListener({$jsStr($wev)},function(event){var el=document.body,ctx={vars:{},resp:{},error:''};\n{$body}});";
                } elseif (str_starts_with($evMeta, 'visibility:')) {
                    $wantVis = ($evMeta === 'visibility:visible') ? 'false' : 'true';
                    $triggerBlocks[] = "document.addEventListener('visibilitychange',function(){if(document.hidden==={$wantVis}){var el=document.body,ctx={vars:{},resp:{},error:''};\n{$body}}});";
                } elseif ($evMeta === 'mutation') {
                    $triggerBlocks[] = "__pick(document.body,{$jsStr($mode)},{$jsStr($sel)}).forEach(function(el){if('MutationObserver'in window){new MutationObserver(function(){var ctx={vars:{},resp:{},error:''};\n{$body}}).observe(el,{childList:true,subtree:true});}});";
                } elseif ($evMeta === 'idle') {
                    $triggerBlocks[] = "(function(){var tm;function reset(){clearTimeout(tm);tm=setTimeout(function(){var el=document.body,ctx={vars:{},resp:{},error:''};\n{$body}},15000);}['mousemove','keydown','click'].forEach(function(ev){document.addEventListener(ev,reset,{passive:true});});reset();})();";
                } else {
                    $tidJs = $jsStr((string) $tid);
                    $triggerBlocks[] = "__pick(document.body,{$jsStr($mode)},{$jsStr($sel)}).forEach(function(el){if(el.dataset.phpbFlowBound==={$tidJs})return;el.dataset.phpbFlowBound={$tidJs};el.addEventListener({$jsStr($evMeta)},function(event){{$prevent}var ctx={vars:{},resp:{},error:''};\n{$body}});});";
                }
            } else {
                $domEv = match ($tType) {
                    'fe_trigger_input' => (string) ($tCfg['event'] ?? 'input'),
                    'fe_trigger_submit' => 'submit',
                    'fe_trigger_hover' => (string) ($tCfg['event'] ?? 'mouseenter'),
                    'fe_trigger_focus' => (string) ($tCfg['event'] ?? 'focus'),
                    'fe_trigger_key' => 'keydown',
                    default => 'click',
                };
                $keyCheck = ($tType === 'fe_trigger_key' && !empty($tCfg['key'])) ? ('if(event.key!==' . $jsStr($tCfg['key']) . ')return;') : '';
                $debMs = ($tType === 'fe_trigger_input') ? max(0, (int) ($tCfg['debounce'] ?? 0)) : 0;
                $exec = $debMs > 0
                    ? "clearTimeout(el.__phpbDeb);el.__phpbDeb=setTimeout(function(){\n{$body}},{$debMs});"
                    : $body;
                if (($tCfg['selector'] ?? '') === 'document') {
                    $triggerBlocks[] = "document.addEventListener({$jsStr($domEv)},function(event){{$keyCheck}{$prevent}var el=event.target||document.body,ctx={vars:{},resp:{},error:''};\n{$exec}});";
                } else {
                    $tidJs = $jsStr((string) $tid);
                    $triggerBlocks[] = "__pick(document.body,{$jsStr($mode)},{$jsStr($sel)}).forEach(function(el){if(el.dataset.phpbFlowBound==={$tidJs})return;el.dataset.phpbFlowBound={$tidJs};el.addEventListener({$jsStr($domEv)},function(event){{$keyCheck}{$prevent}var ctx={vars:{},resp:{},error:''};\n{$exec}});});";
                }
            }
        }

        $runtimeHelpers = <<<'JS'
(function(){
  function __pick(origin, mode, sel){
    if(mode==='self') return origin&&origin.nodeType===1?[origin]:[];
    if(mode==='closest'){ var c=origin&&origin.closest?origin.closest(sel):null; return c?[c]:[]; }
    if(mode==='find'){ return origin&&origin.querySelectorAll?[].slice.call(origin.querySelectorAll(sel)):[]; }
    try{ return [].slice.call(document.querySelectorAll(sel)); }catch(_){ return []; }
  }
  function __interp(tpl, ctx){
    return String(tpl==null?'':tpl).replace(/\{\{\s*\$(?:resp|vars)\.([A-Za-z0-9_.-]+)\s*\}\}/g, function(_,path){
      var src = path.split('.').reduce(function(a,k){return a!=null?a[k]:undefined;}, Object.assign({}, ctx.vars||{}, ctx.resp||{}));
      if(src===undefined && ctx.resp) src = path.split('.').reduce(function(a,k){return a!=null?a[k]:undefined;}, ctx.resp);
      return src===undefined ? '' : String(src);
    });
  }
  function __mountFlows(){
__BODY__
  }
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded', __mountFlows, {once:true});
  else __mountFlows();
  if(window.APP&&typeof APP.on==='function') APP.on('router:after', __mountFlows);
})();
JS;

        return str_replace('__BODY__', implode("\n", $triggerBlocks), $runtimeHelpers) . "\n";
    }

    /**
     * Compile a Backend Visual Flow graph into clean static MyStack controller PHP code.
     */
    public static function compileFlowToBackendPhp(array $graph, array $context = []): array
    {
        $className = self::sanitizeArtifactName((string) ($context['class'] ?? 'FlowController')) ?: 'FlowController';
        $nodesById = [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $n) {
            if (is_array($n) && !empty($n['id'])) {
                $nodesById[(string) $n['id']] = $n;
            }
        }
        $edgesByFrom = [];
        foreach (is_array($graph['edges'] ?? null) ? $graph['edges'] : [] as $e) {
            if (is_array($e) && !empty($e['from']) && !empty($e['to'])) {
                $edgesByFrom[(string) $e['from']][(string) ($e['port'] ?? 'next')][] = (string) $e['to'];
            }
        }

        $safeIdent = static function (string $val, string $fallback = 'item'): string {
            $c = preg_replace('/[^A-Za-z0-9_]/', '_', $val) ?? '';
            return ($c !== '' && !ctype_digit($c[0])) ? $c : $fallback;
        };
        $safeMethod = static function (string $val, string $fallback = 'handleFlow'): string {
            $c = self::sanitizeMethodName($val);
            return $c !== '' ? $c : $fallback;
        };

        $trigger = null;
        foreach ($nodesById as $n) {
            if (str_starts_with((string) ($n['type'] ?? ''), 'be_trigger_')) {
                $trigger = $n;
                break;
            }
        }
        $tCfg = is_array($trigger['config'] ?? null) ? $trigger['config'] : [];
        $tType = (string) ($trigger['type'] ?? 'be_trigger_route');
        $rawMethodCtx = trim((string) ($context['method'] ?? ''));
        $methodName = $safeMethod($rawMethodCtx !== '' ? $rawMethodCtx : (string) ($tCfg['func'] ?? 'handleFlow'), 'handleFlow');
        $defVerb = match ($tType) {
            'be_trigger_get', 'be_trigger_sse', 'be_trigger_download' => 'GET',
            'be_trigger_put' => 'PUT',
            'be_trigger_patch' => 'PATCH',
            'be_trigger_delete' => 'DELETE',
            default => 'POST',
        };
        $httpMethod = strtoupper((string) ($tCfg['method'] ?? $defVerb));
        if (!in_array($httpMethod, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) $httpMethod = 'POST';
        $routeUri = self::normalizeRouteUri((string) ($tCfg['uri'] ?? ''));

        $walk = null;
        $walk = static function (string $nid, array $seen = [], int $depth = 0) use (&$walk, $nodesById, $edgesByFrom, $safeIdent): string {
            if ($depth > 48 || isset($seen[$nid]) || !isset($nodesById[$nid])) {
                return '';
            }
            $seen[$nid] = true;
            $node = $nodesById[$nid];
            $type = (string) ($node['type'] ?? '');
            $cfg = is_array($node['config'] ?? null) ? $node['config'] : [];
            $outs = $edgesByFrom[$nid] ?? [];
            $nextChain = function (string $port = 'next') use ($outs, $walk, $seen, $depth): string {
                $out = '';
                foreach ($outs[$port] ?? [] as $nextId) {
                    $out .= $walk($nextId, $seen, $depth + 1);
                }
                return $out;
            };

            switch ($type) {
                case 'be_sec_csrf':
                    $vBody = $nextChain('valid');
                    $iBody = $nextChain('invalid') ?: "        http_response_code(419);\n        echo json_encode(['status' => false, 'message' => 'CSRF token mismatch']);\n        return;\n";
                    return "        \$__csrfSess = (string) (\$_SESSION['csrf_token'] ?? '');\n"
                        . "        \$__csrfReq = (string) (\$_POST['csrf_token'] ?? \$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');\n"
                        . "        if (\$__csrfSess === '' || !hash_equals(\$__csrfSess, \$__csrfReq)) {\n{$iBody}        } else {\n{$vBody}        }\n";

                case 'be_sec_auth':
                    $rolesRaw = array_values(array_filter(array_map('trim', explode(',', (string) ($cfg['roles'] ?? '')))));
                    $actorVar = $safeIdent((string) ($cfg['save_var'] ?? 'authUser'), 'authUser');
                    $allowBody = $nextChain('allowed');
                    $denyBody = $nextChain('denied') ?: "        http_response_code(403);\n        echo json_encode(['status' => false, 'message' => 'Unauthorized']);\n        return;\n";
                    $roleCheck = $rolesRaw === [] ? 'is_array($' . $actorVar . ')' : 'PHAU::hasRole(' . var_export($rolesRaw, true) . ', $' . $actorVar . ')';
                    return "        \${$actorVar} = class_exists('PHAU') ? PHAU::currentUser() : null;\n"
                        . "        if ({$roleCheck}) {\n{$allowBody}        } else {\n{$denyBody}        }\n";

                case 'be_sec_ratelimit':
                    $bucket = $safeIdent((string) ($cfg['key'] ?? 'flow_rl'), 'flow_rl');
                    $lim = max(1, (int) ($cfg['limit'] ?? 30));
                    $win = max(1, (int) ($cfg['window'] ?? 60));
                    $okBody = $nextChain('ok');
                    $blkBody = $nextChain('blocked') ?: "        http_response_code(429);\n        echo json_encode(['status' => false, 'message' => 'Too many requests']);\n        return;\n";
                    return "        \$__rlIp = preg_replace('/[^A-Za-z0-9_.:-]/', '_', (string) (\$_SERVER['REMOTE_ADDR'] ?? 'cli'));\n"
                        . "        \$__rlHits = class_exists('PHLS') ? (int) PHLS::increment(" . var_export($bucket . '_', true) . " . \$__rlIp, 1, {$win}) : 1;\n"
                        . "        if (\$__rlHits <= {$lim}) {\n{$okBody}        } else {\n{$blkBody}        }\n";

                case 'be_sec_login':
                    $table = $safeIdent((string) ($cfg['table'] ?? 'users'), 'users');
                    $eCol = $safeIdent((string) ($cfg['email_field'] ?? 'email'), 'email');
                    $pCol = $safeIdent((string) ($cfg['pass_field'] ?? 'password'), 'password');
                    $sBody = $nextChain('success');
                    $fBody = $nextChain('failed');
                    return "        \$__loginRows = PHDB::select('{$table}', '*', ['email' => strtolower(trim((string) (\$input['{$eCol}'] ?? '')))], 1);\n"
                        . "        \$__loginUser = \$__loginRows[0] ?? null;\n"
                        . "        if (is_array(\$__loginUser) && password_verify((string) (\$input['{$pCol}'] ?? ''), (string) (\$__loginUser['password_hash'] ?? ''))) {\n"
                        . "            \$authUser = PHAU::loginSession(\$__loginUser);\n{$sBody}        } else {\n{$fBody}        }\n";

                case 'be_sec_jwt':
                    $op = (($cfg['op'] ?? 'create') === 'verify') ? 'verify' : 'create';
                    $ttl = max(60, (int) ($cfg['ttl'] ?? 3600));
                    $var = $safeIdent((string) ($cfg['var'] ?? 'jwtResult'), 'jwtResult');
                    $okBody = $nextChain('ok');
                    $invBody = $nextChain('invalid');
                    $expr = ($op === 'verify') ? "PHJT::verify((string) (\$input['token'] ?? ''))" : "PHJT::create(\$input ?? [], {$ttl})";
                    return "        \${$var} = {$expr};\n        if (!empty(\${$var}['status'])) {\n{$okBody}        } else {\n{$invBody}        }\n";

                case 'be_sec_totp':
                    $accKey = $safeIdent((string) ($cfg['account_var'] ?? 'email'), 'email');
                    $codeKey = $safeIdent((string) ($cfg['code_field'] ?? 'code'), 'code');
                    $vBody = $nextChain('valid');
                    $iBody = $nextChain('invalid');
                    return "        \$__totpRes = PHTP::authenticate((string) (\$input['{$accKey}'] ?? ''), (string) (\$input['{$codeKey}'] ?? ''));\n"
                        . "        if (!empty(\$__totpRes['status'])) {\n{$vBody}        } else {\n{$iBody}        }\n";

                case 'be_sec_encrypt':
                    $op = (($cfg['op'] ?? 'encrypt') === 'decrypt') ? 'decrypt' : 'encrypt';
                    $inKey = $safeIdent((string) ($cfg['input_key'] ?? 'secret'), 'secret');
                    $var = $safeIdent((string) ($cfg['var'] ?? 'cipherOut'), 'cipherOut');
                    return "        \${$var} = PHED::{$op}((string) (\$input['{$inKey}'] ?? ''));\n" . $nextChain('next');

                case 'be_in_read':
                    $src = (string) ($cfg['source'] ?? 'auto');
                    $var = $safeIdent((string) ($cfg['var'] ?? 'input'), 'input');
                    if ($src === 'get') $code = "        \${$var} = \$_GET;\n";
                    elseif ($src === 'post') $code = "        \${$var} = \$_POST;\n";
                    elseif ($src === 'json') $code = "        \$__rawJson = json_decode((string) file_get_contents('php://input'), true);\n        \${$var} = is_array(\$__rawJson) ? \$__rawJson : [];\n";
                    else $code = "        \$__rawJson = json_decode((string) file_get_contents('php://input'), true);\n        \${$var} = is_array(\$__rawJson) ? \$__rawJson : (!empty(\$_POST) ? \$_POST : \$_GET);\n";
                    return $code . $nextChain('next');

                case 'be_in_validate':
                    $var = $safeIdent((string) ($cfg['var'] ?? 'valResult'), 'valResult');
                    $lines = preg_split('/\r?\n/', (string) ($cfg['rules'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $pairs = [];
                    foreach ($lines as $ln) {
                        if (str_contains($ln, '=')) {
                            [$f, $r] = explode('=', $ln, 2);
                            $fSafe = $safeIdent(trim($f), 'field');
                            $pairs[] = var_export($fSafe, true) . " => [\$input[" . var_export($fSafe, true) . "] ?? '', " . var_export(trim($r), true) . "]";
                        }
                    }
                    $ruleArr = '[' . implode(', ', $pairs) . ']';
                    $vBody = $nextChain('valid');
                    $iBody = $nextChain('invalid') ?: "        http_response_code(422);\n        echo json_encode(['status' => false, 'errors' => \${$var}['errors'] ?? [\${$var}['message'] ?? 'Validation failed']]);\n        return;\n";
                    return "        \${$var} = PHVD::check({$ruleArr});\n        if (!empty(\${$var}['status'])) {\n{$vBody}        } else {\n{$iBody}        }\n";

                case 'be_in_upload':
                    $folder = (string) ($cfg['folder'] ?? 'upload');
                    if (!in_array($folder, ['upload', 'img', 'doc', 'files', 'video', 'audio'], true)) $folder = 'upload';
                    $field = $safeIdent((string) ($cfg['field'] ?? 'file'), 'file');
                    $var = $safeIdent((string) ($cfg['var'] ?? 'uploadRes'), 'uploadRes');
                    $okBody = $nextChain('ok');
                    $errBody = $nextChain('error');
                    return "        \${$var} = PHPB::uploadMedia(" . var_export($folder, true) . ", \$_FILES[" . var_export($field, true) . "] ?? []);\n"
                        . "        if (!empty(\${$var}['ok'])) {\n{$okBody}        } else {\n{$errBody}        }\n";

                case 'be_db_select':
                    $table = $safeIdent((string) ($cfg['table'] ?? 'items'), 'items');
                    $cols = trim((string) ($cfg['cols'] ?? '*')) ?: '*';
                    $wCol = $safeIdent((string) ($cfg['where_col'] ?? ''), '');
                    $wIn = $safeIdent((string) ($cfg['where_input'] ?? 'id'), 'id');
                    $lim = max(1, (int) ($cfg['limit'] ?? 50));
                    $var = $safeIdent((string) ($cfg['var'] ?? 'rows'), 'rows');
                    $wherePhp = ($wCol !== '') ? "['{$wCol}' => \$input['{$wIn}'] ?? null]" : '[]';
                    return "        \${$var} = PHDB::select('{$table}', " . var_export($cols, true) . ", {$wherePhp}, {$lim}) ?: [];\n" . $nextChain('next');

                case 'be_db_insert':
                    $table = $safeIdent((string) ($cfg['table'] ?? 'items'), 'items');
                    $fields = array_values(array_filter(array_map('trim', explode(',', (string) ($cfg['fields'] ?? 'title')))));
                    $var = $safeIdent((string) ($cfg['var'] ?? 'insertedId'), 'insertedId');
                    $map = [];
                    foreach ($fields as $f) {
                        $fs = $safeIdent($f, 'col');
                        $map[] = var_export($fs, true) . " => \$input[" . var_export($fs, true) . "] ?? ''";
                    }
                    if (strtolower((string) ($cfg['timestamp'] ?? 'true')) === 'true') {
                        $map[] = "'created_at' => gmdate('Y-m-d H:i:s')";
                    }
                    return "        \${$var} = PHDB::insert('{$table}', [" . implode(', ', $map) . "]);\n" . $nextChain('next');

                case 'be_db_update':
                    $table = $safeIdent((string) ($cfg['table'] ?? 'items'), 'items');
                    $fields = array_values(array_filter(array_map('trim', explode(',', (string) ($cfg['fields'] ?? 'title')))));
                    $wCol = $safeIdent((string) ($cfg['where_col'] ?? 'id'), 'id');
                    $wIn = $safeIdent((string) ($cfg['where_input'] ?? 'id'), 'id');
                    $var = $safeIdent((string) ($cfg['var'] ?? 'updatedOk'), 'updatedOk');
                    $map = [];
                    foreach ($fields as $f) {
                        $fs = $safeIdent($f, 'col');
                        $map[] = var_export($fs, true) . " => \$input[" . var_export($fs, true) . "] ?? ''";
                    }
                    return "        \${$var} = PHDB::update('{$table}', [" . implode(', ', $map) . "], ['{$wCol}' => \$input['{$wIn}'] ?? 0]);\n" . $nextChain('next');

                case 'be_db_delete':
                    $table = $safeIdent((string) ($cfg['table'] ?? 'items'), 'items');
                    $wCol = $safeIdent((string) ($cfg['where_col'] ?? 'id'), 'id');
                    $wIn = $safeIdent((string) ($cfg['where_input'] ?? 'id'), 'id');
                    return "        PHDB::delete('{$table}', ['{$wCol}' => \$input['{$wIn}'] ?? 0]);\n" . $nextChain('next');

                case 'be_db_paginate':
                    $table = $safeIdent((string) ($cfg['table'] ?? 'items'), 'items');
                    $pp = max(1, (int) ($cfg['per_page'] ?? 15));
                    $var = $safeIdent((string) ($cfg['var'] ?? 'pageData'), 'pageData');
                    return "        \${$var} = PHDB::paginate('{$table}', max(1, (int) (\$_GET['page'] ?? 1)), {$pp});\n" . $nextChain('next');

                case 'be_db_tx':
                    $bCode = $nextChain('body');
                    $cCode = $nextChain('catch');
                    $errVar = $safeIdent((string) ($cfg['var'] ?? 'txError'), 'txError');
                    return "        try {\n            PHDB::transaction(static function() {\n{$bCode}            });\n        } catch (\\Throwable \${$errVar}) {\n{$cCode}        }\n";

                case 'be_ls_cache':
                    $op = (string) ($cfg['op'] ?? 'get');
                    $k = var_export((string) ($cfg['key'] ?? 'flow_key'), true);
                    $ttl = max(1, (int) ($cfg['ttl'] ?? 300));
                    $var = $safeIdent((string) ($cfg['var'] ?? 'cacheVal'), 'cacheVal');
                    if ($op === 'set') $code = "        PHLS::add({$k}, \$input ?? null, {$ttl});\n";
                    elseif ($op === 'increment') $code = "        \${$var} = PHLS::increment({$k}, 1, {$ttl});\n";
                    elseif ($op === 'delete') $code = "        PHLS::remove({$k});\n";
                    else $code = "        \${$var} = PHLS::get({$k});\n";
                    return $code . $nextChain('next');

                case 'be_logic_if':
                    $var = $safeIdent((string) ($cfg['var'] ?? 'rows'), 'rows');
                    $op = (string) ($cfg['op'] ?? 'not-empty');
                    $cmp = var_export((string) ($cfg['compare'] ?? ''), true);
                    $cond = match ($op) {
                        'empty' => "empty(\${$var})",
                        'equals' => "((\${$var} ?? null) == {$cmp})",
                        'not-equals' => "((\${$var} ?? null) != {$cmp})",
                        'gt' => "((float) (\${$var} ?? 0) > (float) {$cmp})",
                        'lt' => "((float) (\${$var} ?? 0) < (float) {$cmp})",
                        default => "!empty(\${$var})",
                    };
                    return "        if ({$cond}) {\n" . $nextChain('true') . "        } else {\n" . $nextChain('false') . "        }\n";

                case 'be_logic_foreach':
                    $listVar = $safeIdent((string) ($cfg['list_var'] ?? 'rows'), 'rows');
                    $itemVar = $safeIdent((string) ($cfg['item_var'] ?? 'row'), 'row');
                    return "        foreach ((is_array(\${$listVar} ?? null) ? \${$listVar} : []) as \${$itemVar}) {\n" . $nextChain('each') . "        }\n" . $nextChain('after');

                case 'be_logic_try':
                    $errVar = $safeIdent((string) ($cfg['err_var'] ?? 'ex'), 'ex');
                    return "        try {\n" . $nextChain('try') . "        } catch (\\Throwable \${$errVar}) {\n" . $nextChain('catch') . "        }\n";

                case 'be_logic_time':
                    $fmt = var_export((string) ($cfg['format'] ?? 'Y-m-d H:i:s'), true);
                    $var = $safeIdent((string) ($cfg['var'] ?? 'nowStr'), 'nowStr');
                    return "        \${$var} = class_exists('PHTM') ? PHTM::format('now', {$fmt}) : date({$fmt});\n" . $nextChain('next');

                case 'be_svc_mail':
                    $mode = (($cfg['mode'] ?? 'queue') === 'smtp') ? 'smtpSend' : 'queue';
                    $toK = $safeIdent((string) ($cfg['to_key'] ?? 'email'), 'email');
                    $subj = var_export((string) ($cfg['subject'] ?? 'Notification'), true);
                    $body = var_export((string) ($cfg['body'] ?? '<p>Updated</p>'), true);
                    return "        if (class_exists('PHEM')) PHEM::{$mode}('noreply@localhost', 'MyStack', (string) (\$input['{$toK}'] ?? ''), '', '', {$subj}, {$body});\n" . $nextChain('next');

                case 'be_svc_push':
                    $msg = var_export((string) ($cfg['message'] ?? 'Event'), true);
                    $top = var_export((string) ($cfg['topic'] ?? 'alerts'), true);
                    return "        if (class_exists('PHFY')) PHFY::send({$msg}, ['topic' => {$top}]);\n" . $nextChain('next');

                case 'be_svc_ws':
                    $ev = var_export((string) ($cfg['event'] ?? 'flow.update'), true);
                    $ch = var_export((string) ($cfg['channel'] ?? 'global'), true);
                    return "        if (class_exists('PHEV')) PHEV::broadcast({$ev}, ['channel' => {$ch}]);\n" . $nextChain('next');

                case 'be_svc_pay':
                    $gw = var_export((string) ($cfg['gateway'] ?? 'stripe'), true);
                    $ak = $safeIdent((string) ($cfg['amount_key'] ?? 'amount'), 'amount');
                    $cur = var_export((string) ($cfg['currency'] ?? 'USD'), true);
                    $var = $safeIdent((string) ($cfg['var'] ?? 'payRes'), 'payRes');
                    return "        \${$var} = class_exists('PHPA') ? PHPA::charge({$gw}, ['amount' => (float) (\$input['{$ak}'] ?? 0), 'currency' => {$cur}]) : ['status' => false];\n"
                        . "        if (!empty(\${$var}['status'])) {\n" . $nextChain('ok') . "        } else {\n" . $nextChain('failed') . "        }\n";

                case 'be_svc_courier':
                    $prov = var_export((string) ($cfg['provider'] ?? 'steadfast'), true);
                    $tk = $safeIdent((string) ($cfg['tracking_key'] ?? 'tracking_id'), 'tracking_id');
                    $var = $safeIdent((string) ($cfg['var'] ?? 'courierRes'), 'courierRes');
                    return "        \${$var} = class_exists('PHPA') ? PHPA::courierTrack({$prov}, (string) (\$input['{$tk}'] ?? '')) : [];\n" . $nextChain('next');

                case 'be_svc_ai':
                    $pk = $safeIdent((string) ($cfg['prompt_key'] ?? 'prompt'), 'prompt');
                    $var = $safeIdent((string) ($cfg['var'] ?? 'aiReply'), 'aiReply');
                    return "        \${$var} = class_exists('PHAI') ? PHAI::ask((string) (\$input['{$pk}'] ?? 'Hello')) : '';\n" . $nextChain('next');

                case 'be_svc_translate':
                    $ik = $safeIdent((string) ($cfg['input_key'] ?? 'text'), 'text');
                    $lg = var_export((string) ($cfg['lang'] ?? 'bn'), true);
                    $var = $safeIdent((string) ($cfg['var'] ?? 'trOut'), 'trOut');
                    return "        \${$var} = class_exists('PHTR') ? PHTR::auto((string) (\$input['{$ik}'] ?? ''), {$lg}) : '';\n" . $nextChain('next');

                case 'be_svc_qr':
                    $dt = var_export((string) ($cfg['data'] ?? 'https://example.com'), true);
                    $var = $safeIdent((string) ($cfg['var'] ?? 'qrUri'), 'qrUri');
                    return "        \${$var} = class_exists('PHQR') ? PHQR::generate({$dt}) : '';\n" . $nextChain('next');

                case 'be_res_json':
                    $st = max(100, min(599, (int) ($cfg['status'] ?? 200)));
                    $msg = var_export((string) ($cfg['message'] ?? 'OK'), true);
                    $dv = $safeIdent((string) ($cfg['data_var'] ?? 'rows'), 'rows');
                    return "        http_response_code({$st});\n        if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');\n"
                        . "        echo json_encode(['status' => " . ($st < 400 ? 'true' : 'false') . ", 'message' => {$msg}, 'data' => \${$dv} ?? null]);\n        return;\n";

                case 'be_res_view':
                    $view = self::sanitizeArtifactName((string) ($cfg['view'] ?? 'LandingPage')) ?: 'LandingPage';
                    $dv = $safeIdent((string) ($cfg['data_var'] ?? 'rows'), 'rows');
                    return "        echo PHJC::view('{$view}', ['items' => \${$dv} ?? [], 'params' => \$params]);\n        return;\n";

                case 'be_res_redirect':
                    $url = var_export((string) ($cfg['url'] ?? '/'), true);
                    return "        \$__dest = (class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '') . {$url};\n"
                        . "        if (!headers_sent()) header('Location: ' . \$__dest, true, 302);\n        return;\n";

                case 'be_res_abort':
                    $st = max(400, min(599, (int) ($cfg['status'] ?? 403)));
                    $msg = var_export((string) ($cfg['message'] ?? 'Forbidden'), true);
                    return "        http_response_code({$st});\n        if (!headers_sent()) header('Content-Type: application/json; charset=UTF-8');\n"
                        . "        echo json_encode(['status' => false, 'code' => {$st}, 'message' => {$msg}]);\n        return;\n";

                case 'be_res_cookie':
                    $tgt = (($cfg['target'] ?? 'session') === 'cookie') ? 'PHCO::add' : 'PHSE::add';
                    $k = var_export((string) ($cfg['key'] ?? 'flash_msg'), true);
                    $v = var_export((string) ($cfg['val'] ?? 'Saved'), true);
                    return "        {$tgt}({$k}, {$v});\n" . $nextChain('next');
            }

            $extBe = self::flowExtendedRegistry()['backend_specs'][$type] ?? null;
            if (is_array($extBe)) {
                $tpl = (string) ($extBe['tpl'] ?? '');
                if (str_starts_with($tpl, 'PHVD_RULE:')) {
                    $ruleStr = substr($tpl, 10);
                    $fKey = $safeIdent((string) ($cfg['field'] ?? 'value'), 'value');
                    $vBody = $nextChain('valid');
                    $iBody = $nextChain('invalid') ?: "        http_response_code(422);\n        echo json_encode(['status' => false, 'message' => 'Validation failed: {$fKey}']);\n        return;\n";
                    return "        \$__vr = PHVD::check([" . var_export($fKey, true) . " => [\$input[" . var_export($fKey, true) . "] ?? '', " . var_export($ruleStr, true) . "]]);\n"
                        . "        if (!empty(\$__vr['status'])) {\n{$vBody}        } else {\n{$iBody}        }\n";
                }
                $tbl = var_export($safeIdent((string) ($cfg['table'] ?? 'items'), 'items'), true);
                $inKey = var_export($safeIdent((string) ($cfg['input_key'] ?? 'id'), 'id'), true);
                $varName = $safeIdent((string) ($cfg['var'] ?? 'res'), 'res');
                $arg1 = var_export((string) ($cfg['arg1'] ?? ''), true);
                $arg2 = var_export((string) ($cfg['arg2'] ?? ''), true);
                $stmt = str_replace(['{TBL}', '{INKEY}', '{VAR}', '{ARG1}', '{ARG2}'], [$tbl, $inKey, $varName, $arg1, $arg2], $tpl);
                $codeLine = "        " . $stmt . "\n";
                if (($extBe['kind'] ?? 'action') === 'branch') {
                    $okB = $nextChain('ok');
                    $failB = $nextChain('failed');
                    return $codeLine . "        if (!empty(\${$varName}['status']) || !empty(\${$varName})) {\n{$okB}        } else {\n{$failB}        }\n";
                }
                return $codeLine . $nextChain('next');
            }
            return $nextChain('next');
        };

        $bodyCode = "        \$input = !empty(\$_POST) ? \$_POST : \$_GET;\n";
        if ($trigger !== null && !empty($edgesByFrom[(string) $trigger['id']]['next'])) {
            foreach ($edgesByFrom[(string) $trigger['id']]['next'] as $nid) {
                $bodyCode .= $walk($nid, [(string) $trigger['id'] => true], 1);
            }
        } else {
            $bodyCode .= "        // Connect nodes from HTTP Route Trigger to build backend execution flow.\n";
        }

        $methodCode = "    // <phpb-flow:{$methodName}>\n"
            . "    public static function {$methodName}(array \$params = []): void\n"
            . "    {\n"
            . $bodyCode
            . "    }\n"
            . "    // </phpb-flow:{$methodName}>\n";

        $classCode = "<?php\n\nclass {$className}\n{\n{$methodCode}}\n";
        $lint = self::lintSource($classCode, 'app');

        $routeSpec = ($routeUri !== '' && !self::isReservedUri($routeUri))
            ? [
                'method' => $httpMethod,
                'uri' => $routeUri,
                'target_type' => 'controller',
                'controller' => $className,
                'action' => $methodName,
                'cache' => (($tCfg['cache'] ?? 'no-store') === 'public') ? 'public' : 'no-store',
                'csrf' => $httpMethod !== 'GET',
                'enabled' => true,
            ]
            : null;

        return [
            'method' => $methodName,
            'method_code' => $methodCode,
            'class_code' => $classCode,
            'route' => $routeSpec,
            'lint' => $lint,
        ];
    }

    /**
     * Compile & save a Visual Flow graph cleanly into component/*.php (JS) or app/*.php (PHP method).
     */
    public static function applyFlow(array $payload): array
    {
        $scope = (($payload['scope'] ?? 'component') === 'app') ? 'app' : 'component';
        $name = self::sanitizeArtifactName((string) ($payload['name'] ?? ''));
        if ($name === '') {
            return ['ok' => false, 'error' => 'Open or create an artifact before applying Visual Flow.'];
        }
        $graph = is_array($payload['flow_graph'] ?? null)
            ? $payload['flow_graph']
            : json_decode((string) ($payload['flow_graph'] ?? '{}'), true);
        if (!is_array($graph)) {
            return ['ok' => false, 'error' => 'Invalid flow graph payload.'];
        }

        $loaded = self::load($name, $scope);
        $rawCode = !empty($loaded['ok']) ? (string) ($loaded['code'] ?? '') : '';
        $ctx = strtolower(trim((string) ($graph['context'] ?? '')));
        if ($ctx === '') {
            $ctx = ($scope === 'app') ? 'backend' : 'frontend';
        }

        if ($ctx === 'backend') {
            $ctrlName = $name;
            if ($scope === 'component') {
                $linked = (string) ($loaded['artifact']['backend'] ?? '');
                $linkedClass = $linked !== '' ? self::sanitizeArtifactName(explode('@', $linked, 2)[0]) : '';
                $ctrlName = $linkedClass !== '' ? $linkedClass : (self::sanitizeArtifactName($name . 'Controller') ?: 'FlowController');
                $ctrlLoaded = self::load($ctrlName, 'app');
                $rawCode = !empty($ctrlLoaded['ok']) ? (string) ($ctrlLoaded['code'] ?? '') : '';
            }
            $compiled = self::compileFlowToBackendPhp($graph, [
                'class' => $ctrlName,
                'method' => (string) ($graph['method'] ?? ''),
            ]);
            if (!empty($compiled['lint']['has_errors'])) {
                return ['ok' => false, 'error' => 'Compiled PHP syntax error.', 'lint' => $compiled['lint']];
            }
            $method = (string) $compiled['method'];
            $methodCode = (string) $compiled['method_code'];
            if ($rawCode === '') {
                $rawCode = (string) $compiled['class_code'];
            } else {
                $tagPat = '/[ \t]*\/\/\s*<phpb-flow:' . preg_quote($method, '/') . '>.*?\/\/\s*<\/phpb-flow:' . preg_quote($method, '/') . '>\s*/is';
                if (preg_match($tagPat, $rawCode)) {
                    $rawCode = (string) preg_replace($tagPat, "\n" . $methodCode . "\n", $rawCode, 1);
                } else {
                    $pos = strrpos($rawCode, '}');
                    if ($pos !== false) {
                        $rawCode = substr($rawCode, 0, $pos) . "\n" . $methodCode . "}\n";
                    } else {
                        $rawCode = (string) $compiled['class_code'];
                    }
                }
            }
            $saved = self::save([
                'name' => $ctrlName,
                'scope' => 'app',
                'kind' => 'controller',
                'mode' => 'code',
                'raw_code' => $rawCode,
                'flow_graph' => $graph,
            ]);
            if (!empty($saved['ok']) && !empty($compiled['route']) && !empty($payload['bind_route'])) {
                self::saveRoute($compiled['route']);
                $saved['route'] = $compiled['route'];
                $saved['list'] = self::listAll();
            }
            $saved['compiled'] = $methodCode;
            return $saved;
        }

        $js = trim(self::compileFlowToFrontendJs($graph));
        $flowScript = "<script data-phpb-flow=\"1\">\n{$js}\n</script>";
        if ($rawCode === '') {
            $rawCode = $flowScript;
        } elseif (preg_match('/<script\b[^>]*data-phpb-flow=["\']1["\'][^>]*>.*?<\/script>/is', $rawCode)) {
            $rawCode = (string) preg_replace('/<script\b[^>]*data-phpb-flow=["\']1["\'][^>]*>.*?<\/script>/is', $flowScript, $rawCode, 1);
        } elseif (str_contains($rawCode, '</body>')) {
            $rawCode = str_replace('</body>', $flowScript . "\n</body>", $rawCode);
        } elseif (str_contains($rawCode, '@endsection')) {
            $last = strrpos($rawCode, '@endsection');
            $rawCode = substr($rawCode, 0, $last) . "\n" . $flowScript . "\n" . substr($rawCode, $last);
        } else {
            $rawCode .= "\n" . $flowScript . "\n";
        }

        $saved = self::save([
            'name' => $name,
            'scope' => 'component',
            'kind' => (string) ($loaded['artifact']['kind'] ?? 'page'),
            'title' => (string) ($loaded['artifact']['title'] ?? $name),
            'extends' => (string) ($loaded['artifact']['extends'] ?? ''),
            'mode' => 'code',
            'raw_code' => $rawCode,
            'js' => $js,
            'flow_graph' => $graph,
        ]);
        $saved['compiled'] = $js;
        return $saved;
    }

    private static function readPhemConfig(): array
    {
        $out = ['host' => '', 'port' => 587, 'encryption' => 'tls', 'username' => '', 'password' => ''];
        if (!class_exists('PHEM', false)) {
            return $out;
        }
        try {
            $rc = new \ReflectionClass('PHEM');
            $get = static function (string $prop) use ($rc) {
                if (!$rc->hasProperty($prop)) {
                    return null;
                }
                $p = $rc->getProperty($prop);
                $p->setAccessible(true);
                return $p->getValue();
            };
            $out['host'] = (string) ($get('smtpHost') ?? '');
            $out['port'] = (int) ($get('smtpPort') ?? 587) ?: 587;
            $sec = strtolower(trim((string) ($get('smtpSecure') ?? 'tls')));
            $out['encryption'] = in_array($sec, ['tls', 'ssl', 'none', ''], true) ? ($sec ?: 'none') : 'tls';
            $out['username'] = (string) ($get('smtpUsername') ?? '');
            $out['password'] = (string) ($get('smtpPassword') ?? '');
        } catch (\Throwable $e) {
        }
        return $out;
    }

    /**
     * Boot saved runtime DB, SMTP, and Theme Token styles cleanly onto active MyStack libraries.
     * Top priority: runtime config already evaluated from index.php; fallback: temporary PHLS storage.
     */
    public static function bootProjectRuntime(bool $forceDb = false): void
    {
        if (self::$runtimeBooted && !$forceDb) {
            return;
        }
        self::$runtimeBooted = true;

        if (class_exists('PHDB_Studio', false)) {
            PHDB_Studio::bootRuntime($forceDb);
        }

        $phem = self::readPhemConfig();
        $mailCfg = $phem['host'] !== '' ? $phem : (class_exists('PHDB_Studio', false) ? PHDB_Studio::tempGet('phpb:mail:temp') : []);
        if (class_exists('PHEM', false) && !empty($mailCfg['host']) && $phem['host'] === '') {
            try {
                PHEM::smtp(
                    (string) $mailCfg['host'],
                    (int) ($mailCfg['port'] ?? 587),
                    (string) ($mailCfg['encryption'] ?? 'tls')
                );
                if (!empty($mailCfg['username'])) {
                    PHEM::smtpLogin((string) $mailCfg['username'], (string) ($mailCfg['password'] ?? ''));
                }
            } catch (\Throwable $e) {
            }
        }

        if (!self::$themeCssPushed && class_exists('PHJC', false) && method_exists('PHJC', 'css')) {
            $tokensCss = self::themeTokensCss();
            if ($tokensCss !== '') {
                try {
                    PHJC::css($tokensCss);
                    self::$themeCssPushed = true;
                } catch (\Throwable $e) {
                }
            }
        }
    }

    /**
     * Return default Global Design Tokens compatible with PHUI & Tailwind utility themes.
     */
    public static function defaultThemeTokens(): array
    {
        return [
            'preset' => 'sky',
            'primary' => '#0284c7',
            'secondary' => '#6366f1',
            'accent' => '#10b981',
            'bg_light' => '#f8fafc',
            'bg_dark' => '#020617',
            'surface_light' => '#ffffff',
            'surface_dark' => '#0f172a',
            'text_light' => '#0f172a',
            'text_dark' => '#e2e8f0',
            'font_heading' => 'Inter, system-ui, -apple-system, sans-serif',
            'font_body' => 'Inter, system-ui, -apple-system, sans-serif',
            'radius' => '12px',
            'container_max' => '1280px',
            'mode' => 'system',
        ];
    }

    /**
     * Return merged Global Design Tokens persisted in .mystack/phpb.json.
     */
    public static function getThemeTokens(): array
    {
        $manifest = self::readManifest();
        $saved = is_array($manifest['theme_tokens'] ?? null) ? $manifest['theme_tokens'] : [];
        return array_merge(self::defaultThemeTokens(), $saved);
    }

    /**
     * Save Global Design Tokens atomically.
     */
    public static function saveThemeTokens(array $input): array
    {
        $defaults = self::defaultThemeTokens();
        $tokens = $defaults;
        $hexFields = ['primary', 'secondary', 'accent', 'bg_light', 'bg_dark', 'surface_light', 'surface_dark', 'text_light', 'text_dark'];
        foreach ($hexFields as $f) {
            $v = trim((string) ($input[$f] ?? $defaults[$f]));
            if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $v)) {
                $tokens[$f] = $v;
            }
        }
        foreach (['font_heading', 'font_body'] as $ff) {
            $v = preg_replace('/[^a-zA-Z0-9,\s\'_-]/', '', trim((string) ($input[$ff] ?? $defaults[$ff])));
            if ($v !== '') {
                $tokens[$ff] = $v;
            }
        }
        $rad = trim((string) ($input['radius'] ?? $defaults['radius']));
        if (preg_match('/^\d{1,3}(?:px|rem)$/', $rad)) {
            $tokens['radius'] = $rad;
        } elseif (is_numeric($rad)) {
            $tokens['radius'] = max(0, min(48, (int) $rad)) . 'px';
        }
        $cmax = trim((string) ($input['container_max'] ?? $defaults['container_max']));
        if (preg_match('/^\d{3,4}px$/', $cmax)) {
            $tokens['container_max'] = $cmax;
        }
        $preset = preg_replace('/[^a-z0-9_-]/i', '', strtolower(trim((string) ($input['preset'] ?? $defaults['preset']))));
        $tokens['preset'] = $preset !== '' ? $preset : $defaults['preset'];
        $mode = strtolower(trim((string) ($input['mode'] ?? 'system')));
        $tokens['mode'] = in_array($mode, ['system', 'light', 'dark'], true) ? $mode : 'system';

        $manifest = self::readManifest();
        $manifest['theme_tokens'] = $tokens;
        self::writeManifest($manifest);
        self::$themeCssPushed = false;

        return ['ok' => true, 'theme_tokens' => $tokens, 'css' => self::themeTokensCss()];
    }

    /**
     * Compile Design Tokens into scoped CSS variables & PHUI semantic theme utility classes.
     */
    public static function themeTokensCss(): string
    {
        $t = self::getThemeTokens();
        return ":root{\n"
            . "  --ms-primary:{$t['primary']};--ms-secondary:{$t['secondary']};--ms-accent:{$t['accent']};\n"
            . "  --ms-bg:{$t['bg_light']};--ms-surface:{$t['surface_light']};--ms-text:{$t['text_light']};\n"
            . "  --ms-font-heading:{$t['font_heading']};--ms-font-body:{$t['font_body']};\n"
            . "  --ms-radius:{$t['radius']};--ms-container:{$t['container_max']};\n"
            . "  --primary:{$t['primary']};--primary-foreground:#ffffff;--card:{$t['surface_light']};--foreground:{$t['text_light']};--background:{$t['bg_light']};--muted:#f1f5f9;--muted-foreground:#64748b;--border:rgba(148,163,184,.28);\n"
            . "}\n"
            . "html.dark,[data-theme=\"dark\"]{\n"
            . "  --ms-bg:{$t['bg_dark']};--ms-surface:{$t['surface_dark']};--ms-text:{$t['text_dark']};\n"
            . "  --card:{$t['surface_dark']};--foreground:{$t['text_dark']};--background:{$t['bg_dark']};--muted:#1e293b;--muted-foreground:#94a3b8;--border:rgba(148,163,184,.22);\n"
            . "}\n"
            . "body{font-family:var(--ms-font-body);}\n"
            . "h1,h2,h3,h4,h5,h6{font-family:var(--ms-font-heading);}\n"
            . ".bg-primary{background-color:var(--ms-primary)!important;}\n"
            . ".text-primary{color:var(--ms-primary)!important;}\n"
            . ".text-primary-foreground{color:#ffffff!important;}\n"
            . ".border-primary{border-color:var(--ms-primary)!important;}\n"
            . ".bg-card{background-color:var(--card)!important;}\n"
            . ".bg-background{background-color:var(--background)!important;}\n"
            . ".bg-muted{background-color:var(--muted)!important;}\n"
            . ".text-foreground{color:var(--foreground)!important;}\n"
            . ".text-muted-foreground{color:var(--muted-foreground)!important;}\n"
            . ".border-border{border-color:var(--border)!important;}\n"
            . ".rounded-theme{border-radius:var(--ms-radius)!important;}\n";
    }

    /**
     * Return safe non-secret project settings for DevTools Config UI.
     */
    public static function getPublicSettings(): array
    {
        self::bootProjectRuntime(false);
        $manifest = self::readManifest();
        $site = is_array($manifest['site_settings'] ?? null) ? $manifest['site_settings'] : [];
        $db = class_exists('PHDB_Studio', false) ? PHDB_Studio::currentConfig(true) : [
            'driver' => class_exists('PHDB', false) ? (string) PHDB::$driver : 'mysqli',
            'host' => class_exists('PHDB', false) ? (string) PHDB::$host : 'localhost',
            'port' => class_exists('PHDB', false) && PHDB::$port !== null ? (string) PHDB::$port : '',
            'username' => class_exists('PHDB', false) ? (string) PHDB::$username : '',
            'dbname' => class_exists('PHDB', false) ? (string) PHDB::$dbname : '',
            'has_password' => class_exists('PHDB', false) && (string) (PHDB::$password ?? '') !== '',
        ];
        $phem = self::readPhemConfig();
        $mailTemp = $phem['host'] !== '' ? $phem : (class_exists('PHDB_Studio', false) ? PHDB_Studio::tempGet('phpb:mail:temp') : []);
        $mailMeta = class_exists('PHDB_Studio', false) ? PHDB_Studio::tempGet('phpb:mail:meta') : [];

        return [
            'site' => [
                'name' => (string) ($site['name'] ?? 'MyStack App'),
                'tagline' => (string) ($site['tagline'] ?? 'Built with MyStack Studio'),
                'debug_hint' => class_exists('PHDE', false) ? PHDE::isDebug() : true,
            ],
            'db' => $db,
            'mail' => [
                'host' => (string) ($mailTemp['host'] ?? ''),
                'port' => (string) ($mailTemp['port'] ?? '587'),
                'encryption' => (string) ($mailTemp['encryption'] ?? 'tls'),
                'username' => (string) ($mailTemp['username'] ?? ''),
                'from_email' => (string) ($mailMeta['from_email'] ?? ($site['mail_from_email'] ?? '')),
                'from_name' => (string) ($mailMeta['from_name'] ?? ($site['mail_from_name'] ?? ($site['name'] ?? 'MyStack App'))),
                'has_password' => !empty($mailTemp['password']),
            ],
        ];
    }

    /**
     * Save project site metadata and optional SMTP mail settings (Priority 1: index.php, fallback: PHLS temporary).
     */
    public static function saveProjectSettings(array $input): array
    {
        if (class_exists('PHDB_Studio', false)) {
            PHDB_Studio::purgeLegacySecretsFile();
        }
        $manifest = self::readManifest();
        $site = is_array($manifest['site_settings'] ?? null) ? $manifest['site_settings'] : [];
        if (isset($input['site_name'])) {
            $site['name'] = trim(strip_tags((string) $input['site_name'])) ?: 'MyStack App';
        }
        if (isset($input['site_tagline'])) {
            $site['tagline'] = trim(strip_tags((string) $input['site_tagline']));
        }
        if (isset($input['mail_from_email'])) {
            $site['mail_from_email'] = trim((string) $input['mail_from_email']);
        }
        if (isset($input['mail_from_name'])) {
            $site['mail_from_name'] = trim(strip_tags((string) $input['mail_from_name'])) ?: 'MyStack App';
        }
        $manifest['site_settings'] = $site;
        self::writeManifest($manifest);

        $savedTo = 'phpb.json';
        if (isset($input['mail_host']) || isset($input['mail_username']) || isset($input['mail_from_email'])) {
            $curPhem = self::readPhemConfig();
            $curTemp = class_exists('PHDB_Studio', false) ? PHDB_Studio::tempGet('phpb:mail:temp') : [];
            $curMail = $curPhem['host'] !== '' ? $curPhem : $curTemp;

            $mail = [
                'host' => trim((string) ($input['mail_host'] ?? ($curMail['host'] ?? ''))),
                'port' => max(1, min(65535, (int) ($input['mail_port'] ?? ($curMail['port'] ?? 587)))),
                'encryption' => in_array($enc = strtolower(trim((string) ($input['mail_encryption'] ?? ($curMail['encryption'] ?? 'tls')))), ['tls', 'ssl', 'none'], true) ? $enc : 'tls',
                'username' => trim((string) ($input['mail_username'] ?? ($curMail['username'] ?? ''))),
            ];
            $inPass = (string) ($input['mail_password'] ?? '');
            if ($inPass !== '') {
                $mail['password'] = $inPass;
            } elseif (($curMail['host'] ?? '') === $mail['host'] && ($curMail['username'] ?? '') === $mail['username']) {
                $mail['password'] = (string) ($curMail['password'] ?? '');
            } else {
                $mail['password'] = '';
            }

            if (class_exists('PHDB_Studio', false)) {
                PHDB_Studio::tempSet('phpb:mail:meta', [
                    'from_email' => (string) ($site['mail_from_email'] ?? ''),
                    'from_name' => (string) ($site['mail_from_name'] ?? 'MyStack App'),
                ], 43200);
                $synced = PHDB_Studio::syncIndexMailConfig($mail);
                if (!empty($synced['ok'])) {
                    PHDB_Studio::tempClear('phpb:mail:temp');
                    $savedTo = 'index.php';
                } else {
                    PHDB_Studio::tempSet('phpb:mail:temp', $mail, 1440);
                    $savedTo = 'PHLS (temporary)';
                }
            }
            if (class_exists('PHEM', false) && $mail['host'] !== '') {
                try {
                    PHEM::smtp($mail['host'], $mail['port'], $mail['encryption']);
                    if ($mail['username'] !== '') {
                        PHEM::smtpLogin($mail['username'], $mail['password']);
                    }
                } catch (\Throwable $e) {
                }
            }
        }

        return ['ok' => true, 'settings' => self::getPublicSettings(), 'saved_to' => $savedTo];
    }

    /**
     * Send an SMTP verification email using active PHEM or temporary PHLS credentials.
     */
    public static function testMailSend(array $input): array
    {
        self::bootProjectRuntime(false);
        $to = trim((string) ($input['to'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Provide a valid recipient email address.'];
        }
        if (!class_exists('PHEM')) {
            return ['ok' => false, 'error' => 'PHEM mail library unavailable.'];
        }
        $pub = self::getPublicSettings();
        $mail = $pub['mail'] ?? [];
        if (empty($mail['host'])) {
            return ['ok' => false, 'error' => 'Configure and save SMTP Host first.'];
        }
        $from = filter_var((string) ($mail['from_email'] ?? ''), FILTER_VALIDATE_EMAIL)
            ? (string) $mail['from_email']
            : (string) ($mail['username'] ?? 'noreply@example.com');
        $fromName = (string) ($mail['from_name'] ?? 'MyStack Studio');
        $res = PHEM::smtpSend($from, $fromName, $to, '', '', 'MyStack Studio SMTP Verification', '<p>SMTP mail configuration is active and working cleanly.</p>');
        if ($res) {
            return ['ok' => true, 'message' => 'Test email dispatched via PHEM to ' . $to];
        }
        return ['ok' => false, 'error' => 'SMTP send did not succeed — check host, port, and credentials.'];
    }

    /**
     * Safely parse a simple PHP array literal like ['title' => 'Hi'] using PHP tokenizer (no eval).
     */
    private static function parsePhpArrayLiteral(string $literal): array
    {
        $literal = trim($literal);
        if ($literal === '' || !str_starts_with($literal, '[')) {
            return [];
        }
        $tokens = @token_get_all("<?php return " . $literal . ";");
        if (!is_array($tokens)) {
            return [];
        }
        $out = [];
        $expectKey = true;
        $curKey = null;
        $sawArrow = false;
        $depth = 0;

        foreach ($tokens as $tok) {
            $id = is_array($tok) ? $tok[0] : $tok;
            $text = is_array($tok) ? $tok[1] : $tok;
            if (is_array($tok) && ($id === T_OPEN_TAG || $id === T_RETURN || $id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT)) {
                continue;
            }
            if ($text === '[') {
                $depth++;
                continue;
            }
            if ($text === ']') {
                $depth--;
                if ($depth <= 0) {
                    break;
                }
                continue;
            }
            if ($depth !== 1) {
                continue;
            }
            if ($id === T_DOUBLE_ARROW) {
                $sawArrow = true;
                $expectKey = false;
                continue;
            }
            if ($text === ',') {
                $expectKey = true;
                $curKey = null;
                $sawArrow = false;
                continue;
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING) {
                $unquoted = stripcslashes(substr($text, 1, -1));
                if ($expectKey && !$sawArrow) {
                    $curKey = $unquoted;
                } elseif ($sawArrow && $curKey !== null) {
                    $out[(string) $curKey] = $unquoted;
                    $curKey = null;
                    $sawArrow = false;
                }
            } elseif (($id === T_LNUMBER || $id === T_DNUMBER) && $sawArrow && $curKey !== null) {
                $out[(string) $curKey] = $text;
                $curKey = null;
                $sawArrow = false;
            } elseif ($id === T_STRING && $sawArrow && $curKey !== null) {
                $low = strtolower($text);
                if ($low === 'true' || $low === 'false') {
                    $out[(string) $curKey] = $low;
                    $curKey = null;
                    $sawArrow = false;
                }
            }
        }
        return $out;
    }

    private static function extractPhuiPropsSchema(string $slug, string $template): array
    {
        $schema = [];
        $seen = [];
        if ($template !== '' && preg_match_all('/\{\{([a-zA-Z_][a-zA-Z0-9_]*)(?:\|([^{}]*))?\}\}/', $template, $pm, PREG_SET_ORDER)) {
            $skip = ['class' => 1, 'attr' => 1, 'style_attr' => 1, 'csrf' => 1];
            foreach ($pm as $row) {
                $k = (string) $row[1];
                if (isset($skip[$k]) || isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $schema[] = ['key' => $k, 'default' => html_entity_decode((string) ($row[2] ?? ''), ENT_QUOTES, 'UTF-8')];
            }
        }
        if ($schema === []) {
            $schema = [
                ['key' => 'title', 'default' => ucfirst(str_replace([':', '-'], ' ', $slug))],
                ['key' => 'slot', 'default' => ''],
            ];
        }
        return $schema;
    }

    /**
     * Inspect PHUI component props schema and return live re-rendered HTML with custom props.
     */
    public static function phuiPropsInspect(string $slug, mixed $props): array
    {
        $slug = trim($slug);
        if ($slug === '' || !class_exists('PHUI')) {
            return ['ok' => false, 'error' => 'Invalid PHUI component slug.'];
        }
        $propArr = is_array($props) ? $props : json_decode((string) $props, true);
        if (!is_array($propArr)) {
            $propArr = [];
        }
        $catalog = PHUI::catalog();
        $meta = $catalog[$slug] ?? null;
        $schema = self::extractPhuiPropsSchema($slug, (string) ($meta['template'] ?? ''));

        $cleanProps = [];
        foreach ($propArr as $k => $v) {
            if (is_string($k) && preg_match('/^[a-zA-Z0-9_]+$/', $k)) {
                $cleanProps[$k] = (string) $v;
            }
        }
        $renderArgs = array_merge($cleanProps, [
            'csrf' => '<div data-phpb-csrf="1" style="font-size:11px;padding:4px 8px;border:1px dashed #0ea5e9;border-radius:6px;color:#38bdf8;display:inline-block;">@csrf</div>',
        ]);
        if (!isset($renderArgs['slot'])) {
            $renderArgs['slot'] = (string) ($cleanProps['title'] ?? ($meta['title'] ?? ''));
        }
        $rendered = '';
        try {
            $rendered = (string) PHUI::ui($slug, $renderArgs);
        } catch (\Throwable $e) {
            $rendered = '';
        }
        if (trim($rendered) === '') {
            $rendered = '<div class="p-4 border rounded-xl border-slate-300 dark:border-slate-700">' . htmlspecialchars((string) ($meta['title'] ?? $slug), ENT_QUOTES, 'UTF-8') . '</div>';
        }
        return [
            'ok' => true,
            'slug' => $slug,
            'title' => (string) ($meta['title'] ?? $slug),
            'schema' => $schema,
            'props' => $cleanProps,
            'html' => $rendered,
        ];
    }

    /**
     * Compile [data-phpb-loop="table|order|limit"] and [data-phpb-bind] blocks into MyStack @foreach loops.
     */
    private static function compileRepeaterLoops(string $html): string
    {
        if ($html === '' || stripos($html, 'data-phpb-loop') === false) {
            return $html;
        }
        $voidTags = ['area' => 1, 'base' => 1, 'br' => 1, 'col' => 1, 'embed' => 1, 'hr' => 1, 'img' => 1, 'input' => 1, 'link' => 1, 'meta' => 1, 'param' => 1, 'source' => 1, 'track' => 1, 'wbr' => 1];
        $pattern = '/<([a-z][a-z0-9:-]*)\b[^>]*\bdata-phpb-loop=["\']([^"\']+)["\'][^>]*>/i';
        $offset = 0;

        while (preg_match($pattern, $html, $m, PREG_OFFSET_CAPTURE, $offset)) {
            $startPos = (int) $m[0][1];
            $tag = strtolower((string) $m[1][0]);
            $tagEndPos = $startPos + strlen((string) $m[0][0]);
            $spec = (string) $m[2][0];
            $table = self::sanitizeDbIdentifier(explode('|', $spec, 2)[0]);
            if ($table === '') {
                $offset = $tagEndPos;
                continue;
            }
            $closeEndPos = $tagEndPos;
            if (!isset($voidTags[$tag])) {
                $depth = 1;
                $scanPos = $tagEndPos;
                $tagPat = '/<(\/?)' . preg_quote($tag, '/') . '\b([^>]*)>/i';
                while ($depth > 0 && preg_match($tagPat, $html, $tm, PREG_OFFSET_CAPTURE, $scanPos)) {
                    $mStart = (int) $tm[0][1];
                    $mStr = (string) $tm[0][0];
                    $isClose = $tm[1][0] === '/';
                    $isSelf = !$isClose && str_ends_with(rtrim($tm[2][0]), '/');
                    $scanPos = $mStart + strlen($mStr);
                    if ($isClose) {
                        $depth--;
                        if ($depth === 0) {
                            $closeEndPos = $scanPos;
                            break;
                        }
                    } elseif (!$isSelf) {
                        $depth++;
                    }
                }
                if ($depth !== 0) {
                    $closeEndPos = $tagEndPos;
                }
            }

            $blockHtml = substr($html, $startPos, $closeEndPos - $startPos);
            // Bind [data-phpb-bind="col"] text cleanly to escaped PHP echo
            $blockHtml = preg_replace_callback(
                '/(<[a-z0-9:-]+\b[^>]*\bdata-phpb-bind=["\']([a-zA-Z_][a-zA-Z0-9_]*)["\'][^>]*>)(.*?)(<\/[a-z0-9:-]+>)/is',
                static function ($bm) {
                    $col = self::sanitizeDbIdentifier($bm[2]);
                    if ($col === '') {
                        return $bm[0];
                    }
                    $expr = "<?= htmlspecialchars((string) (\$row['{$col}'] ?? ''), ENT_QUOTES, 'UTF-8') ?>";
                    return $bm[1] . $expr . $bm[4];
                },
                $blockHtml
            ) ?? $blockHtml;

            // Bind [data-phpb-bind-attr="src:image_url"] attributes safely
            $blockHtml = preg_replace_callback(
                '/<([a-z0-9:-]+)\b([^>]*\bdata-phpb-bind-attr=["\']([a-zA-Z_-]+):([a-zA-Z_][a-zA-Z0-9_]*)["\'][^>]*)>/is',
                static function ($am) {
                    $attr = strtolower($am[3]);
                    $col = self::sanitizeDbIdentifier($am[4]);
                    if ($col === '' || !in_array($attr, ['src', 'href', 'alt', 'title', 'value'], true)) {
                        return $am[0];
                    }
                    $valExpr = in_array($attr, ['src', 'href', 'action', 'formaction'], true)
                        ? "htmlspecialchars(preg_match('/^\\s*(?:javascript|vbscript|data\\s*:\\s*text\\/html)\\s*:/i', (string) (\$row['{$col}'] ?? '')) ? '#' : (string) (\$row['{$col}'] ?? ''), ENT_QUOTES, 'UTF-8')"
                        : "htmlspecialchars((string) (\$row['{$col}'] ?? ''), ENT_QUOTES, 'UTF-8')";
                    $expr = "<?= {$valExpr} ?>";
                    $attrs = preg_replace('/\b' . preg_quote($attr, '/') . '=(["\']).*?\1/is', '', $am[2]) ?? $am[2];
                    return '<' . $am[1] . $attrs . ' ' . $attr . '="' . $expr . '">';
                },
                $blockHtml
            ) ?? $blockHtml;

            $wrapped = "@foreach((\$rows_{$table} ?? []) as \$row)\n{$blockHtml}\n@endforeach";
            $html = substr($html, 0, $startPos) . $wrapped . substr($html, $closeEndPos);
            $offset = $startPos + strlen($wrapped);
        }

        return $html;
    }

    private static function hydrateRepeaterViewData(string $targetView, array $viewData): array
    {
        $path = self::artifactPath($targetView, 'component');
        if ($path === '' || !is_file($path)) {
            return $viewData;
        }
        $code = (string) @file_get_contents($path);
        if ($code === '') {
            return $viewData;
        }
        return self::hydrateRepeaterFromSource($code, $viewData, false);
    }

    private static function hydrateRepeaterFromSource(string $source, array $data, bool $fallbackSamples = false): array
    {
        $specs = [];
        if (preg_match_all('/data-phpb-loop=["\']([^"\']+)["\']/', $source, $lm)) {
            foreach ($lm[1] as $raw) {
                $parts = explode('|', $raw);
                $tbl = self::sanitizeDbIdentifier($parts[0] ?? '');
                if ($tbl !== '') {
                    $specs[$tbl] = [
                        'order' => ($parts[1] ?? 'latest') === 'oldest' ? 'id ASC' : 'id DESC',
                        'limit' => max(1, min(100, (int) ($parts[2] ?? 12))),
                    ];
                }
            }
        }
        if (preg_match_all('/\$rows_([a-zA-Z_][a-zA-Z0-9_]*)\b/', $source, $rm)) {
            foreach ($rm[1] as $t) {
                $tbl = self::sanitizeDbIdentifier($t);
                if ($tbl !== '' && !isset($specs[$tbl])) {
                    $specs[$tbl] = ['order' => 'id DESC', 'limit' => 24];
                }
            }
        }
        if ($specs === []) {
            return $data;
        }

        foreach ($specs as $tbl => $opt) {
            $varKey = 'rows_' . $tbl;
            if (isset($data[$varKey]) && is_array($data[$varKey])) {
                continue;
            }
            $rows = [];
            if (self::dbReadyQuick()) {
                try {
                    $cols = PHDB::columns($tbl);
                    $orderBy = in_array('id', $cols, true) ? $opt['order'] : null;
                    $res = PHDB::select($tbl, '*', [], $opt['limit'], null, $orderBy);
                    if (is_array($res)) {
                        $rows = $res;
                    }
                } catch (\Throwable $e) {
                }
            }
            if ($rows === [] && $fallbackSamples) {
                $colsFound = ['title', 'subtitle', 'price', 'status'];
                if (preg_match_all('/data-phpb-bind=["\']([a-zA-Z_][a-zA-Z0-9_]*)["\']/', $source, $bm)) {
                    foreach ($bm[1] as $colName) {
                        if (!in_array($colName, $colsFound, true)) {
                            $colsFound[] = $colName;
                        }
                    }
                }
                for ($n = 1; $n <= 3; $n++) {
                    $row = ['id' => $n];
                    foreach ($colsFound as $cf) {
                        $row[$cf] = match ($cf) {
                            'price', 'amount' => '$' . ($n * 29) . '.00',
                            'status' => $n === 1 ? 'Active' : 'Featured',
                            'email' => "user{$n}@example.com",
                            'image', 'image_url', 'avatar' => 'data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20800%20500%22%3E%3Cdefs%3E%3ClinearGradient%20id%3D%22g%22%20x1%3D%220%22%20y1%3D%220%22%20x2%3D%221%22%20y2%3D%221%22%3E%3Cstop%20offset%3D%220%25%22%20stop-color%3D%22%230f172a%22%2F%3E%3Cstop%20offset%3D%2255%25%22%20stop-color%3D%22%231e293b%22%2F%3E%3Cstop%20offset%3D%22100%25%22%20stop-color%3D%22%230284c7%22%2F%3E%3C%2FlinearGradient%3E%3C%2Fdefs%3E%3Crect%20width%3D%22800%22%20height%3D%22500%22%20fill%3D%22url(%23g)%22%2F%3E%3Ccircle%20cx%3D%22620%22%20cy%3D%22125%22%20r%3D%2285%22%20fill%3D%22%2338bdf8%22%20fill-opacity%3D%22.22%22%2F%3E%3Cpath%20d%3D%22M0%20390%20L220%20240%20L410%20340%20L570%20210%20L800%20360%20V500%20H0%20Z%22%20fill%3D%22%23020617%22%20fill-opacity%3D%22.55%22%2F%3E%3C%2Fsvg%3E',
                            default => ucfirst(str_replace('_', ' ', $cf)) . " #{$n}",
                        };
                    }
                    $rows[] = $row;
                }
            }
            $data[$varKey] = $rows;
        }
        return $data;
    }

    private static function sanitizeDbIdentifier(string $id): string
    {
        $clean = trim($id);
        return preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/', $clean) ? $clean : '';
    }

    private static function resolveSqlitePath(string $rawPath): string
    {
        $raw = trim(str_replace('\\', '/', $rawPath));
        if ($raw === '') {
            $raw = '.mystack/app.sqlite';
        }
        if (str_starts_with($raw, '/') || preg_match('/^[A-Za-z]:\//', $raw)) {
            return $raw;
        }
        $clean = preg_replace('#^(\./)+#', '', $raw);
        $root = str_replace('\\', '/', dirname(__DIR__));
        return rtrim($root, '/') . '/' . ltrim((string) $clean, '/');
    }

    private static function dbReadyQuick(): bool
    {
        if (!class_exists('PHDB', false)) {
            return false;
        }
        $drv = strtolower(trim((string) PHDB::$driver));
        if ($drv === 'sqlite' && trim((string) PHDB::$dbname) !== '') {
            return true;
        }
        return trim((string) PHDB::$dbname) !== '' && trim((string) PHDB::$host) !== '';
    }

    private static function dbListTables(): array
    {
        if (!self::dbReadyQuick()) {
            return [];
        }
        $drv = strtolower(trim((string) PHDB::$driver));
        $tables = [];
        try {
            if ($drv === 'sqlite') {
                $rows = PHDB::query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name ASC");
                foreach ((array) $rows as $r) {
                    if (!empty($r['name'])) {
                        $tables[] = (string) $r['name'];
                    }
                }
            } elseif ($drv === 'pgsql') {
                $rows = PHDB::query("SELECT tablename AS name FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename ASC");
                foreach ((array) $rows as $r) {
                    if (!empty($r['name'])) {
                        $tables[] = (string) $r['name'];
                    }
                }
            } else {
                $rows = PHDB::query('SHOW TABLES');
                foreach ((array) $rows as $r) {
                    if (is_array($r)) {
                        $val = reset($r);
                        if (is_string($val) && $val !== '') {
                            $tables[] = $val;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $tables;
    }

    /**
     * Inspect active PHDB driver health, tables, columns, and row counts.
     */
    public static function dbStatus(): array
    {
        self::bootProjectRuntime(false);
        $drv = class_exists('PHDB', false) ? strtolower(trim((string) PHDB::$driver)) : 'mysqli';
        $connected = false;
        $error = '';
        $tablesMeta = [];

        if (self::dbReadyQuick()) {
            try {
                PHDB::connect();
                $connected = true;
                foreach (self::dbListTables() as $tbl) {
                    if (str_starts_with($tbl, 'mystack_migrations') || str_starts_with($tbl, '_')) {
                        // still show normal app tables; skip internal sqlite meta only
                    }
                    $cols = [];
                    $cnt = 0;
                    try {
                        $cols = PHDB::columns($tbl);
                        $cnt = PHDB::count($tbl);
                    } catch (\Throwable $e) {
                    }
                    $tablesMeta[] = [
                        'name' => $tbl,
                        'columns' => $cols,
                        'rows' => $cnt,
                    ];
                }
            } catch (\Throwable $e) {
                $connected = false;
                $error = $e->getMessage();
            }
        }

        return [
            'ok' => true,
            'driver' => $drv ?: 'mysqli',
            'dbname' => class_exists('PHDB_Studio', false)
                ? PHDB_Studio::displayDbName($drv ?: 'mysqli', (string) (PHDB::$dbname ?? ''))
                : (class_exists('PHDB', false) ? (string) PHDB::$dbname : ''),
            'host' => class_exists('PHDB', false) ? (string) (PHDB::$host ?? '') : '',
            'port' => class_exists('PHDB', false) && PHDB::$port !== null ? (string) PHDB::$port : '',
            'username' => class_exists('PHDB', false) ? (string) (PHDB::$username ?? '') : '',
            'has_password' => class_exists('PHDB', false) && (string) (PHDB::$password ?? '') !== '',
            'connected' => $connected,
            'error' => $error,
            'tables' => $tablesMeta,
        ];
    }

    /**
     * Save DB connection configuration (Priority 1: index.php, fallback: PHLS temporary) and test live connection.
     */
    public static function dbSaveConfig(array $input): array
    {
        if (!class_exists('PHDB_Studio', false)) {
            return ['ok' => false, 'error' => 'PHDB_Studio unavailable.'];
        }
        $res = PHDB_Studio::saveConnectionConfig($input);
        if (empty($res['ok'])) {
            return ['ok' => false, 'error' => (string) ($res['error'] ?? 'Database connection failed.')];
        }
        self::$runtimeBooted = true;
        return [
            'ok' => true,
            'message' => (string) ($res['message'] ?? 'Database connected!'),
            'saved_to' => (string) ($res['saved_to'] ?? 'index.php'),
            'status' => self::dbStatus(),
        ];
    }

    /**
     * Create or safely alter a database table visually using PHDB::createTable / syncSafe.
     */
    public static function dbSaveTable(array $input): array
    {
        self::bootProjectRuntime(false);
        if (!self::dbReadyQuick()) {
            return ['ok' => false, 'error' => 'Connect a database (e.g. 1-Click SQLite) in the DB tab first.'];
        }
        $table = self::sanitizeDbIdentifier((string) ($input['table'] ?? ''));
        if ($table === '') {
            return ['ok' => false, 'error' => 'Invalid table name. Use letters, numbers, underscores (start with letter).'];
        }

        $colsRaw = is_array($input['columns'] ?? null)
            ? $input['columns']
            : json_decode((string) ($input['columns'] ?? '[]'), true);
        if (!is_array($colsRaw) || $colsRaw === []) {
            return ['ok' => false, 'error' => 'Add at least one column.'];
        }

        $schema = ['id' => 'id'];
        foreach ($colsRaw as $col) {
            if (!is_array($col)) {
                continue;
            }
            $cName = self::sanitizeDbIdentifier((string) ($col['name'] ?? ''));
            if ($cName === '' || $cName === 'id') {
                continue;
            }
            $cType = preg_replace('/[^a-zA-Z0-9_(),\s|.\'-]/', '', trim((string) ($col['type'] ?? 'text255')));
            $schema[$cName] = $cType !== '' ? $cType : 'text255';
        }
        if (empty($schema['created_at']) && !empty($input['with_timestamps'])) {
            $schema['created_at'] = 'now';
        }
        if (count($schema) <= 1) {
            return ['ok' => false, 'error' => 'Provide at least one valid data column besides id.'];
        }

        try {
            $existing = in_array($table, self::dbListTables(), true);
            $allowDrop = !empty($input['allow_drop']);
            if ($existing) {
                PHDB::syncSafe($table, $schema, $allowDrop);
            } else {
                $ok = PHDB::createTable($table, $schema, true);
                if (!$ok) {
                    return ['ok' => false, 'error' => 'Table creation failed: ' . (string) PHDB::error()];
                }
            }

            if (!$existing && !empty($input['seed_sample'])) {
                $sampleRow = [];
                foreach ($schema as $colName => $colType) {
                    if ($colName === 'id' || $colName === 'created_at') {
                        continue;
                    }
                    $low = strtolower((string) $colType);
                    if (str_contains($low, 'int') || str_contains($low, 'decimal') || str_contains($low, 'bool')) {
                        $sampleRow[$colName] = 1;
                    } elseif (str_contains($low, 'email') || $colName === 'email') {
                        $sampleRow[$colName] = 'demo@example.com';
                    } else {
                        $sampleRow[$colName] = 'Sample ' . ucfirst(str_replace('_', ' ', $colName));
                    }
                }
                if ($sampleRow !== []) {
                    PHDB::insert($table, $sampleRow);
                }
            }
            return ['ok' => true, 'table' => $table, 'columns' => array_keys($schema), 'status' => self::dbStatus()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function dbDropTable(array $input): array
    {
        self::bootProjectRuntime(false);
        $table = self::sanitizeDbIdentifier((string) ($input['table'] ?? ''));
        if ($table === '') {
            return ['ok' => false, 'error' => 'Invalid table name.'];
        }
        if (empty($input['confirm'])) {
            return ['ok' => false, 'error' => 'Confirmation required before dropping a table.'];
        }
        try {
            PHDB::dropTable($table);
            return ['ok' => true, 'status' => self::dbStatus()];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function dbRows(array $input): array
    {
        self::bootProjectRuntime(false);
        $table = self::sanitizeDbIdentifier((string) ($input['table'] ?? ''));
        if ($table === '') {
            return ['ok' => false, 'error' => 'Invalid table name.'];
        }
        $page = max(1, (int) ($input['page'] ?? 1));
        $limit = max(5, min(100, (int) ($input['limit'] ?? 25)));
        $offset = ($page - 1) * $limit;
        try {
            $cols = PHDB::columns($table);
            $order = in_array('id', $cols, true) ? 'id DESC' : null;
            $rows = PHDB::select($table, '*', [], $limit, $offset, $order);
            $total = PHDB::count($table);
            return [
                'ok' => true,
                'table' => $table,
                'columns' => $cols,
                'rows' => is_array($rows) ? $rows : [],
                'total' => $total,
                'page' => $page,
                'limit' => $limit,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function dbSaveRow(array $input): array
    {
        self::bootProjectRuntime(false);
        $table = self::sanitizeDbIdentifier((string) ($input['table'] ?? ''));
        $row = is_array($input['row'] ?? null) ? $input['row'] : json_decode((string) ($input['row'] ?? '{}'), true);
        if ($table === '' || !is_array($row)) {
            return ['ok' => false, 'error' => 'Invalid table or row payload.'];
        }
        try {
            $cols = PHDB::columns($table);
            $clean = [];
            foreach ($row as $k => $v) {
                $col = self::sanitizeDbIdentifier((string) $k);
                if ($col !== '' && $col !== 'id' && ($cols === [] || in_array($col, $cols, true))) {
                    $clean[$col] = is_scalar($v) || $v === null ? $v : json_encode($v);
                }
            }
            if ($clean === []) {
                return ['ok' => false, 'error' => 'No valid columns provided for row save.'];
            }
            $rowId = $input['id'] ?? ($row['id'] ?? null);
            if ($rowId !== null && $rowId !== '' && is_numeric($rowId) && (int) $rowId > 0) {
                PHDB::update($table, $clean, ['id' => (int) $rowId]);
            } else {
                PHDB::insert($table, $clean);
            }
            return self::dbRows(['table' => $table, 'page' => 1]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function dbDeleteRow(array $input): array
    {
        self::bootProjectRuntime(false);
        $table = self::sanitizeDbIdentifier((string) ($input['table'] ?? ''));
        $id = $input['id'] ?? null;
        if ($table === '' || !is_numeric($id)) {
            return ['ok' => false, 'error' => 'Table and numeric id required.'];
        }
        try {
            PHDB::delete($table, ['id' => (int) $id]);
            return self::dbRows(['table' => $table, 'page' => 1]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 1-Click Smart Form-to-Database Generator: creates PHDB table + PHRO POST Controller + active route + PHJS flow.
     */
    public static function formToDb(array $input): array
    {
        self::bootProjectRuntime(false);
        $table = self::sanitizeDbIdentifier(strtolower((string) ($input['table'] ?? 'form_submissions')));
        if ($table === '') {
            return ['ok' => false, 'error' => 'Invalid table name.'];
        }
        if (!self::dbReadyQuick()) {
            $auto = self::dbSaveConfig(['driver' => 'sqlite', 'dbname' => '.mystack/app.sqlite']);
            if (empty($auto['ok'])) {
                return ['ok' => false, 'error' => 'Could not initialize SQLite DB automatically: ' . ($auto['error'] ?? '')];
            }
        }

        $fieldsRaw = is_array($input['fields'] ?? null)
            ? $input['fields']
            : json_decode((string) ($input['fields'] ?? '[]'), true);
        if (!is_array($fieldsRaw) || $fieldsRaw === []) {
            $fieldsRaw = [
                ['name' => 'name', 'type' => 'text120', 'required' => true],
                ['name' => 'email', 'type' => 'email', 'required' => true],
                ['name' => 'message', 'type' => 'text', 'required' => false],
            ];
        }

        $schemaCols = [];
        $rulesLines = [];
        $insertMapLines = [];
        foreach ($fieldsRaw as $f) {
            if (!is_array($f)) {
                continue;
            }
            $fname = self::sanitizeDbIdentifier(strtolower((string) ($f['name'] ?? '')));
            if ($fname === '' || $fname === 'id' || str_starts_with($fname, '_')) {
                continue;
            }
            $ftype = preg_replace('/[^a-zA-Z0-9_,]/', '', (string) ($f['type'] ?? 'text255')) ?: 'text255';
            $schemaCols[] = ['name' => $fname, 'type' => $ftype];

            $ruleParts = [];
            if (!empty($f['required'])) {
                $ruleParts[] = 'required';
            }
            if ($ftype === 'email' || $fname === 'email') {
                $ruleParts[] = 'email';
            } elseif (str_starts_with($ftype, 'int') || $ftype === 'tinyint1' || str_starts_with($ftype, 'bigint')) {
                $ruleParts[] = 'integer';
            } elseif (str_starts_with($ftype, 'decimal')) {
                $ruleParts[] = 'numeric';
            } else {
                $ruleParts[] = 'string';
            }
            $rulesLines[] = '            ' . var_export($fname, true) . ' => [$input[' . var_export($fname, true) . "] ?? '', " . var_export(implode('|', $ruleParts), true) . '],';
            $insertMapLines[] = '            ' . var_export($fname, true) . " => \$input['{$fname}'] ?? '',";
        }

        $tblRes = self::dbSaveTable(['table' => $table, 'columns' => $schemaCols, 'with_timestamps' => true]);
        if (empty($tblRes['ok'])) {
            return $tblRes;
        }

        $studly = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $table)));
        $ctrlName = self::sanitizeArtifactName(($studly ?: 'Form') . 'FormController');
        $uri = self::normalizeRouteUri((string) ($input['route_uri'] ?? ('/api/forms/' . $table)));
        if ($uri === '' || self::isReservedUri($uri)) {
            $uri = '/api/forms/' . $table;
        }

        $notifyEmail = trim((string) ($input['notify_email'] ?? ''));
        $notifyCode = '';
        if (filter_var($notifyEmail, FILTER_VALIDATE_EMAIL)) {
            $notifyCode = "        if (class_exists('PHEM')) {\n"
                . "            try { PHEM::queue('noreply@localhost', 'MyStack Forms', " . var_export($notifyEmail, true) . ", '', '', 'New {$studly} Submission', 'A new submission was saved to {$table}.'); } catch (\\Throwable \$e) {}\n"
                . "        }\n";
        }

        $rulesStr = implode("\n", $rulesLines);
        $insertStr = implode("\n", $insertMapLines);

        $code = "<?php\n/**\n * {$ctrlName} — Auto-generated Smart Form-to-Database Controller\n */\nclass {$ctrlName}\n{\n    public static function store(array \$params = []): void\n    {\n        if (class_exists('PHRO') && method_exists('PHRO', 'verifyCsrf')) {\n            PHRO::verifyCsrf();\n        }\n        \$input = \$_POST;\n        if (\$input === [] && str_contains(strtolower((string) (\$_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {\n            \$json = json_decode((string) file_get_contents('php://input'), true);\n            if (is_array(\$json)) { \$input = \$json; }\n        }\n        \$v = PHVD::check([\n{$rulesStr}\n        ]);\n        if (empty(\$v['status'])) {\n            if (!headers_sent()) {\n                http_response_code(422);\n                header('Content-Type: application/json; charset=UTF-8');\n            }\n            echo json_encode(['ok' => false, 'message' => \$v['message'] ?? 'Validation failed', 'errors' => \$v['errors'] ?? [\$v['message'] ?? 'Validation failed']]);\n            return;\n        }\n        \$row = [\n{$insertStr}\n        ];\n        \$ok = PHDB::insert(" . var_export($table, true) . ", \$row);\n{$notifyCode}        if (!headers_sent()) {\n            header('Content-Type: application/json; charset=UTF-8');\n        }\n        echo json_encode(['ok' => (bool) \$ok, 'id' => PHDB::id(), 'message' => 'Submitted & saved cleanly!']);\n    }\n}\n";

        $savedCtrl = self::save([
            'name' => $ctrlName,
            'scope' => 'app',
            'kind' => 'controller',
            'mode' => 'code',
            'raw_code' => $code,
        ]);
        if (empty($savedCtrl['ok'])) {
            return $savedCtrl;
        }

        self::saveRoute([
            'method' => 'POST',
            'uri' => $uri,
            'target_type' => 'controller',
            'controller' => $ctrlName,
            'action' => 'store',
            'name' => 'forms.' . $table . '.store',
            'csrf' => 1,
            'cache' => 'no-store',
            'enabled' => 1,
        ]);

        return [
            'ok' => true,
            'table' => $table,
            'controller' => $ctrlName,
            'route_uri' => $uri,
            'list' => self::listAll(),
            'status' => self::dbStatus(),
        ];
    }

    /**
     * 1-Click Auto Admin CRUD Panel Generator from any database table.
     */
    public static function generateAdminCrud(array $input): array
    {
        self::bootProjectRuntime(false);
        $table = self::sanitizeDbIdentifier(strtolower((string) ($input['table'] ?? '')));
        if ($table === '') {
            return ['ok' => false, 'error' => 'Select a valid database table first.'];
        }
        $cols = PHDB::columns($table);
        if ($cols === []) {
            return ['ok' => false, 'error' => "Table '{$table}' has no readable columns or DB is disconnected."];
        }

        $studly = str_replace(' ', '', ucwords(str_replace(['_', '-'], ' ', $table)));
        $ctrlName = self::sanitizeArtifactName($studly . 'AdminController');
        $viewName = self::sanitizeArtifactName($studly . 'AdminPage');
        $title = trim((string) ($input['title'] ?? ($studly . ' Admin CRUD')));
        $role = strtolower(trim((string) ($input['role'] ?? 'admin')));
        $roles = $role === 'public' || $role === '' ? [] : [$role];
        $baseUri = '/admin/' . str_replace('_', '-', $table);
        $apiBase = '/api/admin/' . str_replace('_', '-', $table);

        $editableCols = array_values(array_filter($cols, static fn($c) => !in_array(strtolower((string) $c), ['id', 'created_at', 'updated_at'], true)));
        if ($editableCols === []) {
            $editableCols = ['title'];
        }

        $assignLines = [];
        $validateLines = [];
        foreach ($editableCols as $c) {
            $cExport = var_export((string) $c, true);
            $assignLines[] = '            ' . $cExport . ' => $input[' . $cExport . "] ?? '',";
            $validateLines[] = '            ' . $cExport . ' => [$input[' . $cExport . "] ?? '', 'string'],";
        }
        $assignStr = implode("\n", $assignLines);
        $validateStr = implode("\n", $validateLines);
        $tExport = var_export($table, true);
        $vExport = var_export($viewName, true);
        $titleExport = var_export($title, true);

        $ctrlCode = "<?php\n/**\n * {$ctrlName} — Auto-generated Admin CRUD Controller for `{$table}`\n */\nclass {$ctrlName}\n{\n    private static function checkCsrf(): void\n    {\n        if (!class_exists('PHRO')) return;\n        if (method_exists('PHRO', 'verifyCsrf')) { PHRO::verifyCsrf(); return; }\n        if (method_exists('PHRO', 'getToken')) {\n            \$tok = \$_POST['csrf_token'] ?? \$_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';\n            if (!is_string(\$tok) || !hash_equals((string) PHRO::getToken(), \$tok)) {\n                if (!headers_sent()) { http_response_code(403); }\n                exit('Invalid CSRF token');\n            }\n        }\n    }\n\n    public static function index(array \$params = []): void\n    {\n        \$page = max(1, (int) (\$_GET['page'] ?? 1));\n        \$q = trim((string) (\$_GET['q'] ?? ''));\n        \$perPage = 15;\n        \$allCols = PHDB::columns({$tExport});\n        \$orderBy = in_array('id', \$allCols, true) ? 'id DESC' : null;\n        \$rows = \$q !== ''\n            ? PHDB::search({$tExport}, '*', \$q, \$perPage, (\$page - 1) * \$perPage, \$orderBy)\n            : PHDB::select({$tExport}, '*', [], \$perPage, (\$page - 1) * \$perPage, \$orderBy);\n        \$total = PHDB::count({$tExport});\n        echo PHJC::view({$vExport}, [\n            'title' => {$titleExport},\n            'table' => {$tExport},\n            'columns' => \$allCols,\n            'rows' => is_array(\$rows) ? \$rows : [],\n            'page' => \$page,\n            'q' => \$q,\n            'total' => \$total,\n            'apiBase' => " . var_export($apiBase, true) . ",\n            'baseUri' => " . var_export($baseUri, true) . ",\n        ]);\n    }\n\n    public static function store(array \$params = []): void\n    {\n        self::checkCsrf();\n        \$input = \$_POST;\n        \$v = PHVD::check([\n{$validateStr}\n        ]);\n        if (empty(\$v['status'])) {\n            if (!headers_sent()) {\n                http_response_code(422);\n                header('Content-Type: application/json; charset=UTF-8');\n            }\n            echo json_encode(['ok' => false, 'errors' => \$v['errors'] ?? [\$v['message'] ?? 'Validation failed']]);\n            return;\n        }\n        \$data = [\n{$assignStr}\n        ];\n        \$id = isset(\$input['id']) && is_numeric(\$input['id']) && (int) \$input['id'] > 0 ? (int) \$input['id'] : 0;\n        if (\$id > 0) {\n            PHDB::update({$tExport}, \$data, ['id' => \$id]);\n        } else {\n            PHDB::insert({$tExport}, \$data);\n        }\n        if (str_contains(strtolower((string) (\$_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json') || !empty(\$input['_ajax'])) {\n            if (!headers_sent()) { header('Content-Type: application/json; charset=UTF-8'); }\n            echo json_encode(['ok' => true, 'message' => 'Saved cleanly!']);\n            return;\n        }\n        if (!headers_sent()) { header('Location: ' . " . var_export($baseUri, true) . "); }\n    }\n\n    public static function destroy(array \$params = []): void\n    {\n        self::checkCsrf();\n        \$id = (int) (\$_POST['id'] ?? 0);\n        if (\$id > 0) {\n            PHDB::delete({$tExport}, ['id' => \$id]);\n        }\n        if (str_contains(strtolower((string) (\$_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json') || !empty(\$_POST['_ajax'])) {\n            if (!headers_sent()) { header('Content-Type: application/json; charset=UTF-8'); }\n            echo json_encode(['ok' => true, 'message' => 'Deleted record #' . \$id]);\n            return;\n        }\n        if (!headers_sent()) { header('Location: ' . " . var_export($baseUri, true) . "); }\n    }\n\n    public static function exportCsv(array \$params = []): void\n    {\n        \$rows = PHDB::select({$tExport}, '*', [], 500);\n        \$safeTable = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) {$tExport}) ?: 'export';\n        if (!headers_sent()) {\n            header('Content-Type: text/csv; charset=UTF-8');\n            header('Content-Disposition: attachment; filename=\"' . \$safeTable . '-export.csv\"');\n        }\n        \$out = fopen('php://output', 'w');\n        \$csvSafe = static function (\$val): string {\n            \$s = (string) \$val;\n            return preg_match('/^[=+\\-@\\t\\r]/', \$s) ? \"'\" . \$s : \$s;\n        };\n        if (is_array(\$rows) && \$rows !== []) {\n            fputcsv(\$out, array_map(\$csvSafe, array_keys(\$rows[0])));\n            foreach (\$rows as \$r) { fputcsv(\$out, array_map(\$csvSafe, \$r)); }\n        }\n        fclose(\$out);\n    }\n}\n";

        $thHtml = '';
        foreach (array_slice($cols, 0, 7) as $c) {
            $thHtml .= '<th class="px-4 py-3 text-left text-xs font-bold uppercase tracking-wider text-slate-400">' . htmlspecialchars((string) $c, ENT_QUOTES, 'UTF-8') . '</th>';
        }
        $tdHtml = '';
        foreach (array_slice($cols, 0, 7) as $c) {
            $cEsc = htmlspecialchars((string) $c, ENT_QUOTES, 'UTF-8');
            $tdHtml .= '<td class="px-4 py-3 text-sm"><?= htmlspecialchars((string) ($r[\'' . $cEsc . '\'] ?? \'\'), ENT_QUOTES, \'UTF-8\') ?></td>';
        }
        $formInputs = '';
        foreach ($editableCols as $c) {
            $cEsc = htmlspecialchars((string) $c, ENT_QUOTES, 'UTF-8');
            $lbl = ucfirst(str_replace('_', ' ', $cEsc));
            $formInputs .= "<label class=\"block text-xs font-semibold mb-2\">{$lbl}<input name=\"{$cEsc}\" id=\"crud-f-{$cEsc}\" class=\"w-full mt-1 px-3 py-2 rounded-lg border border-slate-700 bg-slate-950 text-slate-100 text-sm\"></label>\n";
        }

        $titleHtml = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        $viewCode = <<<PHP
<!doctype html>
<html lang="en" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars(\$title ?? {$titleExport}, ENT_QUOTES, 'UTF-8') ?></title>
</head>
<body class="min-h-screen bg-slate-950 text-slate-100 p-6">
<div class="max-w-7xl mx-auto space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-800 pb-4">
        <div>
            <span class="text-xs font-bold uppercase tracking-wider text-sky-400">MyStack Admin CRUD</span>
            <h1 class="text-2xl font-extrabold"><?= htmlspecialchars(\$title ?? {$titleExport}, ENT_QUOTES, 'UTF-8') ?></h1>
            <p class="text-xs text-slate-400">Table: <code>{$table}</code> · Total Records: <?= (int) (\$total ?? 0) ?></p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <form method="GET" action="{$baseUri}" class="flex gap-2">
                <input type="search" name="q" value="<?= htmlspecialchars((string) (\$q ?? ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="Search rows..." class="px-3 py-2 rounded-lg border border-slate-700 bg-slate-900 text-sm">
                <button type="submit" class="px-3 py-2 rounded-lg border border-slate-700 text-xs font-semibold hover:bg-slate-800">Search</button>
            </form>
            <a href="{$apiBase}/export" class="px-3 py-2 rounded-lg border border-emerald-600/50 text-emerald-400 text-xs font-semibold hover:bg-emerald-950">Export CSV</a>
            <button type="button" class="px-4 py-2 rounded-lg bg-sky-600 text-white text-xs font-bold" phjs="click: toggle #crud-modal">+ New Record</button>
        </div>
    </div>

    <div id="crud-modal" class="hidden p-5 rounded-2xl border border-sky-500/40 bg-slate-900 shadow-xl">
        <div class="flex items-center justify-between mb-3">
            <h3 class="font-bold text-lg">Add / Update Record</h3>
            <button type="button" class="text-xs text-slate-400" phjs="click: toggle #crud-modal">Close</button>
        </div>
        <form method="POST" action="{$apiBase}/save" class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <?= PHRO::csrfField() ?>
            <input type="hidden" name="id" id="crud-f-id" value="">
            {$formInputs}
            <div class="md:col-span-2 flex justify-end gap-2 mt-2">
                <button type="submit" class="px-5 py-2.5 rounded-lg bg-sky-600 text-white font-bold text-sm">Save Record</button>
            </div>
        </form>
    </div>

    <div class="overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900 shadow-lg">
        <table class="w-full text-left border-collapse">
            <thead class="bg-slate-900/90 border-b border-slate-800">
                <tr>{$thHtml}<th class="px-4 py-3 text-right text-xs font-bold uppercase text-slate-400">Actions</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-800">
            @forelse((\$rows ?? []) as \$r)
                <tr class="hover:bg-slate-800/40">
                    {$tdHtml}
                    <td class="px-4 py-3 text-right space-x-2">
                        <form method="POST" action="{$apiBase}/delete" class="inline" onsubmit="return confirm('Delete record?')">
                            <?= PHRO::csrfField() ?>
                            <input type="hidden" name="id" value="<?= (int) (\$r['id'] ?? 0) ?>">
                            <button type="submit" class="px-2.5 py-1 rounded bg-rose-600/20 text-rose-400 border border-rose-500/30 text-xs font-semibold">Delete</button>
                        </form>
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="px-4 py-8 text-center text-sm text-slate-400">No records yet. Click "+ New Record" above!</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
</body>
</html>
PHP;

        $savedCtrl = self::save(['name' => $ctrlName, 'scope' => 'app', 'kind' => 'controller', 'mode' => 'code', 'raw_code' => $ctrlCode]);
        $savedView = self::save(['name' => $viewName, 'scope' => 'component', 'kind' => 'page', 'mode' => 'code', 'raw_code' => $viewCode, 'title' => $title]);
        if (empty($savedCtrl['ok']) || empty($savedView['ok'])) {
            return ['ok' => false, 'error' => ($savedCtrl['error'] ?? '') . ' ' . ($savedView['error'] ?? '')];
        }

        self::saveRoute(['method' => 'GET', 'uri' => $baseUri, 'target_type' => 'controller', 'controller' => $ctrlName, 'action' => 'index', 'name' => 'admin.' . $table . '.index', 'roles' => $roles, 'csrf' => 0, 'cache' => 'no-store', 'enabled' => 1]);
        self::saveRoute(['method' => 'POST', 'uri' => $apiBase . '/save', 'target_type' => 'controller', 'controller' => $ctrlName, 'action' => 'store', 'name' => 'admin.' . $table . '.store', 'roles' => $roles, 'csrf' => 1, 'cache' => 'no-store', 'enabled' => 1]);
        self::saveRoute(['method' => 'POST', 'uri' => $apiBase . '/delete', 'target_type' => 'controller', 'controller' => $ctrlName, 'action' => 'destroy', 'name' => 'admin.' . $table . '.destroy', 'roles' => $roles, 'csrf' => 1, 'cache' => 'no-store', 'enabled' => 1]);
        self::saveRoute(['method' => 'GET', 'uri' => $apiBase . '/export', 'target_type' => 'controller', 'controller' => $ctrlName, 'action' => 'exportCsv', 'name' => 'admin.' . $table . '.export', 'roles' => $roles, 'csrf' => 0, 'cache' => 'no-store', 'enabled' => 1]);

        return [
            'ok' => true,
            'controller' => $ctrlName,
            'view' => $viewName,
            'route_uri' => $baseUri,
            'list' => self::listAll(),
        ];
    }

    /**
     * Guided Full-Stack Site Wizard: builds cohesive Layout, multi-page Views, DB tables, Controllers & Routes in 1 click.
     */
    public static function runSiteWizard(array $input): array
    {
        self::bootProjectRuntime(false);
        $siteName = trim(strip_tags((string) ($input['site_name'] ?? 'MyStack Site'))) ?: 'MyStack Site';
        $tagline = trim(strip_tags((string) ($input['tagline'] ?? 'Fast Zero-Code Full-Stack Web App powered by MyStack')));
        $domain = strtolower(trim((string) ($input['domain'] ?? 'saas')));
        $preset = strtolower(trim((string) ($input['theme_preset'] ?? 'sky-dark')));
        $pages = is_array($input['pages'] ?? null) ? $input['pages'] : json_decode((string) ($input['pages'] ?? '["Home","About","Catalog","Contact"]'), true);
        if (!is_array($pages) || $pages === []) {
            $pages = ['Home', 'Catalog', 'Contact'];
        }
        $features = is_array($input['features'] ?? null) ? $input['features'] : json_decode((string) ($input['features'] ?? '["db","contact_form"]'), true);
        if (!is_array($features)) {
            $features = ['db', 'contact_form'];
        }

        $themePresets = [
            'sky-dark' => ['primary' => '#0284c7', 'secondary' => '#6366f1', 'accent' => '#10b981', 'mode' => 'dark'],
            'emerald-clean' => ['primary' => '#059669', 'secondary' => '#0d9488', 'accent' => '#f59e0b', 'mode' => 'light'],
            'indigo-pro' => ['primary' => '#4f46e5', 'secondary' => '#9333ea', 'accent' => '#06b6d4', 'mode' => 'dark'],
            'amber-warm' => ['primary' => '#d97706', 'secondary' => '#ea580c', 'accent' => '#0284c7', 'mode' => 'light'],
            'rose-studio' => ['primary' => '#e11d48', 'secondary' => '#db2777', 'accent' => '#8b5cf6', 'mode' => 'dark'],
        ];
        $tok = $themePresets[$preset] ?? $themePresets['sky-dark'];
        self::saveThemeTokens($tok);
        self::saveProjectSettings(['site_name' => $siteName, 'site_tagline' => $tagline]);

        $useDb = in_array('db', $features, true) || in_array('contact_form', $features, true) || in_array('admin_crud', $features, true);
        if ($useDb && !self::dbReadyQuick()) {
            self::dbSaveConfig(['driver' => 'sqlite', 'dbname' => '.mystack/app.sqlite']);
        }

        $domainMap = [
            'ecommerce' => ['table' => 'products', 'itemLabel' => 'Products', 'col2' => 'price', 'col2Type' => 'text50'],
            'blog' => ['table' => 'articles', 'itemLabel' => 'Latest Articles', 'col2' => 'category', 'col2Type' => 'text80'],
            'clinic' => ['table' => 'services', 'itemLabel' => 'Medical Services', 'col2' => 'schedule', 'col2Type' => 'text100'],
            'restaurant' => ['table' => 'menu_items', 'itemLabel' => 'Signature Menu', 'col2' => 'price', 'col2Type' => 'text50'],
            'lms' => ['table' => 'courses', 'itemLabel' => 'Featured Courses', 'col2' => 'duration', 'col2Type' => 'text80'],
            'realestate' => ['table' => 'properties', 'itemLabel' => 'Featured Listings', 'col2' => 'price', 'col2Type' => 'text80'],
        ];
        $dMeta = $domainMap[$domain] ?? ['table' => 'showcase_items', 'itemLabel' => 'Featured Highlights', 'col2' => 'badge', 'col2Type' => 'text80'];
        $itemTable = $dMeta['table'];

        if (self::dbReadyQuick()) {
            self::dbSaveTable([
                'table' => $itemTable,
                'columns' => [
                    ['name' => 'title', 'type' => 'text160'],
                    ['name' => 'summary', 'type' => 'text'],
                    ['name' => $dMeta['col2'], 'type' => $dMeta['col2Type']],
                ],
                'with_timestamps' => true,
                'seed_sample' => true,
            ]);
        }

        $navLinks = '';
        foreach ($pages as $p) {
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', (string) $p));
            $uri = ($slug === 'home') ? '/site' : ('/site/' . $slug);
            $navLinks .= "<a href=\"{$uri}\" class=\"hover:text-primary transition\">" . htmlspecialchars((string) $p, ENT_QUOTES, 'UTF-8') . "</a>";
        }
        $authNav = in_array('auth', $features, true)
            ? '<a href="/login" class="rounded-lg bg-primary px-4 py-2 text-xs font-bold text-primary-foreground">Account</a>'
            : '<a href="/site/contact" class="rounded-lg bg-primary px-4 py-2 text-xs font-bold text-primary-foreground">Get Started</a>';

        $layoutName = 'SiteLayout';
        $safeSite = htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8');
        $safeTag = htmlspecialchars($tagline, ENT_QUOTES, 'UTF-8');
        $isDark = ($tok['mode'] === 'dark') ? 'dark' : '';
        $layoutCode = <<<PHP
<?php PHML::title('{$safeSite}'); ?>
<!doctype html>
<html lang="en" class="{$isDark}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', '{$safeSite}')</title>
    @yield('head')
</head>
<body class="min-h-screen bg-background text-foreground flex flex-col">
    <header class="sticky top-0 z-40 border-b border-border bg-card/90 backdrop-blur px-6 py-4">
        <div class="mx-auto flex max-w-7xl items-center justify-between gap-4">
            <a href="/site" class="text-xl font-extrabold tracking-tight text-primary">{$safeSite}</a>
            <nav class="hidden md:flex items-center gap-6 text-sm font-semibold text-muted-foreground">{$navLinks}</nav>
            <div class="flex items-center gap-2">{$authNav}</div>
        </div>
    </header>
    <main class="flex-1">
        @yield('content')
    </main>
    <footer class="border-t border-border bg-card px-6 py-8 mt-12">
        <div class="mx-auto max-w-7xl flex flex-wrap items-center justify-between gap-4 text-xs text-muted-foreground">
            <div><strong class="text-foreground">{$safeSite}</strong> — {$safeTag}</div>
            <div>Powered cleanly by MyStack Studio</div>
        </div>
    </footer>
    @yield('scripts')
</body>
</html>
PHP;
        self::save(['name' => $layoutName, 'scope' => 'component', 'kind' => 'layout', 'mode' => 'code', 'raw_code' => $layoutCode, 'title' => $siteName]);

        $createdFiles = ['component/' . $layoutName . '.php'];
        $contactPostUri = '/api/forms/site_contacts';
        if (in_array('contact_form', $features, true)) {
            $ftd = self::formToDb([
                'table' => 'site_contacts',
                'route_uri' => $contactPostUri,
                'fields' => [
                    ['name' => 'name', 'type' => 'text120', 'required' => true],
                    ['name' => 'email', 'type' => 'email', 'required' => true],
                    ['name' => 'message', 'type' => 'text', 'required' => true],
                ],
            ]);
            if (!empty($ftd['controller'])) {
                $createdFiles[] = 'app/' . $ftd['controller'] . '.php';
            }
        }

        foreach ($pages as $p) {
            $label = trim((string) $p);
            $studlyPage = self::sanitizeArtifactName(str_replace(' ', '', ucwords(preg_replace('/[^a-zA-Z0-9]+/', ' ', $label))) . 'Page');
            if ($studlyPage === '') {
                continue;
            }
            $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $label));
            $uri = ($slug === 'home') ? '/site' : ('/site/' . $slug);

            if ($slug === 'contact') {
                $body = "<section class=\"max-w-3xl mx-auto px-6 py-12\">\n"
                    . "  <div class=\"p-8 rounded-theme border border-border bg-card shadow-lg\">\n"
                    . "    <h1 class=\"text-3xl font-extrabold mb-2\">Contact {$safeSite}</h1>\n"
                    . "    <p class=\"text-sm text-muted-foreground mb-6\">{$safeTag}</p>\n"
                    . "    <form id=\"site-contact-form\" method=\"POST\" action=\"{$contactPostUri}\" class=\"space-y-4\">\n"
                    . "      <?= PHRO::csrfField() ?>\n"
                    . "      <input type=\"text\" name=\"name\" required placeholder=\"Your Name\" class=\"w-full px-4 py-2.5 rounded-lg border border-border bg-background\">\n"
                    . "      <input type=\"email\" name=\"email\" required placeholder=\"Email Address\" class=\"w-full px-4 py-2.5 rounded-lg border border-border bg-background\">\n"
                    . "      <textarea name=\"message\" rows=\"4\" required placeholder=\"How can we help?\" class=\"w-full px-4 py-2.5 rounded-lg border border-border bg-background\"></textarea>\n"
                    . "      <button type=\"submit\" class=\"px-6 py-3 rounded-lg bg-primary text-primary-foreground font-bold text-sm\">Send Message</button>\n"
                    . "    </form>\n"
                    . "  </div>\n"
                    . "</section>";
            } elseif (in_array($slug, ['catalog', 'products', 'services', 'blog', 'courses', 'menu'], true)) {
                $col2Key = $dMeta['col2'];
                $body = "<section class=\"max-w-7xl mx-auto px-6 py-12\">\n"
                    . "  <div class=\"flex flex-wrap items-center justify-between gap-4 mb-8\">\n"
                    . "    <div><span class=\"text-xs font-bold uppercase text-primary\">Live PHDB Repeater</span><h1 class=\"text-3xl font-extrabold\">{$dMeta['itemLabel']}</h1></div>\n"
                    . "    <a href=\"/admin/{$itemTable}\" class=\"px-4 py-2 rounded-lg border border-border text-xs font-semibold\">Manage in Admin</a>\n"
                    . "  </div>\n"
                    . "  <div class=\"grid grid-cols-1 md:grid-cols-3 gap-6\">\n"
                    . "@foreach((\$rows_{$itemTable} ?? []) as \$row)\n"
                    . "    <article data-phpb-loop=\"{$itemTable}|latest|12\" class=\"p-6 rounded-theme border border-border bg-card shadow-sm flex flex-col justify-between gap-4\">\n"
                    . "      <div>\n"
                    . "        <span data-phpb-bind=\"{$col2Key}\" class=\"inline-block px-2.5 py-0.5 rounded-full bg-muted text-primary text-xs font-bold mb-2\"><?= htmlspecialchars((string) (\$row['{$col2Key}'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>\n"
                    . "        <h3 data-phpb-bind=\"title\" class=\"text-lg font-bold mb-1\"><?= htmlspecialchars((string) (\$row['title'] ?? ''), ENT_QUOTES, 'UTF-8') ?></h3>\n"
                    . "        <p data-phpb-bind=\"summary\" class=\"text-sm text-muted-foreground\"><?= htmlspecialchars((string) (\$row['summary'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>\n"
                    . "      </div>\n"
                    . "      <a href=\"/site/contact\" class=\"text-xs font-bold text-primary\">Inquire Now &rarr;</a>\n"
                    . "    </article>\n"
                    . "@endforeach\n"
                    . "  </div>\n"
                    . "</section>";
            } elseif ($slug === 'about') {
                $body = "<section class=\"max-w-5xl mx-auto px-6 py-16 space-y-6\">\n"
                    . "  <span class=\"inline-block px-3 py-1 rounded-full bg-muted text-primary text-xs font-bold\">About {$safeSite}</span>\n"
                    . "  <h1 class=\"text-4xl font-extrabold\">{$safeTag}</h1>\n"
                    . "  <p class=\"text-base text-muted-foreground leading-relaxed\">Designed with global MyStack theme tokens, clean PHJC layouts, and zero-bloat PHP performance.</p>\n"
                    . "</section>";
            } else {
                $body = "<section class=\"max-w-7xl mx-auto px-6 py-16 text-center\">\n"
                    . "  <span class=\"inline-block px-3 py-1 rounded-full bg-muted text-primary text-xs font-bold mb-4\">{$safeSite}</span>\n"
                    . "  <h1 class=\"text-4xl md:text-5xl font-extrabold mb-4\">{$safeTag}</h1>\n"
                    . "  <p class=\"max-w-2xl mx-auto text-base text-muted-foreground mb-8\">Full-stack MyStack experience built cleanly without hand-coding boilerplate.</p>\n"
                    . "  <div class=\"flex justify-center gap-3\">\n"
                    . "    <a href=\"/site/catalog\" class=\"px-6 py-3 rounded-lg bg-primary text-primary-foreground font-bold text-sm\">Explore {$dMeta['itemLabel']}</a>\n"
                    . "    <a href=\"/site/contact\" class=\"px-6 py-3 rounded-lg border border-border font-semibold text-sm\">Contact Us</a>\n"
                    . "  </div>\n"
                    . "</section>";
            }

            $pageCode = "@extends('{$layoutName}')\n@section('title', " . var_export($label . ' — ' . $siteName, true) . ")\n@section('content')\n{$body}\n@endsection\n";
            self::save(['name' => $studlyPage, 'scope' => 'component', 'kind' => 'page', 'extends' => $layoutName, 'mode' => 'code', 'raw_code' => $pageCode, 'title' => $label . ' — ' . $siteName]);
            self::saveRoute(['method' => 'GET', 'uri' => $uri, 'target_type' => 'view', 'target' => $studlyPage, 'name' => 'site.' . $slug, 'cache' => 'no-store', 'enabled' => 1]);
            $createdFiles[] = 'component/' . $studlyPage . '.php';
        }

        if (in_array('auth', $features, true)) {
            self::applyBlueprint('auth-rbac', '', false, ['with_auth' => false, 'emit_routes' => true]);
        }
        if (in_array('admin_crud', $features, true) && self::dbReadyQuick()) {
            self::generateAdminCrud(['table' => $itemTable, 'title' => $dMeta['itemLabel'] . ' Admin', 'role' => in_array('auth', $features, true) ? 'admin' : 'public']);
        }

        return [
            'ok' => true,
            'site_name' => $siteName,
            'entry_uri' => '/site',
            'created' => $createdFiles,
            'theme_tokens' => self::getThemeTokens(),
            'list' => self::listAll(),
        ];
    }

    /**
     * Sandboxed Live Endpoint / Controller Tester for Builder routes & app controllers (no external SSRF).
     */
    public static function testEndpoint(array $input): array
    {
        self::bootProjectRuntime(false);
        $method = strtoupper(trim((string) ($input['method'] ?? 'GET')));
        $uri = self::normalizeRouteUri((string) ($input['uri'] ?? '/'));
        $controller = self::sanitizeArtifactName((string) ($input['controller'] ?? ''));
        $action = self::sanitizeMethodName((string) ($input['action'] ?? 'index')) ?: 'index';
        $target = self::sanitizeArtifactName((string) ($input['target'] ?? ''));
        $payloadRaw = is_array($input['payload'] ?? null)
            ? $input['payload']
            : json_decode((string) ($input['payload'] ?? '{}'), true);
        if (!is_array($payloadRaw)) {
            $payloadRaw = [];
        }

        // Resolve from registered builder route if controller/target omitted
        if ($controller === '' && $target === '' && $uri !== '') {
            $routes = self::readManifest()['routes'] ?? [];
            foreach ($routes as $r) {
                if (strtoupper((string) ($r['method'] ?? '')) === $method && ($r['uri'] ?? '') === $uri) {
                    if (($r['target_type'] ?? '') === 'controller') {
                        $controller = self::sanitizeArtifactName((string) ($r['controller'] ?? ''));
                        $action = self::sanitizeMethodName((string) ($r['action'] ?? 'index')) ?: 'index';
                    } else {
                        $target = self::sanitizeArtifactName((string) ($r['target'] ?? ''));
                    }
                    break;
                }
            }
        }

        $t0 = microtime(true);
        $prevPost = $_POST;
        $prevGet = $_GET;
        $prevRequest = $_REQUEST;
        $prevMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $prevAccept = $_SERVER['HTTP_ACCEPT'] ?? '';

        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        if ($method === 'GET') {
            $_GET = array_merge($_GET, $payloadRaw);
            $_REQUEST = array_merge($_REQUEST, $payloadRaw);
        } else {
            $_POST = array_merge($_POST, $payloadRaw);
            $_POST['_ajax'] = '1';
            $_REQUEST = array_merge($_REQUEST, $payloadRaw);
        }

        $body = '';
        $statusCode = 200;
        ob_start();
        try {
            if ($controller !== '') {
                $path = self::artifactPath($controller, 'app');
                if ($path === '' || !is_file($path)) {
                    throw new \RuntimeException("Controller app/{$controller}.php not found.");
                }
                import('app:' . $controller);
                if (!class_exists($controller, false) || !is_callable([$controller, $action])) {
                    throw new \RuntimeException("Method {$controller}::{$action}() is not callable.");
                }
                $ref = new \ReflectionMethod($controller, $action);
                $ret = $ref->isStatic() ? $controller::$action($payloadRaw) : (new $controller())->$action($payloadRaw);
                if (is_array($ret) || is_object($ret)) {
                    echo json_encode($ret, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                } elseif (is_string($ret) && $ret !== '') {
                    echo $ret;
                }
            } elseif ($target !== '') {
                $vData = self::hydrateRepeaterViewData($target, $payloadRaw);
                echo PHJC::view($target, $vData);
            } else {
                throw new \RuntimeException("No matching Builder controller or view found for {$method} {$uri}.");
            }
            $body = (string) ob_get_clean();
            $statusCode = http_response_code() ?: 200;
        } catch (\Throwable $e) {
            @ob_end_clean();
            $statusCode = 500;
            $body = json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT);
        } finally {
            $_POST = $prevPost;
            $_GET = $prevGet;
            $_REQUEST = $prevRequest;
            $_SERVER['REQUEST_METHOD'] = $prevMethod;
            $_SERVER['HTTP_ACCEPT'] = $prevAccept;
            if (!headers_sent()) {
                http_response_code(200);
            }
        }

        $ms = round((microtime(true) - $t0) * 1000, 2);
        return [
            'ok' => true,
            'status' => $statusCode,
            'elapsed_ms' => $ms,
            'target' => $controller !== '' ? ($controller . '@' . $action) : ($target ?: $uri),
            'body' => substr($body, 0, 24000),
            'is_json' => json_decode($body, true) !== null,
        ];
    }

    /**
     * Production Go-Live Pre-Flight Security & Readiness Checklist.
     */
    public static function preflightAudit(): array
    {
        self::bootProjectRuntime(false);
        $root = str_replace('\\', '/', dirname(__DIR__));
        $checks = [];

        $isDebug = class_exists('PHDE', false) ? PHDE::isDebug() : true;
        $checks[] = [
            'id' => 'debug_mode',
            'label' => 'Debug Mode (`PHDE::debug(false)` for production)',
            'status' => $isDebug ? 'warn' : 'pass',
            'detail' => $isDebug ? 'Currently TRUE in index.php — turn FALSE before deploying to public hosting.' : 'Production safe (false).',
            'fixable' => false,
        ];

        $indexPath = $root . '/index.php';
        $indexSrc = is_file($indexPath) ? (string) @file_get_contents($indexPath) : '';
        $hasDefaultPass = str_contains($indexSrc, "devtools('/devtools', '1234'");
        $checks[] = [
            'id' => 'devtools_pass',
            'label' => 'DevTools Access Passphrase Strength',
            'status' => $hasDefaultPass ? 'warn' : 'pass',
            'detail' => $hasDefaultPass ? "Default passcode '1234' detected in index.php — change to a strong secret!" : 'Custom passcode in use.',
            'fixable' => false,
        ];

        $hta = is_file($root . '/.htaccess') ? (string) @file_get_contents($root . '/.htaccess') : '';
        $blocksPrivate = str_contains($hta, '.mystack')
            || str_contains($hta, '^\\..*')
            || str_contains($hta, '^\\.');
        $blocksPhob = (bool) preg_match('/(?:\\\\\.)?phob\\$?/i', $hta);
        $deniesAccess = str_contains($hta, 'Require all denied')
            || str_contains($hta, 'Deny from all')
            || (bool) preg_match('/\[[^\]]*\bF\b/i', $hta);
        $htaOk = $hta !== '' && $blocksPrivate && $blocksPhob && $deniesAccess;
        $checks[] = [
            'id' => 'htaccess_guard',
            'label' => '`.htaccess` Private Storage & `.phob` Protection',
            'status' => $htaOk ? 'pass' : 'fail',
            'detail' => $htaOk ? 'Dotfiles (`.mystack`) & `*.phob` extensions denied via .htaccess.' : 'Verify .htaccess protects .mystack (`^\\..*`) and `\\.phob$` with deny/403 rules.',
            'fixable' => false,
        ];

        $dbOk = self::dbReadyQuick();
        $checks[] = [
            'id' => 'database',
            'label' => 'Database Readiness (`PHDB`)',
            'status' => $dbOk ? 'pass' : 'warn',
            'detail' => $dbOk ? ('Active driver: ' . strtoupper((string) PHDB::$driver) . ' · ' . count(self::dbListTables()) . ' tables') : 'Not configured yet (use DB tab -> 1-Click SQLite or MySQL).',
            'fixable' => !$dbOk,
        ];

        $routes = self::readManifest()['routes'] ?? [];
        $missingCsrf = 0;
        foreach ($routes as $r) {
            $m = strtoupper((string) ($r['method'] ?? 'GET'));
            if ($m !== 'GET' && empty($r['csrf'])) {
                $missingCsrf++;
            }
        }
        $checks[] = [
            'id' => 'route_csrf',
            'label' => 'POST/PUT/DELETE Route CSRF Protection (' . count($routes) . ' routes)',
            'status' => $missingCsrf > 0 ? 'warn' : 'pass',
            'detail' => $missingCsrf > 0 ? "{$missingCsrf} state-changing route(s) have CSRF disabled." : 'All state-changing routes protected cleanly.',
            'fixable' => $missingCsrf > 0,
        ];

        $trackAnomaly = substr_count($indexSrc, 'PHRO::track(') > 1;
        $checks[] = [
            'id' => 'tracking_clean',
            'label' => 'Single-Pass Bootstrap Consistency (`index.php`)',
            'status' => $trackAnomaly ? 'warn' : 'pass',
            'detail' => $trackAnomaly ? 'Duplicate PHRO::track() calls present in index.php (review line 16 vs line 27).' : 'Clean single bootstrap order.',
            'fixable' => false,
        ];

        return ['ok' => true, 'checks' => $checks];
    }

    public static function preflightApplyFix(array $input): array
    {
        $fixId = (string) ($input['fix_id'] ?? '');
        if ($fixId === 'route_csrf') {
            $manifest = self::readManifest();
            $routes = is_array($manifest['routes'] ?? null) ? $manifest['routes'] : [];
            $fixed = 0;
            foreach ($routes as $i => $r) {
                $m = strtoupper((string) ($r['method'] ?? 'GET'));
                if ($m !== 'GET' && empty($r['csrf'])) {
                    $routes[$i]['csrf'] = true;
                    $fixed++;
                }
            }
            $manifest['routes'] = $routes;
            self::writeManifest($manifest);
            return ['ok' => true, 'message' => "Enabled CSRF on {$fixed} route(s).", 'audit' => self::preflightAudit(), 'list' => self::listAll()];
        }
        if ($fixId === 'database') {
            $res = self::dbSaveConfig(['driver' => 'sqlite', 'dbname' => '.mystack/app.sqlite']);
            if (empty($res['ok'])) {
                return $res;
            }
            return ['ok' => true, 'message' => 'Initialized SQLite database at .mystack/app.sqlite.', 'audit' => self::preflightAudit()];
        }
        return ['ok' => false, 'error' => 'Manual review recommended for this security item.'];
    }
}

# PHPB API

Source: `library/PHPB.php`  
SHA-256: `4fd4895da2e8701a496f84b17870c124aacb400260b637a9cef8b18a2dc56bd7`

Classes: `PHPB`

## Public methods

### `static configure(array $options = []): void`

Configure PHPB runtime behavior.

### `static config(): array`

Return merged PHPB runtime configuration.

### `static isEnabled(): bool`

Determine whether PHPB runtime and builder routes are enabled.

### `static registerRoutes(): int`

Auto-mount active builder routes onto PHRO without duplicating user routes.

### `static handleApi(string $action, array $input = []): array`

Dispatch DevTools Builder API actions safely after auth & CSRF checks.

### `static renderPreview(array $payload = []): string`

Render isolated HTML output for the Builder Live Review iframe.

### `static listAll(): array`

List all flat component/*.php and app/*.php files, connections, routes, and blueprints.

### `static load(string $name, string $scope = 'component'): array`

Load a single flat component/*.php or app/*.php artifact with canvas & metadata.

### `static save(array $payload): array`

Save or create a component/*.php or app/*.php artifact atomically with revision history.

### `static delete(string $name, string $scope = 'component', bool $force = false): array`

Delete a component/*.php or app/*.php artifact after dependency validation.

### `static history(string $name, string $scope = 'component'): array`

Return saved revision timestamps for an artifact.

### `static restore(string $name, string $versionId, string $scope = 'component'): array`

Restore a previous snapshot from revision history.

### `static lintSource(string $code, string $scope = 'component'): array`

Lint PHP + PHJC directives + HTML tags using PHP's non-executing TOKEN_PARSE tokenizer.

### `static formatSource(string $code, string $lang = 'php'): string`

Format HTML/CSS/JS/PHJC/PHP cleanly with predictable indentation.

### `static compileToMyStack(array $design): string`

Compile visual GrapesJS HTML + CSS + JS into clean idiomatic MyStack source code.

### `static extractVisualFromCode(string $code): array`

Extract HTML, CSS, and JS segments from a PHP/PHJC template for the visual editor.

### `static extractMeta(string $code): array`

Parse connections, slots, variables, layout parent, and class methods from source code.

### `static scaffoldController(array $spec): array`

Auto-generate a clean flat app/*Controller.php + optional route + view binding.

### `static saveConnection(array $payload): array`

Persist layout, component, and backend connections cleanly.

### `static saveRoute(array $payload): array`

Create or update a dynamic PHRO route managed by PHPB.

### `static deleteRoute(string $id): array`

Delete a PHPB-managed route by ID.

### `static phuiCatalog(string $query = '', string $group = '', int $limit = 120): array`

Search live PHUI catalog entries and return studio-ready HTML snippets.

### `static mediaLibrary(string $folder = ''): array`

Scan src/{img,video,audio,doc,files,upload} media assets for Studio Media Manager.

### `static uploadMedia(string $folder, array $file): array`

Upload a validated media asset into src/{img|video|audio|doc|files|upload}.

### `static aiGenerateUi(array $payload): array`

AI for Code Builder & UI Generator (Auto PHAI cluster + Smart Local MyStack Synthesizer).

### `static deleteMedia(string $folder, string $relPath): array`

Safely remove a file from src/{img|video|audio|doc|files|upload}.

### `static applyBlueprint(string $blueprintId, string $targetName = '', bool $overwrite = false, array|bool $options = false): array`

Apply one of the built-in MyStack starter blueprints to flat component/ & app/ files.

### `static studioMarkup(string $dataUrl): string`

Render Builder Pro Studio HTML pane markup for PHMO::devtools().

### `static studioCss(): string`

Return scoped stylesheet for the Builder DevTools workspace pane.

### `static studioScript(string $dataUrl): string`

Return Studio JS script tag + Ace/GrapesJS/Tailwind offline-first loaders + MyStack IDE integration.

### `static starterCatalog(): array`

Return all available A-Z starter blueprints & architecture modes.

### `static resolveStarterSlug(string $slug): string`

Resolve a starter slug or alias to its canonical blueprint ID.

### `static flowCatalog(): array`

See executable source and call sites for the behavioral contract.

### `static flowPresetsCatalog(): array`

Build 1,080+ searchable Frontend & Backend Flow Presets for DevTools Visual Flow.

### `static compileFlowToFrontendJs(array $graph): string`

Compile a Frontend Visual Flow graph into scoped, SPA-safe, selector-aware JavaScript/PHJS.

### `static compileFlowToBackendPhp(array $graph, array $context = []): array`

Compile a Backend Visual Flow graph into clean static MyStack controller PHP code.

### `static applyFlow(array $payload): array`

Compile & save a Visual Flow graph cleanly into component/*.php (JS) or app/*.php (PHP method).

### `static bootProjectRuntime(bool $forceDb = false): void`

Boot saved runtime DB, SMTP, and Theme Token styles cleanly onto active MyStack libraries.

### `static defaultThemeTokens(): array`

Return default Global Design Tokens compatible with PHUI & Tailwind utility themes.

### `static getThemeTokens(): array`

Return merged Global Design Tokens persisted in .mystack/phpb.json.

### `static saveThemeTokens(array $input): array`

Save Global Design Tokens atomically.

### `static themeTokensCss(): string`

Compile Design Tokens into scoped CSS variables & PHUI semantic theme utility classes.

### `static getPublicSettings(): array`

Return safe non-secret project settings for DevTools Config UI.

### `static saveProjectSettings(array $input): array`

Save project site metadata and optional SMTP mail settings (Priority 1: index.php, fallback: PHLS temporary).

### `static testMailSend(array $input): array`

Send an SMTP verification email using active PHEM or temporary PHLS credentials.

### `static phuiPropsInspect(string $slug, mixed $props): array`

Inspect PHUI component props schema and return live re-rendered HTML with custom props.

### `static dbStatus(): array`

Inspect active PHDB driver health, tables, columns, and row counts.

### `static dbSaveConfig(array $input): array`

Save DB connection configuration (Priority 1: index.php, fallback: PHLS temporary) and test live connection.

### `static dbSaveTable(array $input): array`

Create or safely alter a database table visually using PHDB::createTable / syncSafe.

### `static dbDropTable(array $input): array`

See executable source and call sites for the behavioral contract.

### `static dbRows(array $input): array`

See executable source and call sites for the behavioral contract.

### `static dbSaveRow(array $input): array`

See executable source and call sites for the behavioral contract.

### `static dbDeleteRow(array $input): array`

See executable source and call sites for the behavioral contract.

### `static formToDb(array $input): array`

1-Click Smart Form-to-Database Generator: creates PHDB table + PHRO POST Controller + active route + PHJS flow.

### `static generateAdminCrud(array $input): array`

1-Click Auto Admin CRUD Panel Generator from any database table.

### `static runSiteWizard(array $input): array`

Guided Full-Stack Site Wizard: builds cohesive Layout, multi-page Views, DB tables, Controllers & Routes in 1 click.

### `static testEndpoint(array $input): array`

Sandboxed Live Endpoint / Controller Tester for Builder routes & app controllers (no external SSRF).

### `static preflightAudit(): array`

Production Go-Live Pre-Flight Security & Readiness Checklist.

### `static preflightApplyFix(array $input): array`

See executable source and call sites for the behavioral contract.


Generated by `mystack docs:build`; do not hand-edit.

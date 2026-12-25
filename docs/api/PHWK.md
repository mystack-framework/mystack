# PHWK API

Source: `library/PHWK.php`  
SHA-256: `7823f9f6ef9562cf9d01c21e72bfbc071183be8629a682ce1459f2dffe1e84d0`

Classes: `PHWK_CronExpr`, `PHWK_Schedule`, `PHWK_CronJobOrg`, `PHWK`, `PHWK_Studio`

## Public methods

### `static isValid(string $expr): bool`

Validate a cron expression, named alias, or `@every:N` interval (seconds).

### `static isDue(string $expr, int $lastRun, ?int $now = null, ?string $tz = null): bool`

Determine whether a schedule expression is due to run at `$now`.

### `static toCronJobOrgSchedule(string $expr, ?string $tz = null): array`

Convert any expression to cron-job.org `JobSchedule` payload arrays.

### `__construct(string $name)`

See executable source and call sites for the behavioral contract.

### `withoutOverlapping(int $lockSeconds = 300): self`

Prevent overlapping execution for at least `$lockSeconds`.

### `timezone(string $tz): self`

Set an explicit IANA timezone for 5-field cron matching.

### `enabled(bool $enabled = true): self`

Enable or disable this schedule dynamically.

### `persist(): self`

Persist this schedule target (for string/array/URL targets) into SQLite.

### `__construct(?string $apiKey = null, int $timeout = 15)`

See executable source and call sites for the behavioral contract.

### `listJobs(): array`

List all cron jobs configured in the cron-job.org account.

### `getJob(int $jobId): array`

Retrieve full details for one cron-job.org job ID.

### `createJob(array $spec): array`

Create a new cron-job.org HTTP job using either `schedule` array or `cron` string.

### `updateJob(int $jobId, array $patch): array`

Partially update an existing cron-job.org job ID.

### `enableJob(int $jobId, bool $enabled = true): array`

Enable or pause a cron-job.org job ID.

### `deleteJob(int $jobId): array`

Permanently delete a cron-job.org job ID.

### `history(int $jobId): array`

Fetch execution history items for a cron-job.org job ID.

### `historyItem(int $jobId, string $identifier): array`

Fetch detailed headers, body and timing for one history identifier.

### `syncWebCron(?string $url = null, string $cronExpr = '* * * * *', array $options = []): array`

Find an existing job pointing to the same URL or create one automatically.

### `request(string $method, string $path, array $body = []): array`

Execute an authenticated HTTPS request against `https://api.cron-job.org`.

### `static configure(array $options = []): array`

Configure PHWK runtime settings cleanly (merges with defaults and persists toggleable metadata when needed).

### `static defaultWebCronRoute(): string`

Resolve the default project-scoped Web Cron route (`/{PHCO::pre()}phwk/cron`).

### `static config(): array`

Return effective runtime configuration (merged with persisted DevTools settings).

### `static enableOnRequest(bool $enabled = true): void`

Toggle automatic Execute-by-Request execution cleanly.

### `static boot(): void`

Register PHWK shutdown hook for automatic Execute-by-Request on web traffic (skips CLI).

### `static resolveDbPath(): string`

Return resolved `.mystack/console.sqlite` path.

### `static db(): \PDO`

Open unified SQLite connection in WAL mode with backward-compatible column upgrades.

### `static disconnect(): void`

Close cached SQLite handle cleanly (useful during CLI cleanup/tests).

### `static register(string $name, callable $handler): void`

Register a named worker handler so jobs can be queued cleanly without serializing closures.

### `static before(callable $hook): void`

Register a lifecycle hook run before each job executes.

### `static after(callable $hook): void`

Register a lifecycle hook run after each job succeeds.

### `static onFailed(callable $hook): void`

Register a lifecycle hook invoked when a job fails or moves to dead-letter.

### `static push(string|array $job, array $payload = [], array $options = []): int`

Queue a background job into `.mystack/console.sqlite` and return its numeric Job ID.

### `static later(int $delaySeconds, string|array $job, array $payload = [], array $options = []): int`

Schedule a job after `$delaySeconds` delay.

### `static async(string|array $job, array $payload = [], array $options = []): int`

Alias of `PHWK::push()` for intuitive async dispatch.

### `static defer(callable $callback, array $payload = []): void`

Defer an in-memory closure/callback to execute right after the HTTP response finishes.

### `static chain(array $steps, array $options = []): array`

Queue sequential chained jobs so Step N+1 dispatches cleanly after Step N succeeds.

### `static batch(array $jobs, array $options = []): array`

Queue a tracked batch of jobs with progress counters and optional `then` completion job.

### `static ai(string|array $promptOrSpec, array $options = []): int`

Queue an asynchronous AI request (supports offline `PHAI::local()` or `PHAI::cluster()`) without blocking HTTP users.

### `static webhook(string $url, array $payload = [], array $options = []): int`

Queue an SSRF-safe HTTPS webhook delivery with automatic retries.

### `static mail(string $from, string $name, mixed $to, mixed $cc, mixed $bcc, string $subject, string $message, int $delay = 0, int $tries = 3): array`

Queue an SMTP email via `PHEM::queue()` on the unified `.mystack/console.sqlite` queue.

### `static cron(string $name, string $expression, string|array|callable $handler, array $options = []): PHWK_Schedule`

Register a fluent PHP cron schedule (`* * * * *`, 5-field cron, `@hourly`, `@daily`, `@every:60`).

### `static every(string $name, int $seconds, string|array|callable $handler, array $options = []): PHWK_Schedule`

Register a fluent interval schedule running every `$seconds` seconds.

### `static updateMemoryScheduleMeta(string $name, array $patch): void`

Update in-memory schedule metadata cleanly from `PHWK_Schedule`.

### `static persistMemorySchedule(string $name): bool`

Persist a named in-memory schedule into `.mystack/console.sqlite` if its handler is serializable (`php` / `url` / `cli`).

### `static saveSchedule(string $name, string $expression, string $target, array $options = []): array`

Persist or update a cron schedule inside `.mystack/console.sqlite` (`schedules` table).

### `static removeSchedule(string $name): bool`

Remove a persisted cron schedule by name.

### `static listSchedules(): array`

List both persisted SQLite schedules and runtime-registered PHP schedules.

### `static cronDue(string $expression, int $lastRun, ?int $now = null, ?string $tz = null): bool`

Evaluate Cron expression due status cleanly.

### `static runSchedules(bool $force = false, int $timeout = 300, string $triggerSource = 'cron', string $onlyName = ''): array`

Run all due persisted + runtime cron schedules atomically with overlap protection.

### `static reclaimStale(int $timeoutSeconds = 900): int`

Reclaim stale running jobs whose reservation exceeded `$timeoutSeconds`.

### `static tick(array $options = []): array`

Execute one bounded pass of due schedules + pending queued jobs cleanly.

### `static work(array $options = []): array`

Run a dedicated background worker loop (`--once` or `--daemon` mode) with heartbeat & safety caps.

### `static webCron(string $route = '', array $options = []): void`

Configure & register an explicit Web Cron URL endpoint (`/cron`, `/{PHCO::pre()}phwk/cron`, etc.).

### `static registerRoutes(): int`

Auto-mount configured Web Cron URL during `PHRO::listen()` when Web Cron is enabled and a secret exists.

### `static handleWebCron(array $options = []): array`

Handle an incoming HTTP Web Cron trigger (`?key=...` or `Authorization: Bearer ...` or `X-PHWK-Key`).

### `static secret(?string $newSecret = null, bool $regenerate = false): string`

Get, set, or cryptographically generate the Web Cron secret key (stored in `.mystack/console.sqlite`).

### `static webCronUrl(?string $baseUrl = null): string`

Return full ready-to-call Web Cron URL for external services like `cron-job.org`.

### `static onShutdown(): void`

Execute-by-Request shutdown handler: runs non-blocking after response flush on HTTP requests when work exists.

### `static cronJobOrg(?string $apiKey = null): PHWK_CronJobOrg`

Get the `cron-job.org` REST API client bound to saved or provided API key.

### `static saveCronJobOrgKey(string $apiKey): bool`

Persist the `cron-job.org` API key in `.mystack/console.sqlite` (never logged).

### `static getCronJobOrgKey(): string`

Retrieve stored `cron-job.org` API key (decrypting automatically if encrypted).

### `static hasCronJobOrgKey(): bool`

Check whether a cron-job.org API key is saved without exposing it.

### `static systemCronCommand(string $mode = 'crontab'): string`

Generate copy-ready System Cron (crontab, systemd timer, or Windows schtasks) commands.

### `static status(?int $jobId = null): array`

Query aggregate queue/schedule/worker status OR one specific Job ID + result.

### `static result(int $jobId): ?array`

Return stored execution result & timing for a completed/failed job ID.

### `static batchStatus(string $batchId): ?array`

Return tracked batch progress (0..100%) and summary.

### `static counts(): array`

Return status counts (`pending`, `running`, `completed`, `failed`).

### `static retry(int|string $idOrAll = 'all'): int`

Retry one failed job ID or `'all'` failed jobs.

### `static forget(int $jobId): bool`

Delete one job row and its stored result cleanly.

### `static flush(string $scope = 'finished'): int`

Flush finished/failed/completed/runs/all job history safely.

### `static listJobs(string $status = '', int $limit = 50, string $queue = ''): array`

List queued jobs filtered by status or queue.

### `static listWorkers(bool $onlyActive = false): array`

List dedicated worker instances and heartbeats (optionally only active within 120s).

### `static listRuns(int $limit = 50, string $kind = ''): array`

List recent job and cron execution history rows.

### `static studioHandler(array $input): array`

Dispatch authenticated DevTools `phwk_*` actions cleanly.

### `static studioMarkup(string $dataUrl = ''): string`

Render DevTools `Worker` tab HTML markup.

### `static studioCss(): string`

Render scoped DevTools `Worker` CSS.

### `static studioScript(string $dataUrl = ''): string`

Render DevTools `Worker` JS controller.

### `static handle(array $input): array`

See executable source and call sites for the behavioral contract.

### `static markup(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.

### `static css(): string`

See executable source and call sites for the behavioral contract.

### `static script(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.


Generated by `mystack docs:build`; do not hand-edit.

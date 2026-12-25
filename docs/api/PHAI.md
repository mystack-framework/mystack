# PHAI API

Source: `library/PHAI.php`  
SHA-256: `161c7fde0fffe80ff2fef4723e8c654b4ed2fec7dfe85980725b474c3245341f`

Classes: `PHAI`, `PhaiBuilder`, `PhaiMemory`, `PHAI_AI`, `PHAI_Local`, `PHAI_Studio`

## Public methods

### `static setAccounts(array $accounts)`

Sets AI provider accounts.

### `static addAccount(string $provider, string|array $config): void`

Adds a single provider account or OpenAI-compatible custom endpoint.

### `static setPriority(array $priority)`

Sets AI provider priority order.

### `static setModels(array $models)`

Sets AI models for providers.

### `static setTimeout(int $seconds)`

Sets the default timeout for AI requests.

### `static setCooldown(int $seconds): void`

Sets cooldown duration (seconds) for rate-limited/failing accounts in PHLS/memory.

### `static setFallback(mixed $fallback): void`

Sets a graceful fallback text or callable returned when all providers fail.

### `static getModels(?string $provider = null)`

Gets models for a specific provider, or all provider models when omitted.

### `static clearCooldowns(): void`

Clears any cached provider/account rate-limit cooldowns.

### `static registerBridgeProcess($key, $process, $pipes)`

Registers a bridge process and its pipes.

### `static getBridgeProcess($key)`

Gets a registered bridge process.

### `static cleanup()`

Cleans up all registered bridge processes.

### `static serve(string $prefix = "/v1", ?string $apiKey = null)`

AI API SERVE (Universal Compatibility Bridge)

### `static clusterAPI(string $path = "/v1/chat/completions", ?string $apiKey = null)`

See executable source and call sites for the behavioral contract.

### `static isAccountInCooldown(string $provider, string $apiKey, string $baseUrl = ''): bool`

See executable source and call sites for the behavioral contract.

### `static markAccountCooldown(string $provider, string $apiKey, string $baseUrl = '', ?int $seconds = null): void`

See executable source and call sites for the behavioral contract.

### `static cluster(mixed $input, array $options = [])`

See executable source and call sites for the behavioral contract.

### `static useLocalFallback(bool $enabled = true, string $namespace = 'default'): void`

Enables or disables automatic local PHAI_Local engine fallback when external AI providers fail or are unconfigured.

### `static local(string $namespace = 'default', ?string $dbPath = null): PHAI_Local`

Returns an independent offline local AI/NLP/ML engine instance (zero external LLM, zero heavy hardware).

### `static localWidget(array $options = []): string`

Render a customizable, multi-usage offline AI widget (Chat, RAG, KG, Summarize, Analyze)

### `static localRoutes(string $prefix = '/ai', array $options = []): void`

Register customizable, multi-usage PHAI_Local routes (UI + /ask + /feedback + /reset + /stats)

### `static chat(mixed $messages, array $options = []): array`

Direct chat completion helper returning the full response payload.

### `static stream(mixed $input, callable $onDelta, array $options = []): array`

Real-time token streaming helper across OpenAI-compatible SSE, Anthropic & Gemini (falls back cleanly to chunked cluster/local output).

### `static embed(string|array $input, array $options = []): array`

Generate dense normalized vector embeddings offline (PHAI_Local 64-dim LSA/TF-IDF) or via cloud Embeddings API.

### `static cosineSimilarity(array $a, array $b): float`

See executable source and call sites for the behavioral contract.

### `static ask(mixed $input, array $options = []): string`

Direct text prompt helper returning assistant text (or fallback string on failure).

### `static json(mixed $input, array $options = []): ?array`

Structured JSON helper that parses JSON object/array from the model response.

### `static getInstance(): PHAI`

See executable source and call sites for the behavioral contract.

### `static registeredMcp(): array`

Return read-only snapshot of registered MCP tools, prompts, resources & aliases.

### `static routes(string $path = "/mcp")`

See executable source and call sites for the behavioral contract.

### `static tool(string $name, string $description, array|callable $schema = [], mixed $handler = null): PhaiBuilder`

See executable source and call sites for the behavioral contract.

### `static prompt(string $name, string $description = '', array $arguments = [], mixed $handler = null): PhaiBuilder`

See executable source and call sites for the behavioral contract.

### `static resource(string $uri, string $name, string $description, mixed $handler): PhaiBuilder`

See executable source and call sites for the behavioral contract.

### `static resourceTemplate(string $uriTemplate, string $name, string $description, mixed $handler): PhaiBuilder`

See executable source and call sites for the behavioral contract.

### `static alias(string $customAlias, string $targetMethod)`

See executable source and call sites for the behavioral contract.

### `static middleware(callable $middleware)`

See executable source and call sites for the behavioral contract.

### `handleRequest($data)`

See executable source and call sites for the behavioral contract.

### `static isSafeRemoteUrl(string $url, bool $allowPrivate = false, array $allowedHosts = []): bool`

See executable source and call sites for the behavioral contract.

### `static bridge(string $target, string $method, array $params = [], $options = [])`

See executable source and call sites for the behavioral contract.

### `static studioHandler(array $input = []): array`

Handle DevTools AI Studio AJAX actions (phai_*). Debug-mode protected.

### `static studioMarkup(string $dataUrl = ''): string`

Render the Neuro-Symbolic AI Studio HTML UI for DevTools AI tab.

### `static studioCss(): string`

Return scoped CSS for the DevTools AI Studio workspace.

### `static studioScript(string $dataUrl = ''): string`

Return self-contained JS controller for the DevTools AI Studio workspace.

### `__construct(array &$reference)`

See executable source and call sites for the behavioral contract.

### `middleware(callable $callback): self`

See executable source and call sites for the behavioral contract.

### `retries(int $amount): self`

See executable source and call sites for the behavioral contract.

### `set(string $key, $value, ?int $expiration = null, array $tags = [])`

See executable source and call sites for the behavioral contract.

### `remove(string $key)`

See executable source and call sites for the behavioral contract.

### `static call(string $provider, mixed $input, string $apiKey, array $options = [])`

See executable source and call sites for the behavioral contract.

### `static defaultModelsFor($p): array`

See executable source and call sites for the behavioral contract.

### `static streamCall(string $provider, mixed $input, string $apiKey, callable $onDelta, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `static embedCall(string $provider, string|array $input, string $apiKey, array $options = []): array`

See executable source and call sites for the behavioral contract.

### `__construct(string $namespace = 'default', ?string $dbPath = null)`

See executable source and call sites for the behavioral contract.

### `reset(): self`

See executable source and call sites for the behavioral contract.

### `static normalizeDigits(string $text): string`

See executable source and call sites for the behavioral contract.

### `static fstNormalize(string $text): string`

See executable source and call sites for the behavioral contract.

### `static languageRegistry(): array`

Return tiered Top 100+ language registry metadata supported across PHAI_Local.

### `static foldLatinDiacritics(string $text): string`

See executable source and call sites for the behavioral contract.

### `static normalizeText(string $text): string`

See executable source and call sites for the behavioral contract.

### `static jaroWinkler(string $a, string $b): float`

See executable source and call sites for the behavioral contract.

### `static damerauLevenshtein(string $a, string $b): int`

See executable source and call sites for the behavioral contract.

### `static lcsSimilarity(string $a, string $b): float`

See executable source and call sites for the behavioral contract.

### `static phoneticKey(string $word): string`

Soundex + Metaphone-style Latin & Banglish phonetic root folding.

### `static detectLanguageInfo(string $text): array`

See executable source and call sites for the behavioral contract.

### `static sentences(string $text): array`

See executable source and call sites for the behavioral contract.

### `static tokenize(string $text): array`

See executable source and call sites for the behavioral contract.

### `static splitCompoundWord(string $word): array`

Split joined compound words (camelCase, snake/kebab, or joined Banglish/English/Bengali stems)

### `static parseNegationScope(string $text): array`

Parse negation, contrast, and exclusion scopes in Bengali, Banglish, and English.

### `static stemToken(string $tok): string`

See executable source and call sites for the behavioral contract.

### `addPattern(string $pattern, string $target, string $category = 'trigger', array $payload = []): self`

See executable source and call sites for the behavioral contract.

### `addPatterns(array $items): self`

See executable source and call sites for the behavioral contract.

### `ahoCorasickScan(string $text): array`

Multi-pattern Aho-Corasick scan in O(n + m + z) verifying word boundaries.

### `addSynonyms(array $groups): self`

See executable source and call sites for the behavioral contract.

### `train(array $dataset, bool $retrainModel = true): self`

See executable source and call sites for the behavioral contract.

### `addExample(string $label, string $text, bool $retrainModel = true): self`

See executable source and call sites for the behavioral contract.

### `feedback(string $text, string $correctLabel, bool $incremental = true): self`

See executable source and call sites for the behavioral contract.

### `learnIncremental(string $text, string $label): self`

Online Passive-Aggressive (PA-I) incremental update without full dataset retrain.

### `reviewQueue(string $status = 'pending', int $limit = 50): array`

List ambiguous/unknown queries queued for Active Learning review.

### `resolveReview(int $id, string $correctLabel, bool $learn = true): bool`

Resolve a queued Active Learning item and optionally apply incremental learning.

### `embedVector(string $text): array`

Public offline 64-dim dense normalized embedding vector for semantic similarity & search.

### `trainBpeFromCorpus(int $maxMerges = 80): array`

Unsupervised Byte-Pair Encoding (BPE) subword learner trained purely on the namespace corpus.

### `bpeSegment(string $word): array`

Segment an unseen or compound word using corpus-learned BPE merges.

### `discoverTopics(array $unlabeledTexts = [], int $k = 0): array`

Unsupervised Intent & Topic Discovery via Spherical K-Means over embeddings + TF-IDF keyword labeling.

### `recordExpertFeedback(string $expert, float $reward): array`

Record Contextual Bandit (UCB1) reward for an answer expert ('intent', 'knowledge_graph', 'knowledge', 'pcfg_synthesis', 'episodic_memory').

### `getBanditStats(): array`

See executable source and call sites for the behavioral contract.

### `induceTemplatesFromDocs(): array`

Induce natural-language sentence templates per predicate directly from uploaded documents.

### `autoTuneThreshold(): float`

Automatically sweep confidence thresholds on namespace samples to maximize F1 and store optimal_threshold.

### `getOptimalThreshold(): float`

See executable source and call sites for the behavioral contract.

### `consolidate(int $maxEpisodicAgeDays = 7, bool $autoTrainTopics = false): array`

Autonomous "Sleep" Memory Consolidation:

### `static scheduleConsolidation(string $cron = '0 3 * * *', string $namespace = 'default'): bool`

Schedule periodic autonomous memory consolidation via PHWK cron when available.

### `fit(): self`

See executable source and call sites for the behavioral contract.

### `predict(string $text, float $threshold = self::SAFETY_THRESHOLD, bool $withTrace = false): array`

Execute strict 5-layer neuro-symbolic inference with Layer 4 anti-hallucination safety lock (>= 0.85).

### `posTag(string $text): array`

Lightweight HMM + Viterbi Sequence POS Tagger across Unicode scripts.

### `addEntity(string $name, array $valuesOrAliases, string $mode = 'fuzzy'): self`

See executable source and call sites for the behavioral contract.

### `extractEntities(string $text): array`

See executable source and call sites for the behavioral contract.

### `analyze(string $text): array`

See executable source and call sites for the behavioral contract.

### `extractRelations(string $text): array`

Extract structured (subject, predicate, object) relation triples from natural EN/BN/Banglish text.

### `setPersona(array|string $persona): self`

Configure a runtime persona for PHAI_Local responses in the current namespace.

### `getPersona(): array`

See executable source and call sites for the behavioral contract.

### `setCognitiveConfig(array $options): self`

Configure default-ON cognitive & affective engines (emotion, preferences, decision, decoder, situation, deep_analysis).

### `getCognitiveConfig(): array`

See executable source and call sites for the behavioral contract.

### `static analyzeEmotion(string $text): array`

Analyze multi-axis affect (joy, love, anger, hurt/oviman, sadness, calm) and PAD scores without hardcoded replies.

### `updateEmotionalState(string $sessionId, string $message): array`

Update & persist decaying emotional state for a session.

### `getEmotionalState(string $sessionId = 'default'): array`

See executable source and call sites for the behavioral contract.

### `learnPreferences(string $sessionId, string $message): array`

Dynamically learn user/project likes & dislikes from natural text into persistent memory.

### `getPreferences(string $sessionId = 'default'): array`

See executable source and call sites for the behavioral contract.

### `getSituationalContext(string $sessionId = 'default'): array`

Situational & real-time environmental context (time-of-day, timezone, session turn, emotion, web status).

### `intelligentDecode(string $text): array`

Intelligent multilingual, structural & noisy-token decoder (character n-gram + phonetic + script detection).

### `evaluateEthicsAndValues(string $proposition, string $sessionId = 'default'): array`

Evaluate good/bad, right/wrong, safety, and multi-criteria decisions without hardcoded answers.

### `makeDecision(string $query, string $sessionId = 'default'): array`

Multi-criteria decision maker comparing options ("A vs B", "should I ...") using utility, ethics, KG & preferences.

### `deepAnalyze(string $topicOrInput, string $sessionId = 'default'): array`

Multi-dimensional Deep Analysis Engine (KG + FTS5 + PPMI associations + AST + Risk/Value + Real-Time Web).

### `addLogicRule(string $antecedent, string $consequent): self`

Register a deterministic Horn-clause / causal logic rule ("if A then B" / "A => B") for multi-hop inference.

### `inferLogic(string $premise, int $maxHops = 5): array`

Forward-chaining multi-step logical inference (up to 5 hops) over registered rules & KG triples.

### `planGoal(string $goal, string $sessionId = 'default'): array`

Autonomous Goal & Multi-Step Task Planner (decomposes goal into ordered executable steps).

### `setInstructions(string|array $instructions): self`

Set natural-language or structured system instructions that govern reply() rules, format, length, and guards.

### `getInstructions(): array`

See executable source and call sites for the behavioral contract.

### `setFallbackNamespace(?string $namespace): self`

Configure an optional shared fallback namespace (e.g. 'global') used when the current namespace has no confident answer.

### `getFallbackNamespace(): ?string`

See executable source and call sites for the behavioral contract.

### `setAutoFallback(bool $enabled = true): self`

See executable source and call sites for the behavioral contract.

### `setFactMemory(string $sessionId, string $key, mixed $value): void`

See executable source and call sites for the behavioral contract.

### `getFactMemory(string $sessionId): array`

See executable source and call sites for the behavioral contract.

### `rememberEpisode(string $sessionId, string $role, string $content, array $entities = []): void`

See executable source and call sites for the behavioral contract.

### `resolveCoreferences(string $text, string $sessionId): string`

See executable source and call sites for the behavioral contract.

### `recallEpisodic(string $sessionId, string $query, int $limit = 4): array`

See executable source and call sites for the behavioral contract.

### `ingestLongDocument(string $title, string $text, string $sessionId = 'global', int $chunkWords = 180): int`

See executable source and call sites for the behavioral contract.

### `registerTool(string $name, array $schema, callable $handler): self`

See executable source and call sites for the behavioral contract.

### `saveAction(string $name, string $kind, array $config): self`

See executable source and call sites for the behavioral contract.

### `listActions(): array`

See executable source and call sites for the behavioral contract.

### `deleteAction(string $name): int`

See executable source and call sites for the behavioral contract.

### `listRegisteredTools(): array`

See executable source and call sites for the behavioral contract.

### `executeDynamicTool(string $name, array $slots = [], string $rawText = ''): array`

Execute either a runtime PHP registeredTool() or a persisted dynamic_actions rule (db_lookup/mcp/api/framework).

### `invokeTool(string $name, array $args = []): array`

See executable source and call sites for the behavioral contract.

### `configureBridge(array $options): self`

See executable source and call sites for the behavioral contract.

### `callMcp(string $target, string $method, array $params = [], array $options = []): array`

See executable source and call sites for the behavioral contract.

### `callApi(string $endpoint, array $payload = [], string $method = 'POST', array $options = []): array`

See executable source and call sites for the behavioral contract.

### `callFramework(string $capability, array $args = []): array`

Invoke safe read/compute MyStack framework helpers via strict capability allowlist.

### `setWebAccess(bool $enabled = true, array $options = []): self`

Enable or configure autonomous SSRF-safe Web Search & URL Scraping for this namespace.

### `getWebAccess(): array`

See executable source and call sites for the behavioral contract.

### `fetchWebPage(string $url, array $options = []): array`

SSRF-safe HTTPS web page fetcher & HTML-to-clean-text scraper.

### `learnFromUrl(string $url, array $options = []): array`

Scrape a public HTTPS URL and immediately index it into Hybrid RAG + Auto-Mined KG.

### `webSearch(string $query, int $limit = 4, array $options = []): array`

Zero-API-key SSRF-safe Web Search using public DuckDuckGo Instant Answer & Wikipedia REST APIs.

### `static renderTemplate(string $template, array $vars, bool $htmlEscape = false): string`

Render template placeholders: supports {{var}}, {var}, {$var}, {{$var}}, plus {{var|fallback}} / {$var|fallback}.

### `trainIntent(string $label, array $examples, string|array $responses = [], array $options = []): self`

See executable source and call sites for the behavioral contract.

### `think(string $query, string $sessionId = 'default', array $vars = []): array`

Multi-step Neuro-Symbolic Thinking Engine:

### `reply(string $message, string $sessionId = 'default', array $vars = [], float $threshold = self::SAFETY_THRESHOLD): array`

See executable source and call sites for the behavioral contract.

### `chatRespond(string $message, array $options = []): ?array`

See executable source and call sites for the behavioral contract.

### `addFact(string $subject, string $predicate, string $object, array $meta = []): self`

See executable source and call sites for the behavioral contract.

### `addFacts(array $triples): self`

See executable source and call sites for the behavioral contract.

### `queryFacts(string $query, array $extraNegated = []): array`

See executable source and call sites for the behavioral contract.

### `addGrammarRule(string $lhs, array $rhs, float $weight = 1.0): self`

See executable source and call sites for the behavioral contract.

### `trainText(string $corpus, int $maxOrder = 4): self`

See executable source and call sites for the behavioral contract.

### `generate(string $seed = '', array $options = []): string`

Modified Kneser-Ney (4->3->2->1) + Beam Search (width=5) + POS grammatical constraint generator.

### `generateWithTrace(string $seed = '', array $options = []): array`

Modified Kneser-Ney + Beam Search (width=5) generator with optional candidate & step trace.

### `brainstorm(string $topic, array $options = []): array`

Divergent Brainstorming & Conceptual Blending Engine (PPMI-64 + KG + FTS5 + Preferences + Web).

### `composeCreative(string $prompt, array $options = []): array`

Multi-Format Creative Composer with Novelty + Coherence + Preference Ranking.

### `extractAndStoreAutoFacts(string $title, string $content): int`

Automatically extract (Subject, Predicate, Object) KG triples from uploaded documents or articles.

### `addKnowledge(string $title, string $content, array $meta = [], bool $autoMine = true): int`

See executable source and call sites for the behavioral contract.

### `searchKnowledge(string $query, int $limit = 3): array`

See executable source and call sites for the behavioral contract.

### `askKnowledge(string $question): ?array`

See executable source and call sites for the behavioral contract.

### `static analyzePhpAst(string $code): array`

Parses PHP code into a structured Token-AST summary with cyclomatic complexity and static security findings.

### `evolveFormula(array $points, array $options = []): array`

AlphaEvolve Symbolic Regression: evolves expression trees via Genetic Programming,

### `evolveParams(array $paramSpace, callable $fitnessFn, array $options = []): array`

AlphaEvolve Parameter & Heuristic Optimizer against any deterministic fitness callback.

### `evolveModel(array $validationSamples = [], array $options = []): array`

Self-Evolving PHAI_Local threshold & calibration optimizer using validation samples.

### `summarize(string $text, int $maxSentences = 3): string`

See executable source and call sites for the behavioral contract.

### `evaluate(array $testSamples, float $threshold = self::SAFETY_THRESHOLD): array`

See executable source and call sites for the behavioral contract.

### `crossValidate(int $folds = 5, float $threshold = self::SAFETY_THRESHOLD): array`

See executable source and call sites for the behavioral contract.

### `stats(): array`

See executable source and call sites for the behavioral contract.

### `inspectPipeline(string $text, string $sessionId = 'default', float $threshold = self::SAFETY_THRESHOLD, bool $recordMemory = false): array`

Full 5-layer Neuro-Symbolic pipeline trace + Layer 5 dry-run/reply inspection for visualization & debugging.

### `static listNamespaces(?string $dbPath = null, ?string $activeNs = null): array`

List all namespaces stored inside the unified .mystack/phai-model.sqlite model DB.

### `studioList(string $kind, string $search = '', int $limit = 60, int $offset = 0): array`

Query & paginate namespace records for Studio Data Browser.

### `studioDeleteItem(string $kind, string $key): array`

Delete a single record from a namespace table and keep classifier/FTS indexes synchronized.

### `studioExport(): array`

Export complete namespace training bundle & memory as portable JSON-serializable array.

### `studioReset(string $scope = 'all'): array`

Reset entire namespace or targeted memory scope cleanly.

### `static handle(array $input = []): array`

See executable source and call sites for the behavioral contract.

### `static markup(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.

### `static css(): string`

See executable source and call sites for the behavioral contract.

### `static script(string $dataUrl = ''): string`

See executable source and call sites for the behavioral contract.


Generated by `mystack docs:build`; do not hand-edit.

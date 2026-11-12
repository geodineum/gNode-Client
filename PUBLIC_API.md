# gNode-Client — Public API

> **Generated — do not edit by hand.** Regenerate with `php scripts/gen-public-api.php`.
> The complete callable contract of `gNodeClient` plus the supporting public types.
> Methods marked _premium_ are real and callable, but return a `premium: true`
> response until their Chapter-2 extension is installed. [`CONTRACT.md`](CONTRACT.md)
> is the authoritative prose; where the two differ, the code (and this index) win.

## Client — the gNode wire surface

### `gNodeClient`
<sub>`src/gNodeClient.php`</sub>

- `forSite(string $siteId, string $environment = 'production', array $overrides = []): self` — Create a production client for a specific site
- `fromEnvironment(array $overrides = []): self` — Create a production client using only environment variables
- `getComputeStream(): string` — Get the compute stream name for the current site/environment
- `getHealthStream(): string` — Get the health stream name for reporting metrics to the daemon
- `getBroadcastStream(): string` — Get the broadcast stream name for pub-sub messaging
- `postToGeodineum(string $messageType, array $data): ?string` — Post a message to the Geodineum orchestration stream
- `ensureConsumerGroups(): array` — Ensure consumer groups exist for the site's streams
- `getStreamStatus(): array` — Get status information about this client's streams
- `relay(string $target, string $command, array $parameters = [], ?int $timeoutMs = null): ?array` — Send one command to a named service through the relay and wait for its answer
- `getCommsStream(): string` — Get the comms stream key for this site
- `queueCommsMessage( string $type, array $sender, array $content, array $metadata = [], int $priority = 3, array $channels = ['email'], ?array $to = null ): string|false` — Queue a message to the comms stream for gNode-COMMS to process
- `queueAddressedMessage( string $type, array $to, array $content, array $metadata = [], int $priority = 3 ): string|false` — Queue a message for ONE person: gNode-COMMS sends it by email to that address only,
- `queueContactForm( string $name, string $email, string $subject, string $message, array $metadata = [] ): string|false` — Queue a contact form submission to the comms stream
- `isConnected(): bool` — Check if connected to storage
- `getStorage(): StorageInterface` — Get the storage interface for direct access
- `ping()` — Ping the daemon to check connectivity
- `getEnvironment(): string` — Get the current environment (DTAP)
- `luaGet(string $key)` — Get value using FCALL (GNODE_CACHE_GET)
- `luaSet(string $key, $value, ?int $ttl = null, ?string $mode = null): bool` — Set value using FCALL (GNODE_CACHE_SET)
- `luaDel(string $key): bool` — Delete value using FCALL (GNODE_CACHE_DEL)
- `luaExists(string $key): bool` — Check if key exists using FCALL (GNODE_CACHE_EXISTS)
- `luaIncrBy(string $key, int $by = 1): int` — Increment key value using FCALL (GNODE_CACHE_INCR)
- `luaDecrBy(string $key, int $by = 1): int` — Decrement key value using FCALL (GNODE_CACHE_DECR)
- `luaHSet(string $key, string $field, $value): bool` — Set hash field using FCALL (GNODE_HASH_HSET)
- `luaHGet(string $key, string $field)` — Get hash field using FCALL (GNODE_HASH_HGET)
- `luaHGetAll(string $key): array` — Get all hash fields using FCALL (GNODE_HASH_HGETALL)
- `keys(string $pattern, int $limit = 1000): array` — Get keys matching pattern using FCALL (GNODE_KEYS_PATTERN)
- `fcall(string $function, array $keys, array $args)` — Call a registered Lua function
- `publish(string $channel, string $message): int` — Publish message to a channel
- `batchCacheGet(array $keys, ?string $group = null): array` — Batch cache GET operations
- `batchCacheSet(array $data, int $ttl = 0, ?string $group = null): bool` — Batch cache SET operations
- `batchCacheDel(array $keys, ?string $group = null): int` — Batch cache DELETE operations
- `executeBatch(array $commands): array` — Execute batch of commands
- `checkRateLimit(string $operation, int $limit = 100, int $window = 60, array $metadata = []): array` — Check rate limit using GNODE_SERVICE_RATE_LIMIT Lua function
- `getCacheStats(): array` — Get cache statistics
- `invalidateCache(?string $pattern = null): int` — Invalidate cache
- `geometricDiscover(array $requirements, int $limit = 10, string $layer = '3'): array` — Discover services on the one topology by the words of their declaration
- `query(array $query): array` — One discovery, as Query::build() shapes it
- `discoverRange(array $criteria, string $layer = '3'): array` — Discover services using range query operators
- `getCapabilityDimensions(string $shape = 'daemon'): array` — Get registered capability dimensions
- `getTopology(): array` — The constellation grouped by layer: {services, nodes, components, placements}
- `getTopologyNamespace(): string` — The constellation this client reads and registers in
- `getBundle(bool $decompress = true)` — Get entire site bundle
- `getBundled(string $key, bool $decompress = true)` — Get a specific manifest bundle by key (instant key-based retrieval)
- `invalidateBundle(): bool` — Invalidate the full site bundle
- `invalidateManifestBundle(string $manifestId): bool` — Invalidate a specific manifest bundle
- `manifestSet(string $manifestId, array $manifest): array` — Create or update a bundle manifest definition
- `manifestGet(string $manifestId): ?array` — Retrieve a manifest definition
- `manifestDelete(string $manifestId): bool` — Delete a manifest definition
- `manifestList(): array` — List all manifests for this site
- `bundleBuildStatus(string $manifestId): array` — Check bundle build status for a manifest
- `assetStore(string $assetId, string $content, string $contentType = 'text/html', int $ttl = 0): array` — Store an asset for bundle assembly
- `assetGet(string $assetId): ?array` — Retrieve an asset by ID
- `assetDelete(string $assetId): bool` — Delete an asset
- `assetList(?string $contentType = null): array` — List assets for this site
- `featureSet(string $featureName, bool $enabled = true, int $rolloutPercentage = 100, string $description = '', array $targetingRules = []): array`
- `featureEvaluate(string $featureName, string $userId, array $userContext = []): array`
- `featureList(): array`
- `featureDelete(string $featureName): bool`
- `experimentCreate(string $experimentName, array $variants, string $description = ''): array`
- `experimentAssign(string $experimentName, string $userId): array`
- `experimentConvert(string $experimentName, string $userId, string $conversionType = 'default'): array`
- `experimentResults(string $experimentName): array`
- `sessionCreate(string $userId, int $ttl = 3600, array $data = []): array`
- `sessionGet(string $sessionId, bool $extend = true): ?array`
- `sessionUpdate(string $sessionId, array $data): bool`
- `sessionDestroy(string $sessionId): bool`
- `sessionListUser(string $userId): array`
- `traceStart(string $serviceName, string $operationName, float $sampleRate = 1.0, int $ttl = 3600): array`
- `traceSpanStart(string $traceId, string $parentSpanId, string $serviceName, string $operationName, int $ttl = 3600): array`
- `traceSpanEnd(string $traceId, string $spanId, string $status = 'ok', string $errorMessage = ''): array`
- `traceGet(string $traceId): array`
- `traceSearch(string $serviceName, string $startTime = '', string $endTime = '', int $limit = 20): array`
- `traceStats(): array`
- `traceSpanLog(string $traceId, string $spanId, string $message, string $level = 'info', int $ttl = 3600): array`
- `traceSpanTag(string $traceId, string $spanId, array $tags): array`
- `traceBaggageSet(string $traceId, string $key, string $value): array`
- `traceBaggageGet(string $traceId, string $key): ?string`
- `traceBaggageAll(string $traceId): array`
- `endpointRegister(string $serviceId, array $endpointDefinition): array`
- `endpointGet(string $endpointId): ?array`
- `endpointList(string $serviceId = ''): array`
- `endpointTranslate(string $sourceEndpointId, string $targetEndpointId, array $message, string $direction = 'inbound'): array`
- `endpointFind(string $path, string $method = ''): array`
- `endpointTranslateToInternal(string $endpointId, array $message): array`
- `endpointTranslateFromInternal(string $endpointId, array $message): array`
- `endpointDeregister(string $endpointId): bool`
- `endpointRegisterTranslationRule(string $sourceEndpoint, string $targetEndpoint, array $rule): array`
- `endpointGetSchema(): array`
- `parseFormat(string $formatName, string $formatVersion, array $message): array`
- `parseConvert(string $sourceFormat, string $sourceVersion, string $targetFormat, string $targetVersion, array $message): array`
- `parseRegisterFormat(array $formatDefinition): array`
- `parseListFormats(): array`
- `parseGetFormat(string $formatName, string $formatVersion = ''): ?array`
- `parseDetectFormat(string $message): array`
- `executeCommand(string $command, array $parameters = []): ?array` — Execute a generic command
- `templateFragment(string $templateId, string $content, array $dependencies = [], array $variables = [], ?int $ttl = null): array` — Store a template fragment with dependencies and variables
- `renderTemplate(string $templateId, array $variables = [], array $config = []): string` — Render a template with variables
- `getMoney(): \gCore\gNode\Money\MoneyClient` — Get the exact-decimal money client (gNode-MONEY, premium)
- `getStore(): \gCore\gNode\Store\StoreClient` — Get the STORE read-back client (Geodineum-STORE, through the relay)
- `getTemplateManager(): \gCore\gNode\Template\TemplateManager`

## Supporting types

### `BroadcastMessage`
<sub>`src/Broadcast/BroadcastMessage.php`</sub>

- `getMessage(): ?string` — Get message content (user-facing message)
- `getField(string $fieldName, $default = null)` — Get custom field value
- `hasField(string $fieldName): bool` — Check if message has a specific field
- `isStale(int $maxAgeMs, ?int $nowMs = null): bool` — Check if message age exceeds threshold
- `getAgeSeconds(?int $nowMs = null): float` — Get message age in seconds
- `matchesType($types): bool` — Check if message matches type filter
- `toArray(): array` — Convert to associative array
- `toJson(): string` — Convert to JSON string

### `BroadcastReader`
<sub>`src/Broadcast/BroadcastReader.php`</sub>

- `read(int $count = 100, int $blockMs = 0, ?string $typeFilter = null): array` — Read broadcast messages using ValKey function or direct XREAD
- `write(string $messageType, array $fields = []): string` — Write broadcast message using GNODE_BROADCAST_WRITE ValKey function
- `trim(int $retentionSeconds = 300): int` — Trim broadcast stream by retention time using GNODE_BROADCAST_TRIM
- `resetToNewMessages(): void` — Reset position to read only new messages (from now)
- `setPosition(string $messageId): void` — Set position to specific message ID
- `getPosition(): string` — Get current position (last-seen message ID)
- `getStatistics(): array` — Get reader statistics

### `HealthMetrics`
<sub>`src/Health/HealthMetrics.php`</sub>

- `isStale(int $now): bool` — Check if metrics are stale based on TTL
- `isHealthy(): bool` — Check if service is healthy based on load and error thresholds
- `calculateScore(): float` — Calculate composite score for ranking (lower is better)
- `toCompressedFormat(): array` — Convert to compressed message format for health stream
- `toArray(): array` — Convert to associative array (verbose format)
- `validate(): array` — Validate metrics values

### `HealthStreamWriter`
<sub>`src/Health/HealthStreamWriter.php`</sub>

- `publishMetrics(HealthMetrics $metrics): string` — Publish health metrics to the health stream

### `Money`
<sub>`src/Money/Money.php`</sub>

- `of(string $amount, string $currency): self`
- `ofMinor(int $minor, int $exponent, string $currency): self` — Integer minor units at a known exponent, for the one case where a
- `amount(): string` — The exact decimal string, exactly as it will go on the wire
- `currency(): string` — The 3-letter uppercase ISO 4217 code
- `equals(self $other): bool` — Same currency and same value, ignoring trailing zeros
- `isZero(): bool` — True when no digit is non-zero, so "-0.00" is zero
- `isNegative(): bool` — True for a value below zero; negative zero is not negative

### `MoneyClient`
<sub>`src/Money/MoneyClient.php`</sub>

- `parse(string $currency, ?string $value = null, ?int $minor = null): array` — Canonicalise one amount at its currency's precision
- `lines(string $currency, array $lines, array $options = []): array` — Reconcile invoice lines exactly
- `allocate(string $currency, string $amount, array $weights): array` — Split an amount by integer weights so the parts sum to it exactly
- `sum(string $currency, array $values, ?string $expected = null): array` — Sum exact decimal strings, optionally asserting the total
- `sumMatches(string $currency, array $values, string $expected): bool` — Convenience for the common question: do these amounts add up to that one?

### `ValKeyStorage`
<sub>`src/Storage/ValKeyStorage.php`</sub>

- `fcall(string $function, array $keys, array $args)`
- `fcallRo(string $function, array $keys, array $args)`
- `xAdd(string $key, string $id, array $fields): string` — Add a message to a stream

### `StoreClient`
<sub>`src/Store/StoreClient.php`</sub>

- `ping(): bool` — Whether STORE answers this caller at all (reach and placement, no adapter involved)
- `get(string $kind, string $idem, ?string $subject = null): ?array` — One record by its idem (`<c>:<site>:<kind>:<entry id>`), or null when it does not exist
- `list(string $kind, array $filter = []): array` — This caller's records of one kind, newest first (a `ts` tie by idem, descending)
- `payload(array $record): array` — A record's payload: the kept entry's fields. Fields STORE sealed are not here; they are


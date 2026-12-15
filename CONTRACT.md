# gNode-Client — Integration Contract

PHP client library for the gNode daemon over RESP3/ValKey, with FCALL-only operations, stream-based message queueing, and discovery on the one topology (declarations by name, queries by facet and axis range). PSR-4 namespace `gCore\gNode`, Composer-installable. Needs PHP 8.1 or newer (`array_is_list`, `string|false` return types), `ext-redis` and `ext-json`.

---

## 1. PROVIDES

Interfaces other components may rely on. Signatures and stream-key formats are exact; `{siteId}` and `{environment}` are substituted at runtime.

### 1.1 Entry point

| Symbol | Signature | Source |
|---|---|---|
| `gNodeClient` (class) | `gCore\gNode\gNodeClient implements gNodeClientInterface` (PSR-4) | `src/gNodeClient.php` |
| `forSite` (static factory) | `static forSite(string $siteId, string $environment='production', array $overrides=[]): self` — canonical factory | `src/gNodeClient.php` |

### 1.2 Cache (FCALL-backed)

| Method | Signature | Source |
|---|---|---|
| `luaGet` | `luaGet(string $key): mixed` (via `FCALL GNODE_CACHE_GET`) | `src/gNodeClient.php` |
| `luaSet` | `luaSet(string $key, mixed $value, ?int $ttl, ?string $mode): bool` (via `FCALL GNODE_CACHE_SET`) | `src/gNodeClient.php` |

### 1.3 FCALL surface

| Method | Signature | Source |
|---|---|---|
| `fcall` | `fcall(string $function, array $keys, array $args): mixed` — enforces allowlist `^(GNODE\|GCUBE\|COMMS\|GC\|GCORE_MGR_(CONFIG\|SECRETS))_[A-Z0-9_]+$` | `src/gNodeClient.php` |
| `ValKeyStorage::fcall` | `fcall(string $function, array $keys, array $args): mixed` — RESP3 `rawCommand FCALL [function] [numkeys] [keys...] [args...]` | `src/Storage/ValKeyStorage.php` |
| `ValKeyStorage::xAdd` | `xAdd(string $key, string $id, array $fields): string` (RESP3 XADD) | `src/Storage/ValKeyStorage.php` |

`fcall()` rejects any function name not matching the allowlist regex with `InvalidArgumentException` **before** any wire I/O (`src/gNodeClient.php`).

**Premium gate (one style).** `fcallDecode()` checks the function name against
`PREMIUM_FCALL_PREFIXES` before any wire I/O and returns the structured
premium-required shape `{error, premium: true, feature}` for Pro-extension
functions — a base install never puts a Pro function name on the wire:

| Prefixes | Extension | feature |
|---|---|---|
| `GNODE_FEATURE_*`, `GNODE_EXPERIMENT_*`, `GNODE_SESSION_*`, `GNODE_TRACE_*` | gNode-OBSERVE | `observability` |
| `GNODE_ENDPOINT_*` | gNode-BROKER | `endpoint_translation` |

The gNode-MONEY commands (`money_*`) are daemon commands, not FCALLs, and are not
gated client-side: without the extension the daemon's error surfaces as `MoneyException`.

The custom-topology methods `createCustomTopology`, `addTopologyDimension`, `addTopologyValues`,
`registerCustomEntity`, `discoverCustom`, `getCustomTopologySchema` and `listCustomEntities`
always return `{error, premium: true, feature: 'multi_topology'}` (gNode-TOPO) without touching
the wire; `discoverCustomPrecise` and `customTopologyDistance`/`Knn`/`Similarity` send the
`custom_topology_*` daemon commands.

Wrapper methods degrade per their signatures (`bool` → `false`, `?array`
getters may return the premium shape — branch on `['premium']`). The legacy
`registerEndpoint`/`getEndpoint`/`listEndpoints`/`findEndpoints`/
`translate*`/`deregisterEndpoint`/`getEndpointSchema`/`registerTranslationRule`
duals now delegate to the canonical `endpoint*` methods; their former raw
`getRedis()->rawCommand` path is gone, and `ValKeyStorage::getRedis()` now
**throws** `StorageException` (the raw connection bypassed this whole layer).

### 1.4 Comms (→ Geodineum-COMMS)

| Method | Signature | Source |
|---|---|---|
| `queueCommsMessage` | `queueCommsMessage(string $type, array $sender, array $content, array $metadata=[], int $priority=3, array $channels=['email'], ?array $to=null): string\|false` — XADD to comms stream; `to` (`{email,name}`) is the JSON `to` field, used by `queueAddressedMessage` | `src/gNodeClient.php` |
| `queueAddressedMessage` | `queueAddressedMessage(string $type, array $to, array $content, array $metadata=[], int $priority=3): string\|false` — XADD with `to` {email,name}: Geodineum-COMMS emails that one person only (types the site allows, under its daily cap); false unless `to` is one clean mailbox | `src/gNodeClient.php` |
| `queueContactForm` | `queueContactForm(string $name, string $email, string $subject, string $message, array $metadata=[]): string\|false` — convenience wrapper, XADD via `queueCommsMessage` | `src/gNodeClient.php` |
| `getCommsStream` | `getCommsStream(): string` → `{siteId}:gnode:comms:{environment}` | `src/gNodeClient.php` |
| `getCommsSettings` / `saveCommsSettings` / `deleteCommsSettings` | `getCommsSettings(): ?array`, `saveCommsSettings(array $settings): bool`, `deleteCommsSettings(): bool` — the site's channel configuration as plain JSON at `{siteId}:comms:config` (`site_id` and `channels` always present on save); save and delete then queue a control message `type='settings.reload'` (priority 5, no channels) so a running COMMS daemon drops its cached settings | `src/gNodeClient.php` |

### 1.5 Orchestration / registration (→ Geodineum)

| Method | Signature | Source |
|---|---|---|
| `postToGeodineum` | `postToGeodineum(string $messageType, array $data): ?string` — XADD to orchestration stream | `src/gNodeClient.php` |

### 1.6 Stream-key accessors

| Method | Returns | Source |
|---|---|---|
| `getComputeStream` | `{siteId}:gnode:unified:{environment}` (the unified stream the daemon listens on) | `src/gNodeClient.php` |
| `getHealthStream` | `{siteId}:gnode:health` (no environment or node suffix) | `src/gNodeClient.php` |
| `getBroadcastStream` | `{siteId}:gnode:broadcast:global` | `src/gNodeClient.php` |

### 1.7 Consumer groups & status

| Method | Signature | Source |
|---|---|---|
| `ensureConsumerGroups` | `ensureConsumerGroups(): array` — creates the `gnode-daemon` group on unified+health (`gnode-client` is retired: replies are read from `{siteId}:res:{id}`) | `src/gNodeClient.php` |
| `getStreamStatus` | `getStreamStatus(): array` — keys: `site_id, environment, node_id, streams, consumer_groups, connected, using_fallback` | `src/gNodeClient.php` |

### 1.8 Health publishing

| Method | Signature | Source |
|---|---|---|
| `HealthStreamWriter::publishMetrics` | `publishMetrics(HealthMetrics $metrics): string` — XADD to health stream (compressed field names) | `src/Health/HealthStreamWriter.php` |
| `HealthMetrics::toCompressedFormat` | `toCompressedFormat(): array` — fields `t='lu', si, l, cpu, mem, rq, lat, err, ts` | `src/Health/HealthMetrics.php` |

A self-reported load is a secondary signal: the daemon derives load itself, from reply latency against each provider's own baseline.

### 1.9 Broadcast reading

| Method | Signature | Source |
|---|---|---|
| `BroadcastReader::read` | `read(int $count=100, int $blockMs=0, ?string $typeFilter=null): BroadcastMessage[]` | `src/Broadcast/BroadcastReader.php` |
| `BroadcastReader::write` | `write(string $messageType, array $fields=[]): string` — XADD to the broadcast stream | `src/Broadcast/BroadcastReader.php` |
| `BroadcastReader::trim` / `resetPosition` / `resetToNewMessages` / `setPosition` / `getPosition` | `trim(int $retentionSeconds=300): int`; the reader's own position (no consumer group) | `src/Broadcast/BroadcastReader.php` |

### 1.10 Exact decimal money (→ gNode-MONEY)

| Method | Signature | Source |
|---|---|---|
| `gNodeClient::getMoney` | `getMoney(): MoneyClient` — lazily built, shares this client's transport | `src/gNodeClient.php` |
| `MoneyClient::parse` | `parse(string $currency, ?string $value=null, ?int $minor=null): array` → `money_parse` | `src/Money/MoneyClient.php` |
| `MoneyClient::lines` | `lines(string $currency, array $lines, array $options=[]): array` → `money_lines` | `src/Money/MoneyClient.php` |
| `MoneyClient::allocate` | `allocate(string $currency, string $amount, array $weights): array` → `money_allocate` | `src/Money/MoneyClient.php` |
| `MoneyClient::sum` | `sum(string $currency, array $values, ?string $expected=null): array` → `money_sum` | `src/Money/MoneyClient.php` |
| `MoneyClient::sumMatches` | `sumMatches(string $currency, array $values, string $expected): bool` | `src/Money/MoneyClient.php` |
| `Money::of` / `Money::ofMinor` | value object: an exact decimal string and its currency, **and no arithmetic** | `src/Money/Money.php` |

Arithmetic is performed by the daemon, in `g_math`'s decimal domain, because
PHP on this estate has neither `bcmath` nor `gmp` and a local division would
therefore be a float. Three behaviours are contractual rather than incidental:

- **Money fails closed.** `MoneyClient` refuses to call when the client is on
  its topology fallback, treats a `null` reply as an error, and treats a reply
  missing an expected key as an error. No path returns a default, a zero or a
  partially computed amount.
- **A line goes out typed or not at all.** `lines()` sends `unitPrice`,
  `vatRate` and `discountAmount` as strings and `quantity` as an int, and
  requires `unitPrice`, `quantity` and `vatRate`. Any other type, any other key
  (`description` is the caller's label and stays here) and any option other
  than `tie` (string), `strict_rate` (bool) and `expected_amount` (string) is a
  `MoneyException` before the daemon is asked. `allocate()` takes a weight as an
  int or a string of digits and refuses anything else rather than coercing it.
- **Replies are the provider's wire shape.** `lines()` output goes to the
  payment API unchanged; nothing in PHP re-formats an amount.
- **`Money` has no `add`/`multiply`/`round`.** That absence is the contract,
  and a test asserts it.

`Money::of` gates the *shape* of a value (one optional sign, digits, at most
one point, at most six fractional digits, no whitespace) and deliberately does
**not** know how many decimals a currency has. That table lives once, in the
daemon, and `parse()` is how a consumer asks it — which is why nothing in this
library or its consumers divides by 100.

### 1.10a STORE read-back (→ Geodineum-STORE, through the relay)

| Method | Signature / wire | Source |
|---|---|---|
| `gNodeClient::relay` | `relay(string $target, string $command, array $params = [], ?int $timeoutMs = null): ?array` → `XADD {siteId}:gnode:unified:<env> * t=c id=rl-<24 hex> c=<command> p=<params as a JSON object> ss=<siteId> sn=<nodeId> ts=<ms> _rt=<target>`, then polls `{siteId}:res:<id>` | `src/gNodeClient.php` |
| `gNodeClient::getStore` | `getStore(): StoreClient` — lazily built, shares this client's transport | `src/gNodeClient.php` |
| `StoreClient::ping` | `ping(): bool` → `ping` | `src/Store/StoreClient.php` |
| `StoreClient::get` | `get(string $kind, string $idem, ?string $subject = null): ?array` → `store_get {kind, idem, subject?}`; the record or `null` | `src/Store/StoreClient.php` |
| `StoreClient::list` | `list(string $kind, array $filter = []): array` → `store_list {kind, limit?, since?, until?, subject?, path?}`; the records, newest first | `src/Store/StoreClient.php` |
| `StoreClient::payload` | `payload(array $record): array` — the record's `payload` text decoded | `src/Store/StoreClient.php` |

- `relay()` returns the reply envelope `{id, status, result, error, timestamp}` or
  `null` when nothing came back in time. A timeout leaves the daemon-unreachable flag
  as it was: a silent target is not a silent daemon.
- `StoreClient` waits 10 s by default (constructor argument). Every failure is a
  `StoreException` whose `getReason()` names who said no: `invalid` (refused here,
  nothing sent), `denied` (relay reach), `unroutable` (no STORE placement), `not_served`,
  `refused` (STORE), `retry` (every adapter failed), `timeout`, `unreachable`,
  `malformed`. `isRetryable()` is true for `unroutable`, `retry`, `timeout`, `unreachable`.
- Answers carry only the caller's own records (STORE filters by the hash tag of the
  stream the daemon read). The consumer contract, its limits and the onboarding steps
  live with the installer and STORE, not here.

---

### 1.11 One topology (registration + discovery)

One topology per constellation, keyed `{<constellation>}:gnode:constellation` (the
daemon encodes every coordinate; this client never writes one, see gNode `CONTRACT.md`).

| Member | Signature / wire | Notes |
|---|---|---|
| `gNodeClient::registerService` | `registerService(string $id, array $capabilities, array $metadata = []): bool` → unified-stream command `registerService` with `{id, shape, environment, axes, metadata, on?, capacity_weight?, heartbeat?, holds?, requires?, peers?, constellation?}` | `$capabilities` is `['shape' => word, 'axes' => [axis => word \| words \| fraction]]` or the legacy flat `axis => word` map (`Topology\Declaration::fromLegacy` renames `domain_primary`/`domain_secondary` → `domain`, `api_version` → `contract_version`, turns `clearance_required`/`data_sensitivity` into `requires` labels, drops axes the schema no longer has and says so in debug). Registration facts may ride in `$metadata` under the keys named above and are lifted out. A **number** for an axis word is refused with `InvalidArgumentException` before any wire I/O. `true` only on a daemon `status=ok` ACK. |
| `gNodeClient::deregisterService` | `deregisterService(string $id): bool` → `deregisterService {service_id}` | removes the entity and its placements |
| `gNodeClient::query` | `query(array $q): array` → `geometric_discover {layer, facets, axes, limit}` | `layer` = shape word or key (`3` = every service, default); `facets` = axis → word or words (any-of); `axes` = axis → `[lo, hi]` of words or fractions. Axes not named do not count. Answers the daemon's `results`: `{service_id, shape, environment, colour, metadata}`. |
| `gNodeClient::geometricDiscover` / `findServices` / `discoverByCapabilities` / `discoverRange` | legacy entry points, all through `Topology\Query::fromLegacy` | a word is a facet, a list any-of, `min`/`max` `gte`/`lte` or `[lo, hi]` an axis range; a number is refused |
| `gNodeClient::sendCommandToCapable` | `sendCommandToCapable(string $command, array $parameters = [], array $requirements = [], array $opts = []): array` → `sendRawCommand` with `_rt` = the query as JSON (`{layer, facets, axes}`); empty `$requirements` returns `{success:false, error}`; `sendRawCommand` XADDs to the unified stream (no consumer groups needed) and polls `{siteId}:res:{id}` for the reply the daemon carries home | the daemon resolves `_rt` **once per relay**: service by colour, placement by its ring (weighted round-robin; weight 0 = standby; sites are never relay targets). `candidate`/`exclude_self` are gone with the client-side pick. |
| `gNodeClient::getPublishedCapabilitySchema` | `getPublishedCapabilitySchema(string $shape = 'daemon'): ?array` → `FCALL_RO GNODE_SCHEMA_GET 0 <ns> <shape key>` | reads `{<ns>}:gnode:constellation:schema:<shape>`: `schema_version, shape, name, width (24), layer_code, layer_hi, slots, dimension_index, dimension_values, fundamentality_default`; `null` when not yet published |
| `gNodeClient::getTopology` | `getTopology(): array` → native `HGETALL {<ns>}:gnode:constellation:entities` (the client's ACL needs read on that key) | one read, grouped by layer: `{services (3.x), nodes (1), components (2), placements (4.x)}`; each entry `{id, shape, environment, colour, metadata, point[24], load, health, lifecycle, registered_at, registered_order, of?, on?, weight?, heartbeat?, heartbeat_env?}` (`decodeEntity()`). |
| `gNodeClient::getServiceCapabilities` | `getServiceCapabilities(string $id): ?array` → native `HGET {<ns>}:gnode:constellation:entities <id>` | the `decodeEntity()` entry plus `service_id` and `capabilities` (= `colour`); `null` when absent |
| `gNodeClient::getTopologyNamespace` / `fromEnvironment` | `getTopologyNamespace(): string`; `static fromEnvironment(array $overrides=[]): self` — configuration from the environment variables in section 2 | `<ns>` defaults to `geodineum` |
| `gNodeClient::getCapabilityDimensions` / `capabilityDimensionCount` / `capabilityDiscoveryWidth` | per-shape reads of the published schema (`$shape='daemon'`): axis → slot map; slot count (24); provider-written slots | read from `getPublishedCapabilitySchema` |
| `gNodeClient::findCapableTargets` / `getServiceDetails` | `findCapableTargets(array $requirements): array` (service ids, best match first); `getServiceDetails(string $serviceId): array` → daemon command `service_describe` | |
| `Topology\Declaration::SHAPES` | `site\|web → 3.1`, `app\|headless → 3.2`, `daemon\|service\|system → 3.3`, `component\|tool → 2`, `node → 1` | a legacy `tier` of `TOOL` is a component, any other tier a daemon |

### 1.12 Signed receipts

| Member | Signature / wire | Source |
|---|---|---|
| `Receipt\ReceiptEmitter::__construct` | `(Redis $redis, NodeSigner $signer, string $node, string $environment)` | `src/Receipt/ReceiptEmitter.php` |
| `Receipt\ReceiptEmitter::publishPubkey` | `publishPubkey(string $topologyNs): bool` → `HSET {<ns>}:gnode:receipt_pubkeys <signer fingerprint> hybrid-ed25519-mldsa65:<3968-hex>`; call at least once or receipts are unverifiable | `src/Receipt/ReceiptEmitter.php` |
| `Receipt\ReceiptEmitter::emit` | `emit(string $correlationId, string $command, string $status, ?string $error, string $site, string $bodyRef, string $body, ?int $tsMs=null): ?string` → signed `XADD {siteId}:gnode:receipts:{environment}`, trimmed by age (`MINID`, `Receipt::RETENTION_MS`); the stream id or `null` | `src/Receipt/ReceiptEmitter.php` |
| `Receipt\NodeSigner` | strict Hybrid PQ (`hybrid-ed25519-mldsa65`, Ed25519 + NIST FIPS 204 ML-DSA-65) signer delegated to `gnode-daemon` offline subcommands (`receipt-keygen`/`receipt-pubkey`/`receipt-sign`/`receipt-verify` via `proc_open`, canonical bytes over stdin): `fromSeedHex`, `fromSeed`, `loadOrGenerate(string $path)` (auto-upgrades legacy `ed25519:` keyfiles in place), `alg`, `publicKeyHex`, `signerId`, `sign` (6746-char hex), `registryValue` (`hybrid-ed25519-mldsa65:<3968-hex>`) | `src/Receipt/NodeSigner.php` |
| `Receipt\Receipt` | `ALG_HYBRID_PQ = 'hybrid-ed25519-mldsa65'`, `canonicalBytes`, `sign(NodeSigner)`, `verify(string $registryValue)` (fail-closed on standalone `ed25519` or Ed25519/ML-DSA-65 tamper), `toStreamFields` / `toFields` | `src/Receipt/Receipt.php` |

Receipt fields: `v, cid, cmd, st, ss, sn, ts, bref, bh` always; `e, pid, fid, wait_ms, work_ms, model` when set; `alg, sig, signer` once signed. `alg` is covered by the signature. Standalone `ed25519` receipts are retired and refused fail-closed. Binary resolution for `gnode-daemon`: `GNODE_RECEIPT_BIN` → `/opt/geodineum/gNode/daemon/target/release/gnode-daemon` → `/home/august/gh/gNode/daemon/target/release/gnode-daemon` → `gnode-daemon` on `PATH`. The body is hashed (`bh`, sha256) and referenced (`bref`), never stored in the receipt. These are producer/verifier classes; `gNodeClient` does not call them.

Removed with the one topology (no replacement; the daemon codes): `geometricStoreTopology`, `translateCapabilitiesToCoordinates`, `translateCoordinatesToHuman`, `getBuiltinCapabilitySchema`, the `dep*` / `registry*` / `cross*` wrappers, `gNodeConfig::getTopologyKey`.

## 2. CONSUMES / REQUIRES

What this library needs, and from which component.

| Requirement | Expected format | From | Source |
|---|---|---|---|
| RESP3 FCALL | `FCALL [function:string] [numkeys:int] [keys...] [args:scalar_or_json]` | ValKey daemon, port **47445** | `src/Storage/ValKeyStorage.php`; `README.md` |
| RESP3 XADD | `XADD [key] [id (*=autogen)] [field value]...` → `[message_id]` | ValKey daemon, port 47445 | `src/Storage/ValKeyStorage.php`; `src/gNodeClient.php` |
| Credentials (password) | Plain text, trimmed. Chain: env `VALKEY_PASSWORD` → file named by env `VALKEY_PASSWORD_FILE` → `/etc/geodineum/credentials/valkey_client_{site}.password` → `/opt/geodineum/gNode/.gnode/<same name>` → `/opt/gNode/.gnode/<same name>` (the file name is the ACL user `gnode_client_{site}` with `gnode_` replaced by `valkey_`) | Geodineum installer + filesystem | `src/Config/CredentialResolver.php` |
| Environment variables | `VALKEY_HOST` (default `127.0.0.1`), `VALKEY_PORT` (47445), `VALKEY_USER`, `VALKEY_PASSWORD`, `VALKEY_PASSWORD_FILE`, `GNODE_SITE_ID`, `GNODE_NODE_ID`, `GNODE_ENVIRONMENT` (`production`), `GNODE_TOPOLOGY_NAMESPACE` (`geodineum`) | deployment | `src/Config/gNodeConfig.php`; `src/Utils/IntegrationHelper.php` |
| Lua functions in ValKey | `FUNCTION LOAD`; names `GNODE_* \| GCUBE_* \| COMMS_* \| GC_* \| GCORE_MGR_CONFIG_* \| GCORE_MGR_SECRETS_*`; invoked via FCALL | gNode daemon (function registration) | `README.md`; `src/gNodeClient.php` |
| Stream `{siteId}:gnode:unified:{environment}` | RESP3 stream; consumer group `gnode-daemon`; hash-tagged key | gNode daemon (reader) | `src/gNodeClient.php`; `src/ConsumerGroupHandler.php` |
| Stream `{siteId}:gnode:health` | RESP3 stream; consumer group `gnode-daemon`; compressed schema | gNode daemon (reader) | `src/Health/HealthStreamWriter.php`; `src/Health/HealthMetrics.php` |
| Stream `{siteId}:gnode:broadcast:global` | RESP3 stream; **no consumer groups**; readers track own position | gNode daemon (writer); PHP clients (readers) | `src/gNodeClient.php`; `src/Broadcast/BroadcastReader.php` |
| Stream `geodineum:gnode:orchestration` | RESP3 stream; fields `type, site_id, environment, data(JSON), timestamp` | Geodineum orchestration (reader) | `src/gNodeClient.php` |
| Consumer group `gnode-daemon` | Named group on unified+health; daemon auto-creates and claims | gNode daemon | `src/gNodeClient.php`; `src/ConsumerGroupHandler.php` |

Keys written besides the streams (the ACL user needs write on each):

| Key | Written by | Notes |
|---|---|---|
| `{siteId}:comms:config` | `saveCommsSettings` | plain JSON; read by Geodineum-COMMS |
| `{siteId}:res:{id}` | the daemon; polled here | per-request reply key, read through `GNODE_CACHE_GET` |
| `{siteId}:metrics:requests:total`, `{siteId}:metrics:requests:fcalls:<function>`, `{siteId}:metrics:clients:hll:<YYYY-MM-DD>` | every `fcall`, best-effort | `INCR` / `PFADD`; a denied write is silent |
| `{siteId}:gnode:bundle:*`, request keys of `executeBatch` | bundle and batch methods | via `luaSet` |

ACL user pattern: username `gnode_client_{site_id}`, key pattern `~{site_id}:gnode:*`; the Geodineum installer provisions it.

---

## 3. WIRE FORMATS

All stream keys carry literal braces `{siteId}` for Redis Cluster hash-tag routing. Marked **R** = required, **O** = optional. Field type **scalar** = plain string; **JSON** = `json_encode`'d string value of one XADD field.

### 3.1 Comms message stream — `XADD {siteId}:gnode:comms:{environment}`
Source: `src/gNodeClient.php`.

| Field | Req | Type | Notes |
|---|---|---|---|
| `id` | R | scalar | uuid |
| `type` | R | scalar | `contact \| alert \| error \| test \| system` (free-form on the wire; `test` env-filtered, `system` never dispatched) |
| `timestamp` | R | scalar | iso8601 |
| `site_id` | R | scalar | |
| `environment` | R | scalar | **AUTHORITATIVE** for non-prod gating; consumed directly, NOT from `metadata.environment` |
| `priority` | R | scalar | `1`–`5` |
| `sender` | R | JSON | `{name,email,phone,user_agent,ip}` |
| `content` | R | JSON | `{subject,body,attachments}` |
| `metadata` | R | JSON | `{form_type,source_url,face_id,environment}` plus, when the caller passes them as plain values, the presentation fields in `gNodeClient::COMMS_PRESENTATION_METADATA`: `cta_url, cta_label, brand, brand_color, accent_color, paper_color, logo_url, footer, site_url, html, lang, source, compact` (COMMS keeps a link only on the sending site's domain and cleans `html`). Routing fields (`callback_stream`, `reply_options`) are not passed on. |
| `dispatch` | R | JSON | `{channels,status,attempts,last_attempt,next_retry}` |
| `to` | O | JSON | `{email,name}`, set by `queueAddressedMessage`: the one recipient |

ContactForm specialization (`queueContactForm`, `src/gNodeClient.php`): `type='contact'`, `priority=3`, `metadata.form_type='contact'`, `dispatch.channels=['email']`, `dispatch.status='pending'`.

### 3.2 Orchestration message stream — `XADD geodineum:gnode:orchestration`
Source: `src/gNodeClient.php`. Stream key is **hardcoded / not parameterized**.

| Field | Req | Type |
|---|---|---|
| `type` | R | scalar (messageType) |
| `site_id` | R | scalar |
| `environment` | R | scalar |
| `data` | R | JSON-encoded string |
| `timestamp` | R | scalar (unix timestamp) |

### 3.3 Health metrics stream — `XADD {siteId}:gnode:health`
Source: `src/Health/HealthMetrics.php`. All numeric fields **string-encoded**.

| Field | Req | Type | Meaning |
|---|---|---|---|
| `t` | R | scalar | constant `'lu'` |
| `si` | R | scalar | serviceId |
| `l` | R | scalar(float) | loadFactor |
| `cpu` | O | scalar(float) | cpuUsage |
| `mem` | O | scalar(float) | memUsage |
| `rq` | O | scalar(int) | requestCount |
| `lat` | O | scalar(int) | latencyMs |
| `err` | O | scalar(float) | errorRate |
| `ts` | R | scalar(int) | timestampMs |

### 3.4 Unified stream message (Protocol v2) — `XADD {siteId}:gnode:unified:{environment}`
Source: `src/gNodeClient.php` (`executeCommand`, `sendRawCommand`, `relay`), `src/ConsumerGroupHandler.php`. Field names are resolved by the daemon (gNode `COMMAND_SCHEMA.md`).

| Field | Req | Type | Meaning |
|---|---|---|---|
| `t` | R | scalar | message type `c\|r\|bc\|br\|i\|lu` |
| `c` | R | scalar | command name |
| `p` | R | JSON | params |
| `id` | R | scalar | request id |
| `ss` | R | scalar | source site id |
| `sn` | R | scalar | source node id (`client` on `executeCommand`, the configured node id on `sendRawCommand` and `relay`) |
| `ts` | R | scalar | whole milliseconds |
| `bi` | O | scalar | batch id |
| `tc` | O | scalar | total count |
| `m` | O | JSON | message array |
| `_gh` | O | scalar | group hint |
| `_cr` | O | scalar | client-readable flag |
| `_rt` | O | scalar | relay target: a service id (`relay`) or a topology query as JSON (`sendCommandToCapable`) |

Two writers do not use the full canonical set. `ConsumerGroupHandler`'s single-command paths write `t, c, p, s` (`s` = sequence number). `executeBatch` writes `site_id, type='batch', request_ids (JSON), count, priority, ts` as a notification beside the per-request keys.

### 3.5 FCALL response decoding
Source: `src/gNodeClient.php`. Response is a JSON string decoded via `safeJsonDecode` (**max 4MB, max 64-level depth**, returns default on failure), or a scalar (bool/int/string/null). Non-JSON responses are treated as literals.

---

## 4. PUBLIC TYPES

```
gCore\gNode\gNodeClient                 — main entry point (PSR-4)
gCore\gNode\gNodeClientInterface        — implementation contract
gCore\gNode\Storage\StorageInterface    — RESP3 abstraction
gCore\gNode\Storage\ValKeyStorage       — RESP3 implementation (phpredis, port 47445)
gCore\gNode\Health\HealthMetrics        — health structure (t,si,l,cpu,mem,rq,lat,err,ts)
gCore\gNode\Health\HealthStreamWriter   — metrics publisher
gCore\gNode\Broadcast\BroadcastMessage  — broadcast event structure
gCore\gNode\Broadcast\BroadcastReader   — broadcast listener
gCore\gNode\ConsumerGroupHandler        — consumer group operations
gCore\gNode\Queue\CommandQueue          — batching queue
gCore\gNode\Queue\DeferredResult        — deferred reply
gCore\gNode\Config\gNodeConfig          — configuration (forSite / fromEnvironment)
gCore\gNode\Config\CredentialResolver   — ValKey password chain
gCore\gNode\Topology\Declaration        — declaration by name
gCore\gNode\Topology\Query              — query by facet and axis range
gCore\gNode\Money\Money, MoneyClient    — exact decimal money (1.10)
gCore\gNode\Store\StoreClient           — STORE read-back (1.10a)
gCore\gNode\Receipt\Receipt, ReceiptEmitter, NodeSigner — signed receipts (1.12)
gCore\gNode\Template\TemplateManager    — template registration and render
gCore\gNode\Fallback\FallbackHandler    — local execution when the daemon is unreachable
gCore\gNode\Format\*, Discovery\*      — format and service-discovery helpers
gCore\gNode\Exception\*                 — ConnectionException, StorageException,
                                          ConfigException, ScriptException,
                                          MoneyException, StoreException, ...
```

---

## 5. EXAMPLE

```php
use gCore\gNode\gNodeClient;

// Canonical construction.
$client = gNodeClient::forSite('acme', 'production');

// Cache via FCALL-backed Lua functions.
$client->luaSet('homepage:hero', ['title' => 'Welcome'], 3600);
$hero = $client->luaGet('homepage:hero');

// Contact form → Geodineum-COMMS for email dispatch.
$msgId = $client->queueContactForm(
    name:    'Jane Doe',
    email:   'jane@example.com',
    subject: 'Hello',
    message: 'Interested in a demo.'
);
// XADD to {acme}:gnode:comms:production → returns stream message id or false.

// Inspect topology / stream wiring.
$status = $client->getStreamStatus();
// ['site_id'=>'acme','environment'=>'production','node_id'=>...,
//  'streams'=>[...],'consumer_groups'=>[...],'connected'=>true,'using_fallback'=>false]
```

---

## 6. ADHERENCE

Cross-component status (from ecosystem cross-check). Items below either involve this component directly or are gotchas a producer/consumer must honor.

- **ADHERES — comms wire shape.** `queueCommsMessage`/`queueContactForm` (`src/gNodeClient.php`) emit exactly the fields Geodineum-COMMS `parse_message` reads (`stream_reader.rs`): brace-literal `{site_id}:gnode:comms:{env}` key, scalar `id/type/timestamp/site_id/environment/priority`, JSON `sender/content/metadata/dispatch`, and `to` for an addressed message. Field-by-field match.
- **ADHERES — environment authority.** Top-level scalar `environment` is read directly by COMMS as authoritative (`stream_reader.rs`). The field is **double-stamped** (also nested in `metadata.environment`); this is harmless **only because** COMMS reads the top-level flat field. Any consumer that reads `metadata.environment` instead would let non-prod messages on a prod stream bypass gating.
- **ADHERES — unified command fields.** `executeCommand`, `sendRawCommand` and `relay` write canonical-compact `t/c/p/id/ss/sn/ts`, matching the daemon's `field_names` resolver (`utils.rs`); no legacy `st/n` aliases are emitted. The client never emits `ds`/`dn` (dest addressing); those aliases exist daemon-side only. The `ConsumerGroupHandler` single-command paths and `executeBatch` write the non-canonical shapes listed in 3.4.
- **ADHERES — FCALL allowlist.** Client regex `^(GNODE|GCUBE|COMMS|GC|GCORE_MGR_(CONFIG|SECRETS))_` is a correct superset of all registered `GNODE_*` Lua functions and admits the gCore managers' per-site config functions (`gnode_gcore_config.lua`).
- **RESOLVED — message-type enum drift.** This client's docblock now matches the wire convention `contact | alert | error | test | system` (`src/gNodeClient.php`); the earlier `contact-form` entry is gone. `parse_message` still does not validate `type` against an enum, so any residual divergence in COMMS-side docs degrades gracefully.
- **RESOLVED — `ts` unit.** Every command `ts` is whole milliseconds (`(string)(int)(microtime(true)*1000)`): `executeCommand`, `sendRawCommand`, `relay`, `executeBatch`, the consumer-group batch (`t='bc'`) and the broadcast stream; `tests/Unit/WireTimestampTest.php` asserts it, because the daemon parses `ts` as `i64`. `BroadcastReader::write` stamps whole milliseconds too when the caller gave no `ts`/`timestamp`.
- **ADHERES — health stream key.** `getHealthStream()` and `HealthStreamWriter` build `{siteId}:gnode:health`, the same key the daemon builds (`build_health_stream_key`) and the gNode Lua provisions. Records (`t='lu', si, l, cpu, mem, rq, lat, err, ts`) are telemetry: the daemon's load sampler derives load from `t=rq` records the daemon itself writes and does not read `t='lu'`.

### Consumer-leniency notes (latent, not live failures)
- COMMS `CONTRACT.md` marks `environment` and `content` "required" but `stream_reader.rs` treats both as optional with fallbacks. Live producers (including this client) always stamp them, so no message trips the fallback today.

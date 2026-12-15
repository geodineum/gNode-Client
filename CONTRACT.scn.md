# gNode-Client :: CONTRACT primer (SCN)

> one-line: SCN primer — TRUTH = code on disk, this file is a point-in-time compression. Companion: CONTRACT.md (authoritative).

## ::ROLE
PHP client lib for the gNode daemon (gNode=Sun) over RESP3/ValKey (=common backend). FCALL-only ops + stream-based async queueing + one-topology discovery. Stateless yet state-aware via shared ValKey streams/hashes/sets. PSR-4 `gCore\gNode`, Composer-installable. PHP >= 8.1, ext-redis, ext-json. Consumed by gCore/gTemplate/gCube.

## ::ANCHOR
- entry: `gNodeClient` class `src/gNodeClient.php` · `implements gNodeClientInterface`
- factory: `forSite(siteId, environment='production', overrides=[])` (canonical)
- cache: `luaGet` → `FCALL GNODE_CACHE_GET` · `luaSet` → `FCALL GNODE_CACHE_SET`
- fcall gate: `fcall(fn,keys,args)`; allowlist regex `^(GNODE|GCUBE|COMMS|GC|GCORE_MGR_(CONFIG|SECRETS))_[A-Z0-9_]+$` (throws pre-wire)
- comms: `queueCommsMessage`(…, channels, ?to) · `queueAddressedMessage`(type,to{email,name},content,meta,prio → JSON `to`; Geodineum-COMMS emails ONE person, site-allowed types + daily cap; false unless one clean mailbox) · `queueContactForm` · `getCommsStream` · `getCommsSettings`/`saveCommsSettings`/`deleteCommsSettings` (plain JSON `{site}:comms:config`; save+delete queue `type='settings.reload'`, prio 5, no channels)
- orch: `postToGeodineum` (write-only XADD; the sole orchestration surface)
- stream keys: `getComputeStream` (=unified stream the daemon listens on) · `getHealthStream` · `getBroadcastStream`
- groups: `ensureConsumerGroups` (`gnode-daemon` on unified+health; `gnode-client` retired, replies on `{site}:res:{id}`) · `getStreamStatus`
- storage: `ValKeyStorage::fcall` `src/Storage/ValKeyStorage.php` · `::xAdd` (RESP3, phpredis, port 47445)
- health: `HealthStreamWriter::publishMetrics` `src/Health/HealthStreamWriter.php` · `HealthMetrics::toCompressedFormat` `src/Health/HealthMetrics.php`
- broadcast: `BroadcastReader::read(count=100,blockMs=0,typeFilter=null)` `src/Broadcast/BroadcastReader.php`
- creds: `src/Config/CredentialResolver.php` chain: env `VALKEY_PASSWORD` → file at env `VALKEY_PASSWORD_FILE` → `/etc/geodineum/credentials/valkey_client_{site}.password` → `/opt/geodineum/gNode/.gnode/` → `/opt/gNode/.gnode/` (content trimmed); env `VALKEY_HOST|PORT|USER`, `GNODE_SITE_ID|NODE_ID|ENVIRONMENT|TOPOLOGY_NAMESPACE`
- streams (∀ brace-literal `{siteId}` = Cluster hash-tag):
  `{siteId}:gnode:unified:{env}` · `{siteId}:gnode:health` (no env suffix) · `{siteId}:gnode:receipts:{env}` · `{siteId}:gnode:broadcast:global` · `{siteId}:gnode:comms:{env}` · `geodineum:gnode:orchestration` (HARDCODED)

## ::ARCHITECTURE
PHP/PSR-4, one large public class `gNodeClient` delegating to submodules: Storage(ValKeyStorage RESP3/phpredis port 47445) · ConsumerGroupHandler · Health(Metrics+StreamWriter, compressed names) · Broadcast(Reader+Message) · Discovery/* · Format/* · Config/*(CredentialResolver,gNodeConfig) · Queue/*(CommandQueue,DeferredResult) · Topology/*(Declaration,Query) · Money/* · Store/* · Receipt/*(Receipt,ReceiptEmitter,NodeSigner; producer-side, not called by gNodeClient) · Template/* · Utils/* · Exception/* · Fallback/*.
KEY design: FCALL-only (no raw Redis cmds; ACL-enforced Lua) · stream async (XADD fire-and-forget + consumer groups for reliable delivery) · per-env DTAP isolation (unified/comms/receipts keys carry `{environment}`, NOT node_id; health key carries neither) · hash-tagged keys (braces ∀ site_id) for Cluster safety · size-capped JSON decode (4MB/64-depth) as daemon-bug defense · transient-error retry w/ exp backoff · stable client-id (hostname-pid) for group uniqueness · best-effort metrics (INCR+PFADD on `{site}:metrics:*` for gDash) · graceful degradation via FallbackHandler (local exec if daemon unreachable) · environment scalar = authoritative for non-prod gating (NOT nested metadata).

## ::IO
IN ← ValKey daemon (port 47445): FCALL responses (JSON str via safeJsonDecode 4MB/64-depth → default on fail, or scalar); creds (plaintext, trimmed; chain above); registered Lua fns (`FUNCTION LOAD`, names `GNODE|GCUBE|COMMS|GC_*`, `GCORE_MGR_(CONFIG|SECRETS)_*`).
IN ← daemon as stream writer: broadcast stream (no group, self-track position).
OUT → ValKey XADD:
- comms `{siteId}:gnode:comms:{env}`: scalar `id,type,timestamp,site_id,environment(AUTH),priority` + JSON `sender,content,metadata,dispatch` + optional JSON `to`{email,name}; metadata = `form_type,source_url,face_id,environment` + caller's plain-valued COMMS_PRESENTATION_METADATA (`cta_url,cta_label,brand,brand_color,accent_color,paper_color,logo_url,footer,site_url,html,lang,source,compact`); never `callback_stream`/`reply_options`
- orchestration `geodineum:gnode:orchestration`: `type,site_id,environment,data(JSON),timestamp`
- health `{siteId}:gnode:health` `HealthMetrics.php`: `t='lu',si,l,[cpu],[mem],[rq],[lat],[err],ts` (∀ numeric string-encoded)
- unified `{siteId}:gnode:unified:{env}` (Proto v2, `gNodeClient.php`): `t,c,p(JSON),id,ss,sn,ts(whole ms),[bi],[tc],[m(JSON)],[_gh],[_cr],[_rt]`; `sn`=`client` on executeCommand, node id on sendRawCommand/relay; ConsumerGroupHandler single commands write only `t,c,p,s`; executeBatch writes `site_id,type=batch,request_ids,count,priority,ts`
- receipts `{siteId}:gnode:receipts:{env}` (`ReceiptEmitter::emit`): `v,cid,cmd,st,ss,sn,ts,bref,bh` + `e,pid,fid,wait_ms,work_ms,model` + `alg,sig,signer` (strict Hybrid PQ `hybrid-ed25519-mldsa65`, 6746-hex sig, alg is signed; standalone `ed25519` RETIRED/fail-closed; delegated to `gnode-daemon receipt-{keygen,pubkey,sign,verify}` via `proc_open` stdin, auto-upgrades legacy `ed25519:` keyfiles); verifier keys `HSET {ns}:gnode:receipt_pubkeys <fingerprint> hybrid-ed25519-mldsa65:<3968-hex>` (`publishPubkey`); trimmed by age
- best-effort keys: `{site}:metrics:requests:total`, `{site}:metrics:requests:fcalls:<fn>`, `{site}:metrics:clients:hll:<YYYY-MM-DD>`
OUT → FCALL: `GNODE_CACHE_*`, `GNODE_HASH_*`, `GNODE_SERVICE_RATE_LIMIT`, etc.

## ::CONTRACT
PROVIDES → consumers rely on: comms wire shape (Geodineum-COMMS parse_message) · unified field names `t/c/p/id/ss/sn/ts` (daemon utils::field_names) · FCALL allowlist superset · health compressed schema · stream-key format accessors · `forSite` factory · typed Exception hierarchy.
CONSUMES ← it requires: RESP3 FCALL+XADD on port 47445 (ValKey daemon) · Lua fns matching allowlist (daemon registers) · consumer group `gnode-daemon` (daemon auto-creates+claims; mismatch ⇒ orphan groups + PEL stall) · creds file chain (installer) · orchestration stream read by Geodineum (HARDCODED key) · ACL user `gnode_client_{site_id}` key-pattern `~{site_id}:gnode:*` (installer-provisioned).

## ::USECASES
cache get/set/del/exists/incr/decr (`GNODE_CACHE_*`) · hash hset/hget/hgetall (`GNODE_HASH_*`) · service discovery (one topology: declaration by name, query by facet + axis range, `_rt` query relay) · contact-form → COMMS email/SMS/Telegram · health metrics → load-based routing · broadcast (topology/config changes) · manifest bundles (asset store/retrieve, build status) · format translation (endpoint schema reg) · template render via daemon · rate-limit checks · orchestration notify (write-only `postToGeodineum`, e.g. service_request).

## ::TOPOLOGY
ONE topology per constellation `{<c>}:gnode:constellation` (daemon encodes; see gNode CONTRACT.md). Client NEVER codes a coordinate: `Topology\Declaration::fromLegacy(id, caps, meta)` → `registerService {id, shape, environment, axes[word|words|fraction], metadata, on?, capacity_weight?, heartbeat?, holds?, requires?, peers?, constellation?}`; SHAPES site→3.1 app→3.2 daemon→3.3 component→2 node→1; renames domain_primary/secondary→domain · api_version→contract_version; clearance_required/data_sensitivity→`requires` labels; numbers REFUSED pre-wire (InvalidArgumentException). `Topology\Query::fromLegacy(req, limit, layer)` → `query()` → `geometric_discover {layer(default 3=every service), facets(any-of), axes[lo,hi], limit}` → results `{service_id, shape, environment, colour, metadata}`; unnamed axes do not count. `sendCommandToCapable` puts the query JSON in `_rt` (via `sendRawCommand`: XADD unified stream, poll `{site}:res:{id}`, works without consumer groups); daemon resolves ONCE per relay (service by colour, placement by ring WRR, weight 0 = standby, sites never targets) — client-side candidate pick GONE. Schema per shape via `GNODE_SCHEMA_GET ns <shape key>` → `{…:schema:<shape>}` width 24. `getTopology()` = ONE native HGETALL of `…:entities` (no FCALL) → `{services, nodes, components, placements}` decoded by shape (`decodeEntity`). Entity read native `HGET …:entities id` → `decodeEntity`: `{id, shape, environment, colour, metadata, point[24], load=pd[16], health=pd[17], lifecycle=pd[18], registered_at, registered_order, [of], [on], [weight], [heartbeat], [heartbeat_env]}` (+ `service_id`, `capabilities`=colour on getServiceCapabilities). Also `fromEnvironment`, `getTopologyNamespace`, `getCapabilityDimensions`, `capabilityDimensionCount`, `capabilityDiscoveryWidth`, `findCapableTargets`, `getServiceDetails`(`service_describe`). `sendCommandToCapable(cmd, params=[], requirements=[], opts=[])`: empty requirements → `{success:false}`. REMOVED: geometricStoreTopology · translate*Coordinates · getBuiltinCapabilitySchema · dep*/registry*/cross* · gNodeConfig::getTopologyKey.

## ::MONEY
`getMoney(): MoneyClient` (gNode-MONEY; NOT gated client-side, no extension ⇒ daemon error ⇒ `MoneyException`) → daemon cmds `money_parse|money_lines|money_allocate|money_sum` via `executeCommand`, NOT FCALL. `Money` value object = exact decimal string + ISO 4217 code and **NO arithmetic** (asserted by test): PHP here has no bcmath and no gmp, so every local division is a float. `Money::of` gates SHAPE only (`/^-?(?:0|[1-9][0-9]*)(?:\.[0-9]{1,6})?$/`, no whitespace, no float via the signature); the currency-width table lives ONCE, in the daemon, asked via `parse()` — which is why nothing here or downstream divides by 100. TYPED LINES: `lines()` sends unitPrice/vatRate/discountAmount as strings, quantity as int, unitPrice+quantity+vatRate required; other type, other key (`description` kept caller-side) or an option outside tie(string)/strict_rate(bool)/expected_amount(string) = `MoneyException` before the call (the daemon reads a numeric or misspelt optional field as absent = 0% VAT). `allocate()` weight = int or digit string, else refused, never intval'd. FAIL-CLOSED contract: refuses on `isUsingFallback()`, null reply = error, reply missing an expected key = error, daemon error = `MoneyException` with the daemon's sentence. Replies ARE the provider wire shape — nothing in PHP re-formats an amount. Nothing cached (a tie policy or a rate can change between calls). `tests/Unit/MoneyTest.php` asserts it.

## ::STORE
`getStore(): StoreClient` → Geodineum-STORE through the relay: `relay(target, command, params, timeoutMs)` XADDs `t=c id=rl-<24hex> c p(JSON object) ss sn ts _rt=<target>` on the client's own unified stream, polls `{siteId}:res:<id>`, returns `{id,status,result,error,timestamp}` | null on timeout (timeout does NOT set the sticky daemon-unreachable flag). `StoreClient` (`src/Store/StoreClient.php`): `ping()` · `get(kind, idem, subject?) → ?record` (`store_get`) · `list(kind, {limit 1..100, since, until (ms, since ≤ ts < until), subject (raw id), path}) → records newest first` (`store_list`) · `payload(record) → array`. Kind `^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$`, unknown filter keys refused before the wire. Failures = `StoreException::getReason()`: invalid | denied (relay reach) | unroutable (no placement) | not_served | refused | retry | timeout | unreachable | malformed; `isRetryable()` for unroutable/retry/timeout/unreachable. Default wait 10 s. `tests/Unit/StoreClientTest.php`.

## ::LIMITATIONS
- raw Redis/ValKey exposure BLOCKED: `getRedis()` logs the audit line then THROWS StorageException (raw connection bypasses the FCALL allowlist); typed storage API (incr/pfAdd/xAdd/…) covers legit internal needs
- premium gate = ONE style: `fcallDecode()` prefix map (FEATURE_/EXPERIMENT_/SESSION_/TRACE_→gNode-OBSERVE · ENDPOINT_→gNode-BROKER; no money prefix) returns `{error,premium:true,feature}` — base never puts a Pro function name on the wire; bool/nullable wrappers degrade per signature; legacy register/get/list/translate/deregister endpoint duals now DELEGATE to canonical endpoint* methods (raw rawCommand surface deleted); createCustomTopology/addTopologyDimension/addTopologyValues/registerCustomEntity/discoverCustom/getCustomTopologySchema/listCustomEntities always return `{error,premium:true,feature:multi_topology}` (gNode-TOPO), no wire
- FCALL allowlist restrictive — fns outside `GNODE|GCUBE|COMMS|GC_` and `GCORE_MGR_(CONFIG|SECRETS)_` uninvokable
- no HTTP/REST surface — RESP3 only
- PHP-side signed-extension (extension.sig) NOT implemented (Rust/Lua only, `README.md`)
- tests are unit only (`tests/Unit`); nothing here exercises a live ValKey+daemon
- one large class (split would fragment wire-contract surface)
- response cache request-scoped in-mem, no persistent backend
- metrics need ACL on `{site}:metrics:*`; deny ⇒ `recordFcallMetrics` silently fails (best-effort)
- health requires daemon read via group `gnode-daemon`; misconfig ⇒ PEL buildup
- broadcast has NO consumer group — reader tracks own position or replays history
- stream trimming = daemon XTRIM, not client-enforced
GOTCHAS: environment double-stamped (top-level AUTH + nested `metadata.environment`) — safe ONLY because COMMS reads top-level; metadata-read would bypass non-prod gating. `ts` = whole ms on ALL paths (executeCommand, sendRawCommand, relay, executeBatch, CGH batch, BroadcastReader::write; `WireTimestampTest`; daemon parses i64).

## ::GRAPH
DEPENDS_ON: ValKey daemon (RESP3 FCALL+XADD, port 47445) · gNode daemon (Lua fn registration + consumer-group claiming + stream reads) · Geodineum installer (creds) · phpredis ext.
PROVIDES_TO: gCore · gTemplate · gCube (via Composer) · Geodineum-COMMS (comms stream) · Geodineum orchestration (orchestration stream) · gDash (metrics keys).
ADHERES_TO: comms-message contract of Geodineum-COMMS (parse_message stream_reader.rs) · unified field_names contract of gNode daemon (utils.rs) · FCALL allowlist contract.
ADHERENCE: comms shape=ADHERES · environment-authority=ADHERES (top-level read) · unified fields=ADHERES on executeCommand/sendRawCommand/relay (no legacy st/n; `ds`/`dn` never emitted); CGH single commands + executeBatch non-canonical (see unified line) · allowlist=ADHERES (superset) · type-enum=ADHERES (docblock aligned to contact|alert|error|test|system 2026-06-22) · `ts` unit=ADHERES (whole ms, all command paths) · health key=ADHERES (`{site}:gnode:health` == daemon `build_health_stream_key`); `t='lu'` records are telemetry, the daemon's sampler does not read them.
ISOLATED_FROM: HTTP/REST clients · raw Redis cmd callers · non-RESP3 transports.

## ::LATENT
- "FCALL-only, allowlist `^(GNODE|GCUBE|COMMS|GC|GCORE_MGR_(CONFIG|SECRETS))_`, throws pre-wire"
- "brace-literal `{siteId}` hash-tag, per-env DTAP unified/comms/receipts keys, NOT node_id; health key has no suffix"
- "top-level scalar environment is authoritative for non-prod gating, double-stamped in metadata"
- "stream async XADD + consumer group gnode-daemon, PEL stall on group mismatch"
- "health compressed fields t='lu',si,l,cpu,mem,rq,lat,err,ts string-encoded on `{siteId}:gnode:health`"
- "gNodeClient, forSite factory, fallback local-exec, port 47445 phpredis"
- "orchestration key geodineum:gnode:orchestration is HARDCODED; postToGeodineum is the sole orch surface (registerWithGeodineum REMOVED — FCALLed a nonexistent Lua fn)"
- "no client-side coordinates: axes are declared by name and encoded by the daemon from the published topology schema"
- "getComputeStream = unified-stream accessor (getUnifiedStream name is dead)"
- "command ts = whole ms on ALL paths; health key matches the daemon's"

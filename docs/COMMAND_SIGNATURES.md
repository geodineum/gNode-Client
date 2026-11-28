# gNode Command Signatures Reference

> Code-derived reference for the unified-stream commands this client constructs and sends.
> Daemon-side semantics (handlers, return shapes, full schema) are canonical in
> `gNode/COMMAND_SCHEMA.md`; alias resolution lives in the daemon
> (`daemon/src/utils.rs::field_names`), not in this client.

## Transport

- Commands: `XADD {site_id}:gnode:unified:{environment}` (braces literal — Redis Cluster
  hash tag; environment is the DTAP scalar, not node_id). Source: `gNodeClient::getComputeStream`.
- Responses: the daemon writes a JSON blob to the per-request response key
  `{site_id}:res:{request_id}`; the client polls that key via `FCALL GNODE_CACHE_GET` with
  exponential backoff until hit or timeout (`gNodeClient::pollForResponse`). The client does **not** consume responses
  through a consumer group on the primary path.

## Command Format

Built by `gNodeClient::sendCommand()` (public entry: `executeCommand()`). All field names are the
canonical short forms; command names travel **in full** — there is no command-name
abbreviation on the wire.

```json
{
  "t": "c",                       // Type: command
  "id": "example.com:6864...",    // Request id (uniqid, site-prefixed, top-level)
  "c": "geometric_discover",      // Full command name
  "p": "{\"limit\":5,\"_request_id\":\"example.com:6864...\"}", // JSON-encoded params (+_request_id merged in)
  "ss": "example.com",            // Source site
  "sn": "client",                 // Source node ("client" on this path; $nodeId via sendRawCommand)
  "ts": "1751500000000"           // Unix timestamp, whole MILLISECONDS
}
```

`sendRawCommand()` emits the same fields plus caller-supplied
extras, with `sn` set to the configured node id.

## Field Names

The client always writes the short forms below. The daemon accepts long-form aliases
(`command`, `params`, `site_id`, `source_node`, ...) via `daemon/src/utils.rs::field_names`,
but that resolution is a daemon affordance — nothing in this client emits or parses aliases.

| Field | Meaning | Notes |
|-------|--------------|----------------------------------------|
| `t`   | message type | `c`=command, `r`=response, `bc`/`br`=batch, `i`=init, `lu`=load update |
| `id`  | request id   | top-level; also mirrored as `_request_id` inside `p` |
| `c`   | command name | full name, never abbreviated |
| `p`   | params       | JSON-encoded string |
| `ss`  | source site  | |
| `sn`  | source node  | |
| `ts`  | timestamp    | milliseconds; never `t` (collides with type) |

`ds`/`dn` (dest site/node) exist in the daemon schema for addressed messages; this client
never emits them.

## Response Format

Response-key payload, decoded to an array (`safeJsonDecode`, 4 MB / 64-depth caps,
`gNodeClient::safeJsonDecode`):

```json
{
  "status": "ok",   // "ok" or "error"
  "result": {},     // present on success
  "error": null     // present on failure
}
```

On the unified stream itself, daemon responses use the short fields `t='r'`, `id`,
`st|s` (status), `r` (result), `e` (error) per `daemon/src/utils.rs::field_names`.

## Batch Format

- Primary batch path (`gNodeClient::executeBatch`): per-command request
  descriptors stored via `luaSet` on request keys, then one batch-notification XADD to the
  unified stream (`site_id`, `type='batch'`, `request_ids`(JSON), `count`, `priority`,
  `ts` whole ms); responses polled per request id.
- Consumer-group batch path (`ConsumerGroupHandler::sendBatchCommand`):
  single XADD with `t='bc'`, `bi` (batch id), `tc` (total count), `m` (JSON message
  array), `ss`, `sn`, `ts` (whole ms). The single-command paths in `ConsumerGroupHandler`
  write only `t`, `c`, `p`, `s` (sequence number).

## Command Vocabulary

Every command name this client sends over the unified stream, with the public method that
constructs it (all in `gNodeClient`). Parameter and return semantics:
`gNode/COMMAND_SCHEMA.md`.

| Command (wire) | Client method | Source |
|---|---|---|
| `geometric_discover` | `query(array $q): array` (`{layer, facets, axes, limit}` as `Topology\Query::build()` shapes it; records with `service_id`, `shape`, `environment`, `colour`, `metadata`); `geometricDiscover(array $requirements, int $limit=10, string $layer='3')` and `findServices(array $requirements)` route through `Query::fromLegacy` | `src/gNodeClient.php` |
| (`geometric_discover`) | `discoverRange(array $criteria, string $layer='3'): array` (service ids; the same one query, no separate wire command) | `src/gNodeClient.php` |
| (none) | `getCapabilityDimensions(string $shape='daemon'): array` (axis → slot map read from the published `GNODE_SCHEMA_GET` hash, not a wire command) | `src/gNodeClient.php` |
| `geometric_load_sequence` | `getLoadSequence(string $group='default'): array` (the daemon registers no handler for this name on the one topology; the call returns `[]`) | `src/gNodeClient.php` |
| `registerService` | `registerService(string $id, array $capabilities, array $metadata=[]): bool` | `src/gNodeClient.php` |
| `deregisterService` | `deregisterService(string $serviceId): bool` | `src/gNodeClient.php` |
| `service_describe` | `getServiceDetails(string $serviceId): array` | `src/gNodeClient.php` |
| `stream_info` | `streamInfo(string $stream): array` | `src/gNodeClient.php` |
| `stream_group_info` | `streamGroupInfo(string $stream, ?string $group=null): array` | `src/gNodeClient.php` |
| `get_node_info` | `getNodeInfo(string $node='default'): array` | `src/gNodeClient.php` |
| `get_site_info` | `getSiteInfo(string $site='default'): array` | `src/gNodeClient.php` |
| `template_fragment` | `templateFragment(string $templateId, string $content, ...): array` | `src/gNodeClient.php` |
| `content_store` | `contentStore(string $key, string $content, ...): array` | `src/gNodeClient.php` |
| `content_retrieve` | `contentRetrieve(string $key): array` | `src/gNodeClient.php` |
| `asset_bundle` | `assetBundle(string $bundleId, array $assets, ...): array` | `src/gNodeClient.php` |
| `custom_topology_discover` | `discoverCustomPrecise(string $topologyKey, array $requirements, ...): ?array` | `src/gNodeClient.php` |
| `custom_topology_distance` | `customTopologyDistance(string $topologyKey, array $point1, array $point2): ?array` | `src/gNodeClient.php` |
| `custom_topology_knn` | `customTopologyKnn(string $topologyKey, array $queryPoint, int $k=5): ?array` | `src/gNodeClient.php` |
| `custom_topology_similarity` | `customTopologySimilarity(string $topologyKey, string $entityId1, string $entityId2): ?array` | `src/gNodeClient.php` |
| `money_parse`, `money_lines`, `money_allocate`, `money_sum` | `getMoney()` → `MoneyClient::parse/lines/allocate/sum` (through `executeCommand`) | `src/Money/MoneyClient.php` |
| `ping`, `store_get`, `store_list` | `getStore()` → `StoreClient::ping/get/list` (through `relay`, `_rt` = the STORE target) | `src/Store/StoreClient.php` |

`executeCommand(string $command, array $parameters=[]): ?array` is the public
generic passthrough for any command name.

Everything else on the public surface is an FCALL wrapper, not a stream command —
`GNODE_CACHE_*`, `GNODE_HASH_*`, and the rest of the
allowlisted `^(GNODE|GCUBE|COMMS|GC|GCORE_MGR_(CONFIG|SECRETS))_[A-Z0-9_]+$` surface. See `CONTRACT.md`.

## Implementation Notes

1. **Consumer groups:** `gnode-daemon` on the unified and health streams
   (`gNodeClient::ensureConsumerGroups`). The former `gnode-client` response group is
   retired: replies are read from `{site_id}:res:{request_id}`.
2. **Timestamps:** whole milliseconds on every command path; portable string-encoded
   numerics on the wire.
3. **Caching:** `sendCommand` has a request-scoped response cache keyed on the command
   names `findServices`/`getLoadSequence`/`getCapabilityDimensions`
   — names the current wrappers no longer emit (they
   send `geometric_*`), so it only engages via `executeCommand` with those literal names.
4. **Failure handling:** first poll timeout sets a sticky daemon-unreachable flag so
   subsequent commands in the request fail fast with full diagnostics;
   optional `FallbackHandler` degraded mode executes
   supported commands locally.
5. **Security:** FCALL names are allowlist-gated before wire I/O
   (`gNodeClient::fcall`); streams are ACL-scoped per site
   (`gnode_client_{site_id}`, `~{site_id}:gnode:*`).

<?php
declare(strict_types=1);

namespace gCore\gNode\Store;

use gCore\gNode\gNodeClient;
use gCore\gNode\Exception\StoreException;

/**
 * StoreClient - read back what this site or service gave Geodineum-STORE
 *
 * Every call is one relayed command (`_rt geodineum_store`) on this client's own unified
 * stream; the answer comes home on `{site}:res:<id>`. STORE answers with the caller's own
 * records only: the caller is the hash tag of the stream the daemon read the command from,
 * never a field the caller wrote. A record is STORE's envelope:
 * `{v, kind, site, c, source: {stream, id}, ts, idem, schema_ver, subject, payload, path?}`,
 * where `payload` is the kept entry's fields as one JSON text (`payload()` decodes it).
 *
 * To be answered, the caller holds the `persistence` label (an app or daemon also lists
 * `geodineum_store` in its `peers`) and runs in STORE's environment (production).
 *
 * @package gCore\gNode\Store
 */
final class StoreClient
{
    public const TARGET = 'geodineum_store';
    /** STORE answers at most this many records per list. */
    public const LIST_CAP = 100;
    public const TIMEOUT_MS = 10000;
    private const KIND = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';
    private const FILTERS = ['limit', 'since', 'until', 'subject', 'path'];

    /** @var gNodeClient */
    private $client;
    /** @var int */
    private $timeoutMs;
    /** @var string */
    private $target;

    public function __construct(gNodeClient $client, int $timeoutMs = self::TIMEOUT_MS, string $target = self::TARGET)
    {
        $this->client = $client;
        $this->timeoutMs = $timeoutMs;
        $this->target = $target;
    }

    /**
     * Whether STORE answers this caller at all (reach and placement, no adapter involved).
     *
     * @throws StoreException
     * @api
     */
    public function ping(): bool
    {
        return $this->call('ping', []) === 'pong';
    }

    /**
     * One record by its idem (`<c>:<site>:<kind>:<entry id>`), or null when it does not exist
     * or belongs to another site (both answer the same).
     *
     * @param string      $kind    Dotted lowercase kind (`app.booking.created`)
     * @param string      $idem    The record's idem, from an earlier list
     * @param string|null $subject The raw subject id, to narrow where STORE looks
     * @return array<string,mixed>|null
     * @throws StoreException
     * @api
     */
    public function get(string $kind, string $idem, ?string $subject = null): ?array
    {
        $this->kind($kind);
        if ($idem === '') {
            throw new StoreException('store_get needs an idem', StoreException::INVALID);
        }
        $params = ['kind' => $kind, 'idem' => $idem];
        if ($subject !== null && $subject !== '') {
            $params['subject'] = $subject;
        }
        $result = $this->call('store_get', $params);
        if (!is_array($result) || !array_key_exists('record', $result) || !($result['record'] === null || is_array($result['record']))) {
            throw new StoreException('store_get answered without a record field', StoreException::MALFORMED);
        }
        return $result['record'];
    }

    /**
     * This caller's records of one kind, newest first (a `ts` tie by idem, descending).
     *
     * @param string              $kind   Dotted lowercase kind
     * @param array<string,mixed> $filter `limit` (1..100, default 100), `since` / `until` (ms,
     *                                    `since <= ts < until`), `subject` (the raw id; STORE
     *                                    hashes it), `path` (a branch of the kind's hierarchy)
     * @return array<int,array<string,mixed>>
     * @throws StoreException
     * @api
     */
    public function list(string $kind, array $filter = []): array
    {
        $this->kind($kind);
        $unknown = array_diff(array_keys($filter), self::FILTERS);
        if ($unknown !== []) {
            throw new StoreException('store_list does not take ' . implode(', ', $unknown), StoreException::INVALID);
        }
        $params = ['kind' => $kind];
        if (array_key_exists('limit', $filter)) {
            if (!is_int($filter['limit']) || $filter['limit'] < 1 || $filter['limit'] > self::LIST_CAP) {
                throw new StoreException('store_list limit is an integer 1..' . self::LIST_CAP, StoreException::INVALID);
            }
            $params['limit'] = $filter['limit'];
        }
        foreach (['since', 'until'] as $k) {
            if (array_key_exists($k, $filter)) {
                if (!is_int($filter[$k])) {
                    throw new StoreException("store_list {$k} is integer milliseconds", StoreException::INVALID);
                }
                $params[$k] = $filter[$k];
            }
        }
        foreach (['subject', 'path'] as $k) {
            if (array_key_exists($k, $filter)) {
                if (!is_string($filter[$k]) || $filter[$k] === '') {
                    throw new StoreException("store_list {$k} is a non-empty string", StoreException::INVALID);
                }
                $params[$k] = $filter[$k];
            }
        }
        $result = $this->call('store_list', $params);
        if (!is_array($result) || !isset($result['records']) || !is_array($result['records'])) {
            throw new StoreException('store_list answered without records', StoreException::MALFORMED);
        }
        return array_values($result['records']);
    }

    /**
     * A record's payload: the kept entry's fields. Fields STORE sealed are not here; they are
     * in `sc`, which only the STORE node can open.
     *
     * @param array<string,mixed> $record
     * @return array<string,mixed>
     * @throws StoreException
     * @api
     */
    public static function payload(array $record): array
    {
        $p = isset($record['payload']) && is_string($record['payload']) ? json_decode($record['payload'], true) : null;
        if (!is_array($p)) {
            throw new StoreException('record has no JSON object payload', StoreException::MALFORMED);
        }
        return $p;
    }

    private function kind(string $kind): void
    {
        if (preg_match(self::KIND, $kind) !== 1) {
            throw new StoreException("kind {$kind} is not dotted lowercase", StoreException::INVALID);
        }
    }

    /**
     * @param array<string,mixed> $params
     * @return mixed STORE's result
     * @throws StoreException
     */
    private function call(string $command, array $params)
    {
        try {
            $reply = $this->client->relay($this->target, $command, $params, $this->timeoutMs);
        } catch (\Throwable $e) {
            throw new StoreException("{$command}: could not send: " . $e->getMessage(), StoreException::UNREACHABLE, $e);
        }
        if ($reply === null) {
            throw new StoreException(
                "{$command}: no answer from {$this->target} within {$this->timeoutMs} ms",
                StoreException::TIMEOUT
            );
        }
        $status = $reply['status'] ?? null;
        if ($status === 'ok') {
            return $reply['result'] ?? null;
        }
        $error = is_string($reply['error'] ?? null) ? $reply['error'] : 'answered without status';
        throw new StoreException("{$command}: {$error}", $status === 'error' ? self::reason($error) : StoreException::MALFORMED);
    }

    /** Who said no, from the sentence the relay or STORE wrote. */
    private static function reason(string $error): string
    {
        if (strpos($error, 'Relay denied by policy:') === 0) {
            return StoreException::DENIED;
        }
        if (strpos($error, 'Relay target not found:') === 0 || strpos($error, 'Relay error:') === 0) {
            return StoreException::UNROUTABLE;
        }
        if (strpos($error, 'is not served over the relay') !== false) {
            return StoreException::NOT_SERVED;
        }
        if (strpos($error, 'retry:') === 0) {
            return StoreException::RETRY;
        }
        return StoreException::REFUSED;
    }
}

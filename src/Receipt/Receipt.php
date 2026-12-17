<?php

declare(strict_types=1);

namespace gCore\gNode\Receipt;

use RuntimeException;

/**
 * A signed receipt — the PHP producer/verifier for the strict Post-Quantum
 * receipt-stream contract (`hybrid-ed25519-mldsa65`).
 *
 * A receipt is the durable, tamper-evident record of a command's outcome. It is
 * METADATA + a REFERENCE, never the body: status, timing, command, correlation,
 * lineage, plus `body_ref` (where the full result lives) and `body_hash` (a
 * content-anomaly signal that needs no body read).
 *
 * Strict post-quantum policy: standalone `ed25519` receipts are retired and
 * rejected fail-closed. Signing and verification use `hybrid-ed25519-mldsa65`
 * (Ed25519 + NIST FIPS 204 ML-DSA-65, BOTH required to verify) delegated via
 * `gnode-daemon` offline subcommands and pinned to `tests/receipt-vectors.json`.
 */
final class Receipt
{
    /** Must match the daemon's RECEIPT_SCHEMA_VERSION. */
    public const SCHEMA_VERSION = 1;

    /** 30 days, matching the daemon's retention floor. */
    public const RETENTION_MS = 30 * 24 * 60 * 60 * 1000;

    /** Strict Hybrid Post-Quantum signature algorithm (Ed25519 + ML-DSA-65). */
    public const ALG_HYBRID_PQ = NodeSigner::ALG_HYBRID_PQ;

    public string $correlationId;
    public string $command;
    public string $status;
    public ?string $error;
    public string $site;
    public string $node;
    public int $tsMs;
    public string $bodyRef;
    public string $bodyHash;
    public ?string $parentId = null;
    public ?string $flowId = null;
    public ?int $waitMs = null;
    public ?int $workMs = null;
    public ?string $model = null;
    public ?string $placement = null;
    public ?int $rrCounter = null;
    public int $v = self::SCHEMA_VERSION;
    public string $alg = '';
    public string $sig = '';
    public string $signer = '';

    public function __construct(
        string $correlationId,
        string $command,
        string $status,
        ?string $error,
        string $site,
        string $node,
        int $tsMs,
        string $bodyRef,
        string $body
    ) {
        $this->correlationId = $correlationId;
        $this->command = $command;
        $this->status = $status;
        $this->error = $error;
        $this->site = $site;
        $this->node = $node;
        $this->tsMs = $tsMs;
        $this->bodyRef = $bodyRef;
        $this->bodyHash = self::bodyHash($body);
    }

    /**
     * The exact bytes a signature covers.
     *
     * Field ORDER is part of the signature, and an absent optional renders as
     * the EMPTY STRING rather than an omitted line. A verifier that skips the
     * line computes different bytes and rejects precisely the HEALTHY receipts
     * — the ones with no error and no lineage.
     *
     * Byte-identical to the daemon's `canonical_bytes()` in
     * `gNode/daemon/src/integration/receipt.rs`; pinned to `receipt-vectors.json`.
     */
    public function canonicalBytes(): string
    {
        return 'v=' . $this->v . "\n"
            . 'alg=' . $this->alg . "\n"
            . 'cid=' . $this->correlationId . "\n"
            . 'cmd=' . $this->command . "\n"
            . 'st=' . $this->status . "\n"
            . 'e=' . ($this->error ?? '') . "\n"
            . 'ss=' . $this->site . "\n"
            . 'sn=' . $this->node . "\n"
            . 'ts=' . $this->tsMs . "\n"
            . 'bref=' . $this->bodyRef . "\n"
            . 'bh=' . $this->bodyHash . "\n"
            . 'pid=' . ($this->parentId ?? '') . "\n"
            . 'fid=' . ($this->flowId ?? '') . "\n";
    }

    /**
     * Sign in place with `hybrid-ed25519-mldsa65`. `alg` is set BEFORE the
     * canonical bytes are taken, so the algorithm is covered by the signature
     * and cannot be silently downgraded.
     */
    public function sign(NodeSigner $signer): void
    {
        if ($signer->alg() === NodeSigner::ALG_ED25519) {
            throw new RuntimeException(NodeSigner::ERR_STANDALONE_ED25519_RETIRED);
        }
        if ($signer->alg() !== self::ALG_HYBRID_PQ) {
            throw new RuntimeException(
                "unsupported receipt signing algorithm '{$signer->alg()}'; " . self::ALG_HYBRID_PQ . ' required'
            );
        }

        $this->alg = $signer->alg();
        $this->sig = $signer->sign($this->canonicalBytes());
        $this->signer = $signer->signerId();
    }

    /**
     * Verify this receipt against a topology registry entry
     * (`hybrid-ed25519-mldsa65:<3968-hex>`) via `gnode-daemon receipt-verify`.
     *
     * Fails closed on unsigned receipts, standalone `ed25519`, algorithm or
     * signer fingerprint mismatches, or any Ed25519/ML-DSA-65 signature tamper.
     */
    public function verify(string $registryValue): bool
    {
        if ($this->alg === '' || $this->sig === '') {
            return false;
        }
        if ($this->alg === NodeSigner::ALG_ED25519 || $this->alg !== self::ALG_HYBRID_PQ) {
            return false;
        }

        $parts = explode(':', trim($registryValue), 2);
        if (count($parts) !== 2) {
            return false;
        }
        $regAlg = trim($parts[0]);
        $pkHex = strtolower(trim($parts[1]));
        if ($regAlg === NodeSigner::ALG_ED25519 || $regAlg !== self::ALG_HYBRID_PQ) {
            return false;
        }
        if (strlen($pkHex) !== NodeSigner::HYBRID_PUBKEY_HEX_LEN || !ctype_xdigit($pkHex)) {
            return false;
        }

        if ($this->signer !== '') {
            $pkBytes = hex2bin($pkHex);
            if ($pkBytes === false) {
                return false;
            }
            $expectedSignerId = substr(hash('sha256', $pkBytes), 0, NodeSigner::SIGNER_ID_HEX_LEN);
            if (!hash_equals($expectedSignerId, strtolower($this->signer))) {
                return false;
            }
        }

        return NodeSigner::verifyRawSignature(
            $this->alg,
            $regAlg . ':' . $pkHex,
            $this->canonicalBytes(),
            $this->sig
        );
    }

    /**
     * Wire fields for XADD. Short names and exact field ordering matching
     * `gNode/daemon/src/integration/receipt.rs::to_fields()`.
     * Empty optionals are omitted from the wire but still SIGNED as empty —
     * the two are not in conflict: the wire is a projection, the canonical
     * bytes are the contract.
     *
     * @return array<string, string> flat field => value
     */
    public function toStreamFields(): array
    {
        $f = [
            'v'    => (string) $this->v,
            'cid'  => $this->correlationId,
            'cmd'  => $this->command,
            'st'   => $this->status,
            'ss'   => $this->site,
            'sn'   => $this->node,
            'ts'   => (string) $this->tsMs,
            'bref' => $this->bodyRef,
            'bh'   => $this->bodyHash,
        ];
        if ($this->error !== null)    { $f['e'] = $this->error; }
        if ($this->parentId !== null) { $f['pid'] = $this->parentId; }
        if ($this->flowId !== null)   { $f['fid'] = $this->flowId; }
        if ($this->waitMs !== null)   { $f['wait_ms'] = (string) $this->waitMs; }
        if ($this->workMs !== null)   { $f['work_ms'] = (string) $this->workMs; }
        if ($this->model !== null)     { $f['model'] = $this->model; }
        if ($this->placement !== null) { $f['placement'] = $this->placement; }
        if ($this->rrCounter !== null) { $f['rr_counter'] = (string) $this->rrCounter; }
        if ($this->alg !== '')        { $f['alg'] = $this->alg; }
        if ($this->sig !== '')        { $f['sig'] = $this->sig; }
        if ($this->signer !== '')     { $f['signer'] = $this->signer; }

        return $f;
    }

    /**
     * Alias for {@see self::toStreamFields()} retained for backwards compatibility.
     *
     * @return array<string, string> flat field => value
     */
    public function toFields(): array
    {
        return $this->toStreamFields();
    }

    /** Hex sha256 of the body. */
    public static function bodyHash(string $body): string
    {
        return hash('sha256', $body);
    }

    /** `{site}:gnode:receipts:{env}` — the shape every producer writes. */
    public static function streamKey(string $site, string $environment): string
    {
        return sprintf('{%s}:gnode:receipts:%s', $site, $environment);
    }

    /** Registry of verifier keys: field = fingerprint, value = `hybrid-ed25519-mldsa65:<3968-hex>`. */
    public static function pubkeyRegistryKey(string $topologyNs): string
    {
        return sprintf('{%s}:gnode:receipt_pubkeys', $topologyNs);
    }

    public static function nowMs(): int
    {
        return (int) round(microtime(true) * 1000);
    }
}

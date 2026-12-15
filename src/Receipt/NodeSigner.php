<?php

declare(strict_types=1);

namespace gCore\gNode\Receipt;

use RuntimeException;
use Throwable;

/**
 * A producer's strict Post-Quantum hybrid signing identity (`hybrid-ed25519-mldsa65`).
 *
 * Standalone Ed25519 receipts are retired and refused fail-closed. Because PHP's
 * ext-sodium does not implement NIST FIPS 204 ML-DSA-65, key generation, public
 * key derivation, signing, and verification are delegated to `gnode-daemon`'s
 * offline subcommands (`receipt-keygen`, `receipt-pubkey`, `receipt-sign`,
 * `receipt-verify`) via `proc_open` with canonical bytes piped over stdin (zero
 * secrets in argv).
 *
 * The private key never leaves the host. Only the public half is published, to
 * the topology registry (`{constellation}:gnode:receipt_pubkeys`), where
 * verifiers resolve a receipt's `signer` fingerprint back to
 * `hybrid-ed25519-mldsa65:<3968-hex>`.
 */
final class NodeSigner
{
    public const ALG_HYBRID_PQ = 'hybrid-ed25519-mldsa65';
    public const ALG_ED25519 = 'ed25519';

    public const ERR_STANDALONE_ED25519_RETIRED =
        'standalone ed25519 receipts are retired; hybrid-ed25519-mldsa65 or PQ required';

    /** 64-byte hybrid seed = Ed25519 seed (32B) || ML-DSA-65 seed (32B). */
    public const HYBRID_SEED_HEX_LEN = 128;

    /** 1984-byte hybrid pubkey = Ed25519 pk (32B) || ML-DSA-65 pk (1952B). */
    public const HYBRID_PUBKEY_HEX_LEN = 3968;

    /** 3373-byte hybrid signature = Ed25519 sig (64B) || ML-DSA-65 sig (3309B). */
    public const HYBRID_SIG_HEX_LEN = 6746;

    /** Short fingerprint: first 8 bytes of sha256(public_key_bytes), hex. */
    public const SIGNER_ID_HEX_LEN = 16;

    private string $alg;
    private string $keyFile;
    private string $publicKeyHex;
    private string $signerId;
    private bool $ephemeral;

    private function __construct(
        string $alg,
        string $keyFile,
        string $publicKeyHex,
        string $signerId,
        bool $ephemeral
    ) {
        if ($alg === self::ALG_ED25519) {
            throw new RuntimeException(self::ERR_STANDALONE_ED25519_RETIRED);
        }
        if ($alg !== self::ALG_HYBRID_PQ) {
            throw new RuntimeException(
                "unsupported receipt signing algorithm '{$alg}'; only " . self::ALG_HYBRID_PQ . ' is permitted'
            );
        }

        $pkHex = strtolower(trim($publicKeyHex));
        if (strlen($pkHex) !== self::HYBRID_PUBKEY_HEX_LEN || !ctype_xdigit($pkHex)) {
            throw new RuntimeException(
                'invalid hybrid-ed25519-mldsa65 public key hex length: expected ' . self::HYBRID_PUBKEY_HEX_LEN
            );
        }
        $pkBytes = hex2bin($pkHex);
        if ($pkBytes === false) {
            throw new RuntimeException('invalid hybrid-ed25519-mldsa65 public key hex');
        }

        $id = strtolower(trim($signerId));
        $expectedId = substr(hash('sha256', $pkBytes), 0, self::SIGNER_ID_HEX_LEN);
        if (!hash_equals($expectedId, $id)) {
            throw new RuntimeException('signer_id fingerprint does not match derived public key');
        }

        $this->alg = $alg;
        $this->keyFile = $keyFile;
        $this->publicKeyHex = $pkHex;
        $this->signerId = $id;
        $this->ephemeral = $ephemeral;
    }

    public function __destruct()
    {
        if ($this->ephemeral && $this->keyFile !== '' && is_file($this->keyFile)) {
            $size = @filesize($this->keyFile);
            if (is_int($size) && $size > 0) {
                @file_put_contents($this->keyFile, str_repeat("\0", $size));
            }
            @unlink($this->keyFile);
        }
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return [
            'alg' => $this->alg,
            'signerId' => $this->signerId,
            'publicKeyHex' => $this->publicKeyHex,
        ];
    }

    /**
     * Construct a deterministic `hybrid-ed25519-mldsa65` signer from a 128-char
     * hex seed (64 bytes: `ed25519_seed[32] || mldsa65_seed[32]`).
     *
     * Writes an ephemeral `0600` keyfile in `sys_get_temp_dir()` (never passes
     * secret material in argv) and cleans it up in `__destruct()` or on failure.
     */
    public static function fromSeedHex(string $seedHex128): self
    {
        $hex = strtolower(trim($seedHex128));
        if (strlen($hex) === 64 && ctype_xdigit($hex)) {
            throw new RuntimeException(
                self::ERR_STANDALONE_ED25519_RETIRED . ' (got 32-byte ed25519 seed; 64-byte / 128-hex hybrid seed required)'
            );
        }
        if (strlen($hex) !== self::HYBRID_SEED_HEX_LEN || !ctype_xdigit($hex)) {
            throw new RuntimeException(
                'hybrid-ed25519-mldsa65 seed must be exactly 128 hex characters (64 bytes)'
            );
        }

        $tmp = tempnam(sys_get_temp_dir(), 'gnode_receipt_key_');
        if ($tmp === false) {
            throw new RuntimeException('cannot allocate ephemeral receipt signing key file');
        }

        try {
            if (!@chmod($tmp, 0600)) {
                throw new RuntimeException("cannot secure ephemeral receipt key file {$tmp} as 0600");
            }
            $payload = self::ALG_HYBRID_PQ . ':' . $hex . "\n";
            if (@file_put_contents($tmp, $payload) !== strlen($payload)) {
                throw new RuntimeException("cannot write ephemeral receipt key file {$tmp}");
            }

            $res = self::runDaemon(['receipt-pubkey', '--key-file', $tmp]);
            if ($res['exit'] !== 0) {
                throw new RuntimeException(
                    'gnode-daemon receipt-pubkey failed: ' . trim($res['stderr'])
                );
            }

            return self::fromDaemonPubkeyJson($res['stdout'], $tmp, true);
        } catch (Throwable $e) {
            @unlink($tmp);
            throw $e;
        }
    }

    /**
     * Construct a deterministic `hybrid-ed25519-mldsa65` signer from raw 64-byte
     * seed bytes. Refuses 32-byte standalone Ed25519 seeds fail-closed.
     */
    public static function fromSeed(string $seed): self
    {
        if (strlen($seed) === 32) {
            throw new RuntimeException(
                self::ERR_STANDALONE_ED25519_RETIRED . ' (got 32-byte ed25519 seed; 64-byte hybrid seed required)'
            );
        }
        if (strlen($seed) !== 64) {
            throw new RuntimeException('hybrid-ed25519-mldsa65 seed must be exactly 64 bytes');
        }

        return self::fromSeedHex(bin2hex($seed));
    }

    /**
     * Load this producer's key, generating and persisting a `0600`
     * `hybrid-ed25519-mldsa65` keyfile on first use via `gnode-daemon receipt-keygen`.
     *
     * When the keyfile already exists, `gnode-daemon receipt-pubkey` loads it
     * and automatically upgrades legacy `ed25519:<64-hex>` keyfiles in place to
     * `hybrid-ed25519-mldsa65:<128-hex>` (preserving the Ed25519 seed in bytes [..32]).
     */
    public static function loadOrGenerate(string $path): self
    {
        if (file_exists($path)) {
            if (!is_readable($path)) {
                throw new RuntimeException("unreadable signing key at {$path}");
            }
            $res = self::runDaemon(['receipt-pubkey', '--key-file', $path]);
            if ($res['exit'] !== 0) {
                throw new RuntimeException(
                    "gnode-daemon receipt-pubkey failed for {$path}: " . trim($res['stderr'])
                );
            }

            return self::fromDaemonPubkeyJson($res['stdout'], $path, false);
        }

        $dir = dirname($path);
        if ($dir !== '' && !is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException("cannot create key directory {$dir}");
        }

        $res = self::runDaemon(['receipt-keygen', '--out', $path]);
        if ($res['exit'] !== 0) {
            throw new RuntimeException(
                "gnode-daemon receipt-keygen failed for {$path}: " . trim($res['stderr'])
            );
        }

        return self::fromDaemonPubkeyJson($res['stdout'], $path, false);
    }

    public function alg(): string
    {
        return $this->alg;
    }

    /** Raw 1984-byte hybrid public key (`ed25519_pk[32] || mldsa65_pk[1952]`). */
    public function publicKey(): string
    {
        $raw = hex2bin($this->publicKeyHex);
        if ($raw === false) {
            throw new RuntimeException('corrupt internal public key hex');
        }

        return $raw;
    }

    /** Lowercase 3968-char hex hybrid public key. */
    public function publicKeyHex(): string
    {
        return $this->publicKeyHex;
    }

    /**
     * Short fingerprint: first 8 bytes of sha256(public key), lowercase hex (16 chars).
     */
    public function signerId(): string
    {
        return $this->signerId;
    }

    /**
     * Sign raw canonical receipt bytes over stdin via `gnode-daemon receipt-sign`.
     * Returns the 6746-char lowercase hex `hybrid-ed25519-mldsa65` signature.
     */
    public function sign(string $canonicalBytes): string
    {
        if ($this->alg === self::ALG_ED25519) {
            throw new RuntimeException(self::ERR_STANDALONE_ED25519_RETIRED);
        }
        if ($this->alg !== self::ALG_HYBRID_PQ) {
            throw new RuntimeException(
                "unsupported receipt signing algorithm '{$this->alg}'; only " . self::ALG_HYBRID_PQ . ' is permitted'
            );
        }

        $res = self::runDaemon(['receipt-sign', '--key-file', $this->keyFile], $canonicalBytes);
        if ($res['exit'] !== 0) {
            throw new RuntimeException(
                'gnode-daemon receipt-sign failed: ' . trim($res['stderr'])
            );
        }

        $data = json_decode($res['stdout'], true);
        if (
            !is_array($data)
            || !isset($data['alg'], $data['sig'])
            || !is_string($data['alg'])
            || !is_string($data['sig'])
        ) {
            throw new RuntimeException('malformed JSON output from gnode-daemon receipt-sign');
        }
        if ($data['alg'] === self::ALG_ED25519) {
            throw new RuntimeException(self::ERR_STANDALONE_ED25519_RETIRED);
        }
        if ($data['alg'] !== self::ALG_HYBRID_PQ) {
            throw new RuntimeException(
                "gnode-daemon receipt-sign returned unexpected algorithm '{$data['alg']}'"
            );
        }

        $sigHex = strtolower(trim($data['sig']));
        if (strlen($sigHex) !== self::HYBRID_SIG_HEX_LEN || !ctype_xdigit($sigHex)) {
            throw new RuntimeException(
                'invalid hybrid-ed25519-mldsa65 signature hex length: expected ' . self::HYBRID_SIG_HEX_LEN
            );
        }

        return $sigHex;
    }

    /** The registry value a verifier stores: `hybrid-ed25519-mldsa65:<3968-hex>`. */
    public function registryValue(): string
    {
        return $this->alg . ':' . $this->publicKeyHex;
    }

    /**
     * Verify a raw hybrid PQ receipt signature over canonical bytes via
     * `gnode-daemon receipt-verify`. Fails closed on standalone `ed25519`,
     * malformed input, or any Ed25519/ML-DSA-65 tamper.
     */
    public static function verifyRawSignature(
        string $alg,
        string $registryValue,
        string $canonicalBytes,
        string $sigHex
    ): bool {
        $resolvedAlg = trim($alg);
        if ($resolvedAlg === self::ALG_ED25519 || $resolvedAlg !== self::ALG_HYBRID_PQ) {
            return false;
        }

        $parts = explode(':', trim($registryValue), 2);
        if (count($parts) !== 2) {
            return false;
        }
        $regAlg = trim($parts[0]);
        $pkHex = strtolower(trim($parts[1]));
        if ($regAlg === self::ALG_ED25519 || $regAlg !== self::ALG_HYBRID_PQ) {
            return false;
        }
        if (strlen($pkHex) !== self::HYBRID_PUBKEY_HEX_LEN || !ctype_xdigit($pkHex)) {
            return false;
        }

        $sig = strtolower(trim($sigHex));
        if (strlen($sig) !== self::HYBRID_SIG_HEX_LEN || !ctype_xdigit($sig)) {
            return false;
        }

        $res = self::runDaemon(
            [
                'receipt-verify',
                '--alg',
                $resolvedAlg,
                '--pubkey',
                $regAlg . ':' . $pkHex,
                '--sig',
                $sig,
            ],
            $canonicalBytes
        );

        return $res['exit'] === 0 && trim($res['stdout']) === 'OK';
    }

    /**
     * Resolve the `gnode-daemon` binary used for offline Hybrid PQ crypto.
     *
     * Resolution order:
     * 1. `getenv('GNODE_RECEIPT_BIN')`
     * 2. `/opt/geodineum/gNode/daemon/target/release/gnode-daemon`
     * 3. `/home/august/gh/gNode/daemon/target/release/gnode-daemon`
     * 4. `gnode-daemon` on `PATH`
     */
    public static function resolveBinary(): string
    {
        $envBin = getenv('GNODE_RECEIPT_BIN');
        if (is_string($envBin) && trim($envBin) !== '') {
            $candidate = trim($envBin);
            if (str_contains($candidate, '/') || str_contains($candidate, DIRECTORY_SEPARATOR)) {
                if (is_file($candidate) && is_executable($candidate)) {
                    return $candidate;
                }
                throw new RuntimeException("GNODE_RECEIPT_BIN is not an executable file: {$candidate}");
            }
            $onPath = self::findOnPath($candidate);
            if ($onPath !== null) {
                return $onPath;
            }
            throw new RuntimeException("GNODE_RECEIPT_BIN binary not found on PATH: {$candidate}");
        }

        $candidates = [
            '/opt/geodineum/gNode/daemon/target/release/gnode-daemon',
            '/home/august/gh/gNode/daemon/target/release/gnode-daemon',
        ];
        foreach ($candidates as $path) {
            if (is_file($path) && is_executable($path)) {
                return $path;
            }
        }

        $onPath = self::findOnPath('gnode-daemon');
        if ($onPath !== null) {
            return $onPath;
        }

        throw new RuntimeException(
            'gnode-daemon binary not found; set GNODE_RECEIPT_BIN or install gnode-daemon'
        );
    }

    private static function findOnPath(string $binary): ?string
    {
        $pathEnv = getenv('PATH');
        if (!is_string($pathEnv) || $pathEnv === '') {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $binary;
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Execute a `gnode-daemon` offline subcommand directly via `proc_open`
     * (array argv, no shell) with optional stdin bytes.
     *
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private static function runDaemon(array $args, string $stdin = ''): array
    {
        $cmd = array_merge([self::resolveBinary()], $args);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($cmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('failed to execute gnode-daemon via proc_open');
        }

        $len = strlen($stdin);
        $written = 0;
        while ($written < $len) {
            $chunk = @fwrite($pipes[0], substr($stdin, $written));
            if ($chunk === false || $chunk === 0) {
                break;
            }
            $written += $chunk;
        }
        fclose($pipes[0]);

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exit = proc_close($proc);

        return [
            'exit' => $exit,
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
        ];
    }

    private static function fromDaemonPubkeyJson(
        string $stdout,
        string $keyFile,
        bool $ephemeral
    ): self {
        $data = json_decode($stdout, true);
        if (
            !is_array($data)
            || !isset($data['alg'], $data['public_hex'], $data['signer_id'])
            || !is_string($data['alg'])
            || !is_string($data['public_hex'])
            || !is_string($data['signer_id'])
        ) {
            throw new RuntimeException('malformed JSON output from gnode-daemon receipt key command');
        }

        return new self(
            $data['alg'],
            $keyFile,
            $data['public_hex'],
            $data['signer_id'],
            $ephemeral
        );
    }
}

<?php

declare(strict_types=1);

namespace gCore\gNode\Tests\Unit;

use gCore\gNode\Receipt\NodeSigner;
use gCore\gNode\Receipt\Receipt;
use gCore\gNode\Receipt\ReceiptEmitter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The PHP producer/verifier must reproduce the SHARED Hybrid Post-Quantum
 * receipt vectors (`hybrid-ed25519-mldsa65`) byte-for-byte, and reject
 * standalone `ed25519` fail-closed.
 *
 * Both RFC 8032 Ed25519 and NIST FIPS 204 ML-DSA-65 (deterministic, context=b"")
 * are 100% deterministic: a fixed 64-byte hybrid seed (07*32 || 08*32) over
 * fixed canonical bytes yields one bit-identical 1984-byte pubkey (3968 hex)
 * and 3373-byte signature (6746 hex).
 */
final class ReceiptVectorsTest extends TestCase
{
    /** @return array<string, mixed> */
    private function vectors(): array
    {
        $path = __DIR__ . '/../receipt-vectors.json';
        self::assertFileExists(
            $path,
            'receipt-vectors.json is missing — it is the shared fixture, and '
            . 'byte-identical copies must exist across gNode and clients'
        );
        $data = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($data, 'receipt-vectors.json is not valid JSON');

        return $data;
    }

    private static function flipHexByte(string $hex, int $byteOffset): string
    {
        $raw = hex2bin($hex);
        self::assertIsString($raw);
        $raw[$byteOffset] = chr(ord($raw[$byteOffset]) ^ 0x01);

        return bin2hex($raw);
    }

    public function testPublicKeyAndFingerprintMatchTheSharedVectors(): void
    {
        $v = $this->vectors();
        $h = $v['hybrid_ed25519_mldsa65'];

        $signer = NodeSigner::fromSeedHex($h['signer_key']['seed_hex']);

        self::assertSame(Receipt::ALG_HYBRID_PQ, $signer->alg());
        self::assertSame(3968, strlen($signer->publicKeyHex()));
        self::assertSame(
            $h['signer_key']['public_hex'],
            $signer->publicKeyHex(),
            'hybrid public key derivation drifted from the shared vectors'
        );
        self::assertSame(
            $h['signer_key']['signer_id'],
            $signer->signerId(),
            'signer fingerprint drifted — verifiers resolve receipts by this'
        );
        self::assertSame(
            'hybrid-ed25519-mldsa65:' . $h['signer_key']['public_hex'],
            $signer->registryValue()
        );
    }

    public function testCanonicalBytesAndSignatureMatchTheSharedVectors(): void
    {
        $v = $this->vectors();
        $h = $v['hybrid_ed25519_mldsa65'];
        $signer = NodeSigner::fromSeedHex($h['signer_key']['seed_hex']);

        $r = $h['receipt'];
        $receipt = new Receipt(
            $r['correlation_id'],
            $r['command'],
            $r['status'],
            $r['error'],
            $r['site'],
            $r['node'],
            $r['ts_ms'],
            $r['body_ref'],
            $r['body']
        );
        $receipt->sign($signer);

        self::assertSame(Receipt::ALG_HYBRID_PQ, $receipt->alg);
        self::assertSame($h['signer_key']['signer_id'], $receipt->signer);
        self::assertSame(
            $r['body_hash'],
            $receipt->bodyHash,
            'body hash drifted from the shared vectors'
        );
        self::assertSame(
            $h['canonical_bytes_utf8'],
            $receipt->canonicalBytes(),
            'canonical bytes drifted — every other producer and verifier in the '
            . 'ecosystem now disagrees with this one'
        );
        self::assertSame(6746, strlen($receipt->sig));
        self::assertSame(
            $h['signature_hex'],
            $receipt->sig,
            'hybrid signature drifted from the shared vectors'
        );
        self::assertTrue(
            $receipt->verify($signer->registryValue()),
            'untampered hybrid receipt must verify'
        );
    }

    /**
     * Both halves of the composite hybrid signature (Ed25519 bytes 0..63 and
     * ML-DSA-65 bytes 64..3372) AND the canonical payload MUST verify strictly.
     */
    public function testVerifyRejectsEd25519FlipMlDsa65FlipAndPayloadTamper(): void
    {
        $v = $this->vectors();
        $h = $v['hybrid_ed25519_mldsa65'];
        $signer = NodeSigner::fromSeedHex($h['signer_key']['seed_hex']);
        $registryValue = $signer->registryValue();

        $r = $h['receipt'];
        $makeSigned = static function () use ($r, $signer): Receipt {
            $receipt = new Receipt(
                $r['correlation_id'],
                $r['command'],
                $r['status'],
                $r['error'],
                $r['site'],
                $r['node'],
                $r['ts_ms'],
                $r['body_ref'],
                $r['body']
            );
            $receipt->sign($signer);

            return $receipt;
        };

        $valid = $makeSigned();
        self::assertTrue($valid->verify($registryValue));

        // Flip 1 bit in the Ed25519 portion (byte 0, inside 0..63).
        $edFlipped = $makeSigned();
        $edFlipped->sig = self::flipHexByte($edFlipped->sig, 0);
        self::assertFalse(
            $edFlipped->verify($registryValue),
            'bit flip in Ed25519 half of hybrid signature MUST fail verification'
        );

        // Flip 1 bit in the ML-DSA-65 portion (byte 64, inside 64..3372).
        $pqFlipped = $makeSigned();
        $pqFlipped->sig = self::flipHexByte($pqFlipped->sig, 64);
        self::assertFalse(
            $pqFlipped->verify($registryValue),
            'bit flip in ML-DSA-65 half of hybrid signature MUST fail verification'
        );

        // Alter a signed payload field after signing.
        $payloadTampered = $makeSigned();
        $payloadTampered->status = 'failed';
        self::assertFalse(
            $payloadTampered->verify($registryValue),
            'a receipt altered after signing MUST NOT verify'
        );

        // Signer fingerprint mismatch must fail closed.
        $wrongSigner = $makeSigned();
        $wrongSigner->signer = '0000000000000000';
        self::assertFalse(
            $wrongSigner->verify($registryValue),
            'signer fingerprint mismatch MUST fail verification'
        );
    }

    /**
     * Standalone `ed25519` receipts from `rejected_standalone_ed25519` MUST fail
     * closed, and standalone 32-byte Ed25519 seeds MUST be refused.
     */
    public function testStandaloneEd25519IsRejectedFailClosed(): void
    {
        $v = $this->vectors();
        $rej = $v['rejected_standalone_ed25519'];
        $r = $rej['receipt'];

        $receipt = new Receipt(
            $r['correlation_id'],
            $r['command'],
            $r['status'],
            $r['error'],
            $r['site'],
            $r['node'],
            $r['ts_ms'],
            $r['body_ref'],
            $r['body']
        );
        $receipt->alg = $rej['alg'];
        $receipt->sig = $rej['signature_hex'];
        $receipt->signer = $rej['signer_key']['signer_id'];

        self::assertSame($rej['canonical_bytes_utf8'], $receipt->canonicalBytes());

        $edRegistryValue = 'ed25519:' . $rej['signer_key']['public_hex'];
        self::assertFalse(
            $receipt->verify($edRegistryValue),
            'standalone ed25519 receipt MUST be rejected fail-closed'
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('standalone ed25519 receipts are retired');
        NodeSigner::fromSeedHex($rej['signer_key']['seed_hex']);
    }

    /**
     * Absent optionals are SIGNED as empty lines but OMITTED from the wire,
     * while populated fields match `gNode/daemon/src/integration/receipt.rs::to_fields()`.
     */
    public function testAbsentOptionalsAreSignedEmptyAndStreamFieldsMatchDaemon(): void
    {
        $receipt = new Receipt('c', 'cmd', 'ok', null, 's', 'n', 1, 'ref', 'b');
        $canonical = $receipt->canonicalBytes();

        self::assertStringContainsString("\ne=\n", $canonical);
        self::assertStringContainsString("\npid=\n", $canonical);
        self::assertStringContainsString("\nfid=\n", $canonical);

        $fields = $receipt->toStreamFields();
        self::assertSame($fields, $receipt->toFields());
        self::assertSame(
            ['v', 'cid', 'cmd', 'st', 'ss', 'sn', 'ts', 'bref', 'bh'],
            array_keys($fields)
        );

        $receipt->error = 'boom';
        $receipt->parentId = 'p-1';
        $receipt->flowId = 'f-1';
        $receipt->waitMs = 12;
        $receipt->workMs = 34;
        $receipt->model = 'llama';
        $receipt->alg = Receipt::ALG_HYBRID_PQ;
        $receipt->sig = 'ab';
        $receipt->signer = '0123456789abcdef';

        self::assertSame(
            [
                'v', 'cid', 'cmd', 'st', 'ss', 'sn', 'ts', 'bref', 'bh',
                'e', 'pid', 'fid', 'wait_ms', 'work_ms', 'model',
                'alg', 'sig', 'signer',
            ],
            array_keys($receipt->toStreamFields())
        );

        $beforeCanonical = $receipt->canonicalBytes();
        $receipt->placement = 'gflow@node-alpha';
        $receipt->rrCounter = 7;

        self::assertSame(
            $beforeCanonical,
            $receipt->canonicalBytes(),
            'routing operational fields must not alter v=1 canonicalBytes()'
        );
        $withRouting = $receipt->toStreamFields();
        self::assertSame('gflow@node-alpha', $withRouting['placement'] ?? null);
        self::assertSame('7', $withRouting['rr_counter'] ?? null);
        self::assertSame(
            [
                'v', 'cid', 'cmd', 'st', 'ss', 'sn', 'ts', 'bref', 'bh',
                'e', 'pid', 'fid', 'wait_ms', 'work_ms', 'model',
                'placement', 'rr_counter',
                'alg', 'sig', 'signer',
            ],
            array_keys($withRouting)
        );
    }

    /**
     * `alg` must be inside the signed bytes, or an attacker could rewrite it to
     * a weaker scheme without invalidating the signature.
     */
    public function testAlgorithmIsCoveredBySignature(): void
    {
        $v = $this->vectors();
        $signer = NodeSigner::fromSeedHex($v['hybrid_ed25519_mldsa65']['signer_key']['seed_hex']);

        $receipt = new Receipt('c', 'cmd', 'ok', null, 's', 'n', 1, 'ref', 'b');
        self::assertStringNotContainsString('alg=hybrid-ed25519-mldsa65', $receipt->canonicalBytes());

        $receipt->sign($signer);
        self::assertStringContainsString("alg=hybrid-ed25519-mldsa65\n", $receipt->canonicalBytes());
    }

    /**
     * A legacy `ed25519:<64-hex>` keyfile on disk MUST automatically upgrade
     * in place to `0600` `hybrid-ed25519-mldsa65:<128-hex>` on load, preserving
     * the Ed25519 seed in bytes `[..32]` and producing verifiable Hybrid PQ receipts.
     */
    public function testLegacyEd25519KeyfileAutoUpgradesOnLoad(): void
    {
        $dir = sys_get_temp_dir() . '/gnode_receipt_upgrade_' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700, true));
        $keyPath = $dir . '/receipt_signing.key';
        $legacySeedHex = str_repeat('07', 32);

        try {
            file_put_contents($keyPath, "ed25519:{$legacySeedHex}\n");
            chmod($keyPath, 0600);

            $signer = NodeSigner::loadOrGenerate($keyPath);
            self::assertSame(Receipt::ALG_HYBRID_PQ, $signer->alg());
            self::assertSame(3968, strlen($signer->publicKeyHex()));
            self::assertStringStartsWith('hybrid-ed25519-mldsa65:', $signer->registryValue());

            // Verify keyfile on disk was atomically rewritten to hybrid-ed25519-mldsa65
            // preserving the original Ed25519 seed in the first 64 hex chars (32 bytes).
            $onDisk = trim((string) file_get_contents($keyPath));
            $parts = explode(':', $onDisk, 2);
            self::assertCount(2, $parts);
            self::assertSame(Receipt::ALG_HYBRID_PQ, $parts[0]);
            self::assertSame(128, strlen($parts[1]));
            self::assertStringStartsWith($legacySeedHex, $parts[1]);

            clearstatcache(true, $keyPath);
            self::assertSame(0600, fileperms($keyPath) & 0777);

            // Reloading the upgraded file yields the exact same identity and signs/verifies cleanly.
            $reloaded = NodeSigner::loadOrGenerate($keyPath);
            self::assertSame($signer->publicKeyHex(), $reloaded->publicKeyHex());
            self::assertSame($signer->signerId(), $reloaded->signerId());

            $receipt = new Receipt('req-up', 'ping', 'ok', null, 'site', 'node', 100, 'ref', 'body');
            $receipt->sign($reloaded);
            self::assertSame(6746, strlen($receipt->sig));
            self::assertTrue($receipt->verify($reloaded->registryValue()));
        } finally {
            @unlink($keyPath);
            @rmdir($dir);
        }
    }

    /**
     * `loadOrGenerate()` on an absent path creates a `0600` Hybrid PQ keyfile
     * and reloads the exact same identity on subsequent calls.
     */
    public function testLoadOrGenerateCreatesAndReloadsHybridKeyfile(): void
    {
        $dir = sys_get_temp_dir() . '/gnode_receipt_gen_' . bin2hex(random_bytes(8));
        $keyPath = $dir . '/receipt_signing.key';

        try {
            $first = NodeSigner::loadOrGenerate($keyPath);
            self::assertFileExists($keyPath);
            clearstatcache(true, $keyPath);
            self::assertSame(0600, fileperms($keyPath) & 0777);
            self::assertSame(Receipt::ALG_HYBRID_PQ, $first->alg());
            self::assertSame(3968, strlen($first->publicKeyHex()));

            $second = NodeSigner::loadOrGenerate($keyPath);
            self::assertSame($first->publicKeyHex(), $second->publicKeyHex());
            self::assertSame($first->signerId(), $second->signerId());
        } finally {
            @unlink($keyPath);
            @rmdir($dir);
        }
    }

    /**
     * `ReceiptEmitter` publishes `hybrid-ed25519-mldsa65:<3968-hex>` to
     * `{constellation}:gnode:receipt_pubkeys` and emits signed Hybrid PQ
     * receipt fields to `{site}:gnode:receipts:<env>`.
     */
    public function testReceiptEmitterPublishesHybridPubkeyAndEmitsSignedReceipt(): void
    {
        $v = $this->vectors();
        $h = $v['hybrid_ed25519_mldsa65'];
        $signer = NodeSigner::fromSeedHex($h['signer_key']['seed_hex']);
        $r = $h['receipt'];

        $redis = $this->createMock(\Redis::class);
        $redis->expects(self::once())
            ->method('hSet')
            ->with(
                '{geodineum}:gnode:receipt_pubkeys',
                $h['signer_key']['signer_id'],
                'hybrid-ed25519-mldsa65:' . $h['signer_key']['public_hex']
            )
            ->willReturn(1);

        $redis->expects(self::once())
            ->method('xAdd')
            ->with(
                '{site}:gnode:receipts:production',
                '*',
                self::callback(static function (array $fields) use ($h): bool {
                    return ($fields['alg'] ?? '') === Receipt::ALG_HYBRID_PQ
                        && ($fields['sig'] ?? '') === $h['signature_hex']
                        && ($fields['signer'] ?? '') === $h['signer_key']['signer_id']
                        && ($fields['bh'] ?? '') === $h['receipt']['body_hash'];
                }),
                0,
                true
            )
            ->willReturn('1700000000000-0');

        $redis->expects(self::once())
            ->method('rawCommand')
            ->with('XTRIM', '{site}:gnode:receipts:production', 'MINID', '~', '0-0')
            ->willReturn(0);

        $emitter = new ReceiptEmitter($redis, $signer, $r['node'], 'production');
        self::assertTrue($emitter->publishPubkey('geodineum'));
        self::assertSame(
            '1700000000000-0',
            $emitter->emit(
                $r['correlation_id'],
                $r['command'],
                $r['status'],
                $r['error'],
                $r['site'],
                $r['body_ref'],
                $r['body'],
                $r['ts_ms']
            )
        );
    }
}

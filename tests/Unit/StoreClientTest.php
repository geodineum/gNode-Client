<?php
declare(strict_types=1);
namespace gCore\gNode\Tests\Unit;

use gCore\gNode\gNodeClient as Client;
use gCore\gNode\Exception\StoreException;
use gCore\gNode\Storage\StorageInterface;
use gCore\gNode\Store\StoreClient;
use PHPUnit\Framework\TestCase;

/**
 * STORE read-back without a daemon: what reaches the wire, and every way an answer that is
 * not a list of records could be taken for one. The relay and STORE themselves are proven
 * on a throwaway ValKey by Geodineum-STORE's scripts/s45-cycle.sh.
 */
final class StoreClientTest extends TestCase
{
    /** @var array<int,array> */
    private array $sent = [];

    private function storage(): StorageInterface
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->method('isConnected')->willReturn(true);
        $storage->method('ping')->willReturn(true);
        return $storage;
    }

    /** @param array|null|\Throwable $reply */
    private function store($reply, int $timeoutMs = 10000): StoreClient
    {
        $client = $this->getMockBuilder(Client::class)
            ->setConstructorArgs([$this->storage(), 'web', 'test-node', ['use_fallback' => false]])
            ->onlyMethods(['relay'])
            ->getMock();
        $client->method('relay')->willReturnCallback(function (string $t, string $c, array $p, ?int $ms) use ($reply) {
            $this->sent[] = [$t, $c, $p, $ms];
            if ($reply instanceof \Throwable) {
                throw $reply;
            }
            return $reply;
        });
        return new StoreClient($client, $timeoutMs);
    }

    private static function ok($result): array
    {
        return ['id' => 'rl-1', 'status' => 'ok', 'result' => $result, 'error' => null, 'timestamp' => 1];
    }

    private static function error(string $e): array
    {
        return ['id' => 'rl-1', 'status' => 'error', 'result' => null, 'error' => $e, 'timestamp' => 1];
    }

    private function reasonOf(callable $f): string
    {
        try {
            $f();
        } catch (StoreException $e) {
            return $e->getReason();
        }
        $this->fail('no StoreException');
    }

    public function testListSendsOnlyWhatWasAskedToStore(): void
    {
        $rec = ['kind' => 'app.booking.created', 'site' => 'web', 'idem' => 'geodineum:web:app.booking.created:2-0', 'ts' => 2, 'payload' => '{"id":"b2","seats":"3"}'];
        $out = $this->store(self::ok(['records' => [$rec], 'limit' => 5, 'adapter' => 'sqlite-local']), 2500)
            ->list('app.booking.created', ['limit' => 5, 'since' => 1, 'until' => 3, 'subject' => 'web.u.1', 'path' => '2026/11']);
        self::assertSame([$rec], $out);
        self::assertSame(['geodineum_store', 'store_list',
            ['kind' => 'app.booking.created', 'limit' => 5, 'since' => 1, 'until' => 3, 'subject' => 'web.u.1', 'path' => '2026/11'], 2500], $this->sent[0]);
        self::assertSame(['id' => 'b2', 'seats' => '3'], StoreClient::payload($out[0]));
    }

    public function testGetAnswersTheRecordOrNull(): void
    {
        $rec = ['kind' => 'app.event', 'idem' => 'x'];
        self::assertSame($rec, $this->store(self::ok(['record' => $rec, 'adapter' => 'a']))->get('app.event', 'x', 'web.u.1'));
        self::assertSame(['kind' => 'app.event', 'idem' => 'x', 'subject' => 'web.u.1'], $this->sent[0][2]);
        self::assertNull($this->store(self::ok(['record' => null, 'adapter' => 'a']))->get('app.event', 'x'));
        self::assertSame(['kind' => 'app.event', 'idem' => 'x'], $this->sent[1][2]);
    }

    public function testPingIsPong(): void
    {
        self::assertTrue($this->store(self::ok('pong'))->ping());
        self::assertSame([], $this->sent[0][2]);
    }

    public function testABadRequestIsRefusedBeforeTheWire(): void
    {
        $s = $this->store(self::ok(['records' => []]));
        foreach ([
            fn () => $s->list('Not A Kind'),
            fn () => $s->list('app'),
            fn () => $s->list('app.x', ['limit' => 0]),
            fn () => $s->list('app.x', ['limit' => 101]),
            fn () => $s->list('app.x', ['limit' => '5']),
            fn () => $s->list('app.x', ['since' => '1']),
            fn () => $s->list('app.x', ['path' => '']),
            fn () => $s->list('app.x', ['sinse' => 1]),
            fn () => $s->get('app.x', ''),
        ] as $i => $f) {
            self::assertSame(StoreException::INVALID, $this->reasonOf($f), (string) $i);
        }
        self::assertSame([], $this->sent, 'nothing was sent');
    }

    public function testEachRefusalNamesWhoRefused(): void
    {
        $cases = [
            'Relay denied by policy: quimba_cafe may not reach geodineum_store (label:persistence)' => StoreException::DENIED,
            'Relay denied by policy: gschedule may not reach geodineum_store (layer)' => StoreException::DENIED,
            'Relay target not found: geodineum_store has no placement' => StoreException::UNROUTABLE,
            'Relay error: boom' => StoreException::UNROUTABLE,
            'kind mail.message is not served over the relay' => StoreException::NOT_SERVED,
            'retry: adapter sqlite-local exited' => StoreException::RETRY,
            'kind (dotted lowercase) required' => StoreException::REFUSED,
            'no adapter keeps app.x' => StoreException::REFUSED,
        ];
        foreach ($cases as $error => $reason) {
            self::assertSame($reason, $this->reasonOf(fn () => $this->store(self::error($error))->list('app.x')), $error);
        }
        self::assertTrue((new StoreException('', StoreException::RETRY))->isRetryable());
        self::assertFalse((new StoreException('', StoreException::DENIED))->isRetryable());
    }

    public function testSilenceAndHalfAnswersAreNotRecords(): void
    {
        self::assertSame(StoreException::TIMEOUT, $this->reasonOf(fn () => $this->store(null)->list('app.x')));
        self::assertSame(StoreException::UNREACHABLE, $this->reasonOf(fn () => $this->store(new \RuntimeException('NOPERM'))->list('app.x')));
        self::assertSame(StoreException::MALFORMED, $this->reasonOf(fn () => $this->store(self::ok(['limit' => 5]))->list('app.x')));
        self::assertSame(StoreException::MALFORMED, $this->reasonOf(fn () => $this->store(self::ok(null))->list('app.x')));
        self::assertSame(StoreException::MALFORMED, $this->reasonOf(fn () => $this->store(self::ok([]))->get('app.x', 'i')));
        self::assertSame(StoreException::MALFORMED, $this->reasonOf(fn () => $this->store(['id' => 'rl-1'])->list('app.x')));
        self::assertSame(StoreException::MALFORMED, $this->reasonOf(fn () => StoreClient::payload(['payload' => 'not json'])));
    }

    public function testRelayWritesOneCommandForTheTargetAndLeavesTheDaemonFlagAlone(): void
    {
        $written = [];
        $client = $this->getMockBuilder(Client::class)
            ->setConstructorArgs([$this->storage(), 'web', 'test-node', ['use_fallback' => false]])
            ->onlyMethods(['sendRawMessage', 'luaGet', 'luaDel'])
            ->getMock();
        $client->method('sendRawMessage')->willReturnCallback(function (array $f, ?string $id) use (&$written) {
            $written[] = [$f, $id];
            return '1-0';
        });
        $answer = null;
        $client->method('luaGet')->willReturnCallback(function (string $key) use (&$answer, &$written) {
            return $answer === null ? false : json_encode(['id' => $written[0][1], 'status' => 'ok', 'result' => $answer]);
        });
        $client->method('luaDel')->willReturn(true);

        $answer = 'pong';
        $r = $client->relay('geodineum_store', 'ping', [], 200);
        self::assertSame('pong', $r['result']);
        [$f, $id] = $written[0];
        self::assertSame($id, $f['id']);
        self::assertMatchesRegularExpression('/^rl-[0-9a-f]{24}$/', $id);
        self::assertSame(['c', 'ping', '{}', 'web', 'test-node', 'geodineum_store'], [$f['t'], $f['c'], $f['p'], $f['ss'], $f['sn'], $f['_rt']]);

        $answer = null;
        $flag = new \ReflectionProperty(Client::class, 'daemonUnreachable');
        $flag->setAccessible(true);
        $log = ini_set('error_log', '/dev/null');
        try {
            self::assertNull($client->relay('geodineum_store', 'store_list', ['kind' => 'app.x'], 30));
        } finally {
            ini_set('error_log', (string) $log);
        }
        self::assertSame('{"kind":"app.x"}', $written[1][0]['p']);
        self::assertFalse($flag->getValue($client), "a target's silence does not mark the daemon unreachable");
    }

    public function testTheClientBuildsOneStoreClient(): void
    {
        $client = new Client($this->storage(), 'web', 'test-node', ['use_fallback' => false]);
        self::assertSame($client->getStore(), $client->getStore());
    }
}

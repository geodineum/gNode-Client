<?php
declare(strict_types=1);
namespace gCore\gNode\Tests\Unit;

use gCore\gNode\Storage\ValKeyStorage;
use PHPUnit\Framework\TestCase;

/** The last error reply leaves the storage as text, never the connection; getRedis() stays closed. */
final class LastErrorTest extends TestCase
{
    private function storage(?\Redis $redis, bool $connected): ValKeyStorage
    {
        $s = (new \ReflectionClass(ValKeyStorage::class))->newInstanceWithoutConstructor();
        $s->redis = $redis;
        (new \ReflectionProperty(ValKeyStorage::class, 'connected'))->setValue($s, $connected);
        return $s;
    }

    public function testTheLastErrorReplyIsTold(): void
    {
        $r = $this->createMock(\Redis::class);
        $r->method('getLastError')->willReturn('NOPERM this user has no permissions to access one of the keys');
        self::assertSame('NOPERM this user has no permissions to access one of the keys', $this->storage($r, true)->lastError());
    }

    public function testNoErrorIsEmpty(): void
    {
        $r = $this->createMock(\Redis::class);
        $r->method('getLastError')->willReturn(null);
        self::assertSame('', $this->storage($r, true)->lastError());
        self::assertSame('', $this->storage(null, false)->lastError());
    }

    public function testClearingReachesTheConnectionAndNeverThrows(): void
    {
        $r = $this->createMock(\Redis::class);
        $r->expects(self::once())->method('clearLastError')->willReturn(true);
        $this->storage($r, true)->clearLastError();
        $broken = $this->createMock(\Redis::class);
        $broken->method('clearLastError')->willThrowException(new \RedisException('gone'));
        $this->storage($broken, true)->clearLastError();
        $broken->method('getLastError')->willThrowException(new \RedisException('gone'));
        self::assertSame('', $this->storage($broken, true)->lastError());
    }
}

<?php
declare(strict_types=1);
namespace gCore\gNode\Tests\Unit;

use PHPUnit\Framework\TestCase;
use gCore\gNode\Storage\ValKeyStorage;

/** xTrim reaches phpredis with the threshold it takes (a string in phpredis 6), so a site's stream cap works under strict_types. */
final class XTrimTest extends TestCase
{
    private function storage(\Redis $redis): ValKeyStorage
    {
        $s = (new \ReflectionClass(ValKeyStorage::class))->newInstanceWithoutConstructor();
        $p = new \ReflectionProperty(ValKeyStorage::class, 'redis');
        $p->setValue($s, $redis);
        return $s;
    }

    public function testApproximateTrimPassesTheThresholdPhpredisTakes(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->once())->method('xTrim')->with('{a_nl}:forms:x', '5000', true)->willReturn(3);
        $this->assertSame(3, $this->storage($redis)->xTrim('{a_nl}:forms:x', 5000, true));
    }

    public function testExactTrimToo(): void
    {
        $redis = $this->createMock(\Redis::class);
        $redis->expects($this->once())->method('xTrim')->with('{a_nl}:audit', '10', false)->willReturn(0);
        $this->assertSame(0, $this->storage($redis)->xTrim('{a_nl}:audit', 10));
    }
}

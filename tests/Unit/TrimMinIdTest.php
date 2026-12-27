<?php
declare(strict_types=1);
namespace gCore\gNode\Tests\Unit;

use gCore\gNode\Storage\ValKeyStorage;
use PHPUnit\Framework\TestCase;

/** A stream trimmed by age goes as XTRIM MINID through the storage, never through getRedis(). */
final class TrimMinIdTest extends TestCase
{
    public function testMinIdTrimAsksPhpredisForMinId(): void
    {
        $r = $this->createMock(\Redis::class);
        $r->expects(self::once())->method('xTrim')->with('{s}:relay', '1798351408000', true, true)->willReturn(7);
        $s = (new \ReflectionClass(ValKeyStorage::class))->newInstanceWithoutConstructor();
        $s->redis = $r;
        self::assertSame(7, $s->xTrimMinId('{s}:relay', '1798351408000'));
    }
}

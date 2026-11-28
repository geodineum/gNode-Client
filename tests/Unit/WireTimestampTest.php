<?php
declare(strict_types=1);
namespace gCore\gNode\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** gNode reads `ts` as whole milliseconds (i64): a decimal is discarded and the daemon's own clock used instead. */
final class WireTimestampTest extends TestCase
{
    public function testEveryTsWrittenToAStreamIsWholeMilliseconds(): void
    {
        $bad = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../src'));
        foreach ($files as $f) {
            if (!$f->isFile() || $f->getExtension() !== 'php') {
                continue;
            }
            foreach (file($f->getPathname()) as $n => $line) {
                if (preg_match("/'ts'(\s*=>|\]\s*=)\s*\(string\)\s*\(\s*microtime/", $line)) {
                    $bad[] = $f->getFilename() . ':' . ($n + 1);
                }
            }
        }
        $this->assertSame([], $bad, 'cast to (int) before (string): ' . implode(', ', $bad));
    }
}

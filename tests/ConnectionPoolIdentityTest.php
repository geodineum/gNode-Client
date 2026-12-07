<?php
declare(strict_types=1);

namespace gCore\gNode\Tests;

use gCore\gNode\ConnectionPool;
use gCore\gNode\gNodeClient;
use gCore\gNode\Storage\StorageInterface;
use PHPUnit\Framework\TestCase;

class ConnectionPoolIdentityTest extends TestCase
{
    public function testPoolKeyIsolatesDifferentAclUsers(): void
    {
        $kA = ConnectionPool::buildPoolKey('127.0.0.1', 47445, 0, 'gnode_client_site_a', 'secret-a');
        $kB = ConnectionPool::buildPoolKey('127.0.0.1', 47445, 0, 'gnode_client_site_b', 'secret-b');

        $this->assertNotSame($kA, $kB, 'Two sites must never share the same pool key');
        $this->assertStringNotContainsString('secret-a', $kA, 'Raw password must never appear in pool key');
        $this->assertStringNotContainsString('secret-b', $kB, 'Raw password must never appear in pool key');
    }

    public function testPoolKeyIsolatesDifferentPasswordsForSameUser(): void
    {
        $k1 = ConnectionPool::buildPoolKey('127.0.0.1', 47445, 0, 'gnode_client_site_a', 'good-pass');
        $k2 = ConnectionPool::buildPoolKey('127.0.0.1', 47445, 0, 'gnode_client_site_a', 'wrong-pass');

        $this->assertNotSame($k1, $k2, 'A wrong password must never reuse an authenticated socket');
    }

    public function testPoolKeyIsolatesAnonymousFromAuthenticated(): void
    {
        $anon = ConnectionPool::buildPoolKey('127.0.0.1', 47445, 0, null, null);
        $auth = ConnectionPool::buildPoolKey('127.0.0.1', 47445, 0, 'gnode_client_site_a', 'pass');

        $this->assertNotSame($anon, $auth);
    }

    public function testLuaHDelCallsFcallAndFallsBackToHDel(): void
    {
        $storage = $this->createMock(StorageInterface::class);
        $storage->expects($this->once())
            ->method('fcall')
            ->with('GNODE_HASH_HDEL', ['site1:api_keys'], ['key123', 'site1'])
            ->willReturn(1);

        $client = new gNodeClient($storage, 'site1');
        $this->assertTrue($client->luaHDel('site1:api_keys', 'key123'));

        $fallbackStorage = $this->createMock(StorageInterface::class);
        $fallbackStorage->expects($this->once())
            ->method('fcall')
            ->willThrowException(new \RuntimeException('ERR Function not found'));
        $fallbackStorage->expects($this->once())
            ->method('hDel')
            ->with('site1:api_keys', 'key123')
            ->willReturn(true);

        $fallbackClient = new gNodeClient($fallbackStorage, 'site1');
        $this->assertTrue($fallbackClient->luaHDel('site1:api_keys', 'key123'));
    }
}

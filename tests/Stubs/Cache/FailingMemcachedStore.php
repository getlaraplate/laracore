<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Cache;

use Illuminate\Cache\MemcachedStore;
use Memcached;
use Mockery;

/**
 * A memcached store on a client double that answers every call with the result code given, as a pool with a node
 * down.
 */
final class FailingMemcachedStore
{
    public static function answering(int $resultCode): MemcachedStore
    {
        $memcached = Mockery::mock(Memcached::class);
        $memcached->shouldReceive('getMulti')->andReturn(false);
        $memcached->shouldReceive('get')->andReturn(false);
        $memcached->shouldReceive('set')->andReturn(false);
        $memcached->shouldReceive('add')->andReturn(false);
        $memcached->shouldReceive('increment')->andReturn(false);
        $memcached->shouldReceive('getResultCode')->andReturn($resultCode);
        $memcached->shouldReceive('getResultMessage')->andReturn('SOME ERRORS WERE REPORTED');

        return new MemcachedStore($memcached);
    }
}

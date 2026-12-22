<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Test\Unit\Model;

use Idea89\Assistant\Model\StaffOrderRateLimit;
use Magento\Framework\App\CacheInterface;
use PHPUnit\Framework\TestCase;

class StaffOrderRateLimitTest extends TestCase
{
    /** @var array<string, string> */
    private array $store = [];

    private function limiter(): StaffOrderRateLimit
    {
        $this->store = [];
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn (string $k) => $this->store[$k] ?? false);
        $cache->method('save')->willReturnCallback(function (string $data, string $key) {
            $this->store[$key] = $data;
            return true;
        });
        return new StaffOrderRateLimit($cache);
    }

    public function testThirtyAreAllowedAndTheThirtyFirstIsNot(): void
    {
        $limiter = $this->limiter();
        for ($i = 1; $i <= 30; $i++) {
            $this->assertTrue($limiter->check('store:1')['allowed'], "request $i");
        }
        $blocked = $limiter->check('store:1');
        $this->assertFalse($blocked['allowed']);
        $this->assertGreaterThan(0, $blocked['retry_after']);
        $this->assertLessThanOrEqual(3600, $blocked['retry_after']);
    }

    public function testBucketsAreKeyedPerStore(): void
    {
        $limiter = $this->limiter();
        for ($i = 0; $i < 31; $i++) {
            $limiter->check('store:1');
        }
        $this->assertTrue($limiter->check('store:2')['allowed']);
    }

    public function testUsesItsOwnCacheKeyPrefix(): void
    {
        $limiter = $this->limiter();
        $limiter->check('store:1');
        foreach (array_keys($this->store) as $key) {
            $this->assertStringStartsWith('idea89_staff_order_lookup:', $key);
        }
    }

    public function testAnExpiredWindowStartsAgain(): void
    {
        $limiter = $this->limiter();
        $limiter->check('store:1');
        $key = array_key_first($this->store);
        $this->store[$key] = (string) json_encode(['attempts' => 99, 'window_start' => time() - 3601]);
        $this->assertTrue($limiter->check('store:1')['allowed']);
    }
}

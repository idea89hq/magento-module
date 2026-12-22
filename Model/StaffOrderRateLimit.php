<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Model;

use Magento\Framework\App\CacheInterface;

/**
 * Store-wide throttle for the staff order endpoint: 30 lookups per store per
 * hour, counted on every request that carried a valid pass (found or not).
 * Same cache-backed bucket as GuestLookupRateLimit, but keyed on the store
 * (not an IP: the caller is a team member's browser) and with its own key
 * prefix so the two never share a bucket.
 */
class StaffOrderRateLimit
{
    public const LIMIT_PER_WINDOW = 30;
    public const WINDOW_SECONDS   = 3600;

    private const CACHE_KEY_PREFIX = 'idea89_staff_order_lookup:';
    private const CACHE_TAG = 'IDEA89_RATE_LIMIT';

    public function __construct(
        private readonly CacheInterface $cache
    ) {}

    /**
     * @return array{allowed: bool, attempts: int, retry_after: int}
     */
    public function check(string $storeKey): array
    {
        $key = self::CACHE_KEY_PREFIX . substr(hash('sha256', $storeKey), 0, 24);
        $raw = $this->cache->load($key);
        $now = time();

        $attempts = 0;
        $windowStart = $now;
        if (is_string($raw) && $raw !== '') {
            $parsed = json_decode($raw, true);
            if (is_array($parsed)
                && isset($parsed['attempts'], $parsed['window_start'])
                && is_int($parsed['attempts'])
                && is_int($parsed['window_start'])
            ) {
                $attempts = $parsed['attempts'];
                $windowStart = $parsed['window_start'];
            }
        }

        if ($now - $windowStart >= self::WINDOW_SECONDS) {
            $attempts = 0;
            $windowStart = $now;
        }

        $attempts++;
        $allowed = $attempts <= self::LIMIT_PER_WINDOW;
        $retryAfter = $allowed ? 0 : max(0, ($windowStart + self::WINDOW_SECONDS) - $now);

        $remaining = ($windowStart + self::WINDOW_SECONDS) - $now;
        $this->cache->save(
            (string) json_encode(['attempts' => $attempts, 'window_start' => $windowStart]),
            $key,
            [self::CACHE_TAG],
            max(1, $remaining)
        );

        return ['allowed' => $allowed, 'attempts' => $attempts, 'retry_after' => $retryAfter];
    }
}

<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Test\Unit\Controller\Staff;

use Idea89\Assistant\Controller\Staff\Order;
use Idea89\Assistant\Model\OrderSanitizer;
use Idea89\Assistant\Model\OrderTrackingConfig;
use Idea89\Assistant\Model\PersonalizationConfig;
use Idea89\Assistant\Model\StaffAdminUrl;
use Idea89\Assistant\Model\StaffOrderPass;
use Idea89\Assistant\Model\StaffOrderRateLimit;
use Idea89\Assistant\Test\Unit\Model\StaffOrderPassTest;
use Magento\Framework\Api\SearchCriteria;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\State;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Api\Data\OrderInterface;
use Magento\Sales\Api\Data\OrderSearchResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Every rejected request and every miss must look identical (404
 * order_not_found); only the rate limit differs (429). Order contents only
 * come back for a good pass from an allowed dashboard origin.
 */
class OrderTest extends TestCase
{
    private const GOOD_ORIGIN = 'https://app.idea89.com';

    /**
     * @param ?string $pass            The ?pass= query value.
     * @param ?string $origin          The Origin header (null = absent).
     * @param list<OrderInterface> $orders What the repository finds.
     */
    private function build(
        ?string $pass,
        ?string $origin = self::GOOD_ORIGIN,
        array $orders = [],
        bool $developerMode = false,
        bool $allowed = true,
        bool $enabled = true,
        string $secret = StaffOrderPassTest::SECRET,
        string $apiKey = StaffOrderPassTest::API_KEY
    ): array {
        $jsonData = null;
        $jsonCode = 200;
        $headers = [];
        $json = $this->createMock(Json::class);
        $json->method('setData')->willReturnCallback(function ($d) use ($json, &$jsonData) {
            $jsonData = $d;
            return $json;
        });
        $json->method('setHttpResponseCode')->willReturnCallback(function (int $c) use ($json, &$jsonCode) {
            $jsonCode = $c;
            return $json;
        });
        $json->method('setHeader')->willReturnCallback(function (string $n, string $v) use ($json, &$headers) {
            $headers[$n] = $v;
            return $json;
        });
        $jsonFactory = $this->createMock(JsonFactory::class);
        $jsonFactory->method('create')->willReturn($json);

        $request = $this->createMock(HttpRequest::class);
        $request->method('getHeader')->willReturnCallback(
            fn (string $name) => $name === 'Origin' && $origin !== null ? $origin : false
        );
        $request->method('getParam')->willReturnCallback(
            fn (string $name) => $name === 'pass' ? $pass : null
        );

        $config = $this->createMock(OrderTrackingConfig::class);
        $config->method('isEnabled')->willReturn($enabled);
        $personalization = $this->createMock(PersonalizationConfig::class);
        $personalization->method('getSigningSecret')->willReturn($secret);
        $personalization->method('getApiKey')->willReturn($apiKey);

        $rateLimit = $this->createMock(StaffOrderRateLimit::class);
        $rateLimit->method('check')->willReturn(
            ['allowed' => $allowed, 'attempts' => $allowed ? 1 : 31, 'retry_after' => $allowed ? 0 : 1800]
        );

        $criteriaBuilder = $this->createMock(SearchCriteriaBuilder::class);
        $filters = [];
        $criteriaBuilder->method('addFilter')->willReturnCallback(
            function (string $f, $v) use ($criteriaBuilder, &$filters) {
                $filters[$f] = $v;
                return $criteriaBuilder;
            }
        );
        $criteriaBuilder->method('setPageSize')->willReturnSelf();
        $criteriaBuilder->method('create')->willReturn($this->createMock(SearchCriteria::class));
        $list = $this->createMock(OrderSearchResultInterface::class);
        $list->method('getItems')->willReturn($orders);
        $repository = $this->createMock(OrderRepositoryInterface::class);
        $repository->method('getList')->willReturn($list);

        $store = $this->createMock(Store::class);
        $store->method('getId')->willReturn(3);
        $storeManager = $this->createMock(StoreManagerInterface::class);
        $storeManager->method('getStore')->willReturn($store);

        $sanitizer = $this->createMock(OrderSanitizer::class);
        $sanitizer->method('sanitizeForStaff')->willReturn(['increment_id' => '100000023', 'email_match' => 'yes']);
        $adminUrl = $this->createMock(StaffAdminUrl::class);

        $state = $this->createMock(State::class);
        $state->method('getMode')->willReturn($developerMode ? State::MODE_DEVELOPER : State::MODE_PRODUCTION);

        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')->willReturnCallback(function (string $m, array $ctx = []) use (&$logged) {
            $logged[] = [$m, $ctx];
        });

        $controller = new Order(
            $jsonFactory,
            $request,
            $config,
            $personalization,
            new StaffOrderPass(),
            $rateLimit,
            $repository,
            $criteriaBuilder,
            $storeManager,
            $sanitizer,
            $adminUrl,
            $state,
            $logger
        );

        return [
            'controller' => $controller,
            'code' => &$jsonCode,
            'data' => &$jsonData,
            'headers' => &$headers,
            'filters' => &$filters,
            'logged' => &$logged,
            'repository' => $repository,
            'rateLimit' => $rateLimit,
        ];
    }

    private function pass(array $override = [], string $secret = StaffOrderPassTest::SECRET): string
    {
        // The controller verifies against the real clock; mint relative to now.
        $now = time();
        return StaffOrderPassTest::mint(array_merge(['iat' => $now - 5, 'exp' => $now + 115], $override), $secret);
    }

    private function order(): OrderInterface
    {
        $order = $this->createMock(OrderInterface::class);
        $order->method('getEntityId')->willReturn(45);
        return $order;
    }

    private function assertIdenticalNotFound(array $b, string $why): void
    {
        $this->assertSame(404, $b['code'], $why);
        $this->assertSame(['error' => 'order_not_found'], $b['data'], $why);
    }

    public function testEveryRejectionAndMissIsTheSame404(): void
    {
        $cases = [
            'bad mac' => $this->build($this->pass([], 'wrong-secret'), orders: [$this->order()]),
            'expired' => $this->build(
                $this->pass(['iat' => time() - 400, 'exp' => time() - 100]),
                orders: [$this->order()]
            ),
            'wrong aud' => $this->build($this->pass(['aud' => 'identity']), orders: [$this->order()]),
            'wrong store_ref' => $this->build($this->pass(['store_ref' => 'other']), orders: [$this->order()]),
            'missing origin' => $this->build($this->pass(), null, [$this->order()]),
            'wrong origin' => $this->build($this->pass(), 'https://evil.example', [$this->order()]),
            'dev origin in production' => $this->build($this->pass(), 'http://localhost:3001', [$this->order()]),
            'no pass' => $this->build(null, orders: [$this->order()]),
            'garbage pass' => $this->build('not.a.pass', orders: [$this->order()]),
            'tracking disabled' => $this->build($this->pass(), orders: [$this->order()], enabled: false),
            'no secret' => $this->build($this->pass(), orders: [$this->order()], secret: ''),
            'no api key' => $this->build($this->pass(), orders: [$this->order()], apiKey: ''),
            'order not found' => $this->build($this->pass(), orders: []),
        ];
        foreach ($cases as $why => $b) {
            $b['controller']->execute();
            $this->assertIdenticalNotFound($b, $why);
        }
    }

    public function testRejectionsNeverTouchTheRateLimiterOrTheOrderRepository(): void
    {
        $b = $this->build($this->pass([], 'wrong-secret'), orders: [$this->order()]);
        $b['rateLimit']->expects($this->never())->method('check');
        $b['repository']->expects($this->never())->method('getList');
        $b['controller']->execute();
    }

    public function testGoodPassFromAllowedOriginReturnsTheOrder(): void
    {
        $b = $this->build($this->pass(), orders: [$this->order()]);
        $b['controller']->execute();

        $this->assertSame(200, $b['code']);
        $this->assertSame(['order' => ['increment_id' => '100000023', 'email_match' => 'yes']], $b['data']);
        $this->assertSame('no-store', $b['headers']['Cache-Control']);
        $this->assertSame('Origin', $b['headers']['Vary']);
        $this->assertSame(self::GOOD_ORIGIN, $b['headers']['Access-Control-Allow-Origin']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Credentials', $b['headers']);
    }

    public function testTheOrderIsLookedUpByIncrementIdInTheCurrentStore(): void
    {
        $b = $this->build($this->pass(['order_ref' => '100000077']), orders: [$this->order()]);
        $b['controller']->execute();

        $this->assertSame('100000077', $b['filters']['increment_id']);
        $this->assertSame(3, $b['filters']['store_id']);
    }

    public function testCorsHeaderOnlyWhenTheOriginPassed(): void
    {
        foreach ([null, 'https://evil.example', 'http://localhost:3001'] as $origin) {
            $b = $this->build($this->pass(), $origin, [$this->order()]);
            $b['controller']->execute();
            $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $b['headers'], (string) $origin);
            $this->assertSame('no-store', $b['headers']['Cache-Control']);
            $this->assertSame('Origin', $b['headers']['Vary']);
        }
        $b = $this->build($this->pass(), 'https://evil.example', [$this->order()]);
        $b['controller']->execute();
        $this->assertNotSame('*', $b['headers']['Access-Control-Allow-Origin'] ?? null);
    }

    public function testDevOriginsOnlyInDeveloperMode(): void
    {
        foreach (['https://app.idea89.test', 'http://localhost:3001'] as $origin) {
            $b = $this->build($this->pass(), $origin, [$this->order()], developerMode: true);
            $b['controller']->execute();
            $this->assertSame(200, $b['code'], $origin);
            $this->assertSame($origin, $b['headers']['Access-Control-Allow-Origin']);
        }
        // Developer mode does not widen anything else.
        $b = $this->build($this->pass(), 'https://evil.example', [$this->order()], developerMode: true);
        $b['controller']->execute();
        $this->assertIdenticalNotFound($b, 'evil origin in developer mode');
    }

    public function testNotFoundResponseStillCarriesCorsForAnAllowedOrigin(): void
    {
        $b = $this->build($this->pass(), orders: []);
        $b['controller']->execute();
        $this->assertSame(self::GOOD_ORIGIN, $b['headers']['Access-Control-Allow-Origin']);
    }

    public function testRateLimitedReturns429WithRetryAfter(): void
    {
        $b = $this->build($this->pass(), orders: [$this->order()], allowed: false);
        $b['repository']->expects($this->never())->method('getList');
        $b['controller']->execute();

        $this->assertSame(429, $b['code']);
        $this->assertSame(['error' => 'rate_limited', 'retry_after' => 1800], $b['data']);
        $this->assertSame('1800', $b['headers']['Retry-After']);
        $this->assertSame(self::GOOD_ORIGIN, $b['headers']['Access-Control-Allow-Origin']);
    }

    public function testNotFoundOrdersStillCountTowardsTheRateLimit(): void
    {
        $b = $this->build($this->pass(), orders: []);
        $b['rateLimit']->expects($this->once())->method('check');
        $b['controller']->execute();
    }

    public function testLogsOutcomeOrderRefAndMemberButNeverThePassOrHashes(): void
    {
        $hash = hash('sha256', 'shopper@example.com');
        $pass = $this->pass(['email_hash' => $hash]);
        $b = $this->build($pass, orders: [$this->order()]);
        $b['controller']->execute();

        $this->assertCount(1, $b['logged']);
        $this->assertSame(['order_ref' => '100000023', 'member' => 'tm_123'], $b['logged'][0][1]);
        $dump = json_encode($b['logged']);
        $this->assertStringNotContainsString($hash, (string) $dump);
        $this->assertStringNotContainsString(explode('.', $pass)[0], (string) $dump);
        $this->assertStringContainsString('match', $b['logged'][0][0]);
    }
}

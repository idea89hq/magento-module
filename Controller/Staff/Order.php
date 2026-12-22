<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Controller\Staff;

use Idea89\Assistant\Model\OrderSanitizer;
use Idea89\Assistant\Model\OrderTrackingConfig;
use Idea89\Assistant\Model\PersonalizationConfig;
use Idea89\Assistant\Model\StaffAdminUrl;
use Idea89\Assistant\Model\StaffOrderPass;
use Idea89\Assistant\Model\StaffOrderRateLimit;
use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * GET /idea89/staff/order?pass=<pass>
 *
 * A team member opens an order from the idea89 Inbox. The dashboard gets a
 * 2-minute signed pass from the idea89 API and calls this endpoint straight
 * from the team member's browser, so order contents travel store -> browser
 * only. Contract: docs/live-chat/staff-order-endpoint.md.
 *
 * Checks run in the contract's order, all before any order lookup, and every
 * failure (and "no such order") is the same 404 `order_not_found`. Only the
 * rate limit differs (429). No session, cookie or customer state is read or
 * set, and the response never carries email, names, addresses, phone,
 * payment data or comments.
 *
 * Logging: one line per request with the outcome, order_ref and member. The
 * pass, hashes and order fields are never logged.
 */
class Order implements HttpGetActionInterface
{
    private const ORIGINS = ['https://app.idea89.com'];
    private const DEV_ORIGINS = ['https://app.idea89.test', 'http://localhost:3001'];

    public function __construct(
        private readonly JsonFactory $jsonFactory,
        private readonly RequestInterface $request,
        private readonly OrderTrackingConfig $config,
        private readonly PersonalizationConfig $personalization,
        private readonly StaffOrderPass $passVerifier,
        private readonly StaffOrderRateLimit $rateLimit,
        private readonly OrderRepositoryInterface $orderRepository,
        private readonly SearchCriteriaBuilder $criteriaBuilder,
        private readonly StoreManagerInterface $storeManager,
        private readonly OrderSanitizer $sanitizer,
        private readonly StaffAdminUrl $adminUrl,
        private readonly State $appState,
        private readonly LoggerInterface $logger
    ) {}

    public function execute(): ResultInterface
    {
        $result = $this->jsonFactory->create();
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setHeader('Vary', 'Origin', true);

        // Check 2 first so every later response can carry the CORS header
        // (an allowed browser must be able to read the 404/429 too).
        $origin = (string) ($this->request->getHeader('Origin') ?: '');
        $originOk = $this->isAllowedOrigin($origin);
        if ($originOk) {
            $result->setHeader('Access-Control-Allow-Origin', $origin, true);
        }

        // Check 1.
        $secret = $this->personalization->getSigningSecret();
        $apiKey = $this->personalization->getApiKey();
        if (!$this->config->isEnabled() || $secret === '' || $apiKey === '') {
            return $this->reject($result);
        }
        if (!$originOk) {
            return $this->reject($result);
        }

        // Checks 3-5.
        $pass = $this->request->getParam('pass');
        $claims = is_string($pass)
            ? $this->passVerifier->verify($pass, $secret, $apiKey, time())
            : null;
        if ($claims === null) {
            return $this->reject($result);
        }

        // Check 6: store-wide, counted on found and not-found alike.
        $storeId = (int) $this->storeManager->getStore()->getId();
        $gate = $this->rateLimit->check('store:' . $storeId);
        if (!$gate['allowed']) {
            $this->log('rate_limited', $claims);
            $result->setHeader('Retry-After', (string) $gate['retry_after'], true);
            return $result->setHttpResponseCode(429)
                ->setData(['error' => 'rate_limited', 'retry_after' => $gate['retry_after']]);
        }

        $criteria = $this->criteriaBuilder
            ->addFilter('increment_id', $claims['order_ref'])
            ->addFilter('store_id', $storeId)
            ->setPageSize(1)
            ->create();
        try {
            $items = $this->orderRepository->getList($criteria)->getItems();
        } catch (\Throwable $e) {
            $items = [];
        }
        if (empty($items)) {
            $this->log('not_found', $claims);
            return $this->notFound($result);
        }
        $order = reset($items);

        try {
            $payload = $this->sanitizer->sanitizeForStaff(
                $order,
                $claims['email_hash'],
                $claims['ship_hash'],
                $this->adminUrl->forOrder((int) $order->getEntityId())
            );
        } catch (\Throwable $e) {
            $this->log('not_found', $claims);
            return $this->notFound($result);
        }

        $this->log('match', $claims);
        return $result->setData(['order' => $payload]);
    }

    private function isAllowedOrigin(string $origin): bool
    {
        if ($origin === '') {
            return false;
        }
        if (in_array($origin, self::ORIGINS, true)) {
            return true;
        }
        return in_array($origin, self::DEV_ORIGINS, true) && $this->isDeveloperMode();
    }

    private function isDeveloperMode(): bool
    {
        try {
            return $this->appState->getMode() === State::MODE_DEVELOPER;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function reject(\Magento\Framework\Controller\Result\Json $result): ResultInterface
    {
        $this->logger->info('[idea89-staff-order] rejected');
        return $this->notFound($result);
    }

    private function notFound(\Magento\Framework\Controller\Result\Json $result): ResultInterface
    {
        return $result->setHttpResponseCode(404)->setData(['error' => 'order_not_found']);
    }

    /**
     * @param array{order_ref:string,member:string} $claims
     */
    private function log(string $outcome, array $claims): void
    {
        $this->logger->info('[idea89-staff-order] ' . $outcome, [
            'order_ref' => $claims['order_ref'],
            'member' => $claims['member'],
        ]);
    }
}

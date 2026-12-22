<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Builds the admin "view order" link for the staff order response without the
 * backend URL model: that model pulls in the admin session, and this endpoint
 * must not read or set any cookie. The link carries no secret key, so a store
 * with "Add Secret Key to URLs" on lands on the admin login/dashboard first
 * and the team member opens the order from there. Returns null whenever the
 * admin location cannot be worked out safely.
 */
class StaffAdminUrl
{
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager
    ) {}

    public function forOrder(int $orderEntityId): ?string
    {
        if ($orderEntityId <= 0) {
            return null;
        }
        try {
            $front = (string) $this->deploymentConfig->get('backend/frontName');
            if ($this->scopeConfig->isSetFlag('admin/url/use_custom_path')) {
                $front = (string) $this->scopeConfig->getValue('admin/url/custom_path');
            }
            $front = trim($front, '/');
            if ($front === '' || !preg_match('#^[A-Za-z0-9_\-/]+$#', $front)) {
                return null;
            }

            $base = $this->scopeConfig->isSetFlag('admin/url/use_custom')
                ? (string) $this->scopeConfig->getValue('admin/url/custom')
                : (string) $this->storeManager->getStore()->getBaseUrl(UrlInterface::URL_TYPE_WEB);
            if (!preg_match('#^https?://#i', $base)) {
                return null;
            }

            return rtrim($base, '/') . '/' . $front . '/sales/order/view/order_id/' . $orderEntityId . '/';
        } catch (\Throwable $e) {
            return null;
        }
    }
}

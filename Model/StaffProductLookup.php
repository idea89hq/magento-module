<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Product as ProductHelper;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Storefront URL and image for an ordered product, for the staff order view.
 * Returns nulls when the product is gone, disabled or not visible, so a link
 * is never offered to a page the shopper could not open either.
 */
class StaffProductLookup
{
    public function __construct(
        private readonly ProductRepositoryInterface $productRepository,
        private readonly ProductHelper $productHelper,
        private readonly StoreManagerInterface $storeManager
    ) {}

    /**
     * @return array{url:?string,image:?string}
     */
    public function find(int $productId): array
    {
        $none = ['url' => null, 'image' => null];
        if ($productId <= 0) {
            return $none;
        }
        try {
            $store = $this->storeManager->getStore();
            $product = $this->productRepository->getById($productId, false, (int) $store->getId());
            if (!$this->productHelper->canShow($product)) {
                return $none;
            }
            $file = (string) $product->getData('small_image');
            if ($file === '' || $file === 'no_selection') {
                $file = (string) $product->getData('image');
            }
            $image = ($file !== '' && $file !== 'no_selection')
                ? rtrim((string) $store->getBaseUrl(UrlInterface::URL_TYPE_MEDIA), '/')
                    . '/catalog/product/' . ltrim($file, '/')
                : null;
            $url = (string) $product->getProductUrl();
            return ['url' => $url !== '' ? $url : null, 'image' => $image];
        } catch (\Throwable $e) {
            return $none;
        }
    }
}

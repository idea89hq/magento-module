<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Test\Unit\Model\Sync;

use Idea89\Assistant\Model\Sync\ProductSerializer;
use Magento\Catalog\Model\Product;
use PHPUnit\Framework\TestCase;

/**
 * The card image is the product's main image, the one its own page shows.
 * The thumbnail came first and an unset one ('no_selection') stopped the
 * search, so a product with a main image synced with none and the chat
 * showed a placeholder, and a thumbnail set to another photo put that photo
 * on the card (d89 demo catalogue, 2026-10-31). Magento 1, WooCommerce and
 * the live GraphQL lookup already use the main image.
 */
class ProductSerializerImageTest extends TestCase
{
    private const BASE = 'https://shop.test';

    private function url(array $roles): ?string
    {
        $product = $this->getMockBuilder(Product::class)->disableOriginalConstructor()->onlyMethods(['getData'])->getMock();
        $product->method('getData')->willReturnCallback(fn ($key = '') => $roles[$key] ?? null);
        $s = (new \ReflectionClass(ProductSerializer::class))->newInstanceWithoutConstructor();
        return $s->getImageUrl($product, self::BASE);
    }

    public function testTheMainImageWins(): void
    {
        $this->assertSame(
            self::BASE . '/media/catalog/product/w/a/walnut-board.jpg',
            $this->url(['image' => '/w/a/walnut-board.jpg', 'small_image' => '/w/a/walnut-board.jpg', 'thumbnail' => '/o/a/oak-board.jpg'])
        );
    }

    public function testAnUnsetThumbnailDoesNotHideTheMainImage(): void
    {
        $this->assertSame(
            self::BASE . '/media/catalog/product/l/a/lamp.jpg',
            $this->url(['image' => '/l/a/lamp.jpg', 'small_image' => 'no_selection', 'thumbnail' => 'no_selection'])
        );
    }

    public function testFallsBackToTheListingImageThenTheThumbnail(): void
    {
        $this->assertSame(self::BASE . '/media/catalog/product/s/m/small.jpg', $this->url(['image' => 'no_selection', 'small_image' => '/s/m/small.jpg', 'thumbnail' => '/t/h/thumb.jpg']));
        $this->assertSame(self::BASE . '/media/catalog/product/t/h/thumb.jpg', $this->url(['thumbnail' => '/t/h/thumb.jpg']));
    }

    public function testNoImageInAnyRoleIsNull(): void
    {
        $this->assertNull($this->url(['image' => 'no_selection', 'small_image' => '', 'thumbnail' => 'no_selection']));
        $this->assertNull($this->url([]));
    }
}

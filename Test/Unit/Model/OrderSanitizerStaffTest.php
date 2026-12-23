<?php
/**
 * Copyright © 4K Technologies Ltd. All rights reserved.
 * See LICENSE file for license details.
 */

declare(strict_types=1);

namespace Idea89\Assistant\Test\Unit\Model;

use Idea89\Assistant\Model\OrderSanitizer;
use Idea89\Assistant\Model\StaffProductLookup;
use Idea89\Assistant\Model\TrackingUrlResolver;
use Magento\Framework\Pricing\PriceCurrencyInterface;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\Order\Address;
use Magento\Sales\Model\Order\Config as OrderConfig;
use Magento\Sales\Model\Order\Item;
use Magento\Sales\Model\Order\Status\History;
use PHPUnit\Framework\TestCase;

/**
 * The staff response shape: match flags are computed from hashes, nothing
 * personal is ever returned, and history never carries comments.
 */
class OrderSanitizerStaffTest extends TestCase
{
    private function sanitizer(): OrderSanitizer
    {
        $price = $this->createMock(PriceCurrencyInterface::class);
        $price->method('format')->willReturnCallback(
            fn (float $amount) => ($amount < 0 ? '-' : '') . '£' . number_format(abs($amount), 2)
        );
        $lookup = $this->createMock(StaffProductLookup::class);
        $lookup->method('find')->willReturn(['url' => 'https://store.example/candle.html', 'image' => null]);
        return new OrderSanitizer($this->createMock(TrackingUrlResolver::class), $price, $lookup);
    }

    private function history(string $status, string $at, string $comment = 'private note'): History
    {
        $h = $this->createMock(History::class);
        $h->method('getStatus')->willReturn($status);
        $h->method('getCreatedAt')->willReturn($at);
        $h->method('getComment')->willReturn($comment);
        return $h;
    }

    private function order(?string $postcode = 'SW1A 1AA', float $discount = -3.0, array $history = []): Order
    {
        $item = $this->createMock(Item::class);
        $item->method('getName')->willReturn('Lavender candle');
        $item->method('getSku')->willReturn('CAN-LAV');
        $item->method('getQtyOrdered')->willReturn(2.0);
        $item->method('getPrice')->willReturn(15.0);
        $item->method('getRowTotal')->willReturn(30.0);
        $item->method('getProductId')->willReturn(123);

        $config = $this->createMock(OrderConfig::class);
        $config->method('getStatusLabel')->willReturnCallback(fn (string $c) => ucfirst($c));

        $order = $this->createMock(Order::class);
        $order->method('getAllVisibleItems')->willReturn([$item]);
        $order->method('getOrderCurrencyCode')->willReturn('GBP');
        $order->method('getStatus')->willReturn('complete');
        $order->method('getStatusLabel')->willReturn('Complete');
        $order->method('getUpdatedAt')->willReturn('2026-12-04 08:00:00');
        $order->method('getCreatedAt')->willReturn('2026-12-01 10:20:30');
        $order->method('getIncrementId')->willReturn('100000023');
        $order->method('getSubtotal')->willReturn(30.0);
        $order->method('getShippingAmount')->willReturn(4.5);
        $order->method('getDiscountAmount')->willReturn($discount);
        $order->method('getGrandTotal')->willReturn(31.5);
        $order->method('getShippingDescription')->willReturn('Royal Mail Tracked 48');
        $order->method('getCustomerEmail')->willReturn(' Shopper@Example.com ');
        $order->method('getTracksCollection')->willReturn([]);
        $order->method('getStatusHistories')->willReturn($history);
        $order->method('getConfig')->willReturn($config);
        if ($postcode === null) {
            $order->method('getShippingAddress')->willReturn(null);
        } else {
            $address = $this->createMock(Address::class);
            $address->method('getPostcode')->willReturn($postcode);
            $order->method('getShippingAddress')->willReturn($address);
        }
        return $order;
    }

    public function testShapeMatchesTheContract(): void
    {
        $out = $this->sanitizer()->sanitizeForStaff($this->order(), null, null, 'https://store.example/admin/x/');

        $this->assertSame('100000023', $out['increment_id']);
        $this->assertSame('complete', $out['status']);
        $this->assertSame('GBP', $out['currency']);
        $this->assertSame('2026-12-01T10:20:30+00:00', $out['placed_at']);
        $this->assertSame('£30.00', $out['subtotal_formatted']);
        $this->assertSame('£4.50', $out['shipping_formatted']);
        $this->assertSame('-£3.00', $out['discount_formatted']);
        $this->assertSame('£31.50', $out['total_formatted']);
        $this->assertSame('Royal Mail Tracked 48', $out['shipping_method']);
        $this->assertSame('https://store.example/admin/x/', $out['admin_url']);
        $this->assertSame([
            'name' => 'Lavender candle',
            'sku' => 'CAN-LAV',
            'qty' => 2,
            'price_formatted' => '£15.00',
            'row_total_formatted' => '£30.00',
            'product_id' => '123',
            'url' => 'https://store.example/candle.html',
            'image' => null,
        ], $out['items'][0]);
    }

    public function testNoDiscountIsNull(): void
    {
        $out = $this->sanitizer()->sanitizeForStaff($this->order(discount: 0.0), null, null, null);
        $this->assertNull($out['discount_formatted']);
        $this->assertNull($out['admin_url']);
    }

    public function testEmailMatchYesNoNotGiven(): void
    {
        $s = $this->sanitizer();
        $right = hash('sha256', 'shopper@example.com');
        $wrong = hash('sha256', 'other@example.com');

        $this->assertSame('yes', $s->sanitizeForStaff($this->order(), $right, null, null)['email_match']);
        $this->assertSame('no', $s->sanitizeForStaff($this->order(), $wrong, null, null)['email_match']);
        $this->assertSame('not_given', $s->sanitizeForStaff($this->order(), null, null, null)['email_match']);
    }

    public function testShipMatchYesNoNotGiven(): void
    {
        $s = $this->sanitizer();
        $right = hash('sha256', 'SW1A1AA');
        $wrong = hash('sha256', 'M11AE');

        $this->assertSame('yes', $s->sanitizeForStaff($this->order(), null, $right, null)['ship_match']);
        $this->assertSame('no', $s->sanitizeForStaff($this->order(), null, $wrong, null)['ship_match']);
        $this->assertSame('not_given', $s->sanitizeForStaff($this->order(), null, null, null)['ship_match']);
        // No shipping address (virtual order) is not_given even when a hash was supplied.
        $this->assertSame('not_given', $s->sanitizeForStaff($this->order(postcode: null), null, $right, null)['ship_match']);
    }

    public function testPostcodeNormalisation(): void
    {
        $this->assertSame('SW1A1AA', OrderSanitizer::normalisePostcode('sw1a 1aa'));
        $this->assertSame('M11AE', OrderSanitizer::normalisePostcode(" m1-1ae\n"));
    }

    public function testHistoryIsStatusChangesOnlyOldestFirstWithoutComments(): void
    {
        $history = [
            $this->history('complete', '2026-12-03 09:00:00', 'secret refund note'),
            $this->history('pending', '2026-12-01 10:20:30'),
            $this->history('processing', '2026-12-02 09:00:00'),
            $this->history('processing', '2026-12-02 12:00:00', 'a comment, same status'),
        ];
        $out = $this->sanitizer()->sanitizeForStaff($this->order(history: $history), null, null, null);

        $this->assertSame(['Pending', 'Processing', 'Complete'], array_column($out['history'], 'status_label'));
        $this->assertSame('2026-12-01T10:20:30+00:00', $out['history'][0]['at']);
        $this->assertStringNotContainsString('secret', (string) json_encode($out));
        foreach ($out['history'] as $row) {
            $this->assertSame(['status_label', 'at'], array_keys($row));
        }
    }

    public function testHistoryEndsAtTheCurrentStatusWhenMagentoWroteNoRowForIt(): void
    {
        // A shipment completes the order without a history row: the list stopped at Processing.
        $history = [
            $this->history('pending', '2026-12-01 10:20:30'),
            $this->history('processing', '2026-12-02 09:00:00'),
        ];
        $out = $this->sanitizer()->sanitizeForStaff($this->order(history: $history), null, null, null);

        $this->assertSame(['Pending', 'Processing', 'Complete'], array_column($out['history'], 'status_label'));
        $this->assertSame('2026-12-04T08:00:00+00:00', $out['history'][2]['at']);
    }

    public function testHistoryIsCappedAtTwenty(): void
    {
        $history = [];
        for ($i = 0; $i < 30; $i++) {
            $history[] = $this->history($i % 2 ? 'pending' : 'processing', sprintf('2026-11-%02d 10:00:00', $i + 1));
        }
        $out = $this->sanitizer()->sanitizeForStaff($this->order(history: $history), null, null, null);
        $this->assertCount(20, $out['history']);
    }

    public function testResponseHasNoPersonalOrPaymentKeysOrValues(): void
    {
        $out = $this->sanitizer()->sanitizeForStaff(
            $this->order(),
            hash('sha256', 'shopper@example.com'),
            hash('sha256', 'SW1A1AA'),
            null
        );
        $json = (string) json_encode($out);

        $this->assertStringNotContainsStringIgnoringCase('shopper@example.com', $json);
        $this->assertStringNotContainsString('SW1A', $json);
        $banned = ['email', 'customer', 'address', 'street', 'postcode', 'phone', 'telephone', 'firstname',
            'lastname', 'payment', 'comment'];
        $keys = [];
        $walk = static function (array $a) use (&$walk, &$keys): void {
            foreach ($a as $k => $v) {
                $keys[] = (string) $k;
                if (is_array($v)) {
                    $walk($v);
                }
            }
        };
        $walk($out);
        foreach ($keys as $key) {
            $this->assertNotContains($key, ['ip', 'ip_address', 'remote_ip', 'ssn'], "key $key");
            foreach ($banned as $word) {
                if ($key === 'email_match') {
                    continue;
                }
                $this->assertStringNotContainsString($word, strtolower($key), "key $key");
            }
        }
    }
}
